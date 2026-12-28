<?php

namespace App\Actions;

use App\Contracts\AdminAlertServiceInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionPlan;
use App\Enums\SubscriptionStatus;
use App\Mail\RenewalAfterOptOutMail;
use App\Models\Payment;
use App\Models\Subscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CompletePayment
{
    public function __construct(
        private readonly SubscriptionServiceInterface $subscriptions,
        private readonly AdminAlertServiceInterface $adminAlerts,
    ) {}

    /**
     * Marks a confirmed payment as paid and grants or extends Premium. Safe to call again for the same payment,
     * because the provider may repeat its notification.
     *
     * A renewal charged after the buyer opted out (auto renewal off or account deleted) does not renew the
     * subscription: the whole amount goes back to the buyer and the admin is told.
     */
    public function execute(Payment $payment): Payment
    {
        $refundAfterOptOut = false;

        $payment = DB::transaction(function () use ($payment, &$refundAfterOptOut): Payment {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($payment->status === PaymentStatus::Completed || $payment->status->isRefund()) {
                return $payment;
            }

            $renewed = $payment->parent_payment_id !== null ? $payment->subscription : null;

            if ($renewed !== null && $this->optedOut($renewed)) {
                if ($renewed->status === SubscriptionStatus::Active) {
                    $this->subscriptions->expire($renewed);
                }

                $refundAfterOptOut = true;
                $subscription = $renewed;
            } else {
                $subscription = $renewed !== null
                    ? $this->subscriptions->renew($renewed)
                    : $this->subscriptions->subscribe(
                        $payment->user,
                        $payment->plan ?? SubscriptionPlan::Monthly,
                        $payment->is_recurring,
                        $payment->amount,
                    );
            }

            $payment->update([
                'status' => PaymentStatus::Completed,
                'paid_at' => now(),
                'subscription_id' => $subscription->id,
            ]);

            return $payment;
        });

        if ($refundAfterOptOut) {
            $payment = $this->refundAfterOptOut($payment);
        }

        return $payment;
    }

    private function optedOut(Subscription $subscription): bool
    {
        return ! $subscription->auto_renew || $subscription->user->trashed();
    }

    /**
     * RefundPayment is resolved here, not injected: it needs the payment gateway, and the fake gateway completes
     * payments through this class, so constructor injection would loop forever.
     *
     * Any failure is caught: the payment is already completed, so a repeated notification would not try again,
     * and the admin mail is the only way the refund gets done by hand.
     */
    private function refundAfterOptOut(Payment $payment): Payment
    {
        $refunded = true;

        try {
            $payment = app(RefundPayment::class)->execute($payment, $payment->amount, disableAutoRenew: false);
        } catch (Throwable $exception) {
            $refunded = false;

            // @pest-mutate-ignore: RemoveArrayItem
            Log::warning('Refund of a renewal charged after opt out failed', [ // @pest-mutate-ignore: RemoveMethodCall
                'payment_id' => $payment->id,
                'subscription_id' => $payment->subscription_id,
                'error' => $exception->getMessage(),
            ]);
        }

        // @pest-mutate-ignore: IncrementInteger, DecrementInteger
        $this->adminAlerts->send(
            new RenewalAfterOptOutMail($payment, $refunded),
            "renewal-after-opt-out:{$payment->id}",
            24 * 365,
        );

        return $payment;
    }
}
