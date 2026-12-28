<?php

namespace Tests\Feature\SociaMart;

use App\Enums\AdjustmentType;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Tenant\Customer;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\InventoryAdjustment;
use App\Models\Tenant\Order;
use App\Models\Tenant\SociamartItemLink;
use App\Services\SociaMart\PullSociaMartOrders;
use App\Services\Tenant\InventoryService;
use App\Services\Tenant\OrderService;
use App\Services\Tenant\SociaMartStockService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rules\Enum;

class SociaMartOrdersTest extends SociaMartApiTestCase
{
    private function placed(string $no, array $lines): array
    {
        return ['order_number' => $no, 'status' => 'placed', 'store_slug' => 'a', 'lines' => $lines];
    }

    private function line(string $variant, $q): array
    {
        return ['variant_id' => $variant, 'quantity' => $q];
    }

    /** Fakes the orders feed: $pages is a list of order lists, served in turn; stock-result answers with $report. */
    private function feed(array $pages, $report = null): void
    {
        $i = 0;
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/pos/v1/sellers/a/orders?*' => function ($request) use ($pages, &$i) {
                parse_str(parse_url($request->url(), PHP_URL_QUERY), $q);
                $n = ! empty($q['after']) ? (int) substr($q['after'], 1) : 0; // cursors look like "c3"
                $orders = $pages[$n] ?? [];

                return Http::response(['store_slug' => 'a', 'orders' => $orders, 'next_cursor' => $orders ? 'c'.($n + 1) : ($q['after'] ?? null), 'has_more' => isset($pages[$n + 1])]);
            },
            'sm.test/api/pos/v1/sellers/a/orders/*/stock-result' => $report ?? Http::response(['store_slug' => 'a', 'ok' => true]),
            'sm.test/api/pos/v1/sellers/*/stock' => Http::response(['ok' => true]),
        ]);
    }

    private function pull($tenant): bool
    {
        return app(PullSociaMartOrders::class)->handle($tenant);
    }

    private function reports(): array
    {
        return array_map(fn ($r) => $r->data(), $this->apiRequests('/stock-result'));
    }

    private function cursor($tenant): ?string
    {
        return DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->value('cursor');
    }

    public function test_same_order_number_delivered_twice_lowers_stock_once(): void
    {
        [$tenant, $online, $shop, $p] = $this->store('a', 10);
        $order = $this->placed('ORD-1', [$this->line('v1', 3)]);
        $this->feed([[$order, $order], [$order]]); // twice in one page, again on the next page

        $this->assertTrue($this->pull($tenant));

        $this->assertSame(7, $this->on($p, $online));
        $this->assertSame(50, $this->on($p, $shop), 'other branches are never touched');
        $this->assertSame(1, DB::table('stock_deductions')->count());
        $this->assertSame(1, InventoryAdjustment::where('type', AdjustmentType::SociamartOrder)->count());
        $this->assertSame(['deducted', 'deducted', 'deducted'], array_column($this->reports(), 'status'));
        $this->assertSame('c2', $this->cursor($tenant));

        $this->pull($tenant); // a later poll finds nothing new
        $this->assertSame(7, $this->on($p, $online));
    }

    public function test_a_placed_order_shows_under_orders_with_its_buyer_once(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $order = $this->placed('ORD-1', [['variant_id' => 'v1', 'quantity' => 2, 'unit_price' => 150, 'line_total' => 300]])
            + ['order_status' => 'paid', 'subtotal' => 300, 'shipping_fee' => 0, 'discount' => 20, 'total' => 280, 'payment_method' => 'gcash', 'placed_at' => '2026-12-20T10:00:00Z',
                'buyer' => ['buyer_id' => 9, 'name' => 'Ana Cruz', 'email' => 'Ana@Example.com', 'phone' => '0917']];
        $second = $this->placed('ORD-2', [$this->line('v1', 1)]) + ['buyer' => ['name' => 'Ana C.', 'email' => 'ana@example.com']];
        $this->feed([[$order, $order, $second]]);

        $this->pull($tenant);

        $row = Order::forTenant($tenant)->where('order_number', 'ORD-1')->first();
        $this->assertSame(1, Order::forTenant($tenant)->where('order_number', 'ORD-1')->count());
        $this->assertSame(['300.00', '280.00', OrderStatus::Completed], [$row->subtotal, $row->total, $row->status]);
        $this->assertSame([[$p->name, 2, '300.00']], $row->items->map(fn ($i) => [$i->product_name, $i->quantity, $i->subtotal])->all());
        $this->assertSame($p->id, $row->items->first()->product_id);
        $this->assertSame(['20.00', 'SociaMart online order (gcash)'], [$row->discount_amount, $row->notes]);
        $this->assertSame('2026-12-20 10:00', $row->created_at->utc()->format('Y-m-d H:i'));
        // The same buyer on a second order is one customer, left as first saved.
        $this->assertSame(1, Customer::forTenant($tenant)->count());
        $this->assertSame('Ana Cruz', Customer::forTenant($tenant)->first()->name);
        $this->assertSame(Customer::forTenant($tenant)->first()->id, Order::forTenant($tenant)->where('order_number', 'ORD-2')->value('customer_id'));
        $this->assertSame(7, $this->on($p, $online), 'stock was deducted once, not by the mirror');
    }

    public function test_old_orders_already_seen_by_stock_are_replayed_into_orders_without_taking_stock_again(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $order = $this->placed('ORD-1', [$this->line('v1', 3)]);
        $this->feed([[$order]]);
        $this->pull($tenant);
        $this->assertSame(7, $this->on($p, $online));

        // Orders as they were before this feature: stock saw them, Orders never did.
        Order::forTenant($tenant)->delete();
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['backfill_stage' => 0, 'backfill_at' => null, 'cursor' => 'c1']);

        $this->pull($tenant);

        $this->assertSame(7, $this->on($p, $online), 'history never takes stock twice');
        $this->assertSame(1, Order::forTenant($tenant)->where('order_number', 'ORD-1')->count());
        $this->assertSame(1, DB::table('stock_deductions')->count());

        $this->pull($tenant); // done: the next poll does not replay again
        $this->assertSame(1, DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->value('backfill_stage'));
    }

    public function test_replay_asks_for_history_with_after_zero_and_never_deducts_it_but_still_deducts_live_orders(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->feed([[$this->placed('OLD-1', [$this->line('v1', 3)])], [$this->placed('NEW-1', [$this->line('v1', 2)])]]);
        // A store like production: it already has a cursor (c1) past OLD-1, whose sale is already inside the imported stock.
        DB::table('sociamart_order_cursors')->insert(['tenant_id' => $tenant->id, 'cursor' => 'c1', 'failure_count' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $this->pull($tenant);

        $orders = array_values(array_filter($this->apiRequests('/orders?'), fn ($r) => ! str_contains($r->url(), 'stock-result')));
        parse_str(parse_url($orders[0]->url(), PHP_URL_QUERY), $first);
        $this->assertSame('0', $first['after'] ?? null, 'history is requested with an explicit after=0; no `after` is a first poll that returns nothing');
        $this->assertSame(1, Order::forTenant($tenant)->where('order_number', 'OLD-1')->count(), 'history shows in Orders');
        $this->assertSame(0, DB::table('stock_deductions')->where('order_number', 'OLD-1')->count());
        $this->assertSame(8, $this->on($p, $online), 'OLD-1 left stock alone; NEW-1 (after the old cursor) deducted once');
        $this->assertSame(1, DB::table('stock_deductions')->where('order_number', 'NEW-1')->count());
        $this->assertCount(1, $this->reports(), 'only the live order is reported back');
    }

    /** A store like production: cursor already at the very start, stock copied from SociaMart on 21 Dec. */
    private function importedStore(?string $importedAt = '2026-12-21 10:00:00'): array
    {
        [$tenant, $online, $shop, $p] = $this->store('a', 10);
        SociamartItemLink::where('tenant_id', $tenant->id)->update(['stock_imported_at' => $importedAt]);
        DB::table('sociamart_order_cursors')->insert(['tenant_id' => $tenant->id, 'cursor' => 'c0', 'failure_count' => 0, 'created_at' => now(), 'updated_at' => now()]);

        return [$tenant, $online, $p];
    }

    public function test_an_order_placed_before_the_stock_was_imported_is_history_even_when_it_is_past_the_cursor(): void
    {
        [$tenant, $online, $p] = $this->importedStore();
        $oct31 = $this->placed('SM202610313918DF', [$this->line('v1', 1)]) + ['placed_at' => '2026-10-31T09:00:00+08:00', 'order_status' => 'pending'];
        $this->feed([[$oct31]]);

        $this->pull($tenant);

        $this->assertSame(1, Order::forTenant($tenant)->where('order_number', 'SM202610313918DF')->count(), 'it shows in Orders');
        $this->assertSame(10, $this->on($p, $online), 'the imported stock already contains this sale');
        $this->assertSame(0, DB::table('stock_deductions')->count());
        $this->assertCount(0, $this->reports(), 'history is not reported back to SociaMart');
    }

    public function test_an_order_placed_after_the_stock_import_still_deducts_once(): void
    {
        [$tenant, $online, $p] = $this->importedStore();
        $live = $this->placed('LIVE-1', [$this->line('v1', 2)]) + ['placed_at' => '2026-12-22T09:00:00+08:00'];
        $this->feed([[$live]]);

        $this->pull($tenant);
        $this->pull($tenant);

        $this->assertSame(8, $this->on($p, $online));
        $this->assertSame(1, DB::table('stock_deductions')->where('order_number', 'LIVE-1')->count());
        $this->assertCount(1, $this->reports());
    }

    public function test_without_placed_at_the_old_rule_applies(): void
    {
        [$tenant, $online, $p] = $this->importedStore();
        $this->feed([[$this->placed('NO-DATE', [$this->line('v1', 1)])]]);
        $this->pull($tenant);
        $this->assertSame(9, $this->on($p, $online), 'no placed_at: past the cursor, so it is live');
    }

    public function test_without_a_known_import_time_an_old_order_is_still_live(): void
    {
        [$tenant, $online, $p] = $this->importedStore(null);
        $this->feed([[$this->placed('OLD-DATE', [$this->line('v1', 1)]) + ['placed_at' => '2026-10-31T09:00:00+08:00']]]);
        $this->pull($tenant);
        $this->assertSame(9, $this->on($p, $online), 'nothing proves the stock already has it');
    }

    public function test_an_order_already_deducted_stays_live_and_is_not_deducted_twice(): void
    {
        [$tenant, $online, $p] = $this->importedStore();
        $this->feed([[$this->placed('SEEN-1', [$this->line('v1', 2)])]]);
        $this->pull($tenant); // no placed_at: live, deducted
        $this->assertSame(8, $this->on($p, $online));

        $this->feed([[$this->placed('SEEN-1', [$this->line('v1', 2)]) + ['placed_at' => '2026-10-31T09:00:00+08:00']]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => 'c0', 'backfill_stage' => 0, 'backfill_running' => false, 'backfill_at' => now()->subHours(2)]);
        $this->pull($tenant);

        $this->assertSame(8, $this->on($p, $online));
        $this->assertSame(1, DB::table('stock_deductions')->where('order_number', 'SEEN-1')->count());
    }

    public function test_history_is_replayed_again_until_the_feed_carries_totals_and_buyers(): void
    {
        [$tenant] = $this->store('a', 10);
        $poor = $this->placed('ORD-1', [$this->line('v1', 2)]);
        $this->feed([[$poor]]);
        $this->pull($tenant);
        $row = Order::forTenant($tenant)->first();
        $this->assertNull($row->customer_id);

        $rich = $poor + ['order_status' => 'pending_payment', 'payment_status' => 'pending', 'subtotal' => 300, 'total' => 280, 'discount' => 20,
            'buyer' => ['name' => 'Kyle B', 'email' => 'kyle@example.com']];
        $rich['lines'] = [['variant_id' => 'v1', 'quantity' => 2, 'unit_price' => 150, 'line_total' => 300]];
        $this->feed([[$rich]]);

        $this->pull($tenant); // within the hour: no replay
        $this->assertNull($row->fresh()->customer_id);

        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['backfill_at' => now()->subHours(2)]);
        $this->pull($tenant);

        $row = $row->fresh();
        $this->assertSame(['280.00', OrderStatus::Pending], [$row->total, $row->status]);
        $this->assertSame('Kyle B', $row->customer->name);
        $this->assertSame(1, Order::forTenant($tenant)->count());
        $this->assertSame(1, $row->items()->count());
        $this->assertSame(2, DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->value('backfill_stage'));

        // Paid later: the stored order turns into a sale.
        $this->feed([[array_merge($rich, ['payment_status' => 'paid', 'order_status' => 'to_ship'])]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['backfill_stage' => 1, 'backfill_at' => now()->subHours(2)]);
        $this->pull($tenant);
        $this->assertSame(OrderStatus::Completed, $row->fresh()->status);
    }

    public function test_cancel_voids_the_order_and_returns_refund_it_once(): void
    {
        [$tenant, , , $p] = $this->store('a', 10);
        $ret = fn ($id, $q) => ['order_number' => 'ORD-1', 'status' => 'returned', 'return_id' => $id, 'lines' => [$this->line('v1', $q)]];
        $this->feed([[
            $this->placed('ORD-1', [['variant_id' => 'v1', 'quantity' => 4, 'unit_price' => 100]]),
            $ret('r1', 1), $ret('r1', 1), $ret('r2', 3),
            $this->placed('ORD-2', [['variant_id' => 'v1', 'quantity' => 1, 'unit_price' => 50]]),
            ['order_number' => 'ORD-2', 'status' => 'cancelled', 'store_slug' => 'a'],
        ]]);

        $this->pull($tenant);

        $one = Order::forTenant($tenant)->where('order_number', 'ORD-1')->first();
        $this->assertSame(['400.00', OrderStatus::Refunded], [$one->refunded_amount, $one->status]);
        $two = Order::forTenant($tenant)->where('order_number', 'ORD-2')->first();
        $this->assertSame(OrderStatus::Voided, $two->status);
    }

    public function test_a_return_with_a_negative_or_zero_quantity_never_changes_the_order(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->placed('ORD-1', [['variant_id' => 'v1', 'quantity' => 2, 'unit_price' => 10, 'line_total' => 20]]) + ['total' => 20, 'subtotal' => 20]]]);
        $this->pull($tenant);
        $before = Order::forTenant($tenant)->first();
        $this->assertSame('0.00', $before->refunded_amount);

        foreach ([-1, 0, 'x', 1.5] as $i => $bad) {
            app(\App\Services\SociaMart\MirrorSociaMartOrder::class)->returned($tenant, 'ORD-1', "bad{$i}", ['v1' => $bad]);
        }
        // The -10.00 case: before the fix a quantity of -1 on a 10.00 item refunded -10.00.
        app(\App\Services\SociaMart\MirrorSociaMartOrder::class)->returned($tenant, 'ORD-1', 'neg', ['v1' => -1]);

        $after = Order::forTenant($tenant)->first();
        $this->assertSame(['0.00', OrderStatus::Completed, $before->notes], [$after->refunded_amount, $after->status, $after->notes]);

        // A good return afterwards still works.
        app(\App\Services\SociaMart\MirrorSociaMartOrder::class)->returned($tenant, 'ORD-1', 'ok', ['v1' => 1]);
        $this->assertSame('10.00', Order::forTenant($tenant)->first()->refunded_amount);
    }

    private function paidOrder(string $no, int $qty, float $unit, float $discount, float $shipping): array
    {
        $sub = $unit * $qty;

        return $this->placed($no, [['variant_id' => 'v1', 'quantity' => $qty, 'unit_price' => $unit, 'line_total' => $sub]]) + [
            'order_status' => 'to_ship', 'payment_method' => 'gcash', 'payment_status' => 'paid', 'placed_at' => '2026-12-20T10:00:00Z',
            'subtotal' => $sub, 'shipping_fee' => $shipping, 'discount' => $discount, 'total' => $sub - $discount + $shipping,
        ];
    }

    private function returnEvent(string $no, string $id, int $qty): array
    {
        return ['order_number' => $no, 'status' => 'returned', 'return_id' => $id, 'lines' => [$this->line('v1', $qty)], 'store_slug' => 'a'];
    }

    public function test_a_partial_return_refunds_the_discounted_price_without_shipping_and_the_last_one_adds_shipping(): void
    {
        [$tenant] = $this->store('a', 10);
        // 4 x 100, 10% off (40), 20 shipping: paid 380.
        $this->feed([[$this->paidOrder('ORD-1', 4, 100, 40, 20), $this->returnEvent('ORD-1', 'r1', 1), $this->returnEvent('ORD-1', 'r1', 1)]]);
        $this->pull($tenant);

        $row = Order::forTenant($tenant)->first();
        $this->assertSame(['90.00', OrderStatus::Completed], [$row->refunded_amount, $row->status], 'one unit = 100 less its 10% discount; shipping stays; the replayed event counts once');

        $this->feed([[$this->returnEvent('ORD-1', 'r2', 3)]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => '0']);
        $this->pull($tenant);

        $row = $row->fresh();
        $this->assertSame(['380.00', OrderStatus::Refunded], [$row->refunded_amount, $row->status], 'everything returned: shipping comes back too, total matches SociaMart');
    }

    public function test_returning_every_line_of_a_320_order_refunds_320_not_300(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->paidOrder('ORD-1', 3, 100, 0, 20), $this->returnEvent('ORD-1', 'r1', 3)]]);
        $this->pull($tenant);

        $row = Order::forTenant($tenant)->first();
        $this->assertSame(['320.00', OrderStatus::Refunded], [$row->refunded_amount, $row->status]);
    }

    public function test_a_mirrored_return_nets_top_products_and_the_payments_chart_and_never_moves_stock(): void
    {
        [$tenant] = $this->store('a', 10);
        // 4 x 100, 40 off, 20 shipping: paid 380. One unit comes back (refund 90).
        $this->feed([[$this->paidOrder('ORD-1', 4, 100, 40, 20), $this->returnEvent('ORD-1', 'r1', 1), $this->returnEvent('ORD-1', 'r1', 1)]]);
        $this->pull($tenant);

        $order = Order::forTenant($tenant)->first();
        $stockBefore = (int) Inventory::sum('quantity_on_hand');

        // The same measures the Dashboard uses.
        $payments = (float) DB::table('payments')->where('order_id', $order->id)->sum('amount');
        $topRevenue = (float) DB::table('order_items')->where('order_id', $order->id)->selectRaw(
            'sum(subtotal - coalesce((select sum(ri.amount) from refund_items ri where ri.order_item_id = order_items.id), 0)) as r'
        )->value('r');
        $topQty = (int) DB::table('order_items')->where('order_id', $order->id)->selectRaw(
            'sum(quantity - coalesce((select sum(ri.quantity) from refund_items ri where ri.order_item_id = order_items.id), 0)) as q'
        )->value('q');

        $this->assertSame(290.0, $payments, 'payments chart: 380 paid less the 90 refund');
        $this->assertSame(310.0, $topRevenue, 'top products: 400 less the returned unit at what the buyer paid for it (90)');
        $this->assertSame(90.0, (float) DB::table('refund_items')->join('refunds', 'refunds.id', '=', 'refund_items.refund_id')->where('refunds.order_id', $order->id)->sum('refund_items.amount'), 'refund lines carry the discounted amount, the same money as the refund');
        $this->assertSame(3, $topQty);
        $this->assertSame(1, DB::table('refunds')->where('order_id', $order->id)->count(), 'the replayed event refunds once');
        $this->assertSame(-90.0, (float) DB::table('payments')->where('order_id', $order->id)->whereNotNull('refund_id')->value('amount'));
        $this->assertSame(0, InventoryAdjustment::where('type', AdjustmentType::Refund)->count(), 'the refund records never restock');

        // Returning the rest nets everything out, and a unit already refunded is never refunded again.
        $this->feed([[$this->returnEvent('ORD-1', 'r2', 3)]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => '0']);
        $this->pull($tenant);

        $this->assertSame(0.0, (float) DB::table('payments')->where('order_id', $order->id)->sum('amount'));
        $this->assertSame(4, (int) DB::table('refund_items')->join('refunds', 'refunds.id', '=', 'refund_items.refund_id')->where('refunds.order_id', $order->id)->sum('refund_items.quantity'));
        $this->assertSame(OrderStatus::Refunded, $order->fresh()->status);
        $this->assertSame($stockBefore + 3, (int) Inventory::sum('quantity_on_hand'), 'only the stock service put the 3 returned units back; the refund records added nothing');
    }

    public function test_a_discounted_return_is_split_across_the_original_payment_methods_and_every_chart_agrees(): void
    {
        [$tenant] = $this->store('a', 10);
        // 4 x 100, 40 off, 20 shipping: paid 380, of which 190 gcash and 190 cash (staff recorded a split payment).
        $this->feed([[$this->paidOrder('ORD-1', 4, 100, 40, 20)]]);
        $this->pull($tenant);
        $order = Order::forTenant($tenant)->first();
        $gcash = $order->payments()->whereNull('refund_id')->first();
        $gcash->forceFill(['amount' => 190])->save();
        $order->payments()->create(['amount' => 190, 'method' => PaymentMethod::Cash, 'status' => PaymentStatus::Completed, 'paid_at' => now()]);

        // One unit comes back: 90, split 45 / 45.
        $this->feed([[$this->returnEvent('ORD-1', 'r1', 1), $this->returnEvent('ORD-1', 'r1', 1)]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => '0']);
        $this->pull($tenant);

        $refunds = DB::table('payments')->where('order_id', $order->id)->whereNotNull('refund_id')->orderBy('method')->get();
        $this->assertSame(['cash', 'gcash'], $refunds->pluck('method')->all());
        $this->assertSame([-45.0, -45.0], $refunds->map(fn ($r) => (float) $r->amount)->all());
        $this->assertSame(1, $refunds->pluck('refund_id')->unique()->count(), 'both parts belong to the one refund');

        $line = (float) DB::table('refund_items')->join('refunds', 'refunds.id', '=', 'refund_items.refund_id')->where('refunds.order_id', $order->id)->sum('refund_items.amount');
        $this->assertSame(90.0, $line, 'refund line = refund total = what the payments chart nets');
        $this->assertSame(290.0, (float) DB::table('payments')->where('order_id', $order->id)->sum('amount'));

        // A return that leaves an odd cent still adds up exactly.
        $this->feed([[$this->returnEvent('ORD-1', 'r2', 3)]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => '0']);
        $this->pull($tenant);
        $this->assertSame(0.0, (float) DB::table('payments')->where('order_id', $order->id)->sum('amount'));
        $this->assertSame(0.0, (float) DB::table('payments')->where('order_id', $order->id)->where('method', 'cash')->sum('amount'));
        $this->assertSame(0.0, (float) DB::table('payments')->where('order_id', $order->id)->where('method', 'gcash')->sum('amount'));
    }

    public function test_a_refund_splits_over_completed_payments_only_never_a_failed_or_pending_one(): void
    {
        [$tenant] = $this->store('a', 10);
        // 4 x 100, 40 off, 20 shipping: paid 380, of which 190 gcash and 190 cash were really taken.
        $this->feed([[$this->paidOrder('ORD-1', 4, 100, 40, 20)]]);
        $this->pull($tenant);
        $order = Order::forTenant($tenant)->first();
        $order->payments()->first()->forceFill(['amount' => 190])->save();
        $order->payments()->create(['amount' => 190, 'method' => PaymentMethod::Cash, 'status' => PaymentStatus::Completed, 'paid_at' => now()]);
        // A card payment that failed and a maya payment still pending took no money, however large they are.
        $order->payments()->create(['amount' => 500, 'method' => PaymentMethod::Card, 'status' => PaymentStatus::Failed]);
        $order->payments()->create(['amount' => 500, 'method' => PaymentMethod::Maya, 'status' => PaymentStatus::Pending]);

        $this->feed([[$this->returnEvent('ORD-1', 'r1', 1)]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => '0']);
        $this->pull($tenant);

        $refunds = DB::table('payments')->where('order_id', $order->id)->whereNotNull('refund_id')->orderBy('method')->get();
        $this->assertSame(['cash', 'gcash'], $refunds->pluck('method')->all(), 'no refund goes to the failed card or the pending maya payment');
        $this->assertSame([-45.0, -45.0], $refunds->map(fn ($r) => (float) $r->amount)->all());
        $this->assertSame('90.00', $order->fresh()->refunded_amount);
    }

    public function test_a_refund_with_no_completed_payment_to_go_by_refunds_as_online(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->paidOrder('ORD-1', 2, 100, 0, 0)]]);
        $this->pull($tenant);
        $order = Order::forTenant($tenant)->first();
        $order->payments()->update(['status' => PaymentStatus::Failed->value]);

        $this->feed([[$this->returnEvent('ORD-1', 'r1', 1)]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => '0']);
        $this->pull($tenant);

        $refunds = DB::table('payments')->where('order_id', $order->id)->whereNotNull('refund_id')->get();
        $this->assertSame(['online'], $refunds->pluck('method')->all());
        $this->assertSame(-100.0, (float) $refunds->first()->amount);
    }

    public function test_refund_lines_total_and_payments_agree_to_the_centavo_and_shipping_is_its_own_amount(): void
    {
        [$tenant] = $this->store('a', 10);
        // 3 x 100, 10 off (290 paid for the items, so 96.666... a unit), 5.55 shipping: 295.55 in all.
        $this->feed([[$this->paidOrder('ORD-1', 3, 100, 10, 5.55), $this->returnEvent('ORD-1', 'r1', 1), $this->returnEvent('ORD-1', 'r2', 1), $this->returnEvent('ORD-1', 'r3', 1)]]);
        $this->pull($tenant);

        $order = Order::forTenant($tenant)->first();
        $this->assertSame(['295.55', OrderStatus::Refunded], [$order->refunded_amount, $order->status]);

        $refunds = DB::table('refunds')->where('order_id', $order->id)->orderBy('id')->get();
        $this->assertCount(3, $refunds);
        $this->assertSame([9667, 9666, 9667 + 555], $refunds->map(fn ($r) => (int) round($r->amount * 100))->all(), 'whole centavos, and the last return carries the shipping on top');
        foreach ($refunds as $refund) {
            $lines = (int) round(100 * (float) DB::table('refund_items')->where('refund_id', $refund->id)->sum('amount'));
            $paid = (int) round(-100 * (float) DB::table('payments')->where('refund_id', $refund->id)->sum('amount'));
            $shipping = str_contains((string) $refund->reason, 'shipping 5.55') ? 555 : 0;
            $this->assertSame((int) round($refund->amount * 100), $lines + $shipping, 'the refund is its lines plus the returned shipping, nothing unexplained');
            $this->assertSame((int) round($refund->amount * 100), $paid, 'the payment rows add up to the refund');
        }
        $this->assertSame('SociaMart return (items 96.67 + shipping 5.55)', $refunds->last()->reason, 'returned shipping is shown as its own amount');
        $this->assertSame('SociaMart return', $refunds->first()->reason);
        $this->assertSame(29000, (int) round(100 * (float) DB::table('refund_items')->join('refunds', 'refunds.id', '=', 'refund_items.refund_id')->where('refunds.order_id', $order->id)->sum('refund_items.amount')), 'the lines of every return add up to exactly what the buyer paid for the items');
        $this->assertSame(0.0, (float) DB::table('payments')->where('order_id', $order->id)->sum('amount'), 'the payments chart nets to zero');
    }

    public function test_a_split_refund_with_odd_centavos_adds_up_exactly_and_never_goes_negative(): void
    {
        [$tenant] = $this->store('a', 10);
        // 1 x 100.01 paid as 33.34 gcash + 33.34 cash + 33.33 maya; the whole order comes back.
        $this->feed([[$this->paidOrder('ORD-1', 1, 100.01, 0, 0)]]);
        $this->pull($tenant);
        $order = Order::forTenant($tenant)->first();
        $order->payments()->first()->forceFill(['amount' => 33.34])->save();
        $order->payments()->create(['amount' => 33.34, 'method' => PaymentMethod::Cash, 'status' => PaymentStatus::Completed, 'paid_at' => now()]);
        $order->payments()->create(['amount' => 33.33, 'method' => PaymentMethod::Maya, 'status' => PaymentStatus::Completed, 'paid_at' => now()]);

        $this->feed([[$this->returnEvent('ORD-1', 'r1', 1)]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => '0']);
        $this->pull($tenant);

        $parts = DB::table('payments')->where('order_id', $order->id)->whereNotNull('refund_id')->pluck('amount', 'method')->map(fn ($a) => (int) round($a * 100))->all();
        ksort($parts);
        $this->assertSame(-10001, array_sum($parts));
        $this->assertSame(['cash' => -3334, 'gcash' => -3334, 'maya' => -3333], $parts);
        $this->assertSame('100.01', $order->fresh()->refunded_amount);
    }

    public function test_a_returned_line_with_no_linked_product_refunds_zero_and_is_flagged(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->paidOrder('ORD-1', 2, 100, 0, 0), ['order_number' => 'ORD-1', 'status' => 'returned', 'return_id' => 'rx', 'lines' => [$this->line('unknown-variant', 1)], 'store_slug' => 'a']]]);
        \Illuminate\Support\Facades\Log::spy();
        $this->pull($tenant);

        $order = Order::forTenant($tenant)->first();
        $this->assertSame('0.00', $order->refunded_amount, 'a line that cannot be priced refunds nothing');
        $this->assertSame(0, DB::table('refunds')->where('order_id', $order->id)->count());
        $this->assertSame(0, DB::table('sociamart_order_returns')->where('return_id', 'rx')->count(), 'the id is forgotten so a corrected event can still be applied');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'return'))->atLeast()->once();
    }

    public function test_return_dedup_does_not_depend_on_the_order_notes(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->paidOrder('ORD-1', 4, 100, 0, 0), $this->returnEvent('ORD-1', 'r1', 1)]]);
        $this->pull($tenant);
        $row = Order::forTenant($tenant)->first();
        $this->assertStringNotContainsString('[return', (string) $row->notes);
        $this->assertSame('100.00', $row->refunded_amount);

        $row->forceFill(['notes' => 'edited by staff'])->save(); // notes can be rewritten without reopening the refund
        $mirror = app(\App\Services\SociaMart\MirrorSociaMartOrder::class);
        $mirror->returned($tenant, 'ORD-1', 'r1', ['v1' => 1]);
        $this->assertSame('100.00', $row->fresh()->refunded_amount);

        // An order that was refunded before this change only has the marker in its notes: the migration carries it over.
        $row->forceFill(['notes' => 'SociaMart online order [return old1]'])->save();
        (require database_path('migrations/2026_12_23_000003_create_sociamart_order_returns.php'))->up();
        $mirror->returned($tenant, 'ORD-1', 'old1', ['v1' => 1]);
        $this->assertSame('100.00', $row->fresh()->refunded_amount);
    }

    public function test_a_replay_updates_lines_in_place_and_never_drops_a_line_already_shown(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->paidOrder('ORD-1', 2, 100, 0, 0)]]);
        $this->pull($tenant);
        $row = Order::forTenant($tenant)->first();
        $extra = $row->items()->create(['product_id' => null, 'product_name' => 'Gift wrap', 'product_price' => 5, 'quantity' => 1, 'subtotal' => 5]);
        $ids = $row->items()->pluck('id')->sort()->values()->all();

        $replay = $this->paidOrder('ORD-1', 2, 100, 0, 0);
        $replay['lines'][0]['unit_price'] = 110;
        $replay['lines'][0]['line_total'] = 220;
        $replay['total'] = $replay['subtotal'] = 220;
        $this->feed([[$replay]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => '0']);
        $this->pull($tenant);

        $this->assertSame($ids, $row->items()->pluck('id')->sort()->values()->all(), 'no line was deleted or re-created');
        $this->assertSame(['110.00', '220.00'], [$row->items()->where('product_id', '!=', null)->first()->product_price, $row->items()->where('product_id', '!=', null)->first()->subtotal]);
        $this->assertNotNull($extra->fresh());
    }

    public function test_an_order_without_buyer_or_prices_still_shows_using_the_linked_product(): void
    {
        [$tenant, , , $p] = $this->store('a', 10);
        $this->feed([[$this->placed('ORD-1', [$this->line('v1', 2)])]]);

        $this->pull($tenant);

        $row = Order::forTenant($tenant)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->customer_id);
        $this->assertSame($p->name, $row->items->first()->product_name);
    }

    public function test_cancel_puts_stock_back_once_and_a_second_cancel_does_nothing(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $cancel = ['order_number' => 'ORD-1', 'status' => 'cancelled', 'store_slug' => 'a'];
        $this->feed([[$this->placed('ORD-1', [$this->line('v1', 4)]), $cancel, $cancel]]);

        $this->pull($tenant);

        $this->assertSame(10, $this->on($p, $online));
        $this->assertSame(1, InventoryAdjustment::where('type', AdjustmentType::SociamartCancel)->count());
        $this->assertSame(['deducted', 'restocked', 'restocked'], array_column($this->reports(), 'status'));
        $this->assertTrue($this->reports()[2]['items'] === $this->reports()[1]['items']); // second cancel replays the first result
    }

    public function test_partial_returns_never_exceed_what_was_deducted(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $ret = fn ($id, $q) => ['order_number' => 'ORD-1', 'status' => 'returned', 'return_id' => $id, 'lines' => [$this->line('v1', $q)]];
        $this->feed([[$this->placed('ORD-1', [$this->line('v1', 5)]), $ret('r1', 2), $ret('r1', 2), $ret('r2', 4), $ret('r3', 3)]]);

        $this->pull($tenant);

        $this->assertSame(10, $this->on($p, $online)); // 5 out, 2 back, 4 refused, 3 back
        $this->assertSame(['deducted', 'restocked', 'restocked', 'skipped', 'restocked'], array_column($this->reports(), 'status'));
    }

    public function test_cancel_of_an_order_never_deducted_changes_nothing(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 1);
        $this->feed([[$this->placed('BIG', [$this->line('v1', 5)]), ['order_number' => 'BIG', 'status' => 'cancelled'], ['order_number' => 'NEVER', 'status' => 'cancelled']]]);

        $this->pull($tenant);

        $this->assertSame(1, $this->on($p, $online));
        $this->assertSame(['failed', 'skipped', 'skipped'], array_column($this->reports(), 'status'));
    }

    public function test_insufficient_stock_is_not_partial_and_is_reported(): void
    {
        [$tenant, $online, , $p1] = $this->store('a', 5);
        $p2 = $this->product($tenant, 'v2', $online, 1);
        $this->feed([[$this->placed('ORD-1', [$this->line('v1', 2), $this->line('v2', 2)])]]);

        $this->pull($tenant);

        $this->assertSame(5, $this->on($p1, $online));
        $this->assertSame(1, $this->on($p2, $online));
        $this->assertSame(0, InventoryAdjustment::count());
        $report = $this->reports()[0];
        $this->assertSame(['failed', 'insufficient_stock', 'ORD-1'], [$report['status'], $report['reason'], $report['order_number']]);
        $this->assertSame('failed', DB::table('stock_deductions')->value('status'));

        // A redelivery never retries it, even after stock arrives: the first result stands.
        Inventory::where('product_id', $p2->id)->update(['quantity_on_hand' => 9]);
        $this->feed([[$this->placed('ORD-1', [$this->line('v1', 2), $this->line('v2', 2)])]]);
        $this->cursorReset($tenant);
        $this->pull($tenant);
        $this->assertSame(5, $this->on($p1, $online));
    }

    private function cursorReset($tenant): void
    {
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => null]);
    }

    public function test_poison_orders_are_recorded_and_skipped_and_the_queue_moves_on(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->product($tenant, 'svc', $online, 0, ['is_service' => true]);
        $this->feed([[
            $this->placed('UNKNOWN', [$this->line('v1', 1), $this->line('ghost', 1)]),
            $this->placed('SERVICE', [$this->line('svc', 1)]),
            $this->placed('ZERO', [$this->line('v1', 0)]),
            $this->placed('FRACTION', [$this->line('v1', 1.5)]),
            $this->placed('STRING', [$this->line('v1', '2')]),
            $this->placed('EMPTY', []),
            ['order_number' => 'NOLINES', 'status' => 'placed'],
            ['status' => 'placed', 'lines' => [$this->line('v1', 1)]], // no order number at all
            ['order_number' => 'WEIRD', 'status' => 'teleported'],
            'not even an array',
            $this->placed('GOOD', [$this->line('v1', 2)]),
        ]]);

        $this->assertTrue($this->pull($tenant));

        $this->assertSame(8, $this->on($p, $online)); // only GOOD moved stock
        $byOrder = collect($this->reports())->keyBy('order_number');
        $this->assertSame('unknown_variant', $byOrder['UNKNOWN']['reason']);
        $this->assertSame('unknown_variant', $byOrder['SERVICE']['reason']);
        foreach (['ZERO', 'FRACTION', 'STRING', 'EMPTY', 'NOLINES'] as $no) {
            $this->assertSame('invalid_order', $byOrder[$no]['reason'], $no);
        }
        $this->assertSame('skipped', $byOrder['WEIRD']['status']);
        $this->assertSame('deducted', $byOrder['GOOD']['status']);
        $this->assertSame('c1', $this->cursor($tenant));
        $this->assertSame(0, (int) DB::table('sociamart_order_cursors')->value('failure_count'));
    }

    public function test_cursor_advances_page_by_page_and_resumes_after_a_crash_mid_page(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 20);
        $pages = [[$this->placed('A', [$this->line('v1', 1)]), $this->placed('B', [$this->line('v1', 2)])], [$this->placed('C', [$this->line('v1', 4)])]];

        // The stock-result call for B fails with a 500: the process "crashes" mid page.
        $fail = true;
        $this->feed($pages, function ($request) use (&$fail) {
            return $fail && str_contains($request->url(), '/orders/B/') ? Http::response('boom', 500) : Http::response(['store_slug' => 'a', 'ok' => true]);
        });
        $this->assertFalse($this->pull($tenant));

        $this->assertNull($this->cursor($tenant), 'the cursor stays before the unfinished page');
        $this->assertSame(17, $this->on($p, $online), 'A and B are already applied');
        $row = DB::table('sociamart_order_cursors')->first();
        $this->assertSame(1, (int) $row->failure_count);
        $this->assertNotNull($row->last_error_at);

        $fail = false; // the next run resumes from the saved cursor and replays the page
        $this->assertTrue($this->pull($tenant));

        $this->assertSame(13, $this->on($p, $online), 'A and B not deducted twice; C applied');
        $this->assertSame(3, DB::table('stock_deductions')->count());
        $this->assertSame('c2', $this->cursor($tenant));
        $row = DB::table('sociamart_order_cursors')->first();
        $this->assertSame(0, (int) $row->failure_count);
        $this->assertNotNull($row->last_success_at);
    }

    public function test_a_4xx_on_the_report_does_not_block_the_queue(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->feed([[$this->placed('A', [$this->line('v1', 1)])]], Http::response(['message' => 'unknown order'], 404));

        $this->assertTrue($this->pull($tenant));
        $this->assertSame('c1', $this->cursor($tenant));
        $this->assertSame(9, $this->on($p, $online));
    }

    public function test_orders_without_a_next_cursor_are_not_accepted(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        Http::fake(['sm.test/oauth/token' => $this->token(), 'sm.test/api/pos/v1/sellers/a/orders?*' => Http::response(['store_slug' => 'a', 'orders' => [$this->placed('A', [$this->line('v1', 1)])]])]);

        $this->assertFalse($this->pull($tenant));
        $this->assertSame(10, $this->on($p, $online));
    }

    public function test_seller_isolation_between_two_stores(): void
    {
        [$a, $onlineA, , $pA] = $this->store('a', 10, 'va');
        [$b, $onlineB, , $pB] = $this->store('b', 10, 'vb');

        // A's feed contains an order that names B: the whole answer is dropped, nothing moves anywhere.
        Http::fake([
            'sm.test/oauth/token' => $this->token(),
            'sm.test/api/pos/v1/sellers/a/orders?*' => Http::response(['store_slug' => 'a', 'next_cursor' => 'c1', 'orders' => [['order_number' => 'X', 'status' => 'placed', 'store_slug' => 'b', 'lines' => [$this->line('vb', 1)]]]]),
        ]);
        $this->assertFalse($this->pull($a));
        $this->assertSame([10, 10], [$this->on($pA, $onlineA), $this->on($pB, $onlineB)]);

        // B's variant inside A's own feed is simply unknown to A; order numbers are per store.
        $service = app(SociaMartStockService::class);
        $this->assertSame('failed', $service->deduct($a, $onlineA->id, 'X1', ['vb' => 1])['status']);
        $this->assertSame('deducted', $service->deduct($a, $onlineA->id, 'SAME', ['va' => 2])['status']);
        $this->assertSame('deducted', $service->deduct($b, $onlineB->id, 'SAME', ['vb' => 3])['status']);
        $this->assertSame([8, 7], [$this->on($pA, $onlineA), $this->on($pB, $onlineB)]);
        $this->assertSame('skipped', $service->restock($a, 'NOPE', 'cancel', null)['status']);
        $this->assertSame([['variant_id' => 'va', 'quantity' => 8]], $service->levels($a, $onlineA->id));
    }

    public function test_a_link_pointing_at_another_tenants_product_is_not_used(): void
    {
        [$a, $onlineA] = $this->store('a', 10, 'va');
        [, $onlineB, , $pB] = $this->store('b', 10, 'vb');
        SociamartItemLink::create(['tenant_id' => $a->id, 'sociamart_variant_id' => 'evil', 'product_id' => $pB->id]);

        $this->assertSame('failed', app(SociaMartStockService::class)->deduct($a, $onlineA->id, 'X', ['evil' => 1])['status']);
        $this->assertSame(10, $this->on($pB, $onlineB));
    }

    public function test_history_shows_online_orders_and_a_different_body_under_the_same_number_is_refused(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $service = app(SociaMartStockService::class);

        $service->deduct($tenant, $online->id, 'O', ['v1' => 3]);
        $this->assertSame('order_number_reused', $service->deduct($tenant, $online->id, 'O', ['v1' => 4])['reason']);
        $this->assertSame(7, $this->on($p, $online));

        $adj = InventoryAdjustment::firstOrFail();
        $this->assertSame([10, 7, -3, 'sociamart_order'], [$adj->quantity_before, $adj->quantity_after, $adj->quantity_change, $adj->reference_type]);
    }

    public function test_api_down_the_pos_keeps_selling_and_the_pull_catches_up_without_loss_or_doubling(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $inventory = Inventory::where('product_id', $p->id)->where('branch_id', $online->id)->first();
        Http::fake(fn () => throw new ConnectionException('down'));

        // A POS sale while SociaMart is unreachable: the stock change succeeds and nothing throws (push is best effort).
        app(InventoryService::class)->adjust($inventory, AdjustmentType::Sale, -2, 'POS sale', null);
        $this->assertSame(8, $this->on($p, $online));
        $this->assertFalse($this->pull($tenant)); // pull fails quietly
        $this->assertSame(8, $this->on($p, $online));

        // SociaMart is back: the missed order arrives once and stock is neither lost nor doubled.
        $this->feed([[$this->placed('ORD-1', [$this->line('v1', 3)])]]);
        $this->assertTrue($this->pull($tenant));
        $this->assertTrue($this->pull($tenant));
        $this->assertSame(5, $this->on($p, $online));
    }

    public function test_the_pull_command_runs_each_linked_store_and_skips_unlinked_branches(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->store('b', 10, 'vb');
        DB::table('sociamart_links')->where('sociamart_seller_id', 'seller-b')->update(['sync_enabled' => false]);
        $this->feed([[$this->placed('ORD-1', [$this->line('v1', 1)])]]);

        $this->artisan('sociamart:pull-orders')->assertSuccessful();

        $this->assertSame(9, $this->on($p, $online));
        $this->assertCount(0, $this->apiRequests('/sellers/b/'));
    }

    private function codOrder(string $no = 'ORD-1', array $extra = []): array
    {
        return $this->placed($no, [['variant_id' => 'v1', 'quantity' => 1, 'unit_price' => 100, 'line_total' => 100]]) + $extra + [
            'order_status' => 'pending_payment', 'payment_method' => 'cod', 'payment_status' => 'pending',
            'subtotal' => 100, 'shipping_fee' => 40, 'discount' => 0, 'total' => 140, 'placed_at' => '2026-12-20T10:00:00Z',
        ];
    }

    public function test_an_unpaid_cod_order_gets_a_pending_payment_and_its_shipping_fee(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->feed([[$this->codOrder()]]);

        $this->pull($tenant);

        $row = Order::forTenant($tenant)->first();
        $payment = $row->payments()->sole();
        $this->assertSame([PaymentMethod::Cod, PaymentStatus::Pending, '140.00', null], [$payment->method, $payment->status, $payment->amount, $payment->paid_at]);
        $this->assertSame([OrderStatus::Pending, '40.00', '0.00', '140.00', 'sociamart'], [$row->status, $row->shipping_amount, $row->discount_amount, $row->total, $row->channel]);
        $this->assertSame(9, $this->on($p, $online), 'stock moves once, through the stock service');
    }

    public function test_a_paid_gcash_order_gets_a_completed_payment_with_its_paid_time(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->codOrder('ORD-1', ['payment_method' => 'gcash', 'payment_status' => 'paid', 'order_status' => 'to_ship', 'payment_reference' => 'GC-778'])]]);

        $this->pull($tenant);

        $payment = Order::forTenant($tenant)->first()->payments()->sole();
        $this->assertSame([PaymentMethod::Gcash, PaymentStatus::Completed, 'GC-778'], [$payment->method, $payment->status, $payment->reference_number]);
        $this->assertSame('2026-12-20 10:00', $payment->paid_at->utc()->format('Y-m-d H:i'));
    }

    public function test_an_order_with_no_payment_information_gets_no_payment_row(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->placed('ORD-1', [$this->line('v1', 1)])]]);

        $this->pull($tenant);

        $this->assertSame(0, Order::forTenant($tenant)->first()->payments()->count());
    }

    public function test_the_repair_command_queues_one_replay_that_fills_old_orders_without_touching_stock_or_paying_cod(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->feed([[$this->codOrder()]]);
        $this->pull($tenant);
        $this->assertSame(9, $this->on($p, $online));

        // Imported before payments were read: no payment, no channel, shipping folded away.
        $row = Order::forTenant($tenant)->first();
        $row->payments()->delete();
        $row->forceFill(['channel' => null, 'shipping_amount' => 0, 'discount_amount' => 0])->save();

        $this->artisan('sociamart:repair-order-payments')->assertSuccessful(); // dry run changes nothing
        $this->assertSame(0, $row->payments()->count());
        $this->assertSame(1, DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->value('backfill_stage') ?: 1, 'a dry run queues nothing');

        $this->artisan('sociamart:repair-order-payments', ['--apply' => true])->assertSuccessful();
        $this->pull($tenant);

        $row = $row->fresh();
        $payment = $row->payments()->sole();
        $this->assertSame([PaymentMethod::Cod, PaymentStatus::Pending, OrderStatus::Pending], [$payment->method, $payment->status, $row->status]);
        $this->assertSame(['sociamart', '40.00', 1], [$row->channel, $row->shipping_amount, Order::forTenant($tenant)->count()]);
        $this->assertSame(9, $this->on($p, $online), 'the replay never takes stock again');
    }

    public function test_a_pending_payment_turns_completed_once_sociamart_says_paid_and_is_never_reopened(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->codOrder()]]);
        $this->pull($tenant);

        $paid = $this->codOrder('ORD-1', ['payment_status' => 'paid', 'order_status' => 'delivered']);
        $this->feed([[$paid]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['backfill_stage' => 1, 'backfill_at' => now()->subHours(2)]);
        $this->pull($tenant);

        $row = Order::forTenant($tenant)->first();
        $this->assertSame([OrderStatus::Completed, PaymentStatus::Completed], [$row->status, $row->payments()->sole()->status]);
        $this->assertNotNull($row->payments()->sole()->paid_at);

        $this->feed([[$this->codOrder()]]); // a stale replay says pending again
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['backfill_stage' => 1, 'backfill_at' => now()->subHours(2)]);
        $this->pull($tenant);
        $this->assertSame(PaymentStatus::Completed, $row->payments()->sole()->status);
    }

    public function test_the_orders_list_and_detail_load_what_the_payment_card_and_thumbnails_need(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->codOrder()]]);
        $this->pull($tenant);
        $service = app(OrderService::class);

        $listed = $service->list($tenant, Request::create('/orders'))->first();
        $this->assertSame('cod', $listed->payments->first()->method->value);
        $this->assertTrue($listed->items->first()->relationLoaded('product'));

        $shown = $service->findForTenant($tenant, $listed->id);
        $this->assertSame(['cod', 'pending', 'sociamart'], [$shown->payments->first()->method->value, $shown->payments->first()->status->value, $shown->channel]);
    }

    public function test_the_till_cannot_take_online_only_methods(): void
    {
        $rule = (new Enum(PaymentMethod::class))->only(PaymentMethod::tillMethods());
        $this->assertTrue(validator(['m' => 'cash'], ['m' => [$rule]])->passes());
        $this->assertFalse(validator(['m' => 'cod'], ['m' => [$rule]])->passes());
    }

    public function test_two_buyers_sharing_a_phone_both_get_their_order_shown(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $one = $this->placed('ORD-1', [$this->line('v1', 1)]) + ['buyer' => ['name' => 'Ana Cruz', 'email' => 'ana@example.com', 'phone' => '0917']];
        $two = $this->placed('ORD-2', [$this->line('v1', 2)]) + ['buyer' => ['name' => 'Ben Cruz', 'email' => 'ben@example.com', 'phone' => '0917']];
        $this->feed([[$one, $two]]);

        $this->pull($tenant);

        $this->assertSame(2, Order::forTenant($tenant)->count(), 'the second order is not lost');
        $this->assertSame(2, Customer::forTenant($tenant)->count());
        $this->assertSame('0917', Customer::forTenant($tenant)->where('email', 'ana@example.com')->value('phone'));
        $this->assertNull(Customer::forTenant($tenant)->where('email', 'ben@example.com')->value('phone'));
        $this->assertSame(7, $this->on($p, $online), 'stock went down by 3 once');
    }

    public function test_an_order_that_failed_to_show_is_shown_on_the_next_replay_without_touching_stock(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $order = $this->placed('ORD-1', [$this->line('v1', 3)]);
        $this->feed([[$order]]);
        $this->pull($tenant);
        // Stock took it, Orders never showed it (the old failure), and the replay is re-armed.
        Order::forTenant($tenant)->delete();
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['backfill_stage' => 1, 'backfill_at' => now()->subHours(2)]);

        $this->pull($tenant);

        $this->assertSame(1, Order::forTenant($tenant)->where('order_number', 'ORD-1')->count());
        $this->assertSame(7, $this->on($p, $online), 'stock is unchanged by the repair');
        $this->assertSame(1, DB::table('stock_deductions')->count());
    }

    public function test_the_orders_kpi_stats_cover_the_whole_store_and_ignore_the_status_tab(): void
    {
        [$tenant] = $this->store('a', 10);
        $this->feed([[$this->codOrder()]]);
        $this->pull($tenant);
        $service = app(OrderService::class);
        $total = (float) Order::forTenant($tenant)->sole()->total;

        $stats = $service->stats($tenant, Request::create('/orders', 'GET', ['status' => 'completed']));
        $this->assertSame([1, 1, 0], [$stats['total'], $stats['pending'], $stats['completed']]);
        $this->assertSame([1, $total, 0.0], [$stats['awaiting_count'], $stats['awaiting_amount'], $stats['revenue']], 'unpaid COD is to collect, not revenue');

        $none = $service->stats($tenant, Request::create('/orders', 'GET', ['search' => 'no-such-order']));
        $this->assertSame([0, 0, 0.0], [$none['total'], $none['pending'], $none['awaiting_amount']]);
    }

    public function test_a_voided_order_imported_without_shipping_gets_it_on_the_next_replay_without_changing_status_or_stock(): void
    {
        [$tenant, $online, , $p] = $this->store('a', 10);
        $this->feed([[$this->codOrder()]]);
        $this->pull($tenant);
        $row = Order::forTenant($tenant)->first();
        // How it was stored before: voided, shipping not kept (140 total over a 100 subtotal).
        $row->forceFill(['status' => OrderStatus::Voided, 'shipping_amount' => 0])->saveQuietly();
        $stock = $this->on($p, $online);

        $this->feed([[$this->codOrder('ORD-1', ['order_status' => 'cancelled'])]]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['backfill_stage' => 1, 'backfill_at' => now()->subHours(2)]);
        $this->pull($tenant);

        $row->refresh();
        $this->assertSame([OrderStatus::Voided, '40.00', '100.00', '140.00'], [$row->status, $row->shipping_amount, $row->subtotal, $row->total]);
        $this->assertSame($stock, $this->on($p, $online), 'the replay never touches stock');
    }
}
