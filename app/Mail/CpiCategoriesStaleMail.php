<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class CpiCategoriesStaleMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, array{name: string, latest: ?Carbon}>  $laggingCategories
     */
    public function __construct(
        public readonly array $laggingCategories,
        public readonly Carbon $latestTotal,
        public readonly Carbon $checkedAt,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('cpi_alert.categories_subject', ['app' => config('app.name')]),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.cpi-categories-stale',
        );
    }
}
