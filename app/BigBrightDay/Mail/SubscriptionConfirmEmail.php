<?php

declare(strict_types=1);

namespace App\BigBrightDay\Mail;

use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The double opt-in message — the ONE email an unconfirmed address receives.
 *
 * Until its link is pressed the row is not mailable and nothing else reaches
 * it. That is what double opt-in means here rather than a nicety on top of it:
 * anybody can type somebody else's address into a public form, and the only
 * thing that makes a list consent-based is that the address itself answered.
 */
class SubscriptionConfirmEmail extends BbdMessage
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirm your Big Bright Day event emails');
    }

    public function content(): Content
    {
        return new Content(
            view: 'bigbrightday.confirm',
            with: [
                'verifyUrl'   => $this->recipient?->verifyUrl(),
                'unsubUrl'    => $this->recipient?->unsubscribeUrl(),
                'interests'   => $this->recipient?->interests ?? [],
                'consentText' => $this->recipient?->consent_text,
                'ttlDays'     => (int) config('bigbrightday.verify_ttl_days', 30),
            ],
        );
    }
}
