<?php

namespace App\Console\Commands;

use App\Models\SociamartLink;
use App\Services\SociaMart\SyncSociaMartSeller;
use Illuminate\Console\Command;

class SociaMartSyncSellers extends Command
{
    protected $signature = 'sociamart:sync-sellers';

    protected $description = 'Pull plan, status and POS staff roles from SociaMart for every linked store';

    public function handle(SyncSociaMartSeller $sync): int
    {
        if (! config('sociamart.api_enabled')) {
            $this->info('SociaMart API is switched off.');

            return self::SUCCESS;
        }

        $ok = $failed = 0;
        foreach (SociamartLink::with('tenant')->where('sync_enabled', true)->get() as $link) {
            $link->tenant && $sync->handle($link->tenant) ? $ok++ : $failed++;
        }
        $this->info("Synced {$ok} store(s), {$failed} not synced.");

        return self::SUCCESS;
    }
}
