<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('shifts:close-stale')->hourly();
// 23:30 shop time (Manila), not 23:30 server time (UTC), so the summary covers the finished local day.
Schedule::command('reports:daily-summary')->dailyAt('23:30')->timezone(config('app.business_timezone'));

// SociaMart API jobs. Each command does nothing unless SOCIAMART_API_ENABLED is on.
// Overlap locks expire after 10 minutes (default 24 h): a deploy that kills a run must not stall orders for a day.
Schedule::command('sociamart:sync-sellers')->cron('*/'.max(1, min(59, (int) config('sociamart.sync_interval_minutes'))).' * * * *')->withoutOverlapping(10);
Schedule::command('sociamart:sync-products')->cron('*/'.max(1, min(59, (int) config('sociamart.sync_interval_minutes'))).' * * * *')->withoutOverlapping(10);
Schedule::command('sociamart:pull-orders')->cron('*/'.max(1, min(59, (int) config('sociamart.order_poll_minutes'))).' * * * *')->withoutOverlapping(10);
Schedule::command('sociamart:check-health')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('sociamart:push-stock-full')->dailyAt('03:00')->timezone(config('app.business_timezone'));
