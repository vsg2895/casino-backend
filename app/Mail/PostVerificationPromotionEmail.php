<?php

declare(strict_types=1);

namespace App\Mail;

use App\Mail\Concerns\HasSenderOverride;
use App\Mail\Contracts\SenderOverridable;
use App\Services\Mail\Transport\SendgridClickTrackingClient;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\{Address, Envelope, Content, Headers};
use Illuminate\Queue\SerializesModels;

/**
 * The post-verification promotion email, driven entirely by the global
 * {@see \App\Models\VerificationPromotionEmail} template.
 *
 * A sibling of {@see PromotionEmail} but for the richer, light "thanks for
 * subscribing — here's your welcome gift" design: header brand band, hero,
 * eyebrow label, star-rating highlight box, body copy, CTA, responsible-gambling
 * notice and a dark footer with editable navigation links. Every visible string
 * arrives pre-rendered in $template (placeholders substituted, rich fields
 * HTML-safe — see VerificationPromotionEmail::render()); the palette arrives
 * already defaulted, so the view never guards against a missing colour.
 *
 * $siteName / $siteUrl / $contactEmail are the FIXED Winpalack values from
 * config('promotions.after_verification'), not the subscriber's site — this one
 * stream is deliberately single-brand. See
 * {@see \App\Services\PostVerificationPromotionEmailService}.
 */
class PostVerificationPromotionEmail extends Mailable implements SenderOverridable
{
    use HasSenderOverride;
    use Queueable;
    use SerializesModels;

    /**
     * @param  array<string, mixed>  $template  Rendered template values (incl. footer_links array).
     */
    public function __construct(
        public readonly array $template,
        public readonly string $siteName,
        public readonly string $siteUrl,
        /**
         * Footer contact address, from config('promotions.after_verification').
         * Passed in rather than read in the view so the config key stays the
         * single place these strings live.
         */
        public readonly string $contactEmail,
        public readonly string $unsubscribeUrl,
        public readonly string $oneClickUrl = '',
        public readonly string $greeting = '',
        /**
         * Visibility flag per optional block, from
         * {@see \App\Models\VerificationPromotionEmail::visibleBlocks()}.
         * Defaulted so every existing caller keeps rendering everything.
         *
         * @var array<string, bool>
         */
        public readonly array $visibleBlocks = [],
        /**
         * The brand's social accounts for the footer's Follow row, from
         * {@see \App\Services\PostVerificationPromotionEmailService::socialLinks()}.
         * Empty leaves the row out.
         *
         * @var list<array{platform: string, label: string, url: string, icon_url: string|null}>
         */
        public readonly array $socialLinks = [],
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
     * "Unsubscribe" button that opts the recipient out with a single POST — and
     * the marker that keeps SendGrid's hands off the CTA.
     *
     * ── WHY CLICK TRACKING IS OFF ON THIS STREAM (2026-12-18) ───────────────
     *
     * With it on, SendGrid rewrites every href to its branded click domain,
     * `url7462.winpalack.com`, which is a CNAME to sendgrid.net. That host
     * answers :443 with a certificate for `*.sendgrid.net` — no certificate was
     * ever issued for the branded name — so the hostname does not match, and
     * Safari on iOS does not show a bypassable warning for it: it blocks the
     * page with "this site may be impersonating url7462.winpalack.com".
     *
     * The recipient has just confirmed their address and the next thing we send
     * them is a button that their phone calls a phishing attempt. Every click on
     * this campaign was landing there.
     *
     * The marker never leaves the app: {@see SendgridClickTrackingClient} strips
     * it and swaps in `tracking_settings.click_tracking`. Setting it on the
     * MESSAGE keeps it independent of the transport — over SMTP it is an inert
     * X- header, and every other stream on the same mailer still follows the
     * account's own tracking settings.
     *
     * Opens are unaffected (that is a pixel, not a rewritten link). Per-link
     * click stats for this campaign are the price, and they were buying nothing
     * but blocked clicks. Turn this back on only once the branded link domain
     * serves a certificate that matches it.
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
            view: 'mail.promotion.after-verification',
            with: [
                't'              => $this->template,
                'siteName'       => $this->siteName,
                'siteUrl'        => $this->siteUrl,
                'contactEmail'   => $this->contactEmail,
                'unsubscribeUrl' => $this->unsubscribeUrl,
                'greeting'       => $this->greeting,
                'visible'        => $this->visibleBlocks,
                'socialLinks'    => $this->socialLinks,
                // Palette — already defaulted in VerificationPromotionEmail::render().
                'canvas'         => $this->template['background_color'],
                'bodyBg'         => $this->template['body_background_color'],
                'headerColor'    => $this->template['header_color'],
                'headingColor'   => $this->template['heading_color'],
                'textColor'      => $this->template['text_color'],
                'secondaryColor' => $this->template['secondary_text_color'],
                'mutedColor'     => $this->template['muted_text_color'],
                'buttonColor'    => $this->template['button_color'],
                'accent'         => $this->template['accent_color'],
                'footerBg'       => $this->template['footer_background_color'],
                'footerColor'    => $this->template['footer_text_color'],
                'footerLink'     => $this->template['footer_link_color'],
            ],
        );
    }
}
