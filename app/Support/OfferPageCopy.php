<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Casino;
use App\Models\OfferPageText;
use App\Models\Site;
use App\Models\SpecialOffer;

/**
 * THE catalogue of editable strings on a site, and the one place they are
 * resolved.
 *
 * It started as the special-offer page alone, which is what the class is still
 * named after, and now covers three surfaces that are edited on one screen:
 *
 *   one offer's page   keyed by (site, casino) — see {@see forOffer()}
 *   the offers listing keyed by site           — see {@see forListing()}
 *   the site chrome    keyed by site           — see {@see forChrome()}
 *
 * the chrome being the header, the newsletter bar and the footer, which wrap
 * every page on the site rather than belonging to any one of them.
 *
 * ── The rule that governs everything here ───────────────────────────────────
 *
 * A key is published ONLY when somebody actually overrode it. Not resolved to
 * a default and published — OMITTED. Every site in the network ships its own
 * wording in its own `copy.ts` and `page.tsx`, and those sentences differ on
 * purpose: one says "View offer →", another "See the bonus"; one footer reads
 * "Explore", another "// explore". They are separate domains serving the same
 * catalogue, and identical wording is what gets all but one of them suppressed
 * as duplicate content. If this class published a canonical default for an
 * untouched key, every site would be flattened onto one voice the moment the
 * feature shipped, which is the opposite of "leave it empty to keep what the
 * page says now".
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
 *   {bonuses}     the offer's WHOLE bonus sentence, e.g. "100 Free Spins for
 *                 Registration" — the headline above is its first clause
 *   {min_deposit} the stated minimum deposit
 *   {bonus_type}  the bonus category, e.g. "Free Spins"; "offers" when absent
 *   {expires_at}  the offer's stated end date, or '' when it has none
 *   {site}        this site's name
 *   {year}        NOT substituted here — the page does it, so an hour of cache
 *                 cannot print last year into the first hour of January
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

        /*
         * The TICKED LINE under the artwork, confirming what the button above
         * it promised. It prints the offer's own `bonuses` sentence — an
         * editor's words, never a claim the page composes — so an override
         * here replaces that sentence on this page alone; the offer's own
         * field, and every card that reads it, are untouched.
         *
         * It renders on the six sites carrying the CENTRED offer layout
         * (baccardrooms, sevenstarslots, nongambles, viglinksi, netbetus,
         * fsozbet) and nowhere else — the same bargain `sticky_cta` makes on
         * the sites that have no sticky bar.
         *
         * `{bonuses}` is the WHOLE sentence; `{bonus}` is the short headline
         * the claim button carries. They differ on purpose: "100 Free Spins
         * for Registration" is the first, "100 Free Spins" the second.
         *
         * Left empty the page prints `bonuses` as it always has, and an offer
         * with neither prints no line at all.
         */
        'bonus_line' => [
            'group' => 'Breadcrumb & hero',
            'label' => 'Ticked line under the artwork (the centred offer layout only)',
            'default' => '{bonuses}',
            'tokens' => ['{bonuses}', '{bonus}', '{casino}'],
            'multiline' => true,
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

        // ── The Key terms table's row labels ────────────────────────────────
        //
        // These four sit in BonusTerms, NOT on the page itself: the component
        // renders one row per term the offer actually states, so a label with
        // no value never appears. They are offer scope, not site scope — a
        // casino that calls its wagering "playthrough" can say so for its own
        // offers without renaming the row for every other operator.
        'terms_label_wagering' => [
            'group' => 'Key terms table',
            'label' => 'Row label — wagering requirement',
            'default' => 'Wagering',
            'tokens' => [],
            'multiline' => false,
        ],
        'terms_label_min_deposit' => [
            'group' => 'Key terms table',
            'label' => 'Row label — minimum deposit',
            'default' => 'Min deposit',
            'tokens' => [],
            'multiline' => false,
        ],
        'terms_label_max_cashout' => [
            'group' => 'Key terms table',
            'label' => 'Row label — maximum cashout',
            'default' => 'Max cashout',
            'tokens' => [],
            'multiline' => false,
        ],
        'terms_label_bonus_code' => [
            'group' => 'Key terms table',
            'label' => 'Row label — bonus code',
            'default' => 'Bonus code',
            'tokens' => [],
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

        // ── The closing disclosure on an OFFER page ─────────────────────────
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
            'group' => 'Offer page footer',
            'label' => 'Closing 18+ line (replaces the whole line, bold lead included)',
            'default' => '18+ only. Gambling can be addictive — set limits and stop when it stops being fun. {site} earns a commission if you sign up through our links.',
            'tokens' => ['{site}', '{casino}'],
            'multiline' => true,
        ],

        /*
         * ────────────────────────────────────────────────────────────────────
         * EVERYTHING BELOW THIS LINE IS SITE SCOPE ONLY.
         * ────────────────────────────────────────────────────────────────────
         *
         * The keys above describe ONE offer, so "BitStarz's wording" means
         * something for them. The keys below describe the listing page and the
         * header, newsletter bar and footer that wrap EVERY page on the site —
         * surfaces that show many casinos at once, or no casino at all. A
         * casino-scoped row for any of them would be wording that no page could
         * ever read, so {@see SITE_ONLY_KEYS} and UpdateOfferPageCopyRequest
         * refuse it with a 422 rather than storing it quietly.
         */

        // ── The /special-offers LISTING page ────────────────────────────────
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

        // ── The header, on every page ───────────────────────────────────────
        /*
         * Six of the sites draw a logo with no second line at all, and on
         * those this field simply does nothing. That is the same bargain the
         * rest of the catalogue already makes — `sticky_cta` does nothing on
         * the sites with no sticky bar — and the alternative, a per-site
         * catalogue, would mean the admin had to know each site's markup.
         */
        'logo_tagline' => [
            'group' => 'Header & navigation',
            'label' => 'Line under the logo (sites whose logo has no second line ignore this)',
            'default' => 'Casino rankings & bonuses',
            'tokens' => ['{site}'],
            'multiline' => false,
        ],
        /*
         * The three menu items, by their DESTINATION rather than their words.
         *
         * `nav_offers` is "Bonuses" on most sites and "Special Offers" on
         * winpalack, because the pages behind them are not quite the same
         * thing. Keying on the label would make the override stop matching the
         * day somebody edits copy.ts; keying on /special-offers cannot.
         */
        'nav_casinos' => [
            'group' => 'Header & navigation',
            'label' => 'Menu item — Casinos',
            'default' => 'Casinos',
            'tokens' => [],
            'multiline' => false,
        ],
        'nav_offers' => [
            'group' => 'Header & navigation',
            'label' => 'Menu item — the offers page (hidden while the site has no offers)',
            'default' => 'Bonuses',
            'tokens' => [],
            'multiline' => false,
        ],
        'nav_categories' => [
            'group' => 'Header & navigation',
            'label' => 'Menu item — Categories',
            'default' => 'Categories',
            'tokens' => [],
            'multiline' => false,
        ],
        'nav_all_casinos' => [
            'group' => 'Header & navigation',
            'label' => 'First row of the Casinos dropdown',
            'default' => 'All Casinos',
            'tokens' => [],
            'multiline' => false,
        ],
        'nav_all_offers' => [
            'group' => 'Header & navigation',
            'label' => 'First row of the offers dropdown',
            'default' => 'All Offers',
            'tokens' => [],
            'multiline' => false,
        ],

        // ── The newsletter bar ──────────────────────────────────────────────
        'newsletter_title' => [
            'group' => 'Newsletter bar',
            'label' => 'Heading',
            'default' => 'Get the best bonuses first.',
            'tokens' => ['{site}'],
            'multiline' => false,
        ],
        'newsletter_subtitle' => [
            'group' => 'Newsletter bar',
            'label' => 'Line under the heading',
            'default' => 'New offers and changed terms, once a week.',
            'tokens' => ['{site}'],
            'multiline' => true,
        ],
        'newsletter_placeholder' => [
            'group' => 'Newsletter bar',
            'label' => 'Placeholder inside the email field',
            'default' => 'your@email.com',
            'tokens' => [],
            'multiline' => false,
        ],
        /*
         * The field's ACCESSIBLE NAME, which is not the placeholder above it.
         * A placeholder disappears on the first keystroke, so this is the only
         * name the field has once somebody starts typing. Leaving it empty here
         * keeps the site's own, which is never blank — an unnamed input is a
         * WCAG failure, so this override replaces a name, it cannot remove one.
         */
        'newsletter_email_label' => [
            'group' => 'Newsletter bar',
            'label' => 'Accessible name of the email field (screen readers)',
            'default' => 'Email address',
            'tokens' => [],
            'multiline' => false,
        ],
        'newsletter_button' => [
            'group' => 'Newsletter bar',
            'label' => 'Button',
            'default' => 'Subscribe',
            'tokens' => [],
            'multiline' => false,
        ],
        'newsletter_checking' => [
            'group' => 'Newsletter bar',
            'label' => 'Button while the address is being checked',
            'default' => 'Checking…',
            'tokens' => [],
            'multiline' => false,
        ],
        /*
         * The two success messages are NOT interchangeable, and the difference
         * is not cosmetic. This is a double opt-in list: when the site is
         * sending, an unconfirmed subscriber never hears from it again, so the
         * message has to send people to their inbox — and to spam, which is
         * where a first message from a new sender usually lands. When the
         * site's sending is switched off in the admin, no mail is coming at
         * all, and promising an inbox is worse than collecting nothing.
         */
        'newsletter_success' => [
            'group' => 'Newsletter bar',
            'label' => 'After signing up — when a confirmation email is on its way',
            'default' => 'Nearly there — check your inbox and confirm your address to finish. If nothing arrives, it may be sitting in spam or junk.',
            'tokens' => ['{site}'],
            'multiline' => true,
        ],
        'newsletter_success_no_email' => [
            'group' => 'Newsletter bar',
            'label' => 'After signing up — when this site sends no confirmation email',
            'default' => 'You are on the list. We are not sending confirmation emails from this site at the moment.',
            'tokens' => ['{site}'],
            'multiline' => true,
        ],
        'newsletter_error' => [
            'group' => 'Newsletter bar',
            'label' => 'When the sign-up fails',
            'default' => 'That did not send. Please try again.',
            'tokens' => [],
            'multiline' => true,
        ],

        // ── The footer, on every page ───────────────────────────────────────
        'footer_tagline' => [
            'group' => 'Site footer',
            'label' => 'Blurb under the logo',
            'default' => 'Independent casino rankings. We may earn a commission from links on this site; it never changes a placement.',
            'tokens' => ['{site}'],
            'multiline' => true,
        ],
        'footer_follow_us' => [
            'group' => 'Site footer',
            'label' => 'Heading over the social icons (hidden while the site has no social links)',
            'default' => 'Follow us',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_explore_heading' => [
            'group' => 'Site footer',
            'label' => 'Link column heading — Explore',
            'default' => 'Explore',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_legal_heading' => [
            'group' => 'Site footer',
            'label' => 'Link column heading — Legal',
            'default' => 'Legal',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_policies_heading' => [
            'group' => 'Site footer',
            'label' => 'Link column heading — Policies',
            'default' => 'Policies',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_cookie_settings' => [
            'group' => 'Site footer',
            'label' => 'Cookie settings link (reopens the consent banner)',
            'default' => 'Cookie Settings',
            'tokens' => [],
            'multiline' => false,
        ],
        /*
         * The 18+ panel, split in two because the markup is: a bold lead and
         * then the sentence, in separate elements on every site. That is the
         * opposite call to `footer_note` above, and the reason is the same one
         * — follow the markup. Here the two parts ARE two elements, so two
         * keys let an operator change the lead without rewriting the sentence.
         */
        'footer_responsibly_lead' => [
            'group' => 'Site footer',
            'label' => '18+ panel — the bold lead',
            'default' => 'Gamble responsibly.',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_disclaimer' => [
            'group' => 'Site footer',
            'label' => '18+ panel — the sentence after it',
            'default' => 'Gambling is for adults aged 18 or over and carries real financial risk. Set deposit limits, never chase losses, and only stake what you can afford to lose.',
            'tokens' => ['{site}'],
            'multiline' => true,
        ],
        /*
         * {year} is the ONE token this class does not substitute — the page
         * does, at render. A response is cached for an hour, so a server-side
         * year would go on printing the old one into the first hour of every
         * January. The page already knows the date it is rendering on.
         */
        'footer_copyright' => [
            'group' => 'Site footer',
            'label' => 'Copyright line',
            'default' => '© {year} {site}. All rights reserved.',
            'tokens' => ['{year}', '{site}'],
            'multiline' => false,
        ],
        /*
         * A REGISTERED POSTAL ADDRESS, not a slogan. Mailbox providers and the
         * gambling affiliate compliance checks both look for one, and it has to
         * match the address the email templates use. Left empty, the footer
         * omits the whole <address> element rather than printing a blank one.
         */
        'footer_postal_address' => [
            'group' => 'Site footer',
            'label' => 'Registered postal address, beside the copyright',
            'default' => '',
            'tokens' => [],
            'multiline' => false,
        ],

        // ── The footer's LINK LABELS ────────────────────────────────────────
        //
        // The eleven standard pages are listed in each site's
        // constants/legalPages.ts, which is a BUILD-TIME file — renaming a link
        // meant a deploy. These rename the link only; the page's own title and
        // its URL are unaffected, so an existing link never breaks.
        'footer_age_badge' => [
            'group' => 'Footer links',
            'label' => 'Age badge beside the responsible-gambling note',
            'default' => '18+',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_about' => [
            'group' => 'Footer links',
            'label' => 'Link label — About',
            'default' => 'About',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_contact' => [
            'group' => 'Footer links',
            'label' => 'Link label — Contact',
            'default' => 'Contact',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_privacy_policy' => [
            'group' => 'Footer links',
            'label' => 'Link label — Privacy policy',
            'default' => 'Privacy Policy',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_terms' => [
            'group' => 'Footer links',
            'label' => 'Link label — Terms',
            'default' => 'Terms',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_cookie_policy' => [
            'group' => 'Footer links',
            'label' => 'Link label — Cookie policy',
            'default' => 'Cookie Policy',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_disclaimer' => [
            'group' => 'Footer links',
            'label' => 'Link label — Disclaimer',
            'default' => 'Disclaimer',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_responsible_gambling' => [
            'group' => 'Footer links',
            'label' => 'Link label — Responsible gambling',
            'default' => 'Responsible Gambling',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_affiliate_disclosure' => [
            'group' => 'Footer links',
            'label' => 'Link label — Affiliate disclosure',
            'default' => 'Affiliate Disclosure',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_aml_policy' => [
            'group' => 'Footer links',
            'label' => 'Link label — AML policy',
            'default' => 'AML Policy',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_kyc_policy' => [
            'group' => 'Footer links',
            'label' => 'Link label — KYC policy',
            'default' => 'KYC Policy',
            'tokens' => [],
            'multiline' => false,
        ],
        'footer_link_editorial_policy' => [
            'group' => 'Footer links',
            'label' => 'Link label — Editorial policy',
            'default' => 'Editorial Policy',
            'tokens' => [],
            'multiline' => false,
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

    /**
     * Keys that belong to the SITE CHROME — the header, the newsletter bar and
     * the footer, which wrap every page rather than describing one offer.
     *
     * Site-scoped for the same reason as {@see LISTING_KEYS}: the footer under
     * a BitStarz offer is the same footer as the one under a Winbolt offer and
     * the one on the home page, so a casino-scoped row here could only ever be
     * wording that never renders.
     *
     * @var list<string>
     */
    public const array CHROME_KEYS = [
        'logo_tagline',
        'nav_casinos',
        'nav_offers',
        'nav_categories',
        'nav_all_casinos',
        'nav_all_offers',
        'newsletter_title',
        'newsletter_subtitle',
        'newsletter_placeholder',
        'newsletter_email_label',
        'newsletter_button',
        'newsletter_checking',
        'newsletter_success',
        'newsletter_success_no_email',
        'newsletter_error',
        'footer_tagline',
        'footer_follow_us',
        'footer_explore_heading',
        'footer_legal_heading',
        'footer_policies_heading',
        'footer_cookie_settings',
        'footer_responsibly_lead',
        'footer_disclaimer',
        'footer_copyright',
        'footer_postal_address',
        'footer_age_badge',
        'footer_link_about',
        'footer_link_contact',
        'footer_link_privacy_policy',
        'footer_link_terms',
        'footer_link_cookie_policy',
        'footer_link_disclaimer',
        'footer_link_responsible_gambling',
        'footer_link_affiliate_disclosure',
        'footer_link_aml_policy',
        'footer_link_kyc_policy',
        'footer_link_editorial_policy',
    ];

    /**
     * Every key that may only be stored against the site, never against one
     * casino. The Form Request refuses the rest of the combination with a 422,
     * {@see forOffer()} strips them, and the admin screen hides them under a
     * casino scope so the 422 is a backstop rather than something an operator
     * ever meets.
     *
     * @var list<string>
     */
    public const array SITE_ONLY_KEYS = [...self::LISTING_KEYS, ...self::CHROME_KEYS];

    public static function isListingKey(string $key): bool
    {
        return in_array($key, self::LISTING_KEYS, true);
    }

    public static function isChromeKey(string $key): bool
    {
        return in_array($key, self::CHROME_KEYS, true);
    }

    public static function isSiteOnlyKey(string $key): bool
    {
        return in_array($key, self::SITE_ONLY_KEYS, true);
    }

    /**
     * What the header, newsletter bar and footer publish: the chrome keys
     * somebody overrode on this site, with `{site}` substituted.
     *
     * Same contract as everything else here — an untouched key is ABSENT and
     * the layout keeps its own wording. `{year}` is deliberately left standing
     * for the page to replace; see the note on `footer_copyright`.
     *
     * `footer_postal_address` is the one key an operator may want to set to
     * NOTHING, because a site with no registered address must print no
     * <address> element at all. A blank value deletes the row everywhere else
     * in this feature, which would mean "keep the site's own" — so a site that
     * has an address compiled into copy.ts cannot be talked out of it here.
     * That is a limit worth knowing, not a bug to route around: the address in
     * copy.ts is the one the email templates use, and silently blanking it on
     * the site alone would put the two out of step.
     *
     * @return array<string, string>
     */
    public static function forChrome(Site $site): array
    {
        $stored = self::stored($site, null);
        $out = [];

        foreach (self::CHROME_KEYS as $key) {
            if (isset($stored[$key])) {
                $out[$key] = strtr($stored[$key], ['{site}' => (string) $site->name]);
            }
        }

        return $out;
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
            '{bonuses}'     => trim((string) $offer->bonuses),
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

        foreach ([...self::INTERNAL_KEYS, ...self::SITE_ONLY_KEYS] as $key) {
            // The site-only keys belong to the listing page or to the chrome
            // around every page; publishing them in ONE offer's payload would
            // invite that page to render the wrong one.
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
