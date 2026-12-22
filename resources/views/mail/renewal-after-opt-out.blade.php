<x-mail::message>
# {{ __('payments.opt_out_alert_heading') }}

{{ __('payments.opt_out_alert_text', [
    'payment' => $payment->id,
    'subscription' => $payment->subscription_id,
    'amount' => $formattedAmount,
]) }}

{{ __($refunded ? 'payments.opt_out_alert_refunded' : 'payments.opt_out_alert_refund_failed', [
    'request' => $payment->refund_request_id,
    'payment' => $payment->id,
]) }}
</x-mail::message>
