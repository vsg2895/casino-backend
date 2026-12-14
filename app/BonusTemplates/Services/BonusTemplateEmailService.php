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
    /**
     * What `SitePromotionEmail::defaultsFor()` writes into every branding row.
     * Compared against, never displayed as a "choice" — see unsubscribeLabel().
     */
    private const string DEFAULT_UNSUBSCRIBE_LABEL = 'Unsubscribe';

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

        /*
         * The banner. The campaign's own field first — the editor fills it
         * with the chosen bonus's banner the moment the bonus is picked — then
         * the frozen artwork itself, then the branding row's. A campaign saved
         * before this feature existed has no field of its own and still shows
         * its offer's banner rather than nothing.
         */
        $hero = $replace($template->hero_image_url);

        if ($hero === '') {
            $hero = BonusImage::fromSnapshot($template->bonus_snapshot ?? []);
        }

        if ($hero === '') {
            $hero = $replace($branding->hero_image_url);
        }

        // Where everything clickable points. The bonus's own link wins over
        // the branding row's: this message is about one offer, and that
        // offer's URL is the whole point of it.
        $offerUrl = $context['bonus_url'] !== '' ? $context['bonus_url'] : $replace($branding->cta_button_url);
        $heroUrl = $replace($template->hero_url);

        return new BonusTemplateEmail(
            subjectLine: $replace($template->subject),
            fromName: $replace($template->from_name),
            fromEmail: trim((string) $template->from_email),
            unsubscribeUrl: $unsubscribeUrl,
            colors: $colors,
            preheader: $replace($template->preheader),

            /*
             * The message blocks. The two rich ones are escaped and
             * **bold**-converted the way every other template here treats
             * operator copy, so a stray `<script>` typed into the editor
             * cannot ship; the rest are escaped by the view.
             */
            eyebrow: $replace($template->eyebrow_text),
            heading: $replace($template->heading),
            intro: self::richToHtml($replace($template->intro_text)),
            secondary: self::richToHtml($replace($template->secondary_text)),
            highlight: $replace($template->highlight_text),
            offerTerms: self::terms($template, $replace),

            heroImageUrl: $hero,
            heroUrl: $heroUrl !== '' ? $heroUrl : $offerUrl,
            ctaText: $replace($template->cta_button_text) !== ''
                ? $replace($template->cta_button_text)
                : $replace($branding->top_button_text),
            ctaUrl: $replace($template->cta_button_url) !== '' ? $replace($template->cta_button_url) : $offerUrl,
            postalAddress: $replace($branding->postal_address),
            contactEmail: $replace($branding->contact_email),
            copyright: $replace($branding->copyright_text),
            unsubscribeLabel: self::unsubscribeLabel($branding, $context),
            oneClickUrl: $oneClickUrl,
        );
    }

    /**
     * What the footer link SAYS, which has to match what it DOES.
     *
     * This stream's opt-out is per casino: pressing it stops this brand's
     * bonus campaigns and leaves the newsletter, promotion and verification
     * mail running. A bare "Unsubscribe" promises the opposite, and a reader
     * who presses it and keeps hearing from us reports the next message as
     * spam rather than pressing it again — which costs the sending domain far
     * more than the one address would have.
     *
     * So the default names the brand. The branding row's own
     * `unsubscribe_label` still wins when the operator has set one: those are
     * their words and this is not the place to overrule them — but that field
     * belongs to the PROMOTION template, whose link is global, so a custom
     * label written for that stream will understate what this one does.
     */
    private static function unsubscribeLabel(SitePromotionEmail $branding, array $context): string
    {
        $custom = trim((string) $branding->unsubscribe_label);
        $casino = trim((string) ($context['bonus_title'] ?? ''));

        /*
         * A label equal to the shared DEFAULT is not a choice.
         *
         * `SitePromotionEmail::defaultsFor()` stores the literal 'Unsubscribe'
         * on every row, so "the operator set one" cannot be read as "the field
         * is non-empty" — every site would match and the casino-aware wording
         * below would never appear anywhere. Only a label somebody actually
         * changed outranks it.
         */
        $chosen = $custom !== '' && $custom !== self::DEFAULT_UNSUBSCRIBE_LABEL;

        if ($chosen || $casino === '') {
            return $custom !== '' ? $custom : self::DEFAULT_UNSUBSCRIBE_LABEL;
        }

        return 'Unsubscribe from ' . $casino . ' offers';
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

    /**
     * The offer ticket's columns, with placeholders resolved in both halves.
     *
     * Rows missing either half are dropped rather than rendered as a column
     * with a gap — an empty label under a value reads as a layout fault.
     *
     * @param  callable(?string): string  $replace
     * @return list<array{label: string, value: string}>
     */
    private static function terms(BonusTemplate $template, callable $replace): array
    {
        $terms = [];

        foreach ($template->offer_terms ?? [] as $term) {
            $label = $replace(is_array($term) ? ($term['label'] ?? null) : null);
            $value = $replace(is_array($term) ? ($term['value'] ?? null) : null);

            if (trim($label) !== '' && trim($value) !== '') {
                $terms[] = ['label' => trim($label), 'value' => trim($value)];
            }
        }

        return $terms;
    }

    /** Escape, then convert the house `**bold**` syntax, then keep paragraphs. */
    private static function richToHtml(string $value): string
    {
        $escaped = e($value);
        $bolded = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $escaped);

        return nl2br($bolded);
    }
}
