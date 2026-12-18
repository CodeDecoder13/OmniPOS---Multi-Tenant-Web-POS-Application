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
 * Stock API for SociaMart. Everything is confined to one store (by slug), its linked products, and the
 * link's online branch. The SociaMart order number is the idempotency key.
 */
class SociaMartStockService
{
    public function __construct(private InventoryService $inventory) {}

    /** @return array{0: Tenant, 1: int} store and its online branch id; 404 for anything that is not an active link. */
    public function resolve(string $slug): array
    {
        $tenant = Tenant::where('slug', $slug)->first();
        $link = $tenant ? SociamartLink::forTenant($tenant)->first() : null;

        abort_unless($link && $link->sync_enabled && $link->online_branch_id
            && Branch::where('tenant_id', $tenant->id)->whereKey($link->online_branch_id)->exists(), 404, 'Store not found.');

        return [$tenant, $link->online_branch_id];
    }

    /** @param list<string>|null $variantIds @return list<array{variant_id: string, quantity: int}> */
    public function levels(Tenant $tenant, int $branchId, ?array $variantIds): array
    {
        $links = SociamartItemLink::forTenant($tenant)->with('product')
            ->when($variantIds, fn ($q) => $q->whereIn('sociamart_variant_id', $variantIds))
            ->orderBy('id')->get()->filter(fn ($l) => $l->product && $l->product->tenant_id === $tenant->id && $l->product->tracksStock());

        $qty = Inventory::where('tenant_id', $tenant->id)->where('branch_id', $branchId)
            ->whereIn('product_id', $links->pluck('product_id'))->pluck('quantity_on_hand', 'product_id');

        return $links->map(fn ($l) => ['variant_id' => $l->sociamart_variant_id, 'quantity' => (int) ($qty[$l->product_id] ?? 0)])->values()->all();
    }

    /** @param array<string,int> $lines variant_id => quantity @return array{0: array, 1: bool} result and whether it is a replay */
    public function deduct(Tenant $tenant, int $branchId, string $orderNumber, array $lines): array
    {
        ksort($lines, SORT_STRING);
        $hash = hash('sha256', json_encode([$orderNumber, $lines]));

        // Failures roll the whole transaction back, including the key row, so a failed order can be retried after restock.
        return DB::transaction(function () use ($tenant, $branchId, $orderNumber, $lines, $hash) {
            // ON CONFLICT DO NOTHING waits for a concurrent insert to commit instead of aborting the transaction.
            $inserted = DB::table('stock_deductions')->insertOrIgnore([
                'tenant_id' => $tenant->id, 'order_number' => $orderNumber, 'request_hash' => $hash,
                'status' => 'processing', 'branch_id' => $branchId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $row = DB::table('stock_deductions')->where('tenant_id', $tenant->id)->where('order_number', $orderNumber)->lockForUpdate()->first();

            if (! $inserted) {
                abort_unless(hash_equals($row->request_hash, $hash), 409, 'Order number was already used with a different request.');

                return [$this->present($orderNumber, json_decode($row->result, true)), true];
            }

            $products = $this->resolveProducts($tenant, array_keys($lines));
            $byProduct = [];
            $items = [];
            foreach ($lines as $variantId => $quantity) {
                $productId = $products[$variantId];
                $byProduct[$productId] = ($byProduct[$productId] ?? 0) + $quantity;
                $items[] = ['variant_id' => (string) $variantId, 'product_id' => $productId, 'quantity' => $quantity];
            }

            $this->inventory->moveStock($tenant, $branchId, $byProduct, -1, AdjustmentType::SociamartOrder,
                "SociaMart order {$orderNumber}", 'sociamart_order', $row->id);

            $result = ['items' => $items];
            DB::table('stock_deductions')->where('id', $row->id)->update(['status' => 'completed', 'result' => json_encode($result)]);

            return [$this->present($orderNumber, $result), false];
        });
    }

    /**
     * @param  array<string,int>|null  $lines  variant_id => quantity; null restores everything still outstanding
     * @return array{0: array, 1: bool}
     */
    public function restock(Tenant $tenant, string $orderNumber, ?string $restockId, ?array $lines): array
    {
        $key = $restockId ?? 'cancel';
        if ($lines !== null) {
            ksort($lines, SORT_STRING);
        }
        $hash = hash('sha256', json_encode([$orderNumber, $key, $lines]));

        return DB::transaction(function () use ($tenant, $orderNumber, $key, $lines, $hash) {
            // The deduction row lock serializes every restock of this order.
            $d = DB::table('stock_deductions')->where('tenant_id', $tenant->id)->where('order_number', $orderNumber)
                ->where('status', 'completed')->lockForUpdate()->first();
            abort_unless($d, 404, 'No deduction for this order number.');

            $prior = DB::table('stock_restocks')->where('stock_deduction_id', $d->id)->get();
            if ($same = $prior->firstWhere('restock_key', $key)) {
                abort_unless(hash_equals($same->request_hash, $hash), 409, 'Restock key was already used with a different request.');

                return [$this->present($orderNumber, json_decode($same->result, true)), true];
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
                throw ValidationException::withMessages(['items' => 'Nothing left to restock for this order.']);
            }

            $bad = [];
            foreach ($lines as $variantId => $quantity) {
                if (! isset($remaining[$variantId]) || $quantity > $remaining[$variantId]) {
                    $bad[] = $variantId;
                }
            }
            if ($bad) {
                throw ValidationException::withMessages(['items' => 'Cannot restock more than was deducted and not yet restocked: '.implode(', ', $bad).'.']);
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
                'tenant_id' => $tenant->id, 'stock_deduction_id' => $d->id, 'restock_key' => $key,
                'request_hash' => $hash, 'result' => json_encode($result), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$this->present($orderNumber, $result), false];
        });
    }

    /** @param list<string> $variantIds @return array<string,int> variant_id => product_id; 422 if any is unknown or untracked */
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

    private function present(string $orderNumber, array $result): array
    {
        return [
            'order_number' => $orderNumber,
            'items' => array_map(fn ($i) => ['variant_id' => $i['variant_id'], 'quantity' => $i['quantity']], $result['items']),
        ];
    }
}
