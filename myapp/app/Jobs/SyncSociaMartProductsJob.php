<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\SociaMart\SyncSociaMartProducts;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Imports products right after a store connects or saves its SociaMart settings; the schedule covers the rest. */
class SyncSociaMartProductsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 600;

    public function __construct(public string $tenantId) {}

    public function uniqueId(): string
    {
        return $this->tenantId;
    }

    public function handle(SyncSociaMartProducts $sync): void
    {
        if ($tenant = Tenant::find($this->tenantId)) {
            $sync->handle($tenant);
        }
    }

    /** Queues the import when the API is on. Never throws: sign-in and settings must not depend on the queue. */
    public static function dispatchFor(Tenant $tenant): void
    {
        if (! config('sociamart.api_enabled')) {
            return;
        }

        rescue(fn () => self::dispatch($tenant->id)->afterCommit());
    }
}
