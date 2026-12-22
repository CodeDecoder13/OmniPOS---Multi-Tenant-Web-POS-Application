<?php

namespace App\Services\SociaMart;

use App\Models\Tenant;
use App\Models\Tenant\SociamartItemLink;
use App\Services\Tenant\SociaMartStockService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fetches a store's new online orders after its cursor and applies each one to stock, once per order number.
 * The cursor moves only after every order of the page is durably applied and reported (at-least-once delivery,
 * made safe by the idempotent stock service). A malformed or unknown-variant order is recorded as failed,
 * reported, and skipped, so it can never block the queue.
 */
class PullSociaMartOrders
{
    private const MAX_PAGES = 20;

    public function __construct(private SociaMartApiClient $api, private SociaMartStockService $stock, private MirrorSociaMartOrder $mirror) {}

    /** True when the store was caught up without error. */
    public function handle(Tenant $tenant): bool
    {
        $branchId = config('sociamart.api_enabled') ? $this->stock->onlineBranchId($tenant) : null;
        if (! $branchId) {
            return false;
        }

        $lock = Cache::lock("sociamart:orders:{$tenant->id}", 300); // one puller per store
        if (! $lock->get()) {
            return false;
        }

        $this->mirror->failures = 0;

        try {
            DB::table('sociamart_order_cursors')->insertOrIgnore(['tenant_id' => $tenant->id, 'failure_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->first();
            $cursor = $row->cursor;
            $replay = (bool) $row->backfill_running;
            $rich = (bool) $row->backfill_rich;
            $ceiling = $row->backfill_ceiling;

            // Show the orders SociaMart already has: replay the whole feed once, and again each hour until it carries totals and buyers.
            // History is recorded in Orders and Customers only: its sales are already inside the stock SociaMart sent us, so up to
            // the position this store had already reached (the ceiling) nothing touches stock or is reported back.
            if ($row->cursor === null && $row->backfill_at === null) {
                // Never pulled: this first poll only sets the starting position; history is replayed from the next hour on.
                DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['backfill_at' => now()]);
            } elseif (! $replay && $row->cursor !== null && $row->backfill_stage < 2 && ($row->backfill_at === null || now()->subHour()->gt($row->backfill_at))) {
                $ceiling = $row->cursor;
                $cursor = '0'; // an explicit after=0 asks for history; no `after` would be a first poll that returns none
                $replay = true;
                $rich = false;
                DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => $cursor, 'backfill_running' => true, 'backfill_rich' => false, 'backfill_ceiling' => $ceiling]);
            }

            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $answer = $this->api->orders($tenant->slug, $cursor);
                $orders = is_array($answer['orders'] ?? null) ? $answer['orders'] : [];
                $next = is_string($answer['next_cursor'] ?? null) && $answer['next_cursor'] !== '' ? $answer['next_cursor'] : null;

                if ($orders && ! $next) {
                    throw new SociaMartApiException('SociaMart sent orders without a next_cursor.');
                }

                $historical = $replay && $ceiling !== null && $next !== null && $this->upTo($next, $ceiling);
                foreach ($orders as $order) {
                    $order = is_array($order) ? $order : [];
                    $rich = $rich || isset($order['total']);
                    $this->process($tenant, $branchId, $order, $historical);
                }

                if ($next) {
                    $cursor = $next;
                    DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => $cursor, 'backfill_rich' => $rich, 'updated_at' => now()]);
                }
                if (($answer['has_more'] ?? false) !== true || ! $next) {
                    if ($replay) {
                        DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update([
                            'backfill_running' => false, 'backfill_stage' => $rich && $this->mirror->failures === 0 ? 2 : 1, 'backfill_at' => now(), 'backfill_ceiling' => null,
                        ]);
                    }

                    break;
                }
            }

            DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['last_success_at' => now(), 'failure_count' => 0]);

            return true;
        } catch (Throwable $e) {
            DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['last_error_at' => now(), 'failure_count' => DB::raw('failure_count + 1')]);
            Log::warning('SociaMart order pull stopped; it resumes from the saved cursor.', [
                'store' => $tenant->slug, 'error' => $e instanceof SociaMartApiException ? $e->getMessage() : class_basename($e),
            ]);

            return false;
        } finally {
            $lock->release();
        }
    }

    /** Cursors are numeric ids ("c3" in tests): is this page's position at or before the ceiling? */
    private function upTo(string $position, string $ceiling): bool
    {
        return (int) preg_replace('/\D/', '', $position) <= (int) preg_replace('/\D/', '', $ceiling);
    }

    private function process(Tenant $tenant, int $branchId, array $order, bool $historical = false): void
    {
        $number = $order['order_number'] ?? null;
        $number = is_int($number) ? (string) $number : $number;
        if (! is_string($number) || $number === '' || strlen($number) > 100) {
            Log::warning('SociaMart order skipped: no usable order number.', ['store' => $tenant->slug]);

            return;
        }

        $status = $order['status'] ?? null;
        $returnId = is_scalar($order['return_id'] ?? null) ? (string) $order['return_id'] : null;
        $lines = $this->lines($order['lines'] ?? null);

        // Placed before the stock count was copied from SociaMart: that count already contains this sale.
        $historical = $historical || ($status === 'placed' && $lines !== null && $this->predatesStockImport($tenant, $number, $lines, $order['placed_at'] ?? null));

        if ($historical) {
            $this->mirrorHistory($tenant, $branchId, $number, $status, $returnId, $lines, $order);

            return;
        }

        if ($status === 'placed') {
            $result = $lines
                ? $this->stock->deduct($tenant, $branchId, $number, $lines)
                : $this->stock->rejectOrder($tenant, $branchId, $number, 'invalid_order', 'Order lines are missing or malformed.');
            $key = $number;
            if ($lines) {
                $this->mirror->placed($tenant, $branchId, $number, $order);
            }
        } elseif ($status === 'cancelled') {
            $result = $this->stock->restock($tenant, $number, 'cancel', null);
            $this->mirror->cancelled($tenant, $number);
            $key = "{$number}:cancel";
        } elseif ($status === 'returned' && $returnId !== null && $returnId !== '' && $returnId !== 'cancel' && ($lines || ! isset($order['lines']))) {
            $result = $this->stock->restock($tenant, $number, $returnId, $lines);
            $this->mirror->returned($tenant, $number, $returnId, $lines);
            $key = "{$number}:return:{$returnId}";
        } else {
            $result = ['status' => 'skipped', 'reason' => 'invalid_order', 'replayed' => false, 'items' => []];
            $key = "{$number}:invalid";
        }

        try {
            $this->api->reportStockResult($tenant->slug, $number, array_filter([
                'order_number' => $number, 'event' => is_string($status) ? $status : null, 'return_id' => $returnId,
                'status' => $result['status'], 'reason' => $result['reason'], 'items' => $result['items'],
            ], fn ($v) => $v !== null), $key);
        } catch (SociaMartApiException $e) {
            if ($e->isTransient()) {
                throw $e; // keep the cursor: the order is applied, so the retry replays it and only reports again
            }
            Log::warning('SociaMart refused a stock result.', ['store' => $tenant->slug, 'status' => $e->status]);
        }
    }

    /**
     * True when every product on the order took its stock count from SociaMart after the order was placed, so the sale is
     * already inside that count. Without a usable placed_at, an unlinked product, or a product whose count was not imported,
     * this is false and the order is treated as live (an order we already deducted is always live: it replays from its record).
     *
     * @param  array<string,int>  $lines
     */
    private function predatesStockImport(Tenant $tenant, string $number, array $lines, mixed $placedAt): bool
    {
        try {
            $placed = is_string($placedAt) && $placedAt !== '' ? Carbon::parse($placedAt) : null;
        } catch (Throwable) {
            $placed = null;
        }
        if (! $placed || DB::table('stock_deductions')->where('tenant_id', $tenant->id)->where('order_number', $number)->exists()) {
            return false;
        }

        $links = SociamartItemLink::forTenant($tenant)->whereIn('sociamart_variant_id', array_map('strval', array_keys($lines)))->get()->keyBy('sociamart_variant_id');
        foreach (array_keys($lines) as $variant) {
            $imported = $links[(string) $variant]->stock_imported_at ?? null;
            if (! $imported || $placed->gt($imported)) {
                return false;
            }
        }

        return true;
    }

    /** Orders from before this store's cursor: shown in Orders and Customers, never taken from stock again. */
    private function mirrorHistory(Tenant $tenant, int $branchId, string $number, mixed $status, ?string $returnId, ?array $lines, array $order): void
    {
        if ($status === 'placed' && $lines) {
            $this->mirror->placed($tenant, $branchId, $number, $order);
        } elseif ($status === 'cancelled') {
            $this->mirror->cancelled($tenant, $number);
        } elseif ($status === 'returned' && $returnId !== null && $returnId !== '' && $returnId !== 'cancel') {
            $this->mirror->returned($tenant, $number, $returnId, $lines);
        }
    }

    /** @return array<string,int>|null variant_id => quantity (repeats summed); null when missing or malformed */
    private function lines(mixed $raw): ?array
    {
        if (! is_array($raw) || $raw === [] || count($raw) > 100) {
            return null;
        }

        $lines = [];
        foreach ($raw as $line) {
            $variant = is_array($line) ? ($line['variant_id'] ?? null) : null;
            $variant = is_int($variant) ? (string) $variant : $variant;
            $qty = is_array($line) ? ($line['quantity'] ?? null) : null;
            $qty = is_float($qty) && floor($qty) === $qty ? (int) $qty : $qty;

            if (! is_string($variant) || $variant === '' || strlen($variant) > 255 || ! is_int($qty) || $qty < 1 || $qty > 100000) {
                return null;
            }
            $lines[$variant] = ($lines[$variant] ?? 0) + $qty;
        }

        return $lines;
    }
}
