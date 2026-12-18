<?php

namespace App\Console\Commands;

use App\Models\SociamartLink;
use App\Services\SociaMart\PullSociaMartOrders;
use Illuminate\Console\Command;

class SociaMartPullOrders extends Command
{
    protected $signature = 'sociamart:pull-orders';

    protected $description = 'Fetch new SociaMart online orders and deduct stock, once per order number';

    public function handle(PullSociaMartOrders $pull): int
    {
        if (! config('sociamart.api_enabled')) {
            $this->info('SociaMart API is switched off.');

            return self::SUCCESS;
        }

        foreach (SociamartLink::with('tenant')->where('sync_enabled', true)->whereNotNull('online_branch_id')->get() as $link) {
            $link->tenant && $pull->handle($link->tenant);
        }

        return self::SUCCESS;
    }
}
