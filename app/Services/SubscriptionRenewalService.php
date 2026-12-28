<?php

namespace App\Services;

use App\Actions\CompletePayment;
use App\Contracts\PaymentGatewayInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\PaymentGatewayException;
use App\Mail\RenewalReminderMail;
use App\Models\Payment;
use App\Models\Subscription;
use App\Support\RecurringPayments;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SubscriptionRenewalService
{
    public const REMINDER_DAYS = 3;

    /**
     * How long a started renewal charge may wait for the payment notification before the subscription ends.
     */
    public const PENDING_GRACE_HOURS = 48;

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly SubscriptionServiceInterface $subscriptions,
        private readonly CompletePayment $completePayment,
    ) {}

    /** @return array{charged: int, expired: int, waiting: int} */
    public function processDue(): array
    {
        $summary = ['charged' => 0, 'expired' => 0, 'waiting' => 0];

        Subscription::query()
            ->where('status', SubscriptionStatus::Active)
            ->where('ends_at', '<=', now())
            ->with('user')
            ->each(function (Subscription $subscription) use (&$summary): void {
                $summary[$this->processSubscription($subscription)]++;
            });

        return $summary;
    }

    public function sendReminders(): int
    {
        if (! RecurringPayments::enabled()) {
            return 0;
        }

        $sent = 0;

        Subscription::query()
            ->where('status', SubscriptionStatus::Active)
            ->where('auto_renew', true)
            ->whereNull('renewal_reminder_sent_at')
            ->whereBetween('ends_at', [now(), now()->addDays(self::REMINDER_DAYS)])
            ->with('user')
            ->each(function (Subscription $subscription) use (&$sent): void {
                if (! $subscription->user->trashed() && $subscription->user->hasVerifiedEmail()) {
                    Mail::to($subscription->user->email)
                        ->locale($subscription->user->locale->value)
                        ->send(new RenewalReminderMail($subscription));
                    $sent++;
                }

                $subscription->update(['renewal_reminder_sent_at' => now()]);
            });

        return $sent;
    }

    /** @return 'charged'|'expired'|'waiting' */
    private function processSubscription(Subscription $subscription): string
    {
        $renewal = $this->renewalForCurrentPeriod($subscription);

        if ($renewal?->status === PaymentStatus::Pending) {
            return $this->resolvePendingRenewal($subscription, $renewal);
        }

        if ($subscription->user->trashed()) {
            $this->subscriptions->disableAutoRenew($subscription->user);

            return $this->expire($subscription);
        }

        if (! $subscription->auto_renew || ! RecurringPayments::enabled()) {
            return $this->expire($subscription);
        }

        if ($renewal?->status === PaymentStatus::Failed) {
            return $this->expire($subscription);
        }

        $parent = $this->parentPayment($subscription);

        if ($parent === null) {
            return $this->expire($subscription);
        }

        $payment = Payment::create([
            'user_id' => $subscription->user_id,
            'subscription_id' => $subscription->id,
            'plan' => $subscription->plan,
            'parent_payment_id' => $parent->id,
            'amount' => $subscription->price,
            // The table defaults are the same, so dropping currency_code or status changes nothing.
            'currency_code' => 'RUB', // @pest-mutate-ignore: RemoveArrayItem
            'provider' => $this->gateway->provider(),
            'status' => PaymentStatus::Pending, // @pest-mutate-ignore: RemoveArrayItem
        ]);

        try {
            $this->gateway->chargeRecurring($payment);
        } catch (PaymentGatewayException $exception) {
            // @pest-mutate-ignore: RemoveArrayItem
            Log::warning('Subscription renewal charge failed', [ // @pest-mutate-ignore: RemoveMethodCall
                'subscription_id' => $subscription->id,
                'payment_id' => $payment->id,
                'error' => $exception->getMessage(),
            ]);

            $payment->update(['status' => PaymentStatus::Failed]);

            return $this->expire($subscription);
        }

        return 'charged';
    }

    /**
     * A started charge is resolved before anything else: the buyer may opt out while the provider is still charging,
     * and ending the subscription then would leave the payment pending with the money possibly taken.
     *
     * @return 'charged'|'expired'|'waiting'
     */
    private function resolvePendingRenewal(Subscription $subscription, Payment $renewal): string
    {
        $providerStatus = $this->providerStatus($renewal);

        if ($providerStatus === PaymentStatus::Completed) {
            $this->completePayment->execute($renewal);

            // The subscription is not deleted while it is renewed.
            // @pest-mutate-ignore: RemoveNullSafeOperator
            return $subscription->fresh()?->status === SubscriptionStatus::Active ? 'charged' : 'expired';
        }

        // A saved payment always has created_at.
        // @pest-mutate-ignore: RemoveNullSafeOperator
        if ($providerStatus === PaymentStatus::Pending
            && $renewal->created_at?->gt(now()->subHours(self::PENDING_GRACE_HOURS))) {
            return 'waiting';
        }

        $renewal->update(['status' => PaymentStatus::Failed]);

        if ($subscription->user->trashed()) {
            $this->subscriptions->disableAutoRenew($subscription->user);
        }

        return $this->expire($subscription);
    }

    private function renewalForCurrentPeriod(Subscription $subscription): ?Payment
    {
        // Only subscriptions that have ended get here, so ends_at is set.
        // @pest-mutate-ignore: RemoveNullSafeOperator
        return Payment::query()
            ->where('subscription_id', $subscription->id)
            ->whereNotNull('parent_payment_id')
            ->where('created_at', '>=', $subscription->ends_at?->copy()->subDay())
            ->latest('id')
            ->first();
    }

    /**
     * The first payment where the buyer agreed to recurring charges. Every renewal refers to it.
     */
    private function parentPayment(Subscription $subscription): ?Payment
    {
        return Payment::query()
            ->where('user_id', $subscription->user_id)
            ->where('is_recurring', true)
            ->whereNull('parent_payment_id')
            ->where('status', PaymentStatus::Completed)
            ->latest('id')
            ->first();
    }

    /**
     * Robokassa sends ResultURL only for a successful charge, so a declined renewal is visible only through the status
     * interface. A failed status request leaves the renewal waiting for the next run.
     */
    private function providerStatus(Payment $renewal): PaymentStatus
    {
        try {
            return $this->gateway->paymentState($renewal);
        } catch (PaymentGatewayException $exception) {
            // @pest-mutate-ignore: RemoveArrayItem
            Log::warning('Renewal payment status request failed', [ // @pest-mutate-ignore: RemoveMethodCall
                'payment_id' => $renewal->id,
                'error' => $exception->getMessage(),
            ]);

            return PaymentStatus::Pending;
        }
    }

    /** @return 'expired' */
    private function expire(Subscription $subscription): string
    {
        $this->subscriptions->expire($subscription);

        return 'expired';
    }
}
