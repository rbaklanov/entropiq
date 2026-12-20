<x-mail::message>
# {{ __($cancelled ? 'payments.refund_alert_cancelled_heading' : 'payments.refund_alert_stuck_heading') }}

{{ __($cancelled ? 'payments.refund_alert_cancelled_text' : 'payments.refund_alert_stuck_text', [
    'payment' => $payment->id,
    'amount' => $formattedAmount,
    'request' => $payment->refund_request_id,
    'date' => $payment->refund_requested_at?->format('d.m.Y H:i'),
    'days' => $stuckAfterDays,
]) }}

{{ __($cancelled ? 'payments.refund_alert_cancelled_next' : 'payments.refund_alert_stuck_next') }}
</x-mail::message>
