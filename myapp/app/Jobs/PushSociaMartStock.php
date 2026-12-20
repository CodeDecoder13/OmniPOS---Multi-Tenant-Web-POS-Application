<?php

namespace App\Jobs;

use App\Models\SociamartLink;
use App\Models\Tenant;
use App\Models\Tenant\Inventory;
use App\Models\Tenant\SociamartItemLink;
use App\Services\SociaMart\SociaMartApiClient;
use App\Services\SociaMart\SociaMartHealth;
use App\Services\Tenant\SociaMartStockService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pushes the online branch's counts to SociaMart. The delta job is debounced: changed products pile up in the
 * sociamart_dirty_products table (one row per product, so adding is atomic), one delayed job per store (unique until it starts) sends them all. The full job sends every linked product.
 */
class PushSociaMartStock implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $uniqueFor = 600; // never let a lost job block the store's pushes for long

    private const CHUNK = 500;

    public function __construct(public string $tenantId, public bool $full = false) {}

    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function uniqueId(): string
    {
        return $this->tenantId.($this->full ? ':full' : ':delta');
    }

    /** Called from the Inventory model on every stock change. Never throws: the POS keeps selling when SociaMart or the queue is down. */
    public static function stockChanged(Inventory $inventory): void
    {
        if (! config('sociamart.api_enabled')) {
            return;
        }

        try {
            $online = SociamartLink::where('tenant_id', $inventory->tenant_id)->where('sync_enabled', true)->value('online_branch_id');
            if (! $online || (int) $online !== (int) $inventory->branch_id
                || ! SociamartItemLink::where('tenant_id', $inventory->tenant_id)->where('product_id', $inventory->product_id)->exists()) {
                return;
            }

            // Once it has a real count, later zeros are real too and are pushed.
            if ((int) $inventory->quantity_on_hand !== 0) {
                SociamartItemLink::where('tenant_id', $inventory->tenant_id)->where('product_id', $inventory->product_id)
                    ->where('awaiting_stock', true)->update(['awaiting_stock' => false]);
            }

            self::markDirty($inventory->tenant_id, [$inventory->product_id]);

            self::dispatch($inventory->tenant_id)->delay(now()->addSeconds((int) config('sociamart.stock_push_debounce_seconds')));
        } catch (Throwable $e) {
            Log::warning('SociaMart stock push could not be queued.', ['store' => $inventory->tenant_id, 'error' => class_basename($e)]);
        }
    }

    public function handle(SociaMartApiClient $api, SociaMartStockService $stock): void
    {
        $tenant = config('sociamart.api_enabled') ? Tenant::find($this->tenantId) : null;
        $branchId = $tenant ? $stock->onlineBranchId($tenant) : null;
        if (! $branchId) {
            return;
        }

        $dirty = $this->full ? null : self::takeDirty($tenant->id);
        if (! $this->full && ! $dirty) {
            return;
        }

        try {
            $levels = $stock->levels($tenant, $branchId, productIds: $dirty);
            if (! $levels && ! $this->full) {
                return;
            }
            $chunks = array_chunk($levels, self::CHUNK) ?: [[]];
            foreach ($chunks as $i => $items) {
                $api->pushStock($tenant->slug, [
                    'mode' => $this->full ? 'full' : 'delta', 'sent_at' => now()->toIso8601String(),
                    'chunk' => $i + 1, 'chunks' => count($chunks), 'items' => $items,
                ]);
            }
        } catch (Throwable $e) {
            if ($dirty) {
                self::markDirty($tenant->id, $dirty); // the retry sends them again
            }
            throw $e;
        }

        SociaMartHealth::touch($tenant->id, 'last_stock_push_at');
    }

    public function failed(Throwable $e): void
    {
        // Class name and our own sanitized message only; the daily full push repairs anything still out of step.
        Log::warning('SociaMart stock push failed.', ['store' => $this->tenantId, 'full' => $this->full, 'error' => class_basename($e)]);
    }

    /** Atomic: concurrent calls can never overwrite each other (insert-or-ignore on the primary key). */
    private static function markDirty(string $tenantId, array $productIds): void
    {
        DB::table('sociamart_dirty_products')->insertOrIgnore(array_map(fn ($id) => ['tenant_id' => $tenantId, 'product_id' => $id, 'created_at' => now()], array_values($productIds)));
    }

    /**
     * Takes the pending products. Only the rows that were read are deleted, so a product added a moment later stays for the next
     * push instead of being lost.
     *
     * @return list<int>
     */
    private static function takeDirty(string $tenantId): array
    {
        $ids = DB::table('sociamart_dirty_products')->where('tenant_id', $tenantId)->pluck('product_id')->all();
        if ($ids) {
            DB::table('sociamart_dirty_products')->where('tenant_id', $tenantId)->whereIn('product_id', $ids)->delete();
        }

        return array_map('intval', $ids);
    }
}
