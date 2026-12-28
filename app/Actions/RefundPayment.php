<?php

namespace App\Actions;

use App\Contracts\PaymentGatewayInterface;
use App\Contracts\SubscriptionServiceInterface;
use App\Enums\PaymentStatus;
use App\Enums\SubscriptionPlan;
use App\Models\Payment;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

class RefundPayment
{
    public const FULL_REFUND_DAYS = 7;

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly SubscriptionServiceInterface $subscriptions,
    ) {}

    /**
     * Refund rules from the public offer: the whole payment within 7 days, later the unused full days of the period.
     */
    public function refundableAmount(Payment $payment, ?Carbon $at = null): int
    {
        $at ??= now();

        if ($payment->status !== PaymentStatus::Completed || $payment->paid_at === null) {
            return 0;
        }

        $remaining = $payment->amount - $payment->refunded_amount;

        if ($payment->paid_at->copy()->addDays(self::FULL_REFUND_DAYS)->gte($at)) {
            return $remaining;
        }

        $periodEnd = $payment->subscription?->ends_at;

        if ($periodEnd === null || $periodEnd->lte($at) || ! $this->isLatestPayment($payment)) {
            return 0;
        }

        $periodStart = ($payment->plan ?? SubscriptionPlan::Monthly)->periodStart($periodEnd);
        // A period lasts at least 28 whole days, so neither the cast nor the guard changes the result.
        // @pest-mutate-ignore: RemoveIntegerCast, IncrementInteger, DecrementInteger
        $periodDays = max(1, (int) $periodStart->diffInDays($periodEnd));
        // @pest-mutate-ignore: RemoveIntegerCast
        $unusedDays = (int) floor($at->diffInDays($periodEnd));

        return min($remaining, intdiv($payment->amount * $unusedDays, $periodDays));
    }

    /**
     * @param  bool  $disableAutoRenew  false for a charge the buyer already opted out of: the user may have a newer
     *                                  subscription whose auto renewal must stay as it is
     */
    public function execute(Payment $payment, ?int $amount = null, bool $disableAutoRenew = true): Payment
    {
        $amount ??= $this->refundableAmount($payment);

        if ($amount <= 0) {
            throw new InvalidArgumentException("Payment #{$payment->id} has nothing to refund.");
        }

        if ($amount > $payment->amount - $payment->refunded_amount) {
            throw new InvalidArgumentException("Refund for payment #{$payment->id} exceeds the paid amount.");
        }

        $requestId = $this->gateway->refund($payment, $amount);

        $payment->update([
            'refund_request_id' => $requestId,
            'refund_requested_amount' => $amount,
            'refund_requested_at' => now(),
            'status' => PaymentStatus::RefundPending,
        ]);

        if ($disableAutoRenew) {
            $this->subscriptions->disableAutoRenew($payment->user);
        }

        return $payment;
    }

    private function isLatestPayment(Payment $payment): bool
    {
        return ! Payment::query()
            ->where('subscription_id', $payment->subscription_id)
            ->whereIn('status', [PaymentStatus::Completed, PaymentStatus::RefundPending])
            ->where('paid_at', '>', $payment->paid_at)
            ->exists();
    }
}
