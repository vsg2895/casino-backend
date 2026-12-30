<?php

declare(strict_types=1);

namespace App\BigBrightDay\Mail;

use App\BigBrightDay\Models\BbdEvent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "It is nearly here" — the second message the subscribe form promises
 * ("again before it takes place").
 *
 * A SEPARATE `kind` in the log, so it claims its own row: a reminder is not a
 * duplicate announcement, and keying both on the same value would mean the
 * announcement's claim silently suppressed the reminder.
 */
class EventReminderEmail extends BbdMessage
{
    public function __construct(public readonly BbdEvent $event) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Coming up: ' . $this->event->title);
    }

    public function content(): Content
    {
        return new Content(
            view: 'bigbrightday.event',
            with: [
                'event'    => $this->event,
                'lead'     => 'This one is nearly here.',
                'unsubUrl' => $this->recipient?->unsubscribeUrl(),
                'eventUrl' => rtrim((string) config('bigbrightday.site_url'), '/')
                    . '/events/' . $this->event->slug,
            ],
        );
    }
}
