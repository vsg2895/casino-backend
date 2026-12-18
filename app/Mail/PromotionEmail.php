<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\HasSenderOverride;
use App\Mail\Contracts\SenderOverridable;
use App\Services\Mail\Transport\SendgridClickTrackingClient;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Content, Envelope, Address, Headers};
use Illuminate\Queue\SerializesModels;

/**
 * Promotion (marketing offer) email, fully driven by a site's editable template.
 *
 * Every visible string (subject, hero, body, CTA labels, unsubscribe) arrives
 * pre-rendered in $template — placeholders already substituted and body fields
 * already HTML-safe (see SitePromotionEmail::render()). The "from" address is
 * per-site but constrained to the SendGrid-verified domain. Sent through the
 * shared `sendgrid` mailer.
 */
class PromotionEmail extends Mailable implements SenderOverridable
{
    use HasSenderOverride;
    use Queueable;
    use SerializesModels;

    /**
     * @param  array<string, string>  $template  Rendered template strings.
     */
    public function __construct(
        public readonly array $template,
        public readonly string $siteName,
        public readonly string $siteUrl,
        public readonly string $unsubscribeUrl,
        public readonly string $oneClickUrl = '',
        public readonly string $greeting = '',
        /**
         * Visibility flag per optional block, from
         * {@see \App\Models\SitePromotionEmail::visibleBlocks()}. Defaulted so
         * every existing caller keeps rendering everything.
         *
         * @var array<string, bool>
         */
        public readonly array $visibleBlocks = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address($this->fromAddressOverride ?? $this->template['from_email'], $this->template['from_name']),
            subject: $this->template['subject'],
        );
    }

    /**
     * RFC 8058 one-click unsubscribe headers so Gmail/Yahoo/Apple show a native
     * "Unsubscribe" button that opts the recipient out with a single POST.
     */
    /**
     * One-click unsubscribe, plus the marker that keeps SendGrid's hands off
     * the offer's links — the same reason as on
     * {@see PostVerificationPromotionEmail::headers()}, which has the full note:
     * the branded click domain `url7462.winpalack.com` serves a `*.sendgrid.net`
     * certificate, so iOS Safari blocks every rewritten link outright.
     */
    public function headers(): Headers
    {
        $text = [SendgridClickTrackingClient::DISABLE_HEADER => 'disabled'];

        if ($this->oneClickUrl !== '') {
            $text['List-Unsubscribe'] = '<' . $this->oneClickUrl . '>';
            $text['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }

        return new Headers(text: $text);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.promotion.offer',
            with: [
                't'              => $this->template,
                'siteName'       => $this->siteName,
                'siteUrl'        => $this->siteUrl,
                'unsubscribeUrl' => $this->unsubscribeUrl,
                'greeting'       => $this->greeting,
                'visible'        => $this->visibleBlocks,
                // Palette — already defaulted in SitePromotionEmail::render(),
                // so the view never has to guard against a missing colour.
                'buttonColor'    => $this->template['button_color'],
                'accent'         => $this->template['accent_color'],
                'background'     => $this->template['background_color'],
                'headingColor'   => $this->template['heading_color'],
                'textColor'      => $this->template['text_color'],
                'secondaryColor' => $this->template['secondary_text_color'],
                'mutedColor'     => $this->template['muted_text_color'],
            ],
        );
    }
}
