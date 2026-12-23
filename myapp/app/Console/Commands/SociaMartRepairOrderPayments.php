<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\Tenant\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-time repair for online orders imported before payments were read from the feed.
 *
 * It changes no order and no stock itself. With --apply it only asks the next `sociamart:pull-orders` to replay the
 * feed's history once more; that replay is the existing history replay (Orders and Customers only, never stock) and now
 * also fills each order's payment, shipping fee (voided orders included) and channel. An unpaid cash-on-delivery order stays unpaid.
 */
class SociaMartRepairOrderPayments extends Command
{
    protected $signature = 'sociamart:repair-order-payments {--store= : Only this store slug} {--apply : Queue the replay (default only reports)}';

    protected $description = 'Report, and with --apply queue the history replay that fills payments for already-imported SociaMart orders';

    public function handle(): int
    {
        $rows = [];
        foreach (Tenant::query()->when($this->option('store'), fn ($q, $slug) => $q->where('slug', $slug))->get() as $tenant) {
            $missing = Order::forTenant($tenant)
                ->where(fn ($q) => $q->where('channel', 'sociamart')->orWhere('notes', 'like', 'SociaMart online order%'))
                ->whereDoesntHave('payments')
                ->count();
            // Orders whose total is more than subtotal - discount + shipping: the shipping fee was never kept.
            $noShipping = Order::forTenant($tenant)
                ->where(fn ($q) => $q->where('channel', 'sociamart')->orWhere('notes', 'like', 'SociaMart online order%'))
                ->whereRaw('total - subtotal + discount_amount > shipping_amount + 0.005')
                ->count();
            if ($missing === 0 && $noShipping === 0) {
                continue;
            }

            $queued = false;
            if ($this->option('apply')) {
                $queued = DB::table('sociamart_order_cursors')
                    ->where('tenant_id', $tenant->id)->where('backfill_running', false)->whereNotNull('cursor')
                    ->update(['backfill_stage' => 1, 'backfill_at' => null]) > 0;
            }
            $rows[] = [$tenant->slug, $missing, $noShipping, $this->option('apply') ? ($queued ? 'replay queued' : 'no cursor or replay already running') : 'dry run'];
        }

        $rows === []
            ? $this->info('Every imported SociaMart order already has its payment and shipping fee.')
            : $this->table(['Store', 'Orders without payment', 'Orders missing shipping', 'Result'], $rows);

        return self::SUCCESS;
    }
}
