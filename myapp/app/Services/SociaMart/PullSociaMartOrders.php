<?php

namespace App\Services\SociaMart;

use App\Models\Tenant;
use App\Services\Tenant\SociaMartStockService;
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

        try {
            DB::table('sociamart_order_cursors')->insertOrIgnore(['tenant_id' => $tenant->id, 'failure_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
            $cursor = DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->value('cursor');

            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $answer = $this->api->orders($tenant->slug, $cursor);
                $orders = is_array($answer['orders'] ?? null) ? $answer['orders'] : [];
                $next = is_string($answer['next_cursor'] ?? null) && $answer['next_cursor'] !== '' ? $answer['next_cursor'] : null;

                if ($orders && ! $next) {
                    throw new SociaMartApiException('SociaMart sent orders without a next_cursor.');
                }

                foreach ($orders as $order) {
                    $this->process($tenant, $branchId, is_array($order) ? $order : []);
                }

                if ($next) {
                    $cursor = $next;
                    DB::table('sociamart_order_cursors')->where('tenant_id', $tenant->id)->update(['cursor' => $cursor, 'updated_at' => now()]);
                }
                if (($answer['has_more'] ?? false) !== true || ! $next) {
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

    private function process(Tenant $tenant, int $branchId, array $order): void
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

        if ($status === 'placed') {
            $result = $lines
                ? $this->stock->deduct($tenant, $branchId, $number, $lines)
                : $this->stock->rejectOrder($tenant, $branchId, $number, 'invalid_order', 'Order lines are missing or malformed.');
            $key = $number;
            if ($result['status'] === 'deducted') {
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
