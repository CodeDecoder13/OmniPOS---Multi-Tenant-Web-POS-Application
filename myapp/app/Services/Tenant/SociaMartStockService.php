<?php

namespace App\Services\Tenant;

use App\Enums\AdjustmentType;
use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\SociamartItemLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock side of SociaMart online orders, called from the order-pull job with plain arrays (no HTTP request).
 * Everything is confined to one store, its linked products, and the link's online branch.
 * The SociaMart order number is the idempotency key: a repeated order returns its first result, never a second deduction.
 *
 * Result shape: ['status' => 'deducted'|'failed'|'restocked'|'skipped', 'reason' => ?string, 'replayed' => bool, 'items' => [{variant_id, quantity}]]
 */
class SociaMartStockService
{
    public function __construct(private InventoryService $inventory) {}

    /** The online branch id when the store has an active link with an existing online branch, else null. */
    public function onlineBranchId(Tenant $tenant): ?int
    {
        $link = SociamartLink::forTenant($tenant)->first();

        return $link && $link->sync_enabled && $link->online_branch_id
            && Branch::where('tenant_id', $tenant->id)->whereKey($link->online_branch_id)->exists() ? $link->online_branch_id : null;
    }

    /** @param list<string>|null $variantIds @return list<array{variant_id: string, quantity: int}> */
    public function levels(Tenant $tenant, int $branchId, ?array $variantIds = null, ?array $productIds = null): array
    {
        $links = SociamartItemLink::forTenant($tenant)->with('product')
            ->when($variantIds, fn ($q) => $q->whereIn('sociamart_variant_id', $variantIds))
            ->when($productIds, fn ($q) => $q->whereIn('product_id', $productIds))
            ->orderBy('id')->get()->filter(fn ($l) => $l->product && $l->product->tenant_id === $tenant->id && $l->product->tracksStock());

        $qty = Inventory::where('tenant_id', $tenant->id)->where('branch_id', $branchId)
            ->whereIn('product_id', $links->pluck('product_id'))->pluck('quantity_on_hand', 'product_id');

        // An imported product nobody has counted yet is left out: its 0 is "unknown", not "sold out".
        return $links->reject(fn ($l) => $l->awaiting_stock && (int) ($qty[$l->product_id] ?? 0) === 0)->map(fn ($l) => ['variant_id' => $l->sociamart_variant_id, 'quantity' => (int) ($qty[$l->product_id] ?? 0)])->values()->all();
    }

    /**
     * Deducts an online order from the online branch. All lines or none.
     * A failure (unknown variant, no stock) is recorded under the order number and returned, so the order is
     * reported once and never retried or half-applied.
     *
     * @param  array<string,int>  $lines  variant_id => quantity
     */
    public function deduct(Tenant $tenant, int $branchId, string $orderNumber, array $lines): array
    {
        ksort($lines, SORT_STRING);
        $hash = hash('sha256', json_encode([$orderNumber, $lines]));

        try {
            return DB::transaction(function () use ($tenant, $branchId, $orderNumber, $lines, $hash) {
                // ON CONFLICT DO NOTHING waits for a concurrent insert to commit instead of aborting the transaction.
                $inserted = DB::table('stock_deductions')->insertOrIgnore([
                    'tenant_id' => $tenant->id, 'order_number' => $orderNumber, 'request_hash' => $hash,
                    'status' => 'processing', 'branch_id' => $branchId, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $row = DB::table('stock_deductions')->where('tenant_id', $tenant->id)->where('order_number', $orderNumber)->lockForUpdate()->first();

                if (! $inserted) {
                    return $this->replay($row, $hash);
                }

                try {
                    $products = $this->resolveProducts($tenant, array_keys($lines));
                } catch (ValidationException $e) {
                    throw new OrderRejected('unknown_variant', $e);
                }

                $byProduct = [];
                $items = [];
                foreach ($lines as $variantId => $quantity) {
                    $productId = $products[$variantId];
                    $byProduct[$productId] = ($byProduct[$productId] ?? 0) + $quantity;
                    $items[] = ['variant_id' => (string) $variantId, 'product_id' => $productId, 'quantity' => $quantity];
                }

                try {
                    $this->inventory->moveStock($tenant, $branchId, $byProduct, -1, AdjustmentType::SociamartOrder,
                        "SociaMart order {$orderNumber}", 'sociamart_order', $row->id);
                } catch (ValidationException $e) {
                    throw new OrderRejected('insufficient_stock', $e);
                }

                $result = ['items' => $items];
                DB::table('stock_deductions')->where('id', $row->id)->update(['status' => 'completed', 'result' => json_encode($result)]);

                return $this->present('deducted', null, false, $result);
            });
        } catch (OrderRejected $e) {
            // The transaction rolled back (no partial deduction, no key row); keep a permanent failed row so the order is answered the same way next time.
            return $this->recordFailure($tenant, $branchId, $orderNumber, $hash, $e->reason, $e->detail);
        }
    }

    /** Records an order that cannot be processed at all (malformed); same permanence as a failed deduction. */
    public function rejectOrder(Tenant $tenant, int $branchId, string $orderNumber, string $reason, string $detail = ''): array
    {
        return $this->recordFailure($tenant, $branchId, $orderNumber, hash('sha256', json_encode([$orderNumber, 'invalid'])), $reason, $detail);
    }

    /**
     * Puts stock back for a cancelled or returned order, once per restock key.
     *
     * @param  string  $restockKey  'cancel' for a full cancel, else the return id
     * @param  array<string,int>|null  $lines  variant_id => quantity; null restores everything still outstanding
     */
    public function restock(Tenant $tenant, string $orderNumber, string $restockKey, ?array $lines): array
    {
        if ($lines !== null) {
            ksort($lines, SORT_STRING);
        }
        $hash = hash('sha256', json_encode([$orderNumber, $restockKey, $lines]));

        return DB::transaction(function () use ($tenant, $orderNumber, $restockKey, $lines, $hash) {
            // The deduction row lock serializes every restock of this order.
            $d = DB::table('stock_deductions')->where('tenant_id', $tenant->id)->where('order_number', $orderNumber)
                ->where('status', 'completed')->lockForUpdate()->first();
            if (! $d) {
                return $this->present('skipped', 'no_deduction', false, ['items' => []]); // never placed, or its deduction failed
            }

            $prior = DB::table('stock_restocks')->where('stock_deduction_id', $d->id)->get();
            if ($same = $prior->firstWhere('restock_key', $restockKey)) {
                return hash_equals($same->request_hash, $hash)
                    ? $this->present('restocked', null, true, json_decode($same->result, true))
                    : $this->present('skipped', 'restock_key_conflict', true, ['items' => []]);
            }

            $remaining = [];
            $productOf = [];
            foreach (json_decode($d->result, true)['items'] as $item) {
                $remaining[$item['variant_id']] = $item['quantity'];
                $productOf[$item['variant_id']] = $item['product_id'];
            }
            foreach ($prior as $r) {
                foreach (json_decode($r->result, true)['items'] as $item) {
                    $remaining[$item['variant_id']] -= $item['quantity'];
                }
            }

            $lines ??= array_filter($remaining, fn ($q) => $q > 0);
            if (! $lines) {
                return $this->present('skipped', 'nothing_to_restock', false, ['items' => []]);
            }
            foreach ($lines as $variantId => $quantity) {
                if (! isset($remaining[$variantId]) || $quantity > $remaining[$variantId]) {
                    return $this->present('skipped', 'exceeds_deducted', false, ['items' => []]);
                }
            }

            $byProduct = [];
            $items = [];
            foreach ($lines as $variantId => $quantity) {
                $byProduct[$productOf[$variantId]] = ($byProduct[$productOf[$variantId]] ?? 0) + $quantity;
                $items[] = ['variant_id' => (string) $variantId, 'product_id' => $productOf[$variantId], 'quantity' => $quantity];
            }

            $this->inventory->moveStock($tenant, (int) $d->branch_id, $byProduct, 1, AdjustmentType::SociamartCancel,
                "SociaMart order {$orderNumber} cancelled or returned", 'sociamart_order', $d->id);

            $result = ['items' => $items];
            DB::table('stock_restocks')->insert([
                'tenant_id' => $tenant->id, 'stock_deduction_id' => $d->id, 'restock_key' => $restockKey,
                'request_hash' => $hash, 'result' => json_encode($result), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->present('restocked', null, false, $result);
        });
    }

    private function recordFailure(Tenant $tenant, int $branchId, string $orderNumber, string $hash, string $reason, string $detail): array
    {
        $inserted = DB::table('stock_deductions')->insertOrIgnore([
            'tenant_id' => $tenant->id, 'order_number' => $orderNumber, 'request_hash' => $hash, 'status' => 'failed',
            'branch_id' => $branchId, 'result' => json_encode(['reason' => $reason, 'detail' => $detail]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($inserted) {
            return $this->present('failed', $reason, false, ['items' => [], 'detail' => $detail]);
        }

        // An earlier attempt got there first (possibly a success): that first result stands.
        return $this->replay(DB::table('stock_deductions')->where('tenant_id', $tenant->id)->where('order_number', $orderNumber)->first(), $hash);
    }

    /** The stored first answer for an order number. A different request body under the same number is refused, not applied. */
    private function replay(object $row, string $hash): array
    {
        if (! hash_equals($row->request_hash, $hash)) {
            return $this->present('failed', 'order_number_reused', true, ['items' => []]);
        }
        $stored = json_decode($row->result ?? '[]', true) ?: [];

        return $row->status === 'failed'
            ? $this->present('failed', $stored['reason'] ?? 'failed', true, ['items' => [], 'detail' => $stored['detail'] ?? ''])
            : $this->present('deducted', null, true, $stored + ['items' => []]);
    }

    /** @param list<string> $variantIds @return array<string,int> variant_id => product_id; throws if any is unknown or untracked */
    private function resolveProducts(Tenant $tenant, array $variantIds): array
    {
        $links = SociamartItemLink::forTenant($tenant)->whereIn('sociamart_variant_id', $variantIds)->with('product')->get()->keyBy('sociamart_variant_id');

        $unknown = $untracked = [];
        $map = [];
        foreach ($variantIds as $id) {
            $product = $links[$id]->product ?? null;
            if (! $product || $product->tenant_id !== $tenant->id) {
                $unknown[] = $id;
            } elseif (! $product->tracksStock()) {
                $untracked[] = $id;
            } else {
                $map[$id] = $product->id;
            }
        }

        if ($unknown || $untracked) {
            throw ValidationException::withMessages(['items' => trim(
                ($unknown ? 'Unknown variants: '.implode(', ', $unknown).'. ' : '')
                .($untracked ? 'Variants without tracked stock: '.implode(', ', $untracked).'.' : '')
            )]);
        }

        return $map;
    }

    private function present(string $status, ?string $reason, bool $replayed, array $result): array
    {
        return [
            'status' => $status, 'reason' => $reason, 'replayed' => $replayed, 'detail' => $result['detail'] ?? '',
            'items' => array_map(fn ($i) => ['variant_id' => $i['variant_id'], 'quantity' => $i['quantity']], $result['items'] ?? []),
        ];
    }
}

/** Thrown inside the deduction transaction to roll it back; the caller turns it into a recorded failure. */
class OrderRejected extends \RuntimeException
{
    public readonly string $detail;

    public function __construct(public readonly string $reason, ValidationException $e)
    {
        parent::__construct($reason);
        $this->detail = collect($e->errors())->flatten()->implode(' ');
    }
}
