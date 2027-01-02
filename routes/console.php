<?php

use App\Models\VerificationCode;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// schedule:run itself logs only "Running ... DONE", so the summaries of payment commands go to their own file.
// A failed header write is only reported: an exception in a before callback would skip the command itself.
// The output redirect still needs the file writable by www-data, which deploy.sh keeps by chown.
$logSubscriptionOutput = function (Event $event, string $command): Event {
    $path = storage_path('logs/subscriptions.log');

    return $event
        ->before(fn () => rescue(fn () => File::append($path, '['.now()->toDateTimeString()."] {$command}".PHP_EOL)))
        ->appendOutputTo($path);
};

Schedule::command('recurring:process')->daily();
$logSubscriptionOutput(Schedule::command('subscriptions:renew')->hourly()->withoutOverlapping()->onOneServer(), 'subscriptions:renew');
$logSubscriptionOutput(Schedule::command('payments:sync-refunds')->everyTenMinutes()->withoutOverlapping()->onOneServer(), 'payments:sync-refunds');
$logSubscriptionOutput(Schedule::command('subscriptions:remind-renewals')->dailyAt('10:00')->onOneServer(), 'subscriptions:remind-renewals');
Schedule::command('demo:reset')->daily()->onOneServer();
Schedule::command('advice:generate')->daily();
Schedule::command('model:prune', ['--model' => [VerificationCode::class]])->daily()->onOneServer();
Schedule::command('digest:send')->weeklyOn(1, '09:00');
Schedule::command('cpi:sync')->dailyAt('06:00')->withoutOverlapping()->onOneServer();
Schedule::command('cpi:check-freshness')->dailyAt('07:00')->onOneServer();
