<?php

namespace App\Console\Commands;

use App\Jobs\PushSociaMartStock;
use App\Models\SociamartLink;
use Illuminate\Console\Command;

class SociaMartPushStockFull extends Command
{
    protected $signature = 'sociamart:push-stock-full';

    protected $description = 'Queue a full stock push to SociaMart for every linked store (daily reconciliation)';

    public function handle(): int
    {
        if (! config('sociamart.api_enabled')) {
            $this->info('SociaMart API is switched off.');

            return self::SUCCESS;
        }

        foreach (SociamartLink::where('sync_enabled', true)->whereNotNull('online_branch_id')->pluck('tenant_id') as $tenantId) {
            PushSociaMartStock::dispatch($tenantId, full: true);
        }

        return self::SUCCESS;
    }
}
