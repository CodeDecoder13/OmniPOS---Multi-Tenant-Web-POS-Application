<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SociaMartRetryOrder extends Command
{
    protected $signature = 'sociamart:retry-order {slug : store slug} {order_number : the SociaMart order number}';

    protected $description = 'Clear a permanently failed SociaMart order so the next order pull applies it again (never touches deducted orders)';

    public function handle(): int
    {
        $tenant = Tenant::where('slug', $this->argument('slug'))->first();
        if (! $tenant) {
            $this->error('No store with that slug.');

            return self::FAILURE;
        }

        // Only a failed row goes: a completed deduction must stay, or the order would be deducted twice.
        $deleted = DB::table('stock_deductions')->where('tenant_id', $tenant->id)->where('order_number', $this->argument('order_number'))->where('status', 'failed')->delete();
        if (! $deleted) {
            $this->error('No failed order with that number in this store; nothing was changed.');

            return self::FAILURE;
        }

        $this->info('Cleared. The order is applied again when SociaMart next delivers it (re-send it, or reset the order cursor on the SociaMart side).');

        return self::SUCCESS;
    }
}
