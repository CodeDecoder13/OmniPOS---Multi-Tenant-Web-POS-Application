<?php

namespace App\Services\SociaMart;

use App\Models\SociamartLink;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Last-success times and the verdict on one store's SociaMart sync. The numbers live in sociamart_order_cursors
 * (one row per store). Nothing here is secret: only times, a count and short problem codes.
 */
class SociaMartHealth
{
    public const PROBLEMS = [
        'orders_stale' => 'No successful order fetch from SociaMart for %d minutes.',
        'repeated_failures' => 'The order fetch from SociaMart has failed several times in a row.',
        'plan_stale' => 'The plan and staff sync with SociaMart is out of date.',
    ];

    /** Records "worked just now" for one of the *_at columns. */
    public static function touch(string $tenantId, string $column): void
    {
        abort_unless(in_array($column, ['last_plan_sync_at', 'last_stock_push_at', 'last_product_sync_at'], true), 500);

        DB::table('sociamart_order_cursors')->insertOrIgnore(['tenant_id' => $tenantId, 'failure_count' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('sociamart_order_cursors')->where('tenant_id', $tenantId)->update([$column => now()]);
    }

    /**
     * @return array{status: 'off'|'ok'|'attention', problems: list<string>, orders_at: ?Carbon, plan_at: ?Carbon, products_at: ?Carbon, products_skipped: int, stock_at: ?Carbon, failure_count: int}
     */
    public function status(SociamartLink $link): array
    {
        $row = DB::table('sociamart_order_cursors')->where('tenant_id', $link->tenant_id)->first();
        $at = fn ($v) => $v ? Carbon::parse($v) : null;
        $out = [
            'status' => 'off', 'problems' => [], 'failure_count' => (int) ($row->failure_count ?? 0),
            'orders_at' => $at($row->last_success_at ?? null), 'plan_at' => $at($row->last_plan_sync_at ?? null), 'stock_at' => $at($row->last_stock_push_at ?? null),
            'products_at' => $at($row->last_product_sync_at ?? null), 'products_skipped' => (int) ($row->products_skipped ?? 0),
        ];
        if (! config('sociamart.api_enabled') || ! $link->sync_enabled) {
            return $out;
        }

        // A store that never succeeded is judged from when sync was switched on (its row or link was created), so a new link gets a grace period.
        $since = $at($row->created_at ?? null) ?? $link->updated_at ?? now();
        if ($link->updated_at && $link->updated_at->gt($since)) {
            $since = $link->updated_at;
        }

        $ordersAfter = max(1, (int) config('sociamart.alert_orders_stale_minutes'));
        if ($link->online_branch_id && ($out['orders_at'] ?? $since)->lt(now()->subMinutes($ordersAfter))) {
            $out['problems'][] = 'orders_stale';
        }
        if ($out['failure_count'] >= max(1, (int) config('sociamart.alert_failure_threshold'))) {
            $out['problems'][] = 'repeated_failures';
        }
        $planAfter = max(1, (int) config('sociamart.sync_interval_minutes')) * 3;
        if (($out['plan_at'] ?? $since)->lt(now()->subMinutes($planAfter))) {
            $out['problems'][] = 'plan_stale';
        }
        $out['status'] = $out['problems'] ? 'attention' : 'ok';

        return $out;
    }

    public static function describe(string $problem): string
    {
        return sprintf(self::PROBLEMS[$problem] ?? $problem, config('sociamart.alert_orders_stale_minutes'));
    }
}
