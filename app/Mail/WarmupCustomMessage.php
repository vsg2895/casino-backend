<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\HasSenderOverride;
use App\Mail\Contracts\SenderOverridable;
use App\Services\Mail\WarmupCustomContent;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Envelope, Content, Address, Headers};
use Illuminate\Queue\SerializesModels;

/**
 * A "Custom HTML" warmup message: the operator's own subject and HTML, sent as
 * typed, with the parts a sending provider would add around it.
 *
 *  - a plain-text alternative generated from the HTML ({@see WarmupCustomContent::plainText()}),
 *    so the message is multipart/alternative rather than HTML-only;
 *  - a `List-Unsubscribe` header, which Gmail and Yahoo look for on anything
 *    that reads like marketing. It points at the ADDRESS's own opt-out route
 *    when the caller supplies one — a working one-click that takes the person
 *    off the warmup list — and falls back to a `mailto:` at the sending mailbox
 *    when it does not.
 *
 * Same From rule as every admin-originated email ({@see SenderOverridable}): the
 * authenticated mailbox's address, with the warmup site's name as the display
 * name — what a site template's own `from_name` does for the other templates.
 */
class WarmupCustomMessage extends Mailable implements SenderOverridable
{
    use HasSenderOverride;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly WarmupCustomContent $custom,
        public readonly ?string $fromName = null,
        /**
         * This recipient's warmup opt-out URL, or null when the address could
         * not be resolved. Never a shared link: it carries a per-row token.
         */
        public readonly ?string $unsubscribeUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        $from = $this->fromAddressOverride === null
            ? null
            : new Address($this->fromAddressOverride, $this->fromName !== null && $this->fromName !== '' ? $this->fromName : null);

        return new Envelope(
            from: $from,
            subject: $this->custom->subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'mail.warmup.custom-text',
            with: ['bodyText' => $this->custom->plainText()],
            htmlString: $this->custom->html,
        );
    }

    public function headers(): Headers
    {
        /*
         * The real thing when we have it: an HTTPS one-click that actually
         * removes the address, advertised with List-Unsubscribe-Post so Gmail
         * and Apple render their native button. A mailto cannot be clicked by
         * a provider on the recipient's behalf, so it is the weaker fallback
         * rather than the default.
         */
        if (is_string($this->unsubscribeUrl) && $this->unsubscribeUrl !== '') {
            return new Headers(text: [
                'List-Unsubscribe'      => '<'.$this->unsubscribeUrl.'>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ]);
        }

        $address = $this->fromAddressOverride;

        // Only with a real mailbox to point at. A mailto to nowhere is worse than none.
        if (! is_string($address) || ! filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return new Headers();
        }

        return new Headers(text: [
            'List-Unsubscribe' => '<mailto:'.$address.'?subject=unsubscribe>',
        ]);
    }
}
