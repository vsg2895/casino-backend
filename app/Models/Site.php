<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\SiteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsToMany, HasOne, HasMany};
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Sluggable\{HasSlug, SlugOptions};

class Site extends Model
{
    /** @use HasFactory<SiteFactory> */
    use HasFactory, HasSlug, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'domain',
        'positioning',
        'api_key',
        'revalidation_url',
        'settings',
        // Whether this site MAILS the people who subscribe to it. The form and
        // the stored subscriber are unaffected — see the migration.
        'newsletter_emails_enabled',
        'active',
        // Whether this site publishes the countries filter. Off by default —
        // see the migration that added it.
        'countries_enabled',
        // Whether this site displays AND accepts visitor reviews. Off by default.
        'reviews_enabled',
        'review_auto_publish',
        'operator_profile_enabled',
        'byline_enabled',
        'guides_enabled',
        'news_enabled',
        'bonus_enabled',
        'noindex_without_override',
        // The discussion board at /forum. Distinct from `reviews_enabled`,
        // which is the /reviews feed that used to live at that path.
        'forum_enabled',
        // Whether people may hold an account here at all — /login, /register
        // and the header's account control. See allowsAccounts().
        'accounts_enabled',
        'author_name',
        'author_role',
        'author_bio',
        'author_avatar_path',
        'methodology_page_slug',
        // Legal identity — read by legal pages, the footer and the
        // Organization JSON-LD. See App\Support\LegalIdentity.
        'legal_entity_name',
        // Whether this site's email shows the "operated by" line: inherit the
        // network switch, or pin it on or off. See operatorLineMode().
        'operator_line_mode',
        'registered_address',
        'company_number',
        'governing_law',
        'contact_email',
        'support_email',
        'privacy_email',
        'analytics_provider',
    ];

    protected $hidden = [
        'api_key',
    ];

    /**
     * The three states of the per-site "operated by" override.
     *
     * INHERIT is the default and means "whatever the network says", so the
     * line can be turned on or off for every site in one edit until somebody
     * deliberately pins one. Declared here because the Form Request rule, the
     * resolver in {@see OperatorSetting::lineEnabledFor()} and the admin's
     * dropdown must all read one list.
     */
    public const string OPERATOR_LINE_INHERIT = 'inherit';

    public const string OPERATOR_LINE_ON = 'on';

    public const string OPERATOR_LINE_OFF = 'off';

    /** @var list<string> */
    public const array OPERATOR_LINE_MODES = [
        self::OPERATOR_LINE_INHERIT,
        self::OPERATOR_LINE_ON,
        self::OPERATOR_LINE_OFF,
    ];

    /**
     * This site's override, coalesced.
     *
     * A row written before the column existed, a NULL, or anything not in
     * {@see OPERATOR_LINE_MODES} all mean INHERIT: an unrecognised value must
     * fall back to following the network, never to a silent "off" that would
     * drop a required identity line from this site's email without saying so.
     */
    public function operatorLineMode(): string
    {
        $mode = (string) ($this->operator_line_mode ?? self::OPERATOR_LINE_INHERIT);

        return in_array($mode, self::OPERATOR_LINE_MODES, true) ? $mode : self::OPERATOR_LINE_INHERIT;
    }

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'newsletter_emails_enabled' => 'boolean',
            'active' => 'boolean',
            'countries_enabled' => 'boolean',
            'reviews_enabled'     => 'boolean',
            'review_auto_publish' => 'boolean',
            'operator_profile_enabled' => 'boolean',
            'byline_enabled' => 'boolean',
            'guides_enabled' => 'boolean',
            'news_enabled'   => 'boolean',
            'bonus_enabled'  => 'boolean',
            'noindex_without_override' => 'boolean',
            'forum_enabled'    => 'boolean',
            'accounts_enabled' => 'boolean',
            'last_revalidated_at' => 'datetime',
        ];
    }

    /**
     * Whether a visitor may register and sign in on this site.
     *
     * The board IMPLIES accounts. An open discussion board with accounts
     * switched off would render a reply box that can never be used and a
     * "sign in to reply" prompt pointing at a 404 — a combination an operator
     * can reach simply by toggling in the wrong order. Reading it as OR makes
     * that state unreachable rather than merely discouraged.
     *
     * The reverse is genuinely independent: accounts on with the board off is a
     * site collecting members before it opens discussions, which is the whole
     * reason the second flag exists.
     */
    public function allowsAccounts(): bool
    {
        return (bool) $this->accounts_enabled || (bool) $this->forum_enabled;
    }

    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate(); // slug must never change — it's part of the public API path
    }

    public static function generateApiKey(): string
    {
        return Str::random(64);
    }

    public function rotateApiKey(): string
    {
        $plain = self::generateApiKey();
        $this->update(['api_key' => Hash::make($plain)]);

        return $plain;
    }

    public function casinos(): BelongsToMany
    {
        return $this->belongsToMany(Casino::class)
            ->withPivot(['affiliate_url', 'position', 'featured', 'active'])
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /**
     * Countries whose page this site keeps out of search engines (`noindex`,
     * no sitemap entry). See 2026_11_24_100000.
     */
    public function noindexCountries(): BelongsToMany
    {
        return $this->belongsToMany(Country::class, 'country_site_noindex')->withTimestamps();
    }

    /** The real people who write and check this site's content. */
    public function authors(): HasMany
    {
        return $this->hasMany(Author::class);
    }

    public function newsletters(): HasMany
    {
        return $this->hasMany(Newsletter::class);
    }

    public function unsubscribes(): HasMany
    {
        return $this->hasMany(Unsubscribe::class);
    }

    /**
     * Base URL of this site's public front-end, used to build the links baked
     * into emails (verify + unsubscribe pages). Resolved PER SITE so every link
     * points at that site's own real domain — these travel to real inboxes, so
     * they must be the live https URL, never localhost.
     *
     * Order: an explicit per-site override (config('urls.sites.{slug}'), i.e.
     * SITE_URL_<SLUG>) → the site's registered domain over https. New sites not
     * in the config map automatically get https://{domain}.
     */
    public function frontendBaseUrl(): string
    {
        $base = config('urls.sites.' . $this->slug, 'https://' . $this->domain);

        return rtrim((string) $base, '/');
    }

    /**
     * Where this site's pages actually live, for THIS environment.
     *
     * Deliberately NOT {@see self::frontendBaseUrl()}. That one is always the
     * live https domain because it is baked into delivered email — a verify
     * link pointing at localhost reaches nobody. This one is for links an
     * operator clicks from the admin panel, where the opposite is true: a
     * production URL handed to someone working locally opens the live site
     * instead of the change they just made.
     *
     * Derived from `revalidation_url`, which is already exactly this origin —
     * it is where the backend POSTs to revalidate this site's Next.js app, so
     * it is localhost in development and the real domain in production, per
     * site, with no new configuration to keep in step. The path is stripped;
     * only the scheme, host and port are kept.
     *
     * Falls back to the live domain when no revalidation URL is set, which is
     * the safer of the two mistakes: a link that opens the real site is wrong
     * but harmless, a link to a port nobody is serving is just broken.
     */
    public function adminLinkBaseUrl(): string
    {
        $configured = trim((string) $this->revalidation_url);

        if ($configured !== '') {
            $parts = parse_url($configured);

            if (isset($parts['scheme'], $parts['host'])) {
                $port = isset($parts['port']) ? ':' . $parts['port'] : '';

                return $parts['scheme'] . '://' . $parts['host'] . $port;
            }
        }

        return $this->frontendBaseUrl();
    }

    public function emailTemplate(): HasOne
    {
        return $this->hasOne(SiteEmailTemplate::class);
    }

    /**
     * The site's subscription email template, creating it with sensible
     * defaults on first access so every site always has one.
     */
    public function emailTemplateOrDefault(): Model
    {
        return $this->emailTemplate()->firstOrCreate(
            [],
            SiteEmailTemplate::defaultsFor($this),
        );
    }

    public function promotionEmail(): HasOne
    {
        return $this->hasOne(SitePromotionEmail::class);
    }

    /**
     * The site's promotion email template, creating it with sensible defaults
     * on first access so every site always has one.
     */
    public function promotionEmailOrDefault(): Model
    {
        return $this->promotionEmail()->firstOrCreate(
            [],
            SitePromotionEmail::defaultsFor($this),
        );
    }

    public function claimGuide(): HasOne
    {
        return $this->hasOne(SiteClaimGuide::class);
    }

    /**
     * This site's "Claim it in 3 steps" wording, NEVER persisted on read.
     *
     * firstOrNew and not firstOrCreate, unlike the email templates above. A
     * template has to exist before it can be sent; this block does not — every
     * field falls back to SiteClaimGuide::DEFAULTS, so an unsaved instance
     * renders the same page a saved all-empty one would. Writing a row from a
     * public GET would also mean every offer page on a fresh site inserted on
     * first render, which is a write on the read path for no gain.
     *
     * The returned model is therefore `exists === false` until an admin saves
     * one. Callers must not assume a primary key.
     */
    public function claimGuideOrDefault(): SiteClaimGuide
    {
        return $this->claimGuide()->firstOrNew([]);
    }

    public function forum(): HasOne
    {
        return $this->hasOne(SiteForum::class);
    }

    /**
     * This site's forum-page configuration, created on first access.
     *
     * The row is created DISABLED — every column takes its migration default —
     * so merely opening the admin screen can never publish a page. Turning the
     * forum on stays an explicit act.
     */
    public function forumOrDefault(): Model
    {
        return $this->forum()->firstOrCreate([]);
    }

    /**
     * The forum settings as the PUBLIC side should read them, without writing.
     *
     * Deliberately NOT `forumOrDefault()`: that creates the row, and a public
     * GET must never insert. An unsaved model has null everywhere, and
     * `resolved()` turns null into the shipped defaults with `enabled` false —
     * so "no row" and "row that was never switched on" behave identically,
     * which is what they mean.
     *
     * @return array<string, mixed>
     */
    public function forumSettings(): array
    {
        return ($this->forum ?? new SiteForum())->resolved();
    }

    public function verifyEmail(): HasOne
    {
        return $this->hasOne(SiteVerifyEmail::class);
    }

    /**
     * The site's "verify your email" template, creating it with sensible
     * defaults on first access so every site always has one.
     */
    public function verifyEmailOrDefault(): Model
    {
        return $this->verifyEmail()->firstOrCreate(
            [],
            SiteVerifyEmail::defaultsFor($this),
        );
    }

    /**
     * The editorial byline, or null when this site has not configured one.
     *
     * Null when the switch is off OR when no name has been entered — a byline
     * with no person behind it is the exact failure this feature exists to
     * avoid, so both are "no byline" rather than one being a partial state that
     * renders something.
     *
     * @return array<string, mixed>|null
     */
    public function editorialAuthor(): ?array
    {
        if (! $this->byline_enabled || trim((string) $this->author_name) === '') {
            return null;
        }

        return [
            'name'        => $this->author_name,
            'role'        => $this->author_role,
            'bio'         => $this->author_bio,
            'avatar_path' => $this->author_avatar_path,
        ];
    }
}
