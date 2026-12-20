<?php

namespace App\Console\Commands;

use App\Models\SociamartLink;
use App\Services\SociaMart\SyncSociaMartProducts;
use Illuminate\Console\Command;
use Throwable;

class SociaMartSyncProducts extends Command
{
    protected $signature = 'sociamart:sync-products';

    protected $description = 'Import the SociaMart catalog into every linked store';

    public function handle(SyncSociaMartProducts $sync): int
    {
        if (! config('sociamart.api_enabled')) {
            $this->info('SociaMart API is switched off.');

            return self::SUCCESS;
        }

        $ok = $failed = 0;
        foreach (SociamartLink::with('tenant')->where('sync_enabled', true)->get() as $link) {
            try {
                $link->tenant && $sync->handle($link->tenant) ? $ok++ : $failed++;
            } catch (Throwable $e) {
                report($e); // one broken store must not stop the others
                $failed++;
            }
        }
        $this->info("Synced products for {$ok} store(s), {$failed} not synced.");

        return self::SUCCESS;
    }
}
