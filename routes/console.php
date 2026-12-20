<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('recurring:process')->daily();
Schedule::command('subscriptions:renew')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('payments:sync-refunds')->everyTenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('subscriptions:remind-renewals')->dailyAt('10:00')->onOneServer();
Schedule::command('demo:reset')->daily()->onOneServer();
Schedule::command('advice:generate')->daily();
Schedule::command('digest:send')->weeklyOn(1, '09:00');
Schedule::command('cpi:sync')->dailyAt('06:00')->withoutOverlapping()->onOneServer();
Schedule::command('cpi:check-freshness')->dailyAt('07:00')->onOneServer();
