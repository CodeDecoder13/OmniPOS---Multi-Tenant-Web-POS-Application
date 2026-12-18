<?php

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\SociamartLink;
use App\Models\User;
use App\Notifications\SociaMartSyncAlertNotification;
use App\Services\SociaMart\SociaMartHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

class SociaMartCheckHealth extends Command
{
    protected $signature = 'sociamart:check-health';

    protected $description = 'Alert store owners and super admins when a store\'s SociaMart sync has failed or gone stale (once per incident)';

    public function handle(SociaMartHealth $health): int
    {
        if (! config('sociamart.api_enabled')) {
            $this->info('SociaMart API is switched off.');

            return self::SUCCESS;
        }

        foreach (SociamartLink::with('tenant')->where('sync_enabled', true)->get() as $link) {
            if (! $link->tenant) {
                continue;
            }
            $status = $health->status($link);
            $key = "sociamart:health:incident:{$link->tenant_id}";
            $open = Cache::has($key);

            if ($status['problems'] && ! $open) {
                $this->notify($link, $status['problems']) && Cache::put($key, true, now()->addDays(30));
            } elseif (! $status['problems'] && $open) {
                $this->notify($link, []) && Cache::forget($key);
            }
        }

        return self::SUCCESS;
    }

    /** True when the mails were handed to the mailer; false leaves the incident unrecorded so the next run tries again. */
    private function notify(SociamartLink $link, array $problems): bool
    {
        $tenant = $link->tenant;
        $note = new SociaMartSyncAlertNotification($tenant->name, $tenant->slug, $problems);

        try {
            User::find($tenant->owner_id)?->notify($note);
            $admins = Admin::where('is_active', true)->pluck('email')->filter()->all();
            if ($admins) {
                Notification::route('mail', $admins)->notify($note);
            }
        } catch (Throwable $e) {
            Log::warning('SociaMart health mail failed.', ['store' => $tenant->slug, 'error' => class_basename($e)]);

            return false;
        }
        Log::warning($problems ? 'SociaMart sync problem.' : 'SociaMart sync recovered.', ['store' => $tenant->slug, 'problems' => $problems]);

        return true;
    }
}
