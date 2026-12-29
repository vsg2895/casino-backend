<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\TargetsPromotionRecipients;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * The single global "promotion after verification" template + its settings.
 *
 * Extends {@see SitePromotionEmail} for its lifecycle helpers and type identity
 * (so it still flows through {@see \App\Services\Mail\PromotionMailerFactory} and
 * the credential plumbing unchanged), but it OWNS its design: a richer, light
 * "thanks for subscribing — here's your welcome gift" layout with its own set of
 * editable components (eyebrow label, star-rating highlight box, responsible-
 * gambling notice, footer tagline + navigation links, affiliate disclosure,
 * copyright). It therefore overrides the field set, the colour palette, the
 * defaults and render(), and renders through its own Blade view
 * (`mail.promotion.after-verification`) via {@see \App\Mail\PostVerificationPromotionEmail}.
 *
 * Scope & lifecycle vs the parent:
 *  - ONE row for every site (there is no site_id), fetched via {@see current()};
 *  - it also carries the feature's settings (active, delay_minutes, transport).
 */
class VerificationPromotionEmail extends SitePromotionEmail
{
    // WHO this campaign is aimed at — countries and free spins. Shared verbatim
    // with BonusTemplate, because one selector picks between them and has to
    // ask both the same questions.
    use TargetsPromotionRecipients;

    protected $table = 'verification_promotion_emails';

    /** Upper bound for the delay: 30 days in minutes. See the update request. */
    /**
     * Intro paragraph sizing, in px.
     *
     * Declared here so the Form Request rule, the render fallback and the admin's
     * number input all read ONE source. The range is deliberately narrow: body
     * copy below 12px is unreadable on a phone, and above 32px stops being a
     * paragraph.
     */
    public const int INTRO_TEXT_DEFAULT_SIZE = 16;
    public const int INTRO_TEXT_MIN_SIZE = 12;
    public const int INTRO_TEXT_MAX_SIZE = 32;

    /**
     * Button label sizing, in px — ONE value for BOTH buttons.
     *
     * They already share a fixed width so they read as one repeated call to
     * action; letting their labels differ in size would undo that. Same
     * single-source rule as the intro sizing above: the Form Request rule, the
     * render fallback and the admin's number input all read these.
     *
     * The range is narrower than the intro's: a button label under 12px is hard
     * to hit accurately on a phone, and over 24px starts wrapping inside a
     * 280px-wide pill.
     */
    public const int BUTTON_TEXT_DEFAULT_SIZE = 16;
    public const int BUTTON_TEXT_MIN_SIZE = 12;
    public const int BUTTON_TEXT_MAX_SIZE = 24;

    public const int MAX_DELAY_MINUTES = 43200;

    /**
     * Transports this promotion may be sent with.
     *
     * Its own list rather than {@see EmailSchedule::PROVIDERS} because the two
     * features offer different SendGrid options on purpose:
     *  - here, SendGrid means the .env SENDGRID_API_KEY and needs no stored key;
     *  - a scheduled campaign still selects an admin-managed SendGrid key.
     *
     * PROVIDER_SENDGRID (stored key) is therefore absent here. A row saved with
     * it before this change still SENDS correctly — the factory keeps that
     * provider registered — it simply cannot be chosen again.
     *
     * @var list<string>
     */
    public const array PROVIDERS = [
        EmailSchedule::PROVIDER_SENDGRID_ENV,
        EmailSchedule::PROVIDER_MAILGUN,
        EmailSchedule::PROVIDER_SMTP,
    ];

    /** Body fields that support a light **bold** syntax when rendered to HTML. */
    public const array RICH_FIELDS = [
        'intro_text', 'secondary_text', 'disclaimer_text',
        'responsible_notice_text', 'footer_tagline', 'affiliate_disclosure_text',
    ];

    /**
     * Plain text/URL fields: placeholders are substituted but no markup is
     * allowed (Blade escapes them at render time).
     *
     * @var list<string>
     */
    private const array PLAIN_FIELDS = [
        'from_name', 'from_email', 'subject', 'preheader', 'hero_image_url', 'hero_url',
        'top_button_text', 'top_button_url', 'heading', 'cta_button_text', 'cta_button_url', 'unsubscribe_label',
        'header_brand_text', 'eyebrow_text', 'confirmation_text',
        'highlight_text', 'copyright_text',
        // Footer legal/contact lines
        'reason_text', 'age_disclaimer_text', 'postal_address', 'contact_email',
        'email_preferences_label', 'email_preferences_url',
    ];

    /**
     * Every colour the light layout paints with, and the fallback used when a row
     * predates the column or an unsaved preview omits it. Overrides the parent's
     * dark palette: this template has its own header band, white body card and
     * dark footer, none of which the shared dark design had.
     */
    public const array COLOR_DEFAULTS = [
        'background_color'        => '#f4f5f7', // page canvas around the card
        'body_background_color'   => '#ffffff', // the white content card
        'header_color'            => '#059669', // header brand band
        'heading_color'           => '#111827', // the large title
        'text_color'              => '#374151', // body paragraphs
        'secondary_text_color'    => '#4b5563', // secondary paragraph
        'muted_text_color'        => '#6b7280', // fine print / notice
        'button_color'            => '#059669', // CTA + rating highlight
        'accent_color'            => '#059669', // eyebrow + links + unsubscribe
        'footer_background_color' => '#111827', // dark footer band
        // Raised for readability on the dark footer (was #9ca3af — too faint).
        'footer_text_color'       => '#b8bcba', // footer body copy
        'footer_link_color'       => '#d6dad8', // footer links (incl. unsubscribe)
    ];

    protected $fillable = [
        'from_name',
        'from_email',
        'subject',
        'preheader',
        'hero_image_url',
        'hero_url',
        'top_button_text',
        'top_button_url',
        'heading',
        'intro_text',
        'intro_text_font_size',
        'button_text_font_size',
        'intro_text_background_color',
        'secondary_text',
        'cta_button_text',
        'cta_button_url',
        'disclaimer_text',
        'unsubscribe_label',
        'hidden_blocks',
        // Which site the PREVIEW and test render against. Not ownership — this
        // template is global; see the migration for why the name matters.
        // New design components
        'header_brand_text',
        'eyebrow_text',
        'confirmation_text',
        'highlight_text',
        'offer_terms',
        'responsible_notice_text',
        'footer_tagline',
        'footer_links',
        'affiliate_disclosure_text',
        // Footer legal/contact lines
        'reason_text',
        'age_disclaimer_text',
        'postal_address',
        'contact_email',
        'email_preferences_label',
        'email_preferences_url',
        'copyright_text',
        // Palette
        'background_color',
        'body_background_color',
        'header_color',
        'heading_color',
        'text_color',
        'secondary_text_color',
        'muted_text_color',
        'button_color',
        'accent_color',
        'footer_background_color',
        'footer_text_color',
        'footer_link_color',
        // Settings
        'active',
        'delay_minutes',
        'provider',
        'sendgrid_key_id',
        'mailgun_key_id',

        /*
         * WHAT A LIST NEEDS. This table held exactly one row until 2026-12-28 —
         * see the migration — so none of these existed.
         *
         * `activated_at` is NOT fillable: it is stamped by the controller when a
         * campaign is switched on, and it is the backfill line, so a request
         * that could set it could decide who counts as "already past the delay".
         */
        'name',
        'include_existing',

        /*
         * TARGETING. The countries are a pivot and are synced by the controller;
         * these four are the columns beside it. Spelled identically to
         * `bonus_templates`, on purpose — one selector reads both.
         */
        'default_country',
        'for_free_spin_offer',
        'all_free_spins_types',
        'free_spins_type_id',
    ];

    protected function casts(): array
    {
        return [
            'active'          => 'boolean',
            'delay_minutes'   => 'integer',
            'activated_at'         => 'datetime',
            'include_existing'     => 'boolean',
            'default_country'      => 'boolean',
            'for_free_spin_offer'  => 'boolean',
            'all_free_spins_types' => 'boolean',
            'free_spins_type_id'   => 'integer',
            'intro_text_font_size' => 'integer',
            'button_text_font_size' => 'integer',
            'hidden_blocks'   => 'array',
            'sendgrid_key_id' => 'integer',
            'mailgun_key_id'  => 'integer',
            // Ordered list of {label,url} footer navigation links.
            'footer_links'    => 'array',
            // Ordered list of {label,value} offer "ticket" terms (Wagering, etc.).
            'offer_terms'     => 'array',
        ];
    }

    /**
     * THE DEFAULT ROW — the oldest template, created with defaults if the table
     * is empty.
     *
     * This used to be THE row: the table held exactly one, and `firstOrCreate([])`
     * with no conditions was how every caller reached it. The table became a
     * LIST on 2026-12-28, and this method deliberately survived rather than
     * being replaced, because roughly twenty callers want "a template" rather
     * than "the right template for this person":
     *
     *   the preview and the test-sender   an operator is looking at ONE template
     *                                     and already knows which
     *   the per-site override screens     overrides are global per site, not per
     *                                     template, so they need any template to
     *                                     render against
     *   the branding and colour defaults  identical across templates by design
     *
     * WHO GETS WHICH TEMPLATE is a different question and is NOT answered here.
     * That is the selector's job, over {@see self::scopeActive()} candidates
     * with the same delay. A caller that uses this method to decide a RECIPIENT'S
     * template is a bug — it would quietly send everybody the oldest one.
     *
     * `orderBy('id')` rather than the implicit order: with several rows,
     * "whichever the database felt like" would make a preview show a different
     * campaign on different requests.
     */
    public static function current(): self
    {
        return static::query()->orderBy('id')->first()
            // `fresh()`, because `create()` returns the instance it built from
            // the array it was given — any column whose value came from the
            // DDL's own default is NULL on that object. The one request that
            // cannot simply re-read it later is this one.
            ?? static::query()->create(self::defaults())->fresh();
    }

    /**
     * {@see TargetsPromotionRecipients::countries()} for this section.
     *
     * The table name is stated because it HAS to be: the conventional pivot name
     * for this model is `country_verification_promotion_email`, whose derived
     * foreign-key name is 73 characters and MySQL's limit is 64. The migration
     * explains the whole episode.
     */
    public function countries(): BelongsToMany
    {
        return $this->belongsToMany(
            Country::class,
            'verification_promotion_countries',
            'verification_promotion_email_id',
            'country_id',
        )
            // Ordered as the Countries grid orders them, so two templates with
            // the same set render identically.
            ->orderBy('countries.position')
            ->orderBy('countries.name');
    }

    /**
     * {@see TargetsPromotionRecipients::overlapCandidates()} for this section.
     *
     * Same delay, both switched on, not me — and nothing else. Unlike bonus
     * templates there is no audience and no site scope here: this stream
     * carries ONE brand for every recipient and reaches both populations, so
     * two campaigns with the same delay and the same targeting really are
     * competing for the same people.
     */
    public function overlapCandidates(): Builder
    {
        return static::query()
            ->where('active', true)
            ->where('delay_minutes', $this->delay_minutes)
            ->whereKeyNot($this->getKey())
            ->orderBy('id');
    }

    /**
     * The earliest DUE TIME this campaign will mail, or null for no limit.
     *
     * The twin of {@see \App\BonusTemplates\Models\BonusTemplate::eligibilityFloor()},
     * deliberately identical so the selector has one rule:
     *
     *   include_existing = true   no floor. Everybody whose delay has elapsed is
     *                             eligible, including people who verified years
     *                             ago. This is what the single template did
     *                             before there were many, and it is why the
     *                             migration set the flag on the row that already
     *                             existed — switching the feature on must not
     *                             change who the running campaign mails.
     *
     *   include_existing = false  the floor is `activated_at`. Only people whose
     *                             due time falls at or after the moment this
     *                             campaign was switched on. The default for
     *                             anything NEW, because the brief forbids
     *                             activating a template from mailing the
     *                             historical list.
     *
     * A template that has never been activated has `activated_at = null` with
     * the flag off, which means it has no line yet — the sweep treats that as
     * "nobody is eligible", not as "everybody".
     */
    public function eligibilityFloor(): ?Carbon
    {
        if ($this->include_existing) {
            return null;
        }

        return $this->activated_at;
    }

    /**
     * Campaigns that are switched on — the selector's candidate set.
     *
     * @param  Builder<VerificationPromotionEmail>  $query
     * @return Builder<VerificationPromotionEmail>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /**
     * Starting copy. Deliberately brand-neutral: ONE template serves subscribers
     * from every site, so the wording may not name a specific brand. The runtime
     * {{site_name}} / {{site_url}} placeholders (see the service context) fill in
     * with the FIXED Winpalack branding from config — this one template is
     * single-brand and does not resolve against the subscriber's site.
     * the subscriber's own site, which is what keeps a single template correct
     * for all of them.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $domain = (string) config('services.sendgrid.from_domain', 'example.com');

        return [
            /*
             * The operator's label for the campaign.
             *
             * Here rather than only as a column default, because `current()`
             * returns the instance it created WITHOUT re-reading it — so a
             * column default would leave `name` null in memory on the very
             * first access, which is the one request that cannot refresh.
             * Found by PromotionTargetingAdminTest, 2026-12-28.
             */
            'name'              => 'Default',

            /*
             * THE LIST AND TARGETING DEFAULTS, stated here rather than left to
             * the column defaults — for the reason `name` above is.
             *
             * `current()` returns the instance it just created without
             * re-reading it, and the Store request lays this array under an
             * incoming payload before validating it. In both cases a value that
             * lives only in the DDL is NULL in memory, and `(bool) null` is
             * false — so a brand-new campaign would report itself as neither
             * default-country nor country-targeted, which is the one state the
             * validator exists to refuse.
             *
             * `include_existing` is FALSE here and TRUE on the row the
             * migration backfilled, and that difference is deliberate: anything
             * NEW must have a backfill line or switching it on would mail the
             * historical list, while the campaign that was already running never
             * had one and must not acquire one.
             */
            'include_existing'     => false,
            'default_country'      => true,
            'for_free_spin_offer'  => false,
            'all_free_spins_types' => false,
            'free_spins_type_id'   => null,

            'from_name'         => '{{site_name}}',
            'from_email'        => 'offers@' . $domain,
            'subject'           => 'Your welcome offer at {{site_name}}',
            'preheader'         => 'Your welcome offer is ready — 100 free spins waiting inside.',
            'hero_image_url'    => null,
            'hero_url'          => '{{site_url}}',
            'top_button_text'   => null,
            // Talks to the reader about what they GET, not about the confirmation
            // that already happened (that fact lives in the confirmation strip).
            'heading'           => "Here's the offer we promised",
            'intro_text'        => 'We have lined up a special offer with one of our top-rated partners. Register and verify to claim it — no hassle, no delays.',
            // Concrete facts, not a vague "we reviewed it" claim: a real licence
            // and a real withdrawal time are what a reader actually weighs.
            'secondary_text'    => 'Licensed operator with withdrawals typically cleared within 24 hours and 24/7 support — the full terms are always on the offer page.',
            // Built from the offer variables so it stays specific for every offer:
            // {{bonus_amount}} is the ticket bonus, {{offer_brand}} the brand.
            'cta_button_text'   => 'Claim {{bonus_amount}} at {{offer_brand}}',
            'disclaimer_text'   => 'Wagering requirements and withdrawal caps are stated upfront on the offer page, so nothing surprises you later.',
            'unsubscribe_label' => 'Unsubscribe',

            // New design components
            'header_brand_text'         => '{{site_name}}',
            // Thin green strip at the very top — the confirmation fact, one line.
            'confirmation_text'         => '✓ Your email is confirmed — your welcome offer is unlocked',
            'eyebrow_text'              => 'Exclusive subscriber offer',
            // The "ticket": the bonus amount headline...
            'highlight_text'            => '100 Free Spins',
            // ...and the three terms a subscriber actually checks before clicking.
            'offer_terms'               => [
                ['label' => 'Wagering', 'value' => '40x'],
                ['label' => 'Min deposit', 'value' => 'None'],
                ['label' => 'Offer ends', 'value' => '7 days'],
            ],
            'responsible_notice_text'   => '**18+ · Gamble responsibly.** Gambling should stay entertainment, never a way to make money. Set a limit before you play and walk away when you reach it.',
            // "independent" and "finest" contradict each other — an independent
            // guide does not hand out superlatives, so the superlative is dropped.
            'footer_tagline'            => '{{site_name}} — A curated, independent guide to online casinos and current offers.',
            'footer_links'              => [
                ['label' => 'About', 'url' => '{{site_url}}/about'],
                ['label' => 'Contact', 'url' => '{{site_url}}/contact'],
                ['label' => 'Privacy Policy', 'url' => '{{site_url}}/privacy-policy'],
                ['label' => 'Responsible Gambling', 'url' => '{{site_url}}/responsible-gambling'],
            ],
            'affiliate_disclosure_text' => 'Some links in this email earn us a commission, which never influences a rating.',

            // Reason-for-receipt: reminds the reader they opted in, so they reach
            // for Unsubscribe instead of the Spam button.
            'reason_text'               => "You're getting this because you confirmed your subscription at {{site_domain}}.",
            // The age disclaimer itself — a Responsible Gambling link is NOT a
            // substitute for stating it in the email.
            'age_disclaimer_text'       => '18+ only. Gambling can be addictive — play responsibly.',
            // CAN-SPAM requires a real postal address; Gmail/Outlook weigh it for
            // inbox placement. Replace with the company's registered address.
            'postal_address'            => '123 Example Street, City 00000, Country',
            // A MONITORED mailbox that accepts replies — never no-reply@ / promo@.
            // The config value, via its placeholder — never the literal, so
            // config('promotions.after_verification.contact_email') stays the one
            // place this address is written.
            'contact_email'             => '{{contact_email}}',
            // Lets a reader cut back instead of leaving entirely.
            'email_preferences_label'   => 'Email preferences',
            'email_preferences_url'     => '{{site_url}}/email-preferences',
            // "All rights reserved" is empty text with no legal effect — dropped.
            'copyright_text'            => '© {{year}} {{site_name}}',

            ...self::COLOR_DEFAULTS,

            'active'            => false,
            'delay_minutes'     => 60,
            // The .env SendGrid key — usable with no further configuration.
            'provider'          => EmailSchedule::PROVIDER_SENDGRID_ENV,
        ];
    }

    /**
     * Resolve this template into render-ready values for the Blade view.
     *
     * Placeholders ({{site_name}}, {{site_url}}, {{email}}, {{year}},
     * {{unsubscribe_url}}) are substituted everywhere, PLUS two derived offer
     * variables — {{bonus_amount}} (the ticket bonus) and {{offer_brand}} (the
     * brand) — so labels like the CTA stay specific for every offer. RICH_FIELDS
     * additionally get HTML-escaped and a minimal **bold** → <strong> conversion
     * so admins cannot inject markup. Plain/URL fields are left for Blade to
     * escape. `footer_links` / `offer_terms` return as arrays with placeholders
     * substituted — Blade escapes both when it emits them.
     *
     * @param  array<string, string>  $context
     * @return array<string, mixed>
     */
    /**
     * Every block an admin may hide, keyed by its own field name.
     *
     * THE ONE PLACE a block is declared optional. `hidden_blocks` stores the
     * subset currently switched off; the field's own column always keeps its
     * text, so hiding is reversible and restoring is a toggle, never a retype.
     *
     * Adding another optional block is one entry here plus one guard in the
     * Blade — no migration, no change to the mailable, and the admin form picks
     * it up from the same list.
     *
     * @var list<string>
     */
    public const array OPTIONAL_BLOCKS = [
        'preheader',
        'header_brand_text',
        'confirmation_text',
        'eyebrow_text',
        'heading',
        'intro_text',
        'hero_image_url',
        'hero_url',
        'top_button_text',
        'top_button_url',
        'highlight_text',
        'cta_button_text',
        'cta_button_url',
        'secondary_text',
        'disclaimer_text',
        'responsible_notice_text',
        'footer_tagline',
        // Not a column: the Follow row, filled from the brand site's Social
        // Links (PostVerificationPromotionEmailService::socialLinks()).
        'social_links',
        'affiliate_disclosure_text',
        'reason_text',
        'age_disclaimer_text',
        'postal_address',
        'contact_email',
        'email_preferences_label',
        'email_preferences_url',
        'copyright_text',
    ];

    /**
     * Visibility flag per optional block, for the Blade layout.
     *
     * Everything not explicitly hidden is visible, which is what makes this safe
     * to deploy: an existing row has no `hidden_blocks` at all and therefore
     * renders exactly as it does today. The same default covers the live preview,
     * which builds an UNSAVED model where the attribute is simply absent.
     *
     * Unknown keys in the stored list are ignored rather than trusted, so a key
     * left behind by a renamed field can never blank out a block that still exists.
     *
     * @return array<string, bool>
     */
    public function visibleBlocks(): array
    {
        $hidden = array_flip(array_filter(
            (array) ($this->hidden_blocks ?? []),
            static fn (mixed $key): bool => is_string($key),
        ));

        $flags = [];

        foreach (self::OPTIONAL_BLOCKS as $block) {
            $flags[$block] = ! isset($hidden[$block]);
        }

        return $flags;
    }

    public function render(array $context): array
    {
        $replace = static function (string $value) use (&$context): string {
            foreach ($context as $key => $val) {
                $value = str_replace('{{' . $key . '}}', $val, $value);
                $value = str_replace('{{ ' . $key . ' }}', $val, $value);
            }

            return $value;
        };

        // Offer variables derived from THIS template's own fields (site
        // placeholders resolved first). Exposing them lets copy — above all the
        // CTA — be composed from the offer rather than hard-coded, so the label
        // stays specific for every offer, e.g. "Claim {{bonus_amount}} at
        // {{offer_brand}}". Added to $context (captured by reference above) before
        // the field loops so every field substitution can use them.
        $context['bonus_amount'] = trim($replace((string) $this->highlight_text));
        $context['offer_brand']  = trim($replace((string) $this->header_brand_text));

        $out = [];

        foreach (self::PLAIN_FIELDS as $field) {
            $out[$field] = $replace((string) $this->{$field});
        }

        foreach (self::RICH_FIELDS as $field) {
            $out[$field] = self::richToHtml($replace((string) $this->{$field}));
        }

        // Colours never take placeholders. Each falls back to the design default
        // so an unsaved preview — or a row written before these columns existed —
        // still renders a complete palette instead of emitting empty CSS.
        foreach (self::COLOR_DEFAULTS as $field => $default) {
            $value = trim((string) $this->{$field});
            $out[$field] = $value !== '' ? $value : $default;
        }

        // Intro styling. The SIZE falls back to the layout's own 16px so the
        // Blade never emits an empty font-size; the BACKGROUND stays null when
        // unset, because null is what means "no panel" rather than "some default
        // colour". Neither takes placeholders.
        $size = (int) ($this->intro_text_font_size ?? 0);
        $out['intro_text_font_size'] = $size > 0 ? $size : self::INTRO_TEXT_DEFAULT_SIZE;

        $background = trim((string) $this->intro_text_background_color);
        $out['intro_text_background_color'] = $background !== '' ? $background : null;

        // Button label size — same coalescing as the intro's, so the Blade never
        // emits an empty font-size and an untouched row keeps today's 16px.
        $buttonSize = (int) ($this->button_text_font_size ?? 0);
        $out['button_text_font_size'] = $buttonSize > 0 ? $buttonSize : self::BUTTON_TEXT_DEFAULT_SIZE;

        // Footer navigation links: substitute placeholders in each label + url,
        // drop any entry missing either half. Left as raw strings — Blade escapes
        // them where they are emitted.
        $out['footer_links'] = collect($this->footer_links ?? [])
            ->map(fn ($link): array => [
                'label' => $replace((string) ($link['label'] ?? '')),
                'url'   => $replace((string) ($link['url'] ?? '')),
            ])
            ->filter(fn (array $link): bool => $link['label'] !== '' && $link['url'] !== '')
            ->values()
            ->all();

        // Offer "ticket" terms: each {label,value} with placeholders substituted,
        // dropping any entry missing either half. Blade escapes them at emit time.
        $out['offer_terms'] = collect($this->offer_terms ?? [])
            ->map(fn ($term): array => [
                'label' => $replace((string) ($term['label'] ?? '')),
                'value' => $replace((string) ($term['value'] ?? '')),
            ])
            ->filter(fn (array $term): bool => $term['label'] !== '' && $term['value'] !== '')
            ->values()
            ->all();

        return $out;
    }

    /** Escape HTML, then convert a minimal **bold** syntax to <strong>. */
    private static function richToHtml(string $value): string
    {
        $escaped = e($value);

        return (string) preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $escaped);
    }

    /**
     * Row id in the selected provider's own credential table, or null for SMTP —
     * the value {@see \App\Services\Mail\PromotionMailerFactory::resolve()} takes.
     *
     * Reuses EmailSchedule's provider→column map rather than repeating the
     * mapping, so adding a provider there covers this feature too.
     */
    public function credentialId(): ?int
    {
        $column = EmailSchedule::PROVIDER_CREDENTIAL_COLUMNS[$this->provider] ?? null;

        return $column === null ? null : $this->{$column};
    }

    public function sendgridKey(): BelongsTo
    {
        return $this->belongsTo(SendgridKey::class);
    }

    public function mailgunKey(): BelongsTo
    {
        return $this->belongsTo(MailgunKey::class);
    }

    /**
     * This table has no site_id — the parent's relation would query a column
     * that does not exist, so it is closed off explicitly.
     */
    public function site(): BelongsTo
    {
        throw new \LogicException('The verification promotion template is global and belongs to no site.');
    }
}
