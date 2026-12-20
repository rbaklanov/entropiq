<?php

namespace App\Mail;

use App\Actions\SyncRefundState;
use App\Models\Payment;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RefundAttentionMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Payment $payment,
        public readonly int $amount,
        public readonly bool $cancelled,
    ) {}

    public function envelope(): Envelope
    {
        $key = $this->cancelled ? 'payments.refund_alert_cancelled_subject' : 'payments.refund_alert_stuck_subject';

        return new Envelope(
            subject: __($key, ['app' => config('app.name'), 'payment' => $this->payment->id]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.refund-attention',
            with: [
                'formattedAmount' => Money::amount($this->amount),
                'stuckAfterDays' => SyncRefundState::STUCK_AFTER_DAYS,
            ],
        );
    }
}
