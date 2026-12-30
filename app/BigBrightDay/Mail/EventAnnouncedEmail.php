<?php

declare(strict_types=1);

namespace App\BigBrightDay\Mail;

use App\BigBrightDay\Models\BbdEvent;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** "A new date is announced" — sent once per event, to people who want its type. */
class EventAnnouncedEmail extends BbdMessage
{
    public function __construct(public readonly BbdEvent $event) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New date: ' . $this->event->title);
    }

    public function content(): Content
    {
        return new Content(
            view: 'bigbrightday.event',
            with: [
                'event'    => $this->event,
                'lead'     => 'We have announced a new date.',
                'unsubUrl' => $this->recipient?->unsubscribeUrl(),
                'eventUrl' => rtrim((string) config('bigbrightday.site_url'), '/')
                    . '/events/' . $this->event->slug,
            ],
        );
    }
}
