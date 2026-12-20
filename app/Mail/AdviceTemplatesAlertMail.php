<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class AdviceTemplatesAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly int $templates,
        public readonly int $total,
        public readonly Carbon $since,
        public readonly Carbon $checkedAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('advice_alert.subject', ['app' => config('app.name')]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.advice-templates-alert',
        );
    }
}
