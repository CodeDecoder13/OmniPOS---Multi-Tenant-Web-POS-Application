<?php

namespace App\Services\SociaMart;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Tenant;
use App\Models\Tenant\Customer;
use App\Models\Tenant\Order;
use App\Models\Tenant\Payment;
use App\Models\Tenant\Refund;
use App\Models\Tenant\RefundItem;
use App\Services\Tenant\RefundService;
use App\Models\Tenant\SociamartItemLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shows a SociaMart online order under Orders (and its buyer under Customers).
 *
 * Stock is handled by SociaMartStockService; this only writes the sales record, so it never moves stock.
 * Every method is safe to repeat (orders are unique per store by number) and never throws: a failed mirror
 * must not stop the stock cursor.
 */
class MirrorSociaMartOrder
{
    public const NOTE = 'SociaMart online order';

    /** How many orders could not be shown since the last reset; the puller reads it to schedule another replay. */
    public int $failures = 0;

    public const CHANNEL = 'sociamart';

    /** @param array<string,mixed> $order the raw order event */
    public function placed(Tenant $tenant, int $branchId, string $number, array $order): void
    {
        $this->safely($tenant, $number, function () use ($tenant, $branchId, $number, $order) {
            $items = $this->items($tenant, $order['lines'] ?? null);
            if ($items === []) {
                return;
            }

            $sum = round(array_sum(array_column($items, 'subtotal')), 2);
            $subtotal = $this->money($order['subtotal'] ?? null) ?? $sum;
            $total = $this->money($order['total'] ?? null) ?? $subtotal;
            $shipping = $this->money($order['shipping_fee'] ?? null) ?? 0.0;
            $discount = $this->money($order['discount'] ?? null) ?? max(0, round($subtotal + $shipping - $total, 2));
            $method = is_string($order['payment_method'] ?? null) ? Str::limit(trim($order['payment_method']), 40, '') : '';

            DB::transaction(function () use ($tenant, $branchId, $number, $order, $items, $subtotal, $total, $discount, $shipping, $method) {
                $status = $this->statusFor($order);
                $existing = Order::forTenant($tenant)->where('order_number', $number)->lockForUpdate()->first();
                if ($existing) {
                    // Seen before (history replay): fill in what the earlier, poorer event could not say.
                    $this->enrich($tenant, $existing, $order, $items, $subtotal, $total, $discount, $shipping, $status);

                    return;
                }

                $created = $this->placedAt($order['placed_at'] ?? null);
                $row = Order::create([
                    'tenant_id' => $tenant->id, 'branch_id' => $branchId, 'customer_id' => $this->customer($tenant, $order['buyer'] ?? null)?->id,
                    'order_number' => $number, 'subtotal' => $subtotal, 'discount_amount' => $discount,
                    'tax_amount' => 0, 'shipping_amount' => $shipping, 'channel' => self::CHANNEL, 'total' => $total, 'refunded_amount' => 0, 'notes' => self::NOTE.($method !== '' ? " ({$method})" : ''),
                    'order_type' => OrderType::TakeOut, 'status' => $status, 'created_by' => $tenant->owner_id,
                    'receipt_token' => Str::random(40),
                ]);
                if ($created) {
                    $row->forceFill(['created_at' => $created, 'updated_at' => $created])->saveQuietly();
                }
                $row->items()->createMany($items);
                $this->recordPayment($row, $order, $created);
            });
        });
    }

    public function cancelled(Tenant $tenant, string $number): void
    {
        $this->safely($tenant, $number, function () use ($tenant, $number) {
            $row = Order::forTenant($tenant)->where('order_number', $number)->first();
            if ($row && in_array($row->status, [OrderStatus::Completed, OrderStatus::Pending], true)) {
                $row->forceFill(['status' => OrderStatus::Voided, 'voided_at' => now(), 'void_reason' => 'Cancelled on SociaMart'])->save();
            }
        });
    }

    /** @param array<string,int>|null $lines variant_id => quantity returned; null returns the whole order */
    public function returned(Tenant $tenant, string $number, string $returnId, ?array $lines): void
    {
        // Defence in depth: the feed reader already limits quantities to 1..100000, but a refund must never be built from
        // a quantity below 1 (a quantity of -1 on a 10.00 item once produced a refund of -10.00).
        foreach ($lines ?? [] as $qty) {
            if (! is_int($qty) || $qty < 1) {
                Log::warning('SociaMart return ignored: a returned quantity is below 1.', ['store' => $tenant->slug, 'order' => $number, 'return' => $returnId]);

                return;
            }
        }

        $this->safely($tenant, $number, function () use ($tenant, $number, $returnId, $lines) {
            DB::transaction(function () use ($tenant, $number, $returnId, $lines) {
                $row = Order::forTenant($tenant)->where('order_number', $number)->lockForUpdate()->first();
                if (! $row || $row->status === OrderStatus::Voided) {
                    return;
                }
                // One refund per return id, recorded in its own table (not in the order notes), so a replayed event cannot refund twice.
                $isNew = DB::table('sociamart_order_returns')->insertOrIgnore([
                    'tenant_id' => $tenant->id, 'order_number' => $number, 'return_id' => $returnId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($isNew === 0) {
                    return;
                }

                // Everything below is whole centavos, so the refund lines, the refund total and the payment parts always agree.
                $remaining = max(0, $this->cents($row->total) - $this->cents($row->refunded_amount));
                $plan = $this->refundPlan($tenant, $row, $returnId, $lines, $remaining);
                $refundCents = $plan['refund'];
                if ($refundCents <= 0) {
                    // Nothing to refund: forget the id so a corrected event can still be applied.
                    DB::table('sociamart_order_returns')->where('tenant_id', $tenant->id)->where('order_number', $number)->where('return_id', $returnId)->delete();
                    Log::warning('SociaMart return ignored: the refund amount is not positive.', ['store' => $tenant->slug, 'order' => $number, 'return' => $returnId]);

                    return;
                }

                DB::table('sociamart_order_returns')->where('tenant_id', $tenant->id)->where('order_number', $number)->where('return_id', $returnId)
                    ->update(['amount' => $refundCents / 100, 'lines' => $lines === null ? null : json_encode($lines)]);

                $refunded = min($this->cents($row->total), $this->cents($row->refunded_amount) + $refundCents) / 100;
                $this->recordRefund($tenant, $row, $plan, $lines === null);
                $row->forceFill([
                    'refunded_amount' => $refunded,
                    'status' => $refunded >= (float) $row->total ? OrderStatus::Refunded : $row->status,
                ])->save();
            });
        });
    }

    private function cents(mixed $money): int
    {
        return (int) round((float) $money * 100);
    }

    /**
     * Splits $total whole centavos over $weights in proportion (largest remainder, ties to the earlier key), so the
     * parts are never negative and always add up to exactly $total.
     *
     * @param  array<int|string,int>  $weights
     * @return array<int|string,int>
     */
    private function apportion(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $parts = array_fill_keys(array_keys($weights), 0);
        if ($total <= 0 || $sum <= 0) {
            return $parts;
        }
        $rest = [];
        foreach ($weights as $key => $weight) {
            $parts[$key] = intdiv($total * $weight, $sum);
            $rest[$key] = ($total * $weight) % $sum;
        }
        $left = $total - array_sum($parts);
        $order = array_keys($weights);
        $position = array_flip($order);
        usort($order, fn ($a, $b) => $rest[$b] <=> $rest[$a] ?: $position[$a] <=> $position[$b]);
        foreach (array_slice($order, 0, $left) as $key) {
            $parts[$key]++;
        }

        return $parts;
    }

    /**
     * What the buyer actually paid for the returned lines, in centavos: each item's price minus its share of the order
     * discount. Shipping comes back only once every item on the order has been returned (that last return gets whatever
     * is left, shown as its own amount, so the refunds add up to the order total to the centavo).
     *
     * @param  array<string,int>|null  $lines  variant_id => quantity returned; null returns what is left of every line
     * @return array{refund:int, shipping:int, items:list<array{order_item_id:int,quantity:int,cents:int}>}
     */
    private function refundPlan(Tenant $tenant, Order $row, string $returnId, ?array $lines, int $remaining): array
    {
        $items = $row->items()->get();
        $refundedQty = RefundItem::whereIn('order_item_id', $items->pluck('id'))
            ->groupBy('order_item_id')->selectRaw('order_item_id, SUM(quantity) as qty')->pluck('qty', 'order_item_id');

        $wanted = []; // order_item_id => quantity to refund
        if ($lines === null) {
            foreach ($items as $item) {
                $wanted[$item->id] = $item->quantity;
            }
        } else {
            $links = SociamartItemLink::forTenant($tenant)->whereIn('sociamart_variant_id', array_map('strval', array_keys($lines)))->pluck('product_id', 'sociamart_variant_id');
            foreach ($lines as $variant => $qty) {
                $item = $links->has((string) $variant) ? $items->firstWhere('product_id', $links[(string) $variant]) : null;
                if (! $item || $item->quantity < 1) {
                    // No linked product on this order: the line cannot be priced, so it refunds 0. Flag it so a person can refund it by hand.
                    Log::warning('SociaMart return line refunds 0: no linked product for this variant on the order.', ['store' => $tenant->slug, 'order' => $row->order_number, 'return' => $returnId, 'variant' => (string) $variant]);

                    continue;
                }
                $wanted[$item->id] = ($wanted[$item->id] ?? 0) + $qty;
            }
        }

        // What the buyer paid per item: its price less its share of the order discount, shared out in whole centavos.
        $priceCents = $items->mapWithKeys(fn ($item) => [$item->id => $this->cents($item->subtotal)])->all();
        $discountShare = $this->apportion(min($this->cents($row->discount_amount), array_sum($priceCents)), $priceCents);

        $planned = [];
        $itemsCents = 0;
        foreach ($wanted as $itemId => $qty) {
            $item = $items->firstWhere('id', $itemId);
            $done = (int) ($refundedQty[$itemId] ?? 0);
            $qty = min($qty, $item->quantity - $done); // never refund a unit twice
            if ($qty > 0) {
                // Unit k of an item is worth round(paid * k / quantity) cumulatively, so every return of an item adds up to
                // exactly what the buyer paid for it, however many returns it is split into.
                $paid = $priceCents[$itemId] - $discountShare[$itemId];
                $cum = fn (int $k) => intdiv(2 * $paid * $k + $item->quantity, 2 * $item->quantity);
                $cents = $cum($done + $qty) - $cum($done);
                $planned[] = ['order_item_id' => $itemId, 'quantity' => $qty, 'cents' => $cents];
                $itemsCents += $cents;
            }
        }

        $final = $lines === null || $this->everythingReturned($tenant, $row, $items, $lines, $returnId);
        $refund = ($final && ($planned !== [] || $lines === null)) ? $remaining : min($itemsCents, $remaining);
        if ($itemsCents > $refund) {
            // Never more than what is left of the order: take the excess off the last lines so the lines still add up.
            $excess = $itemsCents - $refund;
            for ($i = count($planned) - 1; $i >= 0 && $excess > 0; $i--) {
                $cut = min($excess, $planned[$i]['cents']);
                $planned[$i]['cents'] -= $cut;
                $excess -= $cut;
            }
            $itemsCents = $refund;
        }

        return ['refund' => $refund, 'shipping' => $refund - $itemsCents, 'items' => $planned];
    }

    /**
     * Writes the same refund records a till refund does (refund, refund lines, a negative payment), so top products, the
     * payments chart and commissions net the return like the revenue trend already does. It never moves stock: SociaMart
     * handles its own stock, and the mirror only writes the sales record.
     *
     * @param  array{refund:int, shipping:int, items:list<array{order_item_id:int,quantity:int,cents:int}>}  $plan
     */
    private function recordRefund(Tenant $tenant, Order $row, array $plan, bool $wholeOrder): void
    {
        $amount = $plan['refund'];
        // Returned shipping is its own amount, so the refund total is never an unexplained gap above its lines.
        $reason = 'SociaMart return'.($plan['shipping'] > 0 ? sprintf(' (items %s + shipping %s)', number_format(($amount - $plan['shipping']) / 100, 2, '.', ''), number_format($plan['shipping'] / 100, 2, '.', '')) : '');

        $record = Refund::create([
            'tenant_id' => $tenant->id, 'order_id' => $row->id,
            'refund_number' => app(RefundService::class)->generateRefundNumber($tenant),
            'type' => $wholeOrder ? 'full' : 'partial', 'amount' => $amount / 100,
            'reason' => $reason, 'created_by' => null,
        ]);
        foreach ($plan['items'] as $line) {
            $record->items()->create(['order_item_id' => $line['order_item_id'], 'quantity' => $line['quantity'], 'amount' => $line['cents'] / 100]);
        }
        foreach ($this->splitAcrossPayments($row, $amount) as $method => $part) {
            $row->payments()->create([
                'refund_id' => $record->id, 'amount' => -($part / 100), 'method' => $method,
                'status' => PaymentStatus::Completed, 'paid_at' => now(), 'reference_number' => "REFUND:{$record->refund_number}",
            ]);
        }
    }

    /**
     * Splits a refund (whole centavos) over the order's original payment methods in proportion to what was really paid
     * with each. Only completed payments count: a failed or pending one never took money, so it gets no refund. An order
     * with no completed payment to go by refunds as Online.
     *
     * @return array<string,int> method value => positive centavos
     */
    private function splitAcrossPayments(Order $row, int $amount): array
    {
        $paid = [];
        $payments = $row->payments()->whereNull('refund_id')->where('status', PaymentStatus::Completed->value)->where('amount', '>', 0)->orderBy('id')->get();
        foreach ($payments as $payment) {
            $key = $payment->method instanceof \BackedEnum ? $payment->method->value : (string) $payment->method;
            $paid[$key] = ($paid[$key] ?? 0) + $this->cents($payment->amount);
        }
        if (array_sum($paid) <= 0) {
            return [PaymentMethod::Online->value => $amount];
        }

        return array_filter($this->apportion($amount, $paid), fn (int $part) => $part > 0) ?: [PaymentMethod::Online->value => $amount];
    }

    /** True when this return, together with the earlier ones, covers every unit on the order. Unknown earlier lines count as nothing. */
    private function everythingReturned(Tenant $tenant, Order $row, $items, array $lines, string $returnId): bool
    {
        $returned = [];
        $earlier = DB::table('sociamart_order_returns')->where('tenant_id', $tenant->id)->where('order_number', $row->order_number)
            ->where('return_id', '!=', $returnId)->whereNotNull('lines')->pluck('lines');
        $all = $earlier->map(fn ($json) => json_decode($json, true) ?: [])->push($lines);
        $variantProduct = SociamartItemLink::forTenant($tenant)->pluck('product_id', 'sociamart_variant_id');
        foreach ($all as $set) {
            foreach ($set as $variant => $qty) {
                $product = $variantProduct[(string) $variant] ?? null;
                if ($product !== null) {
                    $returned[$product] = ($returned[$product] ?? 0) + (int) $qty;
                }
            }
        }

        foreach ($items as $item) {
            if ($item->product_id === null || ($returned[$item->product_id] ?? 0) < $item->quantity) {
                return false;
            }
        }

        return $items->isNotEmpty();
    }

    /** Waiting for payment shows as pending; cancelled shows as voided; everything else is a sale. */
    private function statusFor(array $order): OrderStatus
    {
        $state = Str::lower((string) ($order['order_status'] ?? ''));
        $payment = Str::lower((string) ($order['payment_status'] ?? ''));

        return match (true) {
            in_array($state, ['cancelled', 'canceled'], true) => OrderStatus::Voided,
            in_array($payment, ['pending', 'unpaid', 'awaiting_payment', 'pending_payment'], true), str_contains($state, 'pending') => OrderStatus::Pending,
            default => OrderStatus::Completed,
        };
    }

    /** @param list<array<string,mixed>> $items */
    private function enrich(Tenant $tenant, Order $row, array $order, array $items, float $subtotal, float $total, float $discount, float $shipping, OrderStatus $status): void
    {
        $row->channel ??= self::CHANNEL;
        if ($row->customer_id === null && ($customer = $this->customer($tenant, $order['buyer'] ?? null))) {
            $row->customer_id = $customer->id;
        }

        // Real figures (and a changed payment state) only once SociaMart sends them, and never after money went back.
        // A voided order still gets its figures (shipping included) because no money moved; its status and lines stay as they are.
        if (isset($order['total']) && (float) $row->refunded_amount === 0.0 && $row->status !== OrderStatus::Refunded) {
            $row->fill(['subtotal' => $subtotal, 'total' => $total, 'discount_amount' => $discount, 'shipping_amount' => $shipping]);
            if ($row->status !== OrderStatus::Voided) {
                if ($row->status === OrderStatus::Pending && $status === OrderStatus::Completed || $row->status === OrderStatus::Completed && $status === OrderStatus::Pending) {
                    $row->status = $status;
                }
                $this->syncLines($row, $items);
            }
        }

        if ($row->isDirty()) {
            $row->save();
        }

        // Fills in the payment of an order imported before payments were read, and moves it from unpaid to paid.
        $this->recordPayment($row, $order, null);
    }

    /**
     * Updates the order's lines where they are and adds new ones; a line already shown is never deleted or re-created,
     * so anything that points at it (a refund, a report) keeps working and the screen stays stable between replays.
     *
     * @param  list<array<string,mixed>>  $items
     */
    private function syncLines(Order $row, array $items): void
    {
        $existing = $row->items()->orderBy('id')->get();
        $pool = [];
        foreach ($existing as $line) {
            $pool[$line->product_id !== null ? 'p'.$line->product_id : 'n'.$line->product_name][] = $line;
        }
        foreach ($items as $item) {
            $key = $item['product_id'] !== null ? 'p'.$item['product_id'] : 'n'.$item['product_name'];
            $line = isset($pool[$key]) ? array_shift($pool[$key]) : null;
            if ($line) {
                $line->fill($item);
                if ($line->isDirty()) {
                    $line->save();
                }
            } else {
                $row->items()->create($item);
            }
        }
    }

    /**
     * Keeps one payment row per online order, as SociaMart reports it. An unpaid cash-on-delivery order stays pending;
     * nothing here marks an order paid unless the feed says so, and nothing here touches stock.
     *
     * @param  array<string,mixed>  $order
     */
    private function recordPayment(Order $row, array $order, ?Carbon $placedAt): void
    {
        $method = PaymentMethod::fromFeed($order['payment_method'] ?? null);
        $status = PaymentStatus::fromFeed($order['payment_status'] ?? null);
        if ($method === null || $status === null) {
            return;
        }

        $payment = $row->payments()->whereNull('refund_id')->lockForUpdate()->first();
        if (! $payment) {
            $paidAt = $status === PaymentStatus::Completed ? ($placedAt ?? $row->created_at ?? now()) : null;
            $payment = $row->payments()->create([
                'amount' => $row->total, 'method' => $method, 'status' => $status, 'paid_at' => $paidAt,
                'reference_number' => $this->reference($order),
            ]);
            $stamp = $placedAt ?? $row->created_at;
            if ($stamp) {
                $payment->forceFill(['created_at' => $stamp, 'updated_at' => $stamp])->saveQuietly();
            }

            return;
        }

        $payment->method = $method;
        // Only forward: pending becomes paid or failed; a settled payment is never reopened by a replay.
        if ($payment->status === PaymentStatus::Pending && $status !== PaymentStatus::Pending) {
            $payment->status = $status;
            $payment->paid_at = $status === PaymentStatus::Completed ? now() : null;
        }
        if ($payment->status === PaymentStatus::Completed && $status === PaymentStatus::Refunded) {
            $payment->status = PaymentStatus::Refunded;
        }
        $payment->reference_number ??= $this->reference($order);
        if ((float) $row->refunded_amount === 0.0) {
            $payment->amount = $row->total;
        }
        if ($payment->isDirty()) {
            $payment->save();
        }
    }

    private function reference(array $order): ?string
    {
        $ref = $order['payment_reference'] ?? $order['payment_ref'] ?? null;

        return is_string($ref) && trim($ref) !== '' ? Str::limit(trim($ref), 250, '') : null;
    }

    /** @return list<array<string,mixed>> */
    private function items(Tenant $tenant, mixed $lines): array
    {
        if (! is_array($lines)) {
            return [];
        }

        $links = SociamartItemLink::forTenant($tenant)->with('product:id,name,price')->get()->keyBy('sociamart_variant_id');
        $items = [];
        foreach ($lines as $line) {
            $variant = is_array($line) && is_scalar($line['variant_id'] ?? null) ? (string) $line['variant_id'] : '';
            $qty = is_array($line) ? ($line['quantity'] ?? null) : null;
            if ($variant === '' || ! is_int($qty) || $qty < 1) {
                continue;
            }

            $product = $links->get($variant)?->product;
            $price = $this->money($line['unit_price'] ?? $line['price'] ?? null) ?? (float) ($product?->price ?? 0);
            $name = is_string($line['name'] ?? null) && trim($line['name']) !== '' ? trim($line['name']) : ($product?->name ?? 'SociaMart item');
            $items[] = [
                'product_id' => $product?->id, 'product_name' => Str::limit($name, 250, ''), 'product_price' => $price,
                'quantity' => $qty, 'subtotal' => $this->money($line['line_total'] ?? null) ?? round($price * $qty, 2),
            ];
        }

        return $items;
    }

    /**
     * Finds the store's customer by email, then by phone; a new buyer is added, an existing one is left as it is.
     * Phones are unique per store but family members share one, so a number already held by a different person
     * (another email) is not reused: that buyer is added without the number. An order is never blocked by a buyer.
     */
    private function customer(Tenant $tenant, mixed $buyer): ?Customer
    {
        if (! is_array($buyer)) {
            return null;
        }
        $email = is_string($buyer['email'] ?? null) ? Str::lower(trim($buyer['email'])) : '';
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 255 ? $email : '';
        $phone = is_string($buyer['phone'] ?? null) ? Str::limit(trim($buyer['phone']), 50, '') : '';
        $name = is_string($buyer['name'] ?? null) ? Str::limit(trim($buyer['name']), 250, '') : '';
        if ($email === '' && $phone === '') {
            return null;
        }

        if ($email !== '' && ($byEmail = Customer::forTenant($tenant)->whereRaw('lower(email) = ?', [$email])->first())) {
            return $byEmail;
        }

        $byPhone = $phone !== '' ? Customer::forTenant($tenant)->where('phone', $phone)->first() : null;
        if ($byPhone && ($email === '' || $byPhone->email === null || Str::lower((string) $byPhone->email) === $email)) {
            return $byPhone;
        }

        return Customer::create([
            'tenant_id' => $tenant->id, 'name' => $name !== '' ? $name : ($email ?: $phone),
            'email' => $email ?: null, 'phone' => $byPhone ? null : ($phone ?: null), 'is_active' => true, 'created_by' => $tenant->owner_id,
        ]);
    }

    private function money(mixed $v): ?float
    {
        return is_numeric($v) && $v >= 0 && $v <= 99999999 ? round((float) $v, 2) : null;
    }

    private function placedAt(mixed $v): ?Carbon
    {
        try {
            return is_string($v) && $v !== '' ? Carbon::parse($v) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function safely(Tenant $tenant, string $number, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            $this->failures++;
            // Stock is already handled, so just ask the puller to replay the feed within the hour: the replay shows it.
            DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->where('backfill_stage', '>=', 2)->update(['backfill_stage' => 1]);
            Log::warning('SociaMart order could not be shown under Orders.', ['store' => $tenant->slug, 'order' => $number, 'error' => class_basename($e)]);
        }
    }
}
