<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;

function scheduledEvent(string $command): Event
{
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains((string) $event->command, $command));

    expect($event)->not->toBeNull();

    return $event;
}

describe('scheduled payment commands', function () {
    it('appends the output of payment commands to the subscriptions log', function (string $command) {
        $event = scheduledEvent($command);

        expect($event->output)->toBe(storage_path('logs/subscriptions.log'))
            ->and($event->shouldAppendOutput)->toBeTrue();
    })->with(['subscriptions:renew', 'payments:sync-refunds', 'subscriptions:remind-renewals']);

    it('writes a timestamped header before each run', function () {
        $path = storage_path('logs/subscriptions.log');
        File::shouldReceive('append')
            ->once()
            ->withArgs(fn (string $file, string $line) => $file === $path
                && preg_match('/^\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\] subscriptions:renew\n$/', $line) === 1);

        scheduledEvent('subscriptions:renew')->callBeforeCallbacks(app());
    });

    it('still runs the command when the header cannot be written', function () {
        File::shouldReceive('append')->once()->andThrow(new ErrorException('Permission denied'));

        $event = scheduledEvent('subscriptions:renew');

        $event->callBeforeCallbacks(app());

        expect($event->exitCode)->toBeNull();
    });

    it('keeps the output of other commands out of the subscriptions log', function () {
        expect(scheduledEvent('cpi:sync')->output)->not->toBe(storage_path('logs/subscriptions.log'));
    });
});
