<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use App\BonusTemplates\Mail\BonusTemplateEmail;
use App\BonusTemplates\Models\BonusTemplate;
use App\Models\Site;
use App\Models\SitePromotionEmail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Turns a template into a Mailable. The one renderer behind the live preview,
 * the test send and the real send, so the three can never disagree — the same
 * arrangement {@see \App\Services\PromotionEmailService} uses.
 *
 * ── Branding is READ from Promotion Emails, never written ───────────────────
 *
 * The palette, the postal address, the contact mailbox and the copyright line
 * all come from the branding site's `site_promotion_emails` row. {@see
 * branding()} deliberately does NOT call `promotionEmailOrDefault()`, which is
 * a `firstOrCreate` and would insert a row into a table this module is not
 * allowed to write to. It reads the existing row, or builds an unsaved model
 * from that feature's own defaults.
 */
final class BonusTemplateEmailService
{
    /**
     * Placeholder values available to every string in the template.
     *
     * `{{bonus_*}}` always resolves — to an empty string when the offer has no
     * such field — so a raw placeholder can never reach an inbox.
     *
     * @return array<string, string>
     */
    public function context(BonusTemplate $template, Site $brandingSite, string $email, string $unsubscribeUrl): array
    {
        return [
            // The BRANDING site, for every recipient. Someone who subscribed
            // to roulettingo and receives this still sees Winpalack here,
            // because that is the brand the message is from.
            'site_name'       => (string) $brandingSite->name,
            'site_url'        => 'https://' . $brandingSite->domain,
            'email'           => $email,
            'year'            => (string) Carbon::now()->year,
            'unsubscribe_url' => $unsubscribeUrl,
            ...BonusSnapshot::placeholders($template->bonus_snapshot),
        ];
    }

    /** The branding row, read-only — see the class note on firstOrCreate. */
    public function branding(Site $site): SitePromotionEmail
    {
        $row = $site->promotionEmail()->first();

        if ($row instanceof SitePromotionEmail) {
            return $row;
        }

        // Unsaved. Carries that feature's own defaults, so a site whose
        // promotion template has never been opened still renders in this
        // module's palette rather than in empty CSS.
        return new SitePromotionEmail(SitePromotionEmail::defaultsFor($site));
    }

    /**
     * Build the message.
     *
     * `$unsubscribeUrl` and `$oneClickUrl` are passed in already built rather
     * than derived here: a real send resolves them from the recipient's send
     * row, and a preview invents a token, which are two different rules for
     * one value.
     */
    public function mailFor(
        BonusTemplate $template,
        string $email,
        string $unsubscribeUrl,
        string $oneClickUrl = '',
    ): BonusTemplateEmail {
        $site = $template->site;
        $branding = $this->branding($site);
        $context = $this->context($template, $site, $email, $unsubscribeUrl);

        $replace = static function (?string $value) use ($context): string {
            $value = (string) $value;

            foreach ($context as $key => $val) {
                $value = str_replace(['{{' . $key . '}}', '{{ ' . $key . ' }}'], $val, $value);
            }

            return $value;
        };

        // The branding row's own colours, already coalesced against that
        // feature's design defaults.
        $colors = [];

        foreach (SitePromotionEmail::COLOR_DEFAULTS as $field => $default) {
            $value = trim((string) $branding->{$field});
            $colors[$field] = $value !== '' ? $value : $default;
        }

        return new BonusTemplateEmail(
            subjectLine: $replace($template->subject),
            fromName: $replace($template->from_name),
            fromEmail: trim((string) $template->from_email),
            // The body is the operator's own HTML. Escaped and **bold**-
            // converted the same way every other template here treats rich
            // copy, so a stray `<script>` typed into the editor cannot ship.
            body: self::richToHtml($replace($template->body)),
            unsubscribeUrl: $unsubscribeUrl,
            colors: $colors,
            preheader: $replace($template->preheader),
            heroImageUrl: $replace($branding->hero_image_url),
            heroUrl: $replace($branding->hero_url),
            ctaText: $replace($branding->top_button_text),
            // The bonus's own link wins over the branding row's: this message
            // is about one offer, and that offer's URL is the whole point.
            ctaUrl: $context['bonus_url'] !== '' ? $context['bonus_url'] : $replace($branding->cta_button_url),
            postalAddress: $replace($branding->postal_address),
            contactEmail: $replace($branding->contact_email),
            copyright: $replace($branding->copyright_text),
            unsubscribeLabel: trim((string) $branding->unsubscribe_label) !== ''
                ? (string) $branding->unsubscribe_label
                : 'Unsubscribe',
            oneClickUrl: $oneClickUrl,
        );
    }

    /**
     * Preview / "Send test": a realistic random token, so the unsubscribe link
     * looks like a real one rather than a string of zeros — and so a test send
     * can never opt a real person out.
     */
    public function previewMail(BonusTemplate $template, string $sampleEmail = 'subscriber@example.com'): BonusTemplateEmail
    {
        $token = Str::random(64);

        return $this->mailFor($template, $sampleEmail, self::unsubscribeUrl($template->site, $token));
    }

    /** The page a recipient lands on, on the BRANDING site's own domain. */
    public static function unsubscribeUrl(Site $site, string $token): string
    {
        return $site->frontendBaseUrl() . '/unsubscribe/' . trim($token);
    }

    /** Escape, then convert the house `**bold**` syntax, then keep paragraphs. */
    private static function richToHtml(string $value): string
    {
        $escaped = e($value);
        $bolded = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $escaped);

        return nl2br($bolded);
    }
}
