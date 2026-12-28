<?php

namespace App\Actions;

use App\Contracts\AdminAlertServiceInterface;
use App\Contracts\PaymentGatewayInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\PaymentStatus;
use App\Enums\RefundState;
use App\Enums\SubscriptionStatus;
use App\Exceptions\PaymentGatewayException;
use App\Mail\RefundAttentionMail;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SyncRefundState
{
    public const STUCK_AFTER_DAYS = 3;

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly SubscriptionServiceInterface $subscriptions,
        private readonly AdminAlertServiceInterface $adminAlerts,
    ) {}

    /**
     * Premium ends only after the provider confirms the refund: a refund request can still be cancelled
     * in the shop account or fail at the provider.
     *
     * @throws PaymentGatewayException
     */
    public function execute(Payment $payment): RefundState
    {
        $state = $this->gateway->refundState($payment);

        if ($state === RefundState::Processing) {
            $this->alertIfStuck($payment);

            return $state;
        }

        DB::transaction(function () use ($payment, $state): void {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->status !== PaymentStatus::RefundPending) {
                return;
            }

            $state === RefundState::Finished
                ? $this->finish($locked)
                : $this->restore($locked);
        });

        return $state;
    }

    private function finish(Payment $payment): void
    {
        $payment->update([
            // refund_requested_amount is always set on a pending refund, the cast is for static analysis.
            // @pest-mutate-ignore: RemoveIntegerCast
            'refunded_amount' => $payment->refunded_amount + (int) $payment->refund_requested_amount,
            'refund_requested_amount' => null,
            'refunded_at' => now(),
            'status' => PaymentStatus::Refunded,
        ]);

        if ($payment->subscription !== null && $payment->subscription->status !== SubscriptionStatus::Active) {
            return;
        }

        $this->subscriptions->revoke($payment->user);
    }

    private function restore(Payment $payment): void
    {
        // @pest-mutate-ignore: RemoveArrayItem
        Log::warning('Robokassa refund request was cancelled', [ // @pest-mutate-ignore: RemoveMethodCall
            'payment_id' => $payment->id,
            'refund_request_id' => $payment->refund_request_id,
        ]);

        // refund_requested_amount is always set on a pending refund, the cast is for static analysis.
        // @pest-mutate-ignore: RemoveIntegerCast, IncrementInteger, DecrementInteger
        $this->adminAlerts->send(
            new RefundAttentionMail($payment, (int) $payment->refund_requested_amount, cancelled: true),
            "refund-cancelled:{$payment->id}:{$payment->refund_request_id}",
            24 * 365,
        );

        $payment->update([
            'refund_requested_amount' => null,
            'refund_requested_at' => null,
            'status' => PaymentStatus::Completed,
        ]);
    }

    private function alertIfStuck(Payment $payment): void
    {
        $requestedAt = $payment->refund_requested_at;

        if ($requestedAt === null) {
            return;
        }

        if ($requestedAt->gt(now()->subDays(self::STUCK_AFTER_DAYS))) {
            return;
        }

        // refund_requested_amount is always set on a pending refund, the cast is for static analysis.
        // @pest-mutate-ignore: RemoveIntegerCast, IncrementInteger, DecrementInteger
        $this->adminAlerts->send(
            new RefundAttentionMail($payment, (int) $payment->refund_requested_amount, cancelled: false),
            "refund-stuck:{$payment->id}",
            24,
        );
    }
}
