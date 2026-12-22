<?php

namespace App\Mail;

use App\Models\Payment;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class RenewalAfterOptOutMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly Payment $payment,
        public readonly bool $refunded,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('payments.opt_out_alert_subject', ['app' => config('app.name'), 'payment' => $this->payment->id]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.renewal-after-opt-out',
            with: [
                'formattedAmount' => Money::amount($this->payment->amount),
            ],
        );
    }
}
