<?php

declare(strict_types=1);

namespace App\BonusTemplates\Mail;

use App\Mail\Concerns\HasSenderOverride;
use App\Mail\Contracts\SenderOverridable;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Address, Content, Envelope, Headers};
use Illuminate\Queue\SerializesModels;

/**
 * One Bonus Template message.
 *
 * Every visible string arrives pre-rendered, exactly as the promotion and
 * verify mailables take theirs — the caller owns placeholder substitution, so
 * the live preview, the test send and the real send cannot diverge.
 *
 * THE SENDER IS THE BRANDING SITE'S, whoever the recipient is. A subscriber of
 * roulettingo receiving a Winpalack-branded template sees Winpalack in the
 * From line; that is the point of the feature, not an oversight. A real send
 * may still carry a `fromAddressOverride` where the transport requires a
 * verified sender, which is the same arrangement every other stream here uses.
 *
 * Implements SenderOverridable and reuses {@see HasSenderOverride} unchanged —
 * reading existing code, not altering it.
 */
class BonusTemplateEmail extends Mailable implements SenderOverridable
{
    use HasSenderOverride;
    use Queueable;
    use SerializesModels;

    /**
     * @param  array<string, string>  $colors  Resolved palette from the branding
     *                                         site's promotion template.
     */
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $fromName,
        public readonly string $fromEmail,
        public readonly string $unsubscribeUrl,
        public readonly array $colors,
        public readonly string $preheader = '',

        /*
         * The message, block by block, in render order. Each one empty means
         * the block is not drawn — there is no separate visibility flag to
         * fall out of step with the copy.
         *
         * `$intro` and `$secondary` arrive as HTML (escaped, **bold** applied);
         * everything else is plain text the view escapes.
         */
        public readonly string $eyebrow = '',
        public readonly string $heading = '',
        public readonly string $intro = '',
        public readonly string $secondary = '',
        public readonly string $highlight = '',
        /** @var list<array{label: string, value: string}> */
        public readonly array $offerTerms = [],

        public readonly string $heroImageUrl = '',
        public readonly string $heroUrl = '',
        public readonly string $ctaText = '',
        public readonly string $ctaUrl = '',
        public readonly string $postalAddress = '',
        public readonly string $contactEmail = '',
        public readonly string $copyright = '',
        public readonly string $unsubscribeLabel = 'Unsubscribe',
        /** One-click target. Empty leaves the RFC 8058 headers off entirely. */
        public readonly string $oneClickUrl = '',
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->fromAddressOverride ?? $this->fromEmail, $this->fromName),
            subject: $this->subjectLine,
        );
    }

    /**
     * RFC 8058 one-click, when the caller supplied a target.
     *
     * Marketing mail at volume without these headers is marketing mail that
     * gets reported as spam instead of unsubscribed from. The angle brackets
     * are mandatory — RFC 2369 defines the value as a URL in <>, and providers
     * reject the header without them.
     */
    public function headers(): Headers
    {
        if ($this->oneClickUrl === '') {
            return new Headers();
        }

        return new Headers(text: [
            'List-Unsubscribe'      => '<' . $this->oneClickUrl . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.bonus-template.offer',
            with: [
                'subject'          => $this->subjectLine,
                'preheader'        => $this->preheader,
                'eyebrow'          => $this->eyebrow,
                'heading'          => $this->heading,
                'intro'            => $this->intro,
                'secondary'        => $this->secondary,
                'highlight'        => $this->highlight,
                'terms'            => $this->offerTerms,
                'colors'           => $this->colors,
                'heroImageUrl'     => $this->heroImageUrl,
                'heroUrl'          => $this->heroUrl,
                'ctaText'          => $this->ctaText,
                'ctaUrl'           => $this->ctaUrl,
                'postalAddress'    => $this->postalAddress,
                'contactEmail'     => $this->contactEmail,
                'copyright'        => $this->copyright,
                'unsubscribeUrl'   => $this->unsubscribeUrl,
                'unsubscribeLabel' => $this->unsubscribeLabel,
            ],
        );
    }
}
