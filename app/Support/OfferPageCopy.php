<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Casino;
use App\Models\OfferPageText;
use App\Models\Site;
use App\Models\SpecialOffer;

/**
 * THE catalogue of editable strings on a special-offer page, and the one place
 * they are resolved.
 *
 * ── The rule that governs everything here ───────────────────────────────────
 *
 * A key is published ONLY when somebody actually overrode it. Not resolved to
 * a default and published — OMITTED. Each of the 14 sites that render this
 * page ships its own wording in its own `page.tsx`, and those sentences differ:
 * one says "View offer →", another "See the bonus". If this class published a
 * canonical default for an untouched key, every site would be flattened onto
 * one voice the moment the feature shipped, which is the opposite of "leave it
 * empty to keep what the page says now".
 *
 * So the page does `copy.about_heading ?? 'About this offer'`, and the fallback
 * in that `??` is the site's own text. {@see DEFAULTS} is the CANONICAL
 * wording, shown in the admin as a hint — "roughly what a page says here" —
 * never as something the API asserts.
 *
 * ── Scope ───────────────────────────────────────────────────────────────────
 *
 * Two levels, resolved per field:
 *
 *   (site, casino) → (site, null) → not published
 *
 * BitStarz on betpulsehq and Winbolt on betpulsehq are different operators
 * with different sign-up flows, so each can carry its own wording while the
 * site-wide row covers everything else. A casino row with eight of nine fields
 * empty inherits those eight from the site, not from nothing.
 *
 * ── Tokens ──────────────────────────────────────────────────────────────────
 *
 *   {casino}      the operator's name, or "the casino"
 *   {code}        the bonus code — only ever in the code-step pair
 *   {bonus}       the bonus headline, e.g. "100 Free Spins"
 *   {min_deposit} the stated minimum deposit
 *   {bonus_type}  the bonus category, e.g. "Free Spins"; "offers" when absent
 *   {expires_at}  the offer's stated end date, or '' when it has none
 *   {site}        this site's name
 *
 * An unknown token is left alone rather than stripped: an operator who types
 * "{bonuses}" should see their own text and notice, not watch a word vanish.
 */
final class OfferPageCopy
{
    /** What {casino} becomes when the offer carries no casino. */
    public const string CASINO_FALLBACK = 'the casino';

    /** What {bonus_type} becomes when the offer is in no bonus category. */
    public const string BONUS_TYPE_FALLBACK = 'offers';

    /**
     * A claim label longer than this wraps to two lines inside the button, so
     * the bonus headline is used only while it fits. Mirrors the sites, which
     * made the same judgement before this moved server-side.
     */
    private const int CLAIM_LABEL_LIMIT = 28;

    /**
     * Every key, in the order the admin screen prints them.
     *
     * `group` is the card it sits under; `label` names it for an operator, not
     * for a developer; `tokens` is what the help text offers; `multiline`
     * picks a textarea over an input.
     *
     * @var array<string, array{group: string, label: string, default: string, tokens: list<string>, multiline: bool}>
     */
    public const array CATALOGUE = [
        // ── The claim button and the line under it ──────────────────────────
        'sticky_cta' => [
            'group' => 'Buttons',
            'label' => 'Sticky bar button',
            'default' => 'Claim now',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],
        'claim_cta' => [
            'group' => 'Buttons',
            'label' => 'Main claim button (when the bonus headline fits)',
            'default' => 'Claim {bonus}',
            'tokens' => ['{bonus}', '{casino}'],
            'multiline' => false,
        ],
        'claim_cta_fallback' => [
            'group' => 'Buttons',
            'label' => 'Main claim button (when it does not)',
            'default' => 'Claim at {casino}',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],
        'microcopy_deposit' => [
            'group' => 'Buttons',
            'label' => 'Under the button — deposit clause (dropped when the offer states none)',
            'default' => 'Min deposit {min_deposit}',
            'tokens' => ['{min_deposit}'],
            'multiline' => false,
        ],
        'microcopy_tail' => [
            'group' => 'Buttons',
            'label' => 'Under the button — the rest',
            'default' => 'T&Cs apply · 18+',
            'tokens' => [],
            'multiline' => false,
        ],

        // ── "Claim it in 3 steps" ───────────────────────────────────────────
        'claim_heading' => [
            'group' => 'Claim steps',
            'label' => 'Section heading',
            'default' => 'Claim it in 3 steps',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],
        'step_one_title' => [
            'group' => 'Claim steps',
            'label' => 'Step 1 — title',
            'default' => 'Open {casino}',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],
        'step_one_body' => [
            'group' => 'Claim steps',
            'label' => 'Step 1 — body',
            'default' => 'Use the button above, so the offer is tied to the account you create.',
            'tokens' => ['{casino}'],
            'multiline' => true,
        ],
        'step_two_title' => [
            'group' => 'Claim steps',
            'label' => 'Step 2 — title',
            'default' => 'Register and verify your email',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],
        'step_two_body' => [
            'group' => 'Claim steps',
            'label' => 'Step 2 — body',
            'default' => 'The casino confirms the address before it credits anything.',
            'tokens' => ['{casino}'],
            'multiline' => true,
        ],
        'step_three_title' => [
            'group' => 'Claim steps',
            'label' => 'Step 3 — title (offers with no bonus code)',
            'default' => 'Claim it in your account',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],
        'step_three_body' => [
            'group' => 'Claim steps',
            'label' => 'Step 3 — body (offers with no bonus code)',
            'default' => 'The bonus appears in your account once the casino has approved the claim.',
            'tokens' => ['{casino}'],
            'multiline' => true,
        ],
        'code_step_title' => [
            'group' => 'Claim steps',
            'label' => 'Step 3 — title (offers that have a bonus code)',
            'default' => 'Enter the code {code}',
            'tokens' => ['{code}', '{casino}'],
            'multiline' => false,
        ],
        'code_step_body' => [
            'group' => 'Claim steps',
            'label' => 'Step 3 — body (offers that have a bonus code)',
            'default' => 'Add it where the casino asks for a bonus code, before you finish the claim.',
            'tokens' => ['{code}', '{casino}'],
            'multiline' => true,
        ],

        // ── The page's own furniture ────────────────────────────────────────
        'breadcrumb_home' => [
            'group' => 'Breadcrumb & hero',
            'label' => 'Breadcrumb — first crumb',
            'default' => 'Home',
            'tokens' => [],
            'multiline' => false,
        ],
        'breadcrumb_offers' => [
            'group' => 'Breadcrumb & hero',
            'label' => 'Breadcrumb — second crumb',
            'default' => 'Special Offers',
            'tokens' => [],
            'multiline' => false,
        ],
        'hero_offer_by' => [
            'group' => 'Breadcrumb & hero',
            'label' => 'Beside the rating — "Offer by" label',
            'default' => 'Offer by',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],
        /*
         * The expired notice, as ONE sentence — the same trade as footer_note.
         *
         * The page builds it from three parts around a <time> element, and the
         * date clause disappears on an offer with no stated end. An override
         * replaces the whole sentence, so {expires_at} is empty rather than
         * absent when there is no date: an operator writing "Ended {expires_at}"
         * is choosing that, and half a sentence is not something this can fix
         * for them.
         */
        'expired_note' => [
            'group' => 'Breadcrumb & hero',
            'label' => 'Expired offer — the notice (replaces the whole sentence)',
            'default' => 'This offer ended on {expires_at}. It is no longer available to claim.',
            'tokens' => ['{expires_at}', '{casino}'],
            'multiline' => true,
        ],
        'expired_link' => [
            'group' => 'Breadcrumb & hero',
            'label' => 'Expired offer — link back to the listing',
            'default' => 'See current offers',
            'tokens' => [],
            'multiline' => false,
        ],
        'no_link_note' => [
            'group' => 'Breadcrumb & hero',
            'label' => 'Offer with no affiliate link — the note in its place',
            'default' => 'This offer has no link at the moment.',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],

        // ── Section headings and links down the page ────────────────────────
        'terms_heading' => [
            'group' => 'Sections',
            'label' => 'Key terms — heading',
            'default' => 'Key terms',
            'tokens' => [],
            'multiline' => false,
        ],
        'terms_offer_by' => [
            'group' => 'Sections',
            'label' => 'Key terms — "Offer by" row label',
            'default' => 'Offer by',
            'tokens' => [],
            'multiline' => false,
        ],
        'about_heading' => [
            'group' => 'Sections',
            'label' => 'Offer description — heading',
            'default' => 'About this offer',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],
        'review_link' => [
            'group' => 'Sections',
            'label' => 'Link to the casino review',
            'default' => 'Read the full {casino} review',
            'tokens' => ['{casino}'],
            'multiline' => false,
        ],

        // ── "More offers" ───────────────────────────────────────────────────
        'more_heading' => [
            'group' => 'More offers',
            'label' => 'Section heading',
            'default' => 'More {bonus_type}',
            'tokens' => ['{bonus_type}'],
            'multiline' => false,
        ],
        'more_show_all' => [
            'group' => 'More offers',
            'label' => 'Link beside the heading',
            'default' => 'Show all →',
            'tokens' => ['{bonus_type}'],
            'multiline' => false,
        ],
        'more_card_cta' => [
            'group' => 'More offers',
            'label' => 'Call to action on each card',
            'default' => 'View offer →',
            'tokens' => [],
            'multiline' => false,
        ],

        // ── The closing disclosure ──────────────────────────────────────────
        // ── The /special-offers LISTING page ────────────────────────────────
        //
        // SITE SCOPE ONLY. The listing shows many casinos' offers at once, so
        // "BitStarz's wording" has no meaning there — a casino row for one of
        // these keys would be wording no page could ever read. See
        // LISTING_KEYS and the Form Request, which refuse it.
        'listing_title' => [
            'group' => 'Offers listing page',
            'label' => 'Page heading (H1)',
            'default' => 'Special Offers',
            'tokens' => ['{site}'],
            'multiline' => false,
        ],
        'listing_intro' => [
            'group' => 'Offers listing page',
            'label' => 'Line under the heading',
            'default' => 'Every bonus currently running, in one place.',
            'tokens' => ['{site}'],
            'multiline' => true,
        ],
        'listing_empty' => [
            'group' => 'Offers listing page',
            'label' => 'Shown when there are no offers',
            'default' => 'No offers at the moment. Please check back soon.',
            'tokens' => ['{site}'],
            'multiline' => true,
        ],

        /*
         * ONE key for the whole closing line, not a bold lead plus a body.
         *
         * The line is markup on every site — a bold "18+ only." followed by
         * prose that interpolates the site's own name — and the parts differ
         * per site. Splitting it would mean an override of the second half
         * rendering beside a first half it was not written against. Setting
         * this REPLACES the entire line, bold lead included, which the label
         * says out loud; leaving it empty keeps the page's own markup exactly
         * as it is.
         */
        'footer_note' => [
            'group' => 'Footer',
            'label' => 'Closing 18+ line (replaces the whole line, bold lead included)',
            'default' => '18+ only. Gambling can be addictive — set limits and stop when it stops being fun. {site} earns a commission if you sign up through our links.',
            'tokens' => ['{site}', '{casino}'],
            'multiline' => true,
        ],
    ];

    /**
     * Keys the PUBLIC payload never carries under their own name.
     *
     * Both are alternates: the resolver picks one of each pair and publishes it
     * as the key the page reads. Publishing the loser too would invite a page
     * to render the wrong one.
     *
     * @var list<string>
     */
    private const array INTERNAL_KEYS = ['code_step_title', 'code_step_body', 'claim_cta_fallback'];

    /**
     * Keys that belong to the LISTING page rather than to one offer.
     *
     * They are site-scoped only. The listing shows many casinos at once, so a
     * casino-scoped row for one of these would be wording nothing can read —
     * UpdateOfferPageCopyRequest rejects it rather than storing it quietly.
     *
     * @var list<string>
     */
    public const array LISTING_KEYS = ['listing_title', 'listing_intro', 'listing_empty'];

    public static function isListingKey(string $key): bool
    {
        return in_array($key, self::LISTING_KEYS, true);
    }

    /**
     * What the /special-offers listing publishes: the listing keys somebody
     * overrode on this site, with `{site}` substituted.
     *
     * Same contract as {@see forOffer()} — an untouched key is ABSENT, and the
     * page falls back to its own heading. Site scope only; a casino's rows are
     * never consulted here, because the listing is not about one casino.
     *
     * @return array<string, string>
     */
    public static function forListing(Site $site): array
    {
        $stored = self::stored($site, null);
        $out = [];

        foreach (self::LISTING_KEYS as $key) {
            if (isset($stored[$key])) {
                $out[$key] = strtr($stored[$key], ['{site}' => (string) $site->name]);
            }
        }

        return $out;
    }

    /** The canonical wording, for the admin's hint text. @return array<string, string> */
    public static function defaults(): array
    {
        return array_map(static fn (array $spec): string => $spec['default'], self::CATALOGUE);
    }

    public static function isKey(string $key): bool
    {
        return isset(self::CATALOGUE[$key]);
    }

    /**
     * The overrides stored for one scope exactly — NOT inherited.
     *
     * The admin form binds to this: it must show what this scope itself
     * stored, or an operator opening a casino would see the site's wording
     * filled in as if they had typed it, and saving would copy all of it down.
     *
     * @return array<string, string>
     */
    public static function stored(Site $site, ?Casino $casino): array
    {
        return OfferPageText::query()
            ->where('site_id', $site->getKey())
            ->when(
                $casino === null,
                static fn ($q) => $q->whereNull('casino_id'),
                static fn ($q) => $q->where('casino_id', $casino?->getKey()),
            )
            ->pluck('value', 'key')
            ->filter(static fn ($v, $k): bool => self::isKey((string) $k))
            ->all();
    }

    /**
     * The overrides in force for a casino on a site: its own, over the site's.
     *
     * @return array<string, string>
     */
    public static function effective(Site $site, ?Casino $casino): array
    {
        $siteWide = self::stored($site, null);

        if ($casino === null) {
            return $siteWide;
        }

        return self::stored($site, $casino) + $siteWide;
    }

    /**
     * What one offer's page publishes: the keys somebody overrode, resolved.
     *
     * KEYS WITH NO OVERRIDE ARE ABSENT, which is what lets each site keep its
     * own wording — see the class docblock. The two alternating pairs are
     * collapsed here, so the page never has to know a `code_step_*` exists:
     *
     *   step_three_*  ← the code pair when this offer carries a bonus code
     *   claim_cta     ← the fallback label when the bonus headline is too long
     *
     * and each is published only when the variant that WON was itself
     * overridden; otherwise the page falls back to its own text, as it must.
     *
     * @return array<string, string>
     */
    public static function forOffer(Site $site, SpecialOffer $offer): array
    {
        $overrides = self::effective($site, $offer->casino);

        if ($overrides === []) {
            return [];
        }

        $code = trim((string) $offer->bonus_code);
        $casinoName = trim((string) $offer->casino?->name);

        $tokens = [
            '{casino}'      => $casinoName !== '' ? $casinoName : self::CASINO_FALLBACK,
            '{code}'        => $code,
            '{bonus}'       => self::bonusHeadline($offer),
            '{min_deposit}' => trim((string) $offer->min_deposit),
            '{bonus_type}'  => trim((string) $offer->bonusCategory?->name) ?: self::BONUS_TYPE_FALLBACK,
            '{expires_at}'  => (string) $offer->expires_at?->toDateString(),
            '{site}'        => (string) $site->name,
        ];

        // ── Collapse the alternates ─────────────────────────────────────────
        if ($code !== '') {
            foreach (['title', 'body'] as $part) {
                unset($overrides['step_three_'.$part]);

                if (isset($overrides['code_step_'.$part])) {
                    $overrides['step_three_'.$part] = $overrides['code_step_'.$part];
                }
            }
        }

        if ($tokens['{bonus}'] === '') {
            unset($overrides['claim_cta']);

            if (isset($overrides['claim_cta_fallback'])) {
                $overrides['claim_cta'] = $overrides['claim_cta_fallback'];
            }
        }

        foreach ([...self::INTERNAL_KEYS, ...self::LISTING_KEYS] as $key) {
            // The listing keys belong to a different page; publishing them in
            // an offer's payload would invite a page to render the wrong one.
            unset($overrides[$key]);
        }

        return array_map(static fn (string $text): string => strtr($text, $tokens), $overrides);
    }

    /**
     * The bonus headline a claim button can carry, or '' when there is none.
     *
     * `bonuses` is a sentence an editor wrote, not a field with a shape, so
     * this takes its first clause and drops the CONDITION that usually follows
     * ("for Registration", "on your first deposit") — that part is what pushed
     * the button onto two lines. Anything still too long is no headline at all,
     * and the caller swaps in the fallback label.
     */
    private static function bonusHeadline(SpecialOffer $offer): string
    {
        $first = preg_split('/[.·|]/', (string) $offer->bonuses)[0] ?? '';
        $headline = trim((string) preg_split('/\s+(?:for|on|upon|after|when|with)\s+/i', $first)[0]);

        return mb_strlen($headline) > 0 && mb_strlen($headline) <= self::CLAIM_LABEL_LIMIT ? $headline : '';
    }
}
