<?php

use App\Mail\CpiDataStaleMail;
use App\Mail\CpiSyncFailedMail;
use App\Mail\RefundAttentionMail;
use App\Mail\RenewalReminderMail;
use App\Mail\SmsBudgetAlertMail;
use App\Mail\VerifyEmailMail;
use App\Mail\WeeklyDigestMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

describe('mail delivery mode', function () {
    it('queues mail to users after the database commit, with retries', function (string $mailable) {
        $reflection = new ReflectionClass($mailable);
        $defaults = $reflection->getDefaultProperties();

        expect($reflection->implementsInterface(ShouldQueueAfterCommit::class))->toBeTrue()
            ->and($defaults['tries'])->toBe(3)
            ->and($defaults['backoff'])->toBe([60, 300]);
    })->with([
        VerifyEmailMail::class,
        WeeklyDigestMail::class,
        RenewalReminderMail::class,
    ]);

    it('keeps admin alerts synchronous, so a failed send releases the alert throttle', function (string $mailable) {
        expect(is_subclass_of($mailable, ShouldQueue::class))->toBeFalse();
    })->with([
        CpiDataStaleMail::class,
        CpiSyncFailedMail::class,
        RefundAttentionMail::class,
        SmsBudgetAlertMail::class,
    ]);
});
