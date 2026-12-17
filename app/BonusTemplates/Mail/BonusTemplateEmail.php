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
 * ── Why blocks are an ARRAY and not 28 constructor arguments ────────────────
 *
 * The template reached parity with the after-verification promotion, which
 * means the body, the footer identity, the legal lines and the palette are all
 * editable. Promoting each one would make a constructor nobody can call
 * correctly and a diff nobody can review; worse, adding the next block would
 * touch this file, the service and the view, and forgetting the middle one
 * fails silently — the block renders in the preview and vanishes from the
 * email, or the reverse.
 *
 * So {@see \App\BonusTemplates\Services\BonusTemplateEmailService} resolves one
 * keyed array and this hands it straight to the view. A block that does not
 * exist reads as an empty string and is simply not drawn.
 *
 * THE SENDER IS THE BRANDING SITE'S, whoever the recipient is. A subscriber of
 * roulettingo receiving a Winpalack-branded template sees Winpalack in the
 * From line; that is the point of the feature, not an oversight. A real send
 * may still carry a `fromAddressOverride` where the transport requires a
 * verified sender, which is the same arrangement every other stream here uses.
 *
 * Implements SenderOverridable and reuses {@see HasSenderOverride} unchanged.
 */
class BonusTemplateEmail extends Mailable implements SenderOverridable
{
    use HasSenderOverride;
    use Queueable;
    use SerializesModels;

    /**
     * @param  array<string, string>  $colors  Resolved palette — every key in
     *                                         BonusTemplate::COLOR_FIELDS is
     *                                         present and non-empty.
     * @param  array<string, string>  $blocks  Resolved copy, keyed by field
     *                                         name. `intro_text`,
     *                                         `secondary_text`,
     *                                         `disclaimer_text`,
     *                                         `responsible_notice_text`,
     *                                         `footer_tagline` and
     *                                         `affiliate_disclosure_text`
     *                                         arrive as HTML (escaped, then
     *                                         **bold** applied); every other
     *                                         value is plain text the view
     *                                         escapes.
     * @param  array<string, bool>  $visible  One flag per optional block. A
     *                                        block that is present but hidden
     *                                        keeps its text in the database and
     *                                        is not drawn.
     * @param  list<array{label: string, value: string}>  $offerTerms
     * @param  list<array{label: string, url: string}>  $footerLinks
     * @param  array{intro: int, button: int}  $fontSizes  In px, already
     *                                                     coalesced against the
     *                                                     model's own defaults.
     */
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $fromName,
        public readonly string $fromEmail,
        public readonly string $unsubscribeUrl,
        public readonly array $colors,
        public readonly array $blocks = [],
        public readonly array $visible = [],
        public readonly array $offerTerms = [],
        public readonly array $footerLinks = [],
        public readonly array $fontSizes = ['intro' => 16, 'button' => 16],
        /** Null means "no panel", which is not the same as a default colour. */
        public readonly ?string $introBackgroundColor = null,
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
                'b'                => $this->blocks,
                'show'             => $this->visible,
                'colors'           => $this->colors,
                'terms'            => $this->offerTerms,
                'footerLinks'      => $this->footerLinks,
                'fontSizes'        => $this->fontSizes,
                'introBackground'  => $this->introBackgroundColor,
                'unsubscribeUrl'   => $this->unsubscribeUrl,
                'unsubscribeLabel' => $this->unsubscribeLabel,
            ],
        );
    }
}
