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

        $colors = $this->paletteFor($template, $branding);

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

        $ctaText = $replace($template->cta_button_text);
        $topButtonText = $replace($template->top_button_text);
        $topButtonUrl = $replace($template->top_button_url);

        /*
         * The copy, resolved block by block.
         *
         * `inherit()` is the whole compatibility story: a null column falls
         * through to the branding site's value and then to the design default,
         * which is precisely what this service read before any of these fields
         * existed. A campaign nobody has edited therefore renders exactly as it
         * did. See the migration's note.
         */
        $blocks = [
            'preheader'         => $replace($template->preheader),
            /*
             * NO HEADER BAND. The after-verification promotion opens with a
             * coloured strip carrying the brand name; this template
             * deliberately does not, by explicit decision on 2026-12-18. The
             * two screens are otherwise the same field for field.
             *
             * Stated here rather than left as an absence, because "the brand
             * name is missing from the top of the email" is exactly the kind
             * of thing somebody restores as a bug fix.
             */
            'confirmation_text' => $replace($template->confirmation_text),
            'eyebrow_text'      => $replace($template->eyebrow_text),
            'heading'           => $replace($template->heading),
            'highlight_text'    => $replace($template->highlight_text),

            'hero_image_url' => $hero,
            'hero_url'       => $heroUrl !== '' ? $heroUrl : $offerUrl,

            // The second button, under the banner. Its link falls back to the
            // offer for the same reason the hero's does — a button with no
            // destination is a dead end, not a hidden block.
            'top_button_text' => $topButtonText,
            'top_button_url'  => $topButtonUrl !== '' ? $topButtonUrl : $offerUrl,

            // Unchanged precedence: the campaign's own label, else the
            // branding row's top-button label, which is what it always used.
            'cta_button_text' => $ctaText !== '' ? $ctaText : $replace($branding->top_button_text),
            'cta_button_url'  => $replace($template->cta_button_url) !== ''
                ? $replace($template->cta_button_url)
                : $offerUrl,

            /*
             * "See more" — the one button with NO fallback destination, and
             * no inheritance from the branding row either.
             *
             * Every other button here falls back to `$offerUrl`, because it is
             * about the offer and would otherwise be a dead control. This one
             * exists to point somewhere ELSE; defaulted to the offer it would
             * be a duplicate of the CTA directly above it, which is worse than
             * absent. Empty on either half and the Blades draw nothing.
             */
            'see_more_button_text' => $replace($template->see_more_button_text),
            'see_more_button_url'  => $replace($template->see_more_button_url),

            // Footer identity — inherited from the branding row when the
            // campaign has not overridden it, exactly as before.
            'postal_address'          => $this->inherit($template, $branding, 'postal_address', $replace),
            'contact_email'           => $this->inherit($template, $branding, 'contact_email', $replace),
            'copyright_text'          => $this->inherit($template, $branding, 'copyright_text', $replace),
            'reason_text'             => $replace($template->reason_text),
            'age_disclaimer_text'     => $replace($template->age_disclaimer_text),
            'email_preferences_label' => $replace($template->email_preferences_label),
            'email_preferences_url'   => $replace($template->email_preferences_url),

            /*
             * The rich blocks: escaped, **bold**-converted and newline-kept,
             * the way every other template here treats operator copy, so a
             * stray `<script>` typed into the editor cannot ship.
             */
            'intro_text'                => self::richToHtml($replace($template->intro_text)),
            'secondary_text'            => self::richToHtml($replace($template->secondary_text)),
            'disclaimer_text'           => self::richToHtml($this->inherit($template, $branding, 'disclaimer_text', $replace)),
            'responsible_notice_text'   => self::richToHtml($replace($template->responsible_notice_text)),
            'footer_tagline'            => self::richToHtml($replace($template->footer_tagline)),
            'affiliate_disclosure_text' => self::richToHtml($replace($template->affiliate_disclosure_text)),
        ];

        /*
         * The offer list, for the multi-casino layout only.
         *
         * `$offerUrl` is handed in as the last resort for a row whose casino
         * has no link: on a multi campaign there is usually no `casino_id` at
         * all, so that value is the branding row's CTA — which is at least a
         * page of this brand's rather than a dead button.
         */
        $rowButton = trim($replace($template->row_button_text));

        $rows = $template->isMulti()
            ? BonusRows::render(
                $template->rows(),
                $replace,
                $rowButton !== '' ? $rowButton : BonusTemplate::DEFAULT_ROW_BUTTON_TEXT,
                $offerUrl,
            )
            : [];

        return new BonusTemplateEmail(
            subjectLine: $replace($template->subject),
            fromName: $replace($template->from_name),
            fromEmail: trim((string) $template->from_email),
            unsubscribeUrl: $unsubscribeUrl,
            colors: $colors,
            blocks: $blocks,
            visible: $template->visibleBlocks(),
            offerTerms: self::terms($template, $replace),
            footerLinks: self::footerLinks($template, $replace),
            fontSizes: [
                'intro'  => self::size((int) $template->intro_text_font_size, BonusTemplate::INTRO_TEXT_DEFAULT_SIZE),
                'button' => self::size((int) $template->button_text_font_size, BonusTemplate::BUTTON_TEXT_DEFAULT_SIZE),
            ],
            introBackgroundColor: trim((string) $template->intro_text_background_color) ?: null,
            unsubscribeLabel: self::unsubscribeLabel($template, $branding, $context),
            oneClickUrl: $oneClickUrl,
            // Which middle the view draws, and the list it draws there.
            layout: $template->isMulti() ? BonusTemplate::LAYOUT_MULTI : BonusTemplate::LAYOUT_SINGLE,
            rows: $rows,
            // Empty means NO tile, which is not the same as a black one — see
            // the migration.
            rowTileColor: trim((string) $template->row_tile_color) ?: null,
            // Null is meaningful for both: no fill, and "use the accent colour"
            // for the label. See the Mailable's properties.
            seeMoreButtonColor: trim((string) $template->see_more_button_color) ?: null,
            seeMoreButtonTextColor: trim((string) $template->see_more_button_text_color) ?: null,
        );
    }

    /**
     * One block's value: the campaign's own, else the branding site's, else a
     * supplied last resort.
     *
     * THE REASON THIS EXISTS. Before these columns, the footer identity and the
     * disclaimer were read straight off the branding row and the campaign had
     * no say. Making them editable must not change what an un-edited campaign
     * sends — so an empty column here means INHERIT, never "the operator
     * cleared it". That is also why hiding a block is a separate mechanism
     * ({@see BonusTemplate::OPTIONAL_BLOCKS}): clearing the text to remove a
     * line would silently restore the brand's version of it.
     *
     * @param  callable(?string): string  $replace
     */
    private function inherit(
        BonusTemplate $template,
        SitePromotionEmail $branding,
        string $field,
        callable $replace,
        string $fallback = '',
    ): string {
        $own = $replace($template->{$field});

        if (trim($own) !== '') {
            return $own;
        }

        // Only if the branding table actually has the column: it carries the
        // older, smaller field set, and reading a missing attribute off an
        // Eloquent model returns null rather than failing — which would quietly
        // turn "inherited" into "empty".
        $inherited = $replace($branding->getAttribute($field));

        return trim($inherited) !== '' ? $inherited : $fallback;
    }

    /**
     * The resolved palette: every colour the layout paints with.
     *
     * Three sources in order — the campaign's own column, the branding site's
     * column of the SAME NAME, then a default.
     *
     * The four surfaces the branding table does not have (`body_background`
     * and the three footer colours) are defaulted from the palette
     * the layout ALREADY used for them rather than from the light
     * after-verification design. That is deliberate and it is what keeps an
     * un-edited campaign looking identical: the footer was painted with
     * `background_color`, `muted_text_color` and `accent_color` before these
     * columns existed, so those are exactly what they fall back to. Seeding
     * them from a light palette would have flipped every existing dark campaign
     * to a white card on its next send.
     *
     * @return array<string, string>
     */
    public function paletteFor(BonusTemplate $template, SitePromotionEmail $branding): array
    {
        $base = [];

        foreach (SitePromotionEmail::COLOR_DEFAULTS as $field => $default) {
            $own = trim((string) $template->{$field});

            if ($own !== '') {
                $base[$field] = $own;

                continue;
            }

            $inherited = trim((string) $branding->{$field});
            $base[$field] = $inherited !== '' ? $inherited : $default;
        }

        // Surfaces with no column on the branding row: the campaign's own
        // value, else the colour this layout already painted them with.
        $derived = [
            'body_background_color'   => $base['background_color'],
            'footer_background_color' => $base['background_color'],
            'footer_text_color'       => $base['muted_text_color'],
            'footer_link_color'       => $base['accent_color'],
        ];

        foreach ($derived as $field => $default) {
            $own = trim((string) $template->{$field});
            $base[$field] = $own !== '' ? $own : $default;
        }

        return $base;
    }

    /** A bounded px size, or the layout's own default when unset. */
    private static function size(int $value, int $default): int
    {
        return $value > 0 ? $value : $default;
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
    private static function unsubscribeLabel(BonusTemplate $template, SitePromotionEmail $branding, array $context): string
    {
        /*
         * The CAMPAIGN'S own label outranks everything, and needs none of the
         * reasoning below.
         *
         * The whole difficulty this method works around is that
         * `site_promotion_emails.unsubscribe_label` belongs to a different
         * stream, so a value there cannot be read as a decision about this one.
         * A label typed into THIS campaign's editor is exactly that decision,
         * so it is taken at face value — including a bare "Unsubscribe", which
         * here really does mean the operator chose those words.
         */
        $ownLabel = trim((string) $template->unsubscribe_label);

        if ($ownLabel !== '') {
            return $ownLabel;
        }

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

    /**
     * The footer's navigation row, with placeholders resolved in both halves.
     *
     * Same contract as {@see terms()}: an entry missing either half is dropped
     * rather than rendered as a link with no words or words with no link.
     *
     * @param  callable(?string): string  $replace
     * @return list<array{label: string, url: string}>
     */
    private static function footerLinks(BonusTemplate $template, callable $replace): array
    {
        $links = [];

        foreach ($template->footer_links ?? [] as $link) {
            $label = $replace(is_array($link) ? ($link['label'] ?? null) : null);
            $url = $replace(is_array($link) ? ($link['url'] ?? null) : null);

            if (trim($label) !== '' && trim($url) !== '') {
                $links[] = ['label' => trim($label), 'url' => trim($url)];
            }
        }

        return $links;
    }

    /** Escape, then convert the house `**bold**` syntax, then keep paragraphs. */
    private static function richToHtml(string $value): string
    {
        $escaped = e($value);
        $bolded = (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $escaped);

        return nl2br($bolded);
    }
}
