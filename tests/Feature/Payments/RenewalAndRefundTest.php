<?php

use App\Actions\CompletePayment;
use App\Actions\RefundPayment;
use App\Actions\SyncRefundState;
use App\Contracts\PaymentGatewayInterface;
use App\Enums\Locale;
use App\Enums\PaymentStatus;
use App\Enums\RefundState;
use App\Enums\SubscriptionPlan;
use App\Enums\SubscriptionStatus;
use App\Exceptions\PaymentGatewayException;
use App\Livewire\Settings\SubscriptionPage;
use App\Mail\RefundAttentionMail;
use App\Mail\RenewalAfterOptOutMail;
use App\Mail\RenewalReminderMail;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionRenewalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

mutates(CompletePayment::class, SubscriptionRenewalService::class, RefundPayment::class, SyncRefundState::class);

beforeEach(function () {
    config()->set('services.payments.driver', 'fake');
    config()->set('services.payments.recurring', true);
    $this->travelTo(now()->setDateTime(2026, 10, 19, 12, 0));
});

/** @return array{User, Subscription, Payment} */
function paidSubscription(bool $autoRenew = true, string $endsAt = '2026-10-19 11:00', ?User $user = null): array
{
    $user ??= User::factory()->create(['subscription_plan' => SubscriptionPlan::Monthly]);
    $subscription = Subscription::factory()->for($user)->create([
        'auto_renew' => $autoRenew,
        'starts_at' => '2026-09-19 11:00',
        'ends_at' => $endsAt,
    ]);
    $payment = Payment::factory()->for($user)->create([
        'subscription_id' => $subscription->id,
        'plan' => SubscriptionPlan::Monthly,
        'amount' => 9900,
        'is_recurring' => $autoRenew,
        'provider' => 'fake',
        'paid_at' => '2026-09-19 11:00',
    ]);

    return [$user, $subscription, $payment];
}

function failingGateway(): PaymentGatewayInterface
{
    return new class implements PaymentGatewayInterface
    {
        public function provider(): string
        {
            return 'robokassa';
        }

        public function checkoutUrl(Payment $payment): string
        {
            return 'https://example.com';
        }

        public function chargeRecurring(Payment $payment): void
        {
            throw new PaymentGatewayException('card declined');
        }

        public function paymentState(Payment $payment): PaymentStatus
        {
            throw new PaymentGatewayException('status unavailable');
        }

        public function refund(Payment $payment, int $amount): string
        {
            throw new PaymentGatewayException('refund failed');
        }

        public function refundState(Payment $payment): RefundState
        {
            throw new PaymentGatewayException('refund state unavailable');
        }
    };
}

function gatewayReporting(PaymentStatus $state): PaymentGatewayInterface
{
    return new class($state) implements PaymentGatewayInterface
    {
        public function __construct(private readonly PaymentStatus $state) {}

        public function provider(): string
        {
            return 'robokassa';
        }

        public function checkoutUrl(Payment $payment): string
        {
            return 'https://example.com';
        }

        public function chargeRecurring(Payment $payment): void {}

        public function paymentState(Payment $payment): PaymentStatus
        {
            return $this->state;
        }

        public function refund(Payment $payment, int $amount): string
        {
            return 'req-1';
        }

        public function refundState(Payment $payment): RefundState
        {
            return RefundState::Processing;
        }
    };
}

function gatewayWithRefundState(RefundState $state): PaymentGatewayInterface
{
    return new class($state) implements PaymentGatewayInterface
    {
        public function __construct(private readonly RefundState $state) {}

        public function provider(): string
        {
            return 'robokassa';
        }

        public function checkoutUrl(Payment $payment): string
        {
            return 'https://example.com';
        }

        public function chargeRecurring(Payment $payment): void {}

        public function paymentState(Payment $payment): PaymentStatus
        {
            return $payment->status;
        }

        public function refund(Payment $payment, int $amount): string
        {
            return 'req-1';
        }

        public function refundState(Payment $payment): RefundState
        {
            return $this->state;
        }
    };
}

/** @return array{User, Subscription, Payment} */
function pendingRefund(int $amount = 9900, string $requestedAt = '2026-10-19 11:00'): array
{
    [$user, $subscription, $payment] = paidSubscription(endsAt: '2026-11-15 12:00');

    $payment->update([
        'status' => PaymentStatus::RefundPending,
        'refund_request_id' => 'req-1',
        'refund_requested_amount' => $amount,
        'refund_requested_at' => $requestedAt,
    ]);

    return [$user, $subscription, $payment];
}

function gatewayPaidButRefundFails(): PaymentGatewayInterface
{
    return new class implements PaymentGatewayInterface
    {
        public function provider(): string
        {
            return 'robokassa';
        }

        public function checkoutUrl(Payment $payment): string
        {
            return 'https://example.com';
        }

        public function chargeRecurring(Payment $payment): void {}

        public function paymentState(Payment $payment): PaymentStatus
        {
            return PaymentStatus::Completed;
        }

        public function refund(Payment $payment, int $amount): string
        {
            throw new PaymentGatewayException('refund failed');
        }

        public function refundState(Payment $payment): RefundState
        {
            return RefundState::Processing;
        }
    };
}

function robokassaResult(Payment $payment): array
{
    config()->set('services.robokassa', [
        'merchant_login' => 'entropiq',
        'password1' => 'live-pass-1',
        'password2' => 'live-pass-2',
        'password3' => 'refund-pass-3',
        'test_password1' => '',
        'test_password2' => '',
        'test_mode' => false,
        'hash_algorithm' => 'md5',
        'send_receipt' => false,
    ]);
    $payment->update(['provider' => 'robokassa']);

    return [
        'OutSum' => '99.00',
        'InvId' => $payment->id,
        'SignatureValue' => strtoupper(md5("99.00:{$payment->id}:live-pass-2")),
    ];
}

/** @return array{User, Subscription, Payment} */
function pendingRenewal(): array
{
    [$user, $subscription, $parent] = paidSubscription();

    $renewal = Payment::factory()->for($user)->pending()->create([
        'subscription_id' => $subscription->id,
        'parent_payment_id' => $parent->id,
        'amount' => 9900,
        'created_at' => now()->subHour(),
    ]);

    return [$user, $subscription, $renewal];
}

describe('renewal of ended subscriptions', function () {
    it('expires a subscription without auto renewal and moves the user to Free', function () {
        [$user, $subscription] = paidSubscription(autoRenew: false);

        $this->artisan('subscriptions:renew')->assertSuccessful();

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free)
            ->and(Payment::count())->toBe(1);
    });

    it('charges a renewal referring to the first recurring payment and extends the period', function () {
        [$user, $subscription, $parent] = paidSubscription();

        $this->artisan('subscriptions:renew')->assertSuccessful();

        $renewal = Payment::where('parent_payment_id', $parent->id)->sole();

        expect($renewal->status)->toBe(PaymentStatus::Completed)
            ->and($renewal->amount)->toBe(9900)
            ->and($renewal->subscription_id)->toBe($subscription->id)
            ->and($subscription->fresh()->ends_at->toDateString())->toBe('2026-11-19')
            ->and($user->fresh()->isPremium())->toBeTrue();
    });

    it('leaves active subscriptions that have not ended yet', function () {
        [, $subscription] = paidSubscription(endsAt: '2026-10-25 12:00');

        $this->artisan('subscriptions:renew')->assertSuccessful();

        expect(Payment::count())->toBe(1)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);
    });

    it('expires the subscription when the charge is declined', function () {
        $this->app->instance(PaymentGatewayInterface::class, failingGateway());
        [$user, $subscription] = paidSubscription();

        $this->artisan('subscriptions:renew')->assertSuccessful();

        expect(Payment::whereNotNull('parent_payment_id')->sole()->status)->toBe(PaymentStatus::Failed)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free);
    });

    it('waits for the payment notification and gives up after the grace period', function () {
        [$user, $subscription, $parent] = paidSubscription();
        $pending = Payment::factory()->for($user)->pending()->create([
            'subscription_id' => $subscription->id,
            'parent_payment_id' => $parent->id,
            'amount' => 9900,
            'created_at' => now()->subHour(),
        ]);

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 0, 'waiting' => 1]);

        $this->travel(SubscriptionRenewalService::PENDING_GRACE_HOURS)->hours();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0])
            ->and($pending->fresh()->status)->toBe(PaymentStatus::Failed)
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free);
    });

    it('ends the subscription at once when the provider reports a cancelled renewal', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Failed));
        [$user, , $renewal] = pendingRenewal();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Failed)
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free);
    });

    it('completes a renewal the provider has paid when the notification was lost', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Completed));
        [$user, $subscription, $renewal] = pendingRenewal();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 1, 'expired' => 0, 'waiting' => 0])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Completed)
            ->and($subscription->fresh()->ends_at->toDateString())->toBe('2026-11-19')
            ->and($user->fresh()->isPremium())->toBeTrue();
    });

    it('keeps waiting when the status request fails', function () {
        $this->app->instance(PaymentGatewayInterface::class, failingGateway());
        [, , $renewal] = pendingRenewal();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 0, 'waiting' => 1])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Pending);
    });

    it('expires when there is no payment with consent to recurring charges', function () {
        [$user, $subscription, $payment] = paidSubscription();
        $payment->update(['is_recurring' => false]);

        $this->artisan('subscriptions:renew')->assertSuccessful();

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and(Payment::count())->toBe(1);
    });

    it('expires without a new charge when the renewal of this period was declined', function () {
        [$user, $subscription, $parent] = paidSubscription();
        Payment::factory()->for($user)->create([
            'subscription_id' => $subscription->id,
            'parent_payment_id' => $parent->id,
            'amount' => 9900,
            'status' => PaymentStatus::Failed,
            'paid_at' => null,
            'created_at' => now()->subHour(),
        ]);

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0])
            ->and(Payment::count())->toBe(2)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired);
    });

    it('creates the renewal charge with the plan and price of the subscription', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Pending));
        [, $subscription, $parent] = paidSubscription();
        $subscription->update(['plan' => SubscriptionPlan::Yearly, 'price' => 99000]);

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 1, 'expired' => 0, 'waiting' => 0]);

        $renewal = Payment::where('parent_payment_id', $parent->id)->sole();

        expect($renewal->plan)->toBe(SubscriptionPlan::Yearly)
            ->and($renewal->amount)->toBe(99000)
            ->and($renewal->currency_code)->toBe('RUB')
            ->and($renewal->provider)->toBe('robokassa')
            ->and($renewal->status)->toBe(PaymentStatus::Pending);
    });
});

describe('while recurring payments are off', function () {
    beforeEach(function () {
        config()->set('services.payments.recurring', false);
    });

    it('ends a subscription with auto renewal without charging', function () {
        [$user, $subscription] = paidSubscription();

        $this->artisan('subscriptions:renew')->assertSuccessful();

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free)
            ->and(Payment::count())->toBe(1);
    });

    it('reports that no reminders were sent', function () {
        Mail::fake();
        paidSubscription(endsAt: '2026-10-21 12:00', user: User::factory()->withVerifiedEmail('buyer@example.com')->create());

        expect(app(SubscriptionRenewalService::class)->sendReminders())->toBe(0);
    });

    it('sends no renewal reminders', function () {
        Mail::fake();
        paidSubscription(endsAt: '2026-10-21 12:00', user: User::factory()->withVerifiedEmail('buyer@example.com')->create());

        $this->artisan('subscriptions:remind-renewals')->assertSuccessful();

        Mail::assertNothingOutgoing();
    });
});

describe('subscriptions of a deleted user', function () {
    it('are expired with auto renewal off instead of being charged', function () {
        [$user, $subscription] = paidSubscription();
        $user->delete();

        $this->artisan('subscriptions:renew')->assertSuccessful();

        expect(Payment::count())->toBe(1)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and($subscription->fresh()->auto_renew)->toBeFalse()
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free);
    });

    it('get no renewal reminder', function () {
        Mail::fake();
        $user = User::factory()->withVerifiedEmail()->create(['subscription_plan' => SubscriptionPlan::Monthly]);
        paidSubscription(endsAt: '2026-10-21 12:00', user: $user);
        $user->delete();

        $this->artisan('subscriptions:remind-renewals')->assertSuccessful();

        Mail::assertNothingQueued();
    });

    it('can still be refunded', function () {
        [$user, $subscription, $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDay()]);
        $user->delete();

        $this->artisan('payments:refund', ['payment' => $payment->id, '--force' => true])->assertSuccessful();
        $this->artisan('payments:sync-refunds')->assertSuccessful();

        expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Cancelled);
    });
});

describe('renewal charge started before the buyer opted out', function () {
    beforeEach(function () {
        Mail::fake();
        config()->set('services.admin.email', 'admin@example.test');
    });

    it('keeps waiting for the provider after auto renewal is turned off', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Pending));
        [$user, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 0, 'waiting' => 1])
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Pending)
            ->and($user->fresh()->isPremium())->toBeTrue();
    });

    it('keeps waiting for the provider after the account is deleted', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Pending));
        [$user, $subscription, $renewal] = pendingRenewal();
        $user->delete();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 0, 'waiting' => 1])
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Pending);
    });

    it('keeps waiting for the provider after recurring payments are switched off', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Pending));
        config()->set('services.payments.recurring', false);
        [, $subscription, $renewal] = pendingRenewal();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 0, 'waiting' => 1])
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Pending);
    });

    it('renews a paid charge after recurring payments are switched off when the buyer did not opt out', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Completed));
        config()->set('services.payments.recurring', false);
        [$user, $subscription, $renewal] = pendingRenewal();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 1, 'expired' => 0, 'waiting' => 0])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Completed)
            ->and($subscription->fresh()->ends_at->toDateString())->toBe('2026-11-19')
            ->and($user->fresh()->isPremium())->toBeTrue();
    });

    it('does not renew a charge paid after auto renewal is turned off and refunds it in full', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Completed));
        [$user, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0]);

        $renewal->refresh();

        expect($renewal->status)->toBe(PaymentStatus::RefundPending)
            ->and($renewal->refund_requested_amount)->toBe(9900)
            ->and($renewal->refund_request_id)->toBe('req-1')
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and($subscription->fresh()->ends_at->toDateString())->toBe('2026-10-19')
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free);

        Mail::assertSent(RenewalAfterOptOutMail::class, fn (RenewalAfterOptOutMail $mail) => $mail->hasTo('admin@example.test')
            && $mail->payment->is($renewal)
            && $mail->refunded);
    });

    it('does not renew a charge paid after the account is deleted and refunds it in full', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Completed));
        [$user, $subscription, $renewal] = pendingRenewal();
        $user->delete();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::RefundPending)
            ->and($renewal->fresh()->refund_requested_amount)->toBe(9900)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired);

        Mail::assertSent(RenewalAfterOptOutMail::class);
    });

    it('ends the subscription when the provider declines the charge after auto renewal is turned off', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Failed));
        [$user, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Failed)
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free);

        Mail::assertNothingSent();
    });

    it('turns off auto renewal of a deleted account when the provider declines the started charge', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Failed));
        [$user, $subscription, $renewal] = pendingRenewal();
        $user->delete();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Failed)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and($subscription->fresh()->auto_renew)->toBeFalse();
    });

    it('gives up after the grace period when auto renewal is turned off', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Pending));
        [, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);
        $this->travel(SubscriptionRenewalService::PENDING_GRACE_HOURS)->hours();

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Failed)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired);
    });

    it('keeps the subscription unrenewed and alerts the admin when the refund request fails', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayPaidButRefundFails());
        [, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);

        app(SubscriptionRenewalService::class)->processDue();

        expect($renewal->fresh()->status)->toBe(PaymentStatus::Completed)
            ->and($renewal->fresh()->refund_request_id)->toBeNull()
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired);

        Mail::assertSent(RenewalAfterOptOutMail::class, fn (RenewalAfterOptOutMail $mail) => ! $mail->refunded);
    });

    it('does not renew on the payment notification after auto renewal is turned off', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Completed));
        [$user, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);
        $data = robokassaResult($renewal);

        $this->post('/payments/robokassa/result', $data)->assertOk()->assertSeeText("OK{$renewal->id}");
        $this->post('/payments/robokassa/result', $data)->assertOk();

        expect($renewal->fresh()->status)->toBe(PaymentStatus::RefundPending)
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and($subscription->fresh()->ends_at->toDateString())->toBe('2026-10-19')
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free);

        Mail::assertSentCount(1);
    });

    it('does not bring back a subscription on a late notification after auto renewal is turned off', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Pending));
        [, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);
        $this->travel(SubscriptionRenewalService::PENDING_GRACE_HOURS)->hours();
        app(SubscriptionRenewalService::class)->processDue();

        $this->post('/payments/robokassa/result', robokassaResult($renewal))->assertOk();

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Expired)
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::RefundPending);
    });

    it('still renews on a late notification when the buyer did not opt out', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Pending));
        [$user, $subscription, $renewal] = pendingRenewal();
        $this->travel(SubscriptionRenewalService::PENDING_GRACE_HOURS)->hours();
        app(SubscriptionRenewalService::class)->processDue();

        $this->post('/payments/robokassa/result', robokassaResult($renewal))->assertOk();

        expect($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Completed)
            ->and($user->fresh()->isPremium())->toBeTrue();

        Mail::assertNothingSent();
    });

    it('keeps a subscription bought later when the refund of an opted out charge finishes', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Completed));
        [$user, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);
        app(SubscriptionRenewalService::class)->processDue();
        $user->refresh();
        [, $newSubscription] = paidSubscription(endsAt: '2026-11-19 12:00', user: $user);
        $user->update(['subscription_plan' => SubscriptionPlan::Monthly]);
        $this->app->instance(PaymentGatewayInterface::class, gatewayWithRefundState(RefundState::Finished));

        app(SyncRefundState::class)->execute($renewal->fresh());

        expect($renewal->fresh()->status)->toBe(PaymentStatus::Refunded)
            ->and($newSubscription->fresh()->status)->toBe(SubscriptionStatus::Active)
            ->and($user->fresh()->isPremium())->toBeTrue();
    });

    it('keeps auto renewal of a newer subscription when a late opted out charge is refunded', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Pending));
        [$user, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);
        $this->travel(SubscriptionRenewalService::PENDING_GRACE_HOURS)->hours();
        app(SubscriptionRenewalService::class)->processDue();
        [, $newSubscription] = paidSubscription(endsAt: '2026-12-21 12:00', user: $user->fresh());

        $this->post('/payments/robokassa/result', robokassaResult($renewal))->assertOk();

        expect($renewal->fresh()->status)->toBe(PaymentStatus::RefundPending)
            ->and($newSubscription->fresh()->auto_renew)->toBeTrue()
            ->and($newSubscription->fresh()->status)->toBe(SubscriptionStatus::Active);
    });

    it('alerts the admin when the refund fails with an unexpected error', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayReporting(PaymentStatus::Completed));
        $this->app->bind(RefundPayment::class, fn () => throw new RuntimeException('unexpected'));
        [, $subscription, $renewal] = pendingRenewal();
        $subscription->update(['auto_renew' => false]);

        expect(app(SubscriptionRenewalService::class)->processDue())->toBe(['charged' => 0, 'expired' => 1, 'waiting' => 0])
            ->and($renewal->fresh()->status)->toBe(PaymentStatus::Completed);

        Mail::assertSent(RenewalAfterOptOutMail::class, fn (RenewalAfterOptOutMail $mail) => ! $mail->refunded);
    });

    it('does not promise a refund while recurring payments are off and the buyer did not opt out', function () {
        config()->set('services.payments.recurring', false);
        [$user] = pendingRenewal();

        Livewire::actingAs($user)->test(SubscriptionPage::class)
            ->assertDontSee(__('payments.pending_renewal_note_off'))
            ->assertDontSee(__('payments.pending_renewal_note'));
    });

    it('tells the buyer on the subscription page that a started charge will be refunded', function () {
        [$user, $subscription] = pendingRenewal();

        Livewire::actingAs($user)->test(SubscriptionPage::class)
            ->assertSee(__('payments.pending_renewal_note'));

        $subscription->update(['auto_renew' => false]);

        Livewire::actingAs($user)->test(SubscriptionPage::class)
            ->assertSee(__('payments.pending_renewal_note_off'));
    });

    it('does not show the note without a started charge', function () {
        [$user] = paidSubscription(endsAt: '2026-10-25 12:00');

        Livewire::actingAs($user)->test(SubscriptionPage::class)
            ->assertDontSee(__('payments.pending_renewal_note'));
    });
});

describe('renewal reminders', function () {
    it('queues the reminder in the language of the user', function () {
        Mail::fake();
        $user = User::factory()->withVerifiedEmail()->create(['subscription_plan' => SubscriptionPlan::Monthly, 'locale' => Locale::En]);
        paidSubscription(endsAt: '2026-10-21 12:00', user: $user);

        $this->artisan('subscriptions:remind-renewals')->assertSuccessful();

        Mail::assertQueued(RenewalReminderMail::class, fn (RenewalReminderMail $mail) => $mail->locale === 'en');
    });

    it('emails a confirmed address three days before the charge, once', function () {
        Mail::fake();
        $user = User::factory()->withVerifiedEmail('buyer@example.com')->create(['subscription_plan' => SubscriptionPlan::Monthly]);
        [, $subscription] = paidSubscription(endsAt: '2026-10-21 12:00', user: $user);

        $this->artisan('subscriptions:remind-renewals')->assertSuccessful();
        $this->artisan('subscriptions:remind-renewals')->assertSuccessful();

        Mail::assertQueued(RenewalReminderMail::class, 1);
        Mail::assertQueued(RenewalReminderMail::class, fn (RenewalReminderMail $mail) => $mail->hasTo('buyer@example.com'));

        expect($subscription->fresh()->renewal_reminder_sent_at)->not->toBeNull();
    });

    it('does not remind when auto renewal is off, the end is far or the email is not confirmed', function () {
        Mail::fake();
        paidSubscription(autoRenew: false, endsAt: '2026-10-21 12:00', user: User::factory()->withVerifiedEmail('a@example.com')->create());
        paidSubscription(endsAt: '2026-11-10 12:00', user: User::factory()->withVerifiedEmail('b@example.com')->create());
        paidSubscription(endsAt: '2026-10-21 12:00', user: User::factory()->create(['email' => 'c@example.com', 'email_verified_at' => null]));

        $this->artisan('subscriptions:remind-renewals')->assertSuccessful();

        Mail::assertNothingOutgoing();
    });

    it('renders the amount and the date in the reminder', function () {
        app()->setLocale('ru');
        [, $subscription] = paidSubscription(endsAt: '2026-10-21 12:00');

        $html = (new RenewalReminderMail($subscription))->render();

        expect($html)->toContain('99 ₽')->toContain('21 октября 2026');
    });

    it('counts only the reminders it sent', function () {
        Mail::fake();
        paidSubscription(endsAt: '2026-10-21 12:00', user: User::factory()->withVerifiedEmail('a@example.com')->create());
        paidSubscription(endsAt: '2026-10-21 12:00', user: User::factory()->create(['email' => 'c@example.com', 'email_verified_at' => null]));

        expect(app(SubscriptionRenewalService::class)->sendReminders())->toBe(1);
    });
});

describe('refund amount under the offer', function () {
    it('refunds the whole payment within 7 days', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDays(6)]);

        expect(app(RefundPayment::class)->refundableAmount($payment))->toBe(9900);
    });

    it('refunds unused full days after 7 days', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-04 12:00');
        $payment->update(['paid_at' => '2026-10-04 12:00']);

        $amount = app(RefundPayment::class)->refundableAmount($payment);

        expect($amount)->toBe(intdiv(9900 * 16, 31));
    });

    it('refunds nothing for an ended period or an older payment', function () {
        [$user, $subscription, $old] = paidSubscription(endsAt: '2026-11-04 12:00');
        $old->update(['paid_at' => '2026-09-04 12:00']);
        Payment::factory()->for($user)->create(['subscription_id' => $subscription->id, 'amount' => 9900, 'paid_at' => '2026-10-04 12:00']);

        expect(app(RefundPayment::class)->refundableAmount($old))->toBe(0);

        [, $ended, $payment] = paidSubscription(endsAt: '2026-10-10 12:00');
        $payment->update(['paid_at' => '2026-09-10 12:00']);

        expect(app(RefundPayment::class)->refundableAmount($payment))->toBe(0);
    });

    it('refunds what is left after a partial refund', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDay(), 'refunded_amount' => 5050]);

        expect(app(RefundPayment::class)->refundableAmount($payment))->toBe(4850);
    });

    it('refunds nothing for a payment that is not completed', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDay(), 'status' => PaymentStatus::RefundPending]);

        expect(app(RefundPayment::class)->refundableAmount($payment))->toBe(0);
    });

    it('counts the refund from the given moment', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDay()]);

        $amount = app(RefundPayment::class)->refundableAmount($payment, now()->addDays(10));

        expect($amount)->toBe(intdiv(9900 * 17, 31));
    });

    it('does not count a started day as unused', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-05 05:00');
        $payment->update(['paid_at' => '2026-10-05 05:00']);

        $amount = app(RefundPayment::class)->refundableAmount($payment);

        expect($amount)->toBe(intdiv(9900 * 16, 31));
    });

    it('takes the period of a yearly payment', function () {
        [, , $payment] = paidSubscription(endsAt: '2027-10-04 12:00');
        $payment->update(['plan' => SubscriptionPlan::Yearly, 'amount' => 99000, 'paid_at' => '2026-10-04 12:00']);

        $amount = app(RefundPayment::class)->refundableAmount($payment);

        expect($amount)->toBe(intdiv(99000 * 350, 365));
    });

    it('refunds nothing after 7 days for a payment without a subscription', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['subscription_id' => null, 'paid_at' => '2026-10-04 12:00']);

        expect(app(RefundPayment::class)->refundableAmount($payment))->toBe(0);
    });

    it('treats a newer payment with a pending refund as the latest one', function () {
        [$user, $subscription, $old] = paidSubscription(endsAt: '2026-11-04 12:00');
        $old->update(['paid_at' => '2026-09-04 12:00']);
        Payment::factory()->for($user)->create([
            'subscription_id' => $subscription->id,
            'amount' => 9900,
            'paid_at' => '2026-10-04 12:00',
            'status' => PaymentStatus::RefundPending,
        ]);

        expect(app(RefundPayment::class)->refundableAmount($old))->toBe(0);
    });
});

describe('refunding a payment', function () {
    it('creates a refund request, turns off auto renewal and keeps Premium until the refund is done', function () {
        [$user, $subscription, $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDay()]);

        $this->artisan('payments:refund', ['payment' => $payment->id, '--force' => true])->assertSuccessful();

        $payment->refresh();

        expect($payment->status)->toBe(PaymentStatus::RefundPending)
            ->and($payment->refunded_amount)->toBe(0)
            ->and($payment->refund_requested_amount)->toBe(9900)
            ->and($payment->refund_requested_at)->not->toBeNull()
            ->and($payment->refund_request_id)->toStartWith('fake_')
            ->and($subscription->fresh()->auto_renew)->toBeFalse()
            ->and($user->fresh()->isPremium())->toBeTrue();
    });

    it('marks the payment refunded and ends Premium once the provider finishes the refund', function () {
        [$user, $subscription, $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDay()]);

        $this->artisan('payments:refund', ['payment' => $payment->id, '--force' => true])->assertSuccessful();
        $this->artisan('payments:sync-refunds')->assertSuccessful();

        $payment->refresh();

        expect($payment->status)->toBe(PaymentStatus::Refunded)
            ->and($payment->refunded_amount)->toBe(9900)
            ->and($payment->refund_requested_amount)->toBeNull()
            ->and($payment->refunded_at)->not->toBeNull()
            ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Cancelled)
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Free);
    });

    it('refuses a second refund while the first one is pending', function () {
        [, , $payment] = pendingRefund();

        $this->artisan('payments:refund', ['payment' => $payment->id, '--force' => true])->assertFailed();

        expect($payment->fresh()->refund_request_id)->toBe('req-1');
    });

    it('takes a manual amount in rubles', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');

        $this->artisan('payments:refund', ['payment' => $payment->id, '--amount' => '50,50', '--force' => true])
            ->expectsOutputToContain('Issue a new receipt for the kept 48,50 ₽')
            ->assertSuccessful();

        expect($payment->fresh()->refund_requested_amount)->toBe(5050);

        $this->artisan('payments:sync-refunds')->assertSuccessful();

        expect($payment->fresh()->refunded_amount)->toBe(5050);
    });

    it('does not ask for a new receipt after a full refund', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDay()]);

        $this->artisan('payments:refund', ['payment' => $payment->id, '--force' => true])
            ->doesntExpectOutputToContain('Issue a new receipt')
            ->assertSuccessful();
    });

    it('keeps the payment and Premium when the gateway fails', function () {
        $this->app->instance(PaymentGatewayInterface::class, failingGateway());
        [$user, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['paid_at' => now()->subDay()]);

        $this->artisan('payments:refund', ['payment' => $payment->id, '--force' => true])->assertFailed();

        expect($payment->fresh()->status)->toBe(PaymentStatus::Completed)
            ->and($user->fresh()->isPremium())->toBeTrue();
    });

    it('refuses an amount above the payment', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');

        $this->artisan('payments:refund', ['payment' => $payment->id, '--amount' => '500', '--force' => true])->assertFailed();

        expect($payment->fresh()->refunded_amount)->toBe(0);
    });

    it('refunds a single kopeck', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');

        app(RefundPayment::class)->execute($payment, 1);

        expect($payment->fresh()->refund_requested_amount)->toBe(1);
    });

    it('refuses an amount above what is left after a partial refund', function () {
        [, , $payment] = paidSubscription(endsAt: '2026-11-15 12:00');
        $payment->update(['refunded_amount' => 5050]);

        expect(fn () => app(RefundPayment::class)->execute($payment, 4851))->toThrow(InvalidArgumentException::class)
            ->and($payment->fresh()->status)->toBe(PaymentStatus::Completed);

        app(RefundPayment::class)->execute($payment, 4850);

        expect($payment->fresh()->refund_requested_amount)->toBe(4850);
    });
});

describe('completing a first payment', function () {
    it('subscribes to the plan of the payment', function () {
        $user = User::factory()->create();
        $payment = Payment::factory()->for($user)->pending()->create(['plan' => SubscriptionPlan::Yearly, 'amount' => 99000]);

        app(CompletePayment::class)->execute($payment);

        $payment->refresh();

        expect($payment->status)->toBe(PaymentStatus::Completed)
            ->and($payment->subscription->plan)->toBe(SubscriptionPlan::Yearly)
            ->and($user->fresh()->subscription_plan)->toBe(SubscriptionPlan::Yearly);
    });
});

describe('checking pending refunds', function () {
    beforeEach(function () {
        Mail::fake();
        config()->set('services.admin.email', 'admin@example.test');
    });

    it('keeps a processing refund pending and Premium active', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayWithRefundState(RefundState::Processing));
        [$user, , $payment] = pendingRefund();

        $this->artisan('payments:sync-refunds')->expectsOutputToContain('processing')->assertSuccessful();

        expect($payment->fresh()->status)->toBe(PaymentStatus::RefundPending)
            ->and($user->fresh()->isPremium())->toBeTrue();
        Mail::assertNothingOutgoing();
    });

    it('alerts the administrator once a day about a refund processing for more than 3 days', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayWithRefundState(RefundState::Processing));
        [, , $payment] = pendingRefund(requestedAt: '2026-10-15 11:00');

        $this->artisan('payments:sync-refunds')->assertSuccessful();
        $this->artisan('payments:sync-refunds')->assertSuccessful();

        Mail::assertSent(RefundAttentionMail::class, 1);
        Mail::assertSent(RefundAttentionMail::class, fn (RefundAttentionMail $mail) => ! $mail->cancelled
            && $mail->payment->is($payment)
            && $mail->hasTo('admin@example.test'));
    });

    it('does not alert about a processing refund without a request time', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayWithRefundState(RefundState::Processing));
        [, , $payment] = pendingRefund();
        $payment->update(['refund_requested_at' => null]);

        $this->artisan('payments:sync-refunds')->assertSuccessful();

        expect($payment->fresh()->status)->toBe(PaymentStatus::RefundPending);
        Mail::assertNothingOutgoing();
    });

    it('restores a cancelled refund, keeps Premium and alerts the administrator', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayWithRefundState(RefundState::Canceled));
        [$user, , $payment] = pendingRefund(amount: 5050);

        $this->artisan('payments:sync-refunds')->assertSuccessful();

        $payment->refresh();

        expect($payment->status)->toBe(PaymentStatus::Completed)
            ->and($payment->refunded_amount)->toBe(0)
            ->and($payment->refund_requested_amount)->toBeNull()
            ->and($payment->refund_requested_at)->toBeNull()
            ->and($user->fresh()->isPremium())->toBeTrue();
        Mail::assertSent(RefundAttentionMail::class, fn (RefundAttentionMail $mail) => $mail->cancelled && $mail->amount === 5050);
    });

    it('names the payment, the amount and the request in the alert', function () {
        [, , $payment] = pendingRefund(amount: 5050);

        $mail = new RefundAttentionMail($payment, 5050, cancelled: true);

        $mail->assertSeeInText("#{$payment->id}")
            ->assertSeeInText('50,50 ₽')
            ->assertSeeInText('req-1')
            ->assertSeeInText('19.10.2026 11:00');
        expect($mail->envelope()->subject)->toContain('отменена');
    });

    it('allows a new refund after a cancelled one', function () {
        $this->app->instance(PaymentGatewayInterface::class, gatewayWithRefundState(RefundState::Canceled));
        [, , $payment] = pendingRefund();
        $payment->update(['paid_at' => now()->subDay()]);

        $this->artisan('payments:sync-refunds')->assertSuccessful();
        $this->artisan('payments:refund', ['payment' => $payment->id, '--force' => true])->assertSuccessful();

        expect($payment->fresh()->status)->toBe(PaymentStatus::RefundPending);
    });

    it('keeps the refund pending and fails when the provider does not answer', function () {
        $this->app->instance(PaymentGatewayInterface::class, failingGateway());
        [, , $payment] = pendingRefund();

        $this->artisan('payments:sync-refunds')->assertFailed();

        expect($payment->fresh()->status)->toBe(PaymentStatus::RefundPending);
    });

    it('leaves finished and completed payments alone', function () {
        $this->app->instance(PaymentGatewayInterface::class, failingGateway());
        paidSubscription();

        $this->artisan('payments:sync-refunds')->expectsOutputToContain('Checked 0 pending refunds')->assertSuccessful();
    });
});

describe('price kept in the subscription', function () {
    it('stores the paid amount as the subscription price on the first payment', function () {
        $user = User::factory()->create();
        $payment = Payment::factory()->for($user)->pending()->create([
            'plan' => SubscriptionPlan::Monthly,
            'amount' => 7900,
            'is_recurring' => true,
        ]);

        app(CompletePayment::class)->execute($payment);

        expect($payment->fresh()->subscription->price)->toBe(7900);
    });

    it('charges the subscription price on renewal after the plan price has changed', function () {
        [, $subscription, $parent] = paidSubscription();
        $subscription->update(['price' => 7900]);

        $this->artisan('subscriptions:renew')->assertSuccessful();

        expect(Payment::where('parent_payment_id', $parent->id)->sole()->amount)->toBe(7900)
            ->and($subscription->fresh()->price)->toBe(7900);
    });

    it('shows the subscription price in the renewal reminder', function () {
        [, $subscription] = paidSubscription(endsAt: '2026-10-21 12:00');
        $subscription->update(['price' => 7900]);

        (new RenewalReminderMail($subscription->fresh()))
            ->assertSeeInText('79')
            ->assertDontSeeInText('99');
    });

    it('shows the subscription price on the subscription screen', function () {
        [$user, $subscription] = paidSubscription(endsAt: '2026-10-21 12:00');
        $subscription->update(['price' => 7900]);

        Livewire::actingAs($user)
            ->test(SubscriptionPage::class)
            ->assertSee('79 ₽')
            ->assertDontSee('99 ₽');
    });
});
