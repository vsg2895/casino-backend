<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\SlugRedirectService;
use App\Support\TypedSlug;
use Database\Factories\SpecialOfferFactory;
use Illuminate\Database\Eloquent\Relations\{HasMany, BelongsTo};
use Illuminate\Database\Eloquent\{Model, Builder, SoftDeletes};
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Str;

class SpecialOffer extends Model
{
    /** @use HasFactory<SpecialOfferFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'casino_id',
        'bonus_category_id',
        'title',
        // The admin's own label for this row. Never published — see the
        // migration 2026_12_21_100000 and SpecialOfferResource.
        'name',
        'slug',
        'image_path',
        'banner_image',
        'bonuses',
        'affiliate_url',
        'description',
        // Default-site (winpalack) meta; other sites override per site.
        'meta_title',
        'meta_description',
        'rating',
        'sort_order',
        'active',
        'canonical_url',
        'noindex',
        // Structured bonus terms — see the migration for why the money fields
        // are strings rather than decimals.
        'wagering_requirement',
        'min_deposit',
        'max_cashout',
        'bonus_code',
        /*
         * FREE SPINS. The pair is only meaningful on an offer in the Special
         * Offers bonus category, and the Form Requests enforce every rule about
         * it — checked requires a type, unchecked forbids one, and moving the
         * offer out of that category clears both. See StoreSpecialOfferRequest.
         *
         * Fillable because they ARE submitted, by the offer form. The rules
         * live in the request rather than in a model hook so that a 422 names
         * the field an editor can see, instead of a save silently rewriting
         * what they chose.
         */
        'is_free_spin_offer',
        'free_spins_type_id',
        'expires_at',
        'terms_url',
    ];

    protected function casts(): array
    {
        return [
            'noindex' => 'boolean',
            'expires_at' => 'date',
            'rating' => 'integer',
            'sort_order' => 'integer',
            'active' => 'boolean',
            'is_free_spin_offer' => 'boolean',
            'free_spins_type_id' => 'integer',
        ];
    }

    /**
     * Slug lifecycle: the address is MINTED ONCE and then owned by the admin.
     *
     * Format is casino-first and readable: `{casino-slug}-{offer-title}`, e.g.
     * "bitstarz-100-free-spins".
     *
     * Two cases, in the order they are decided:
     *
     *  1. NO SLUG — on create, and on a duplicate, which replicates without
     *     one. Generated from the casino and the title.
     *  2. A SLUG EXISTS. It is left exactly as it is, whatever the save does to
     *     the title. An address that is already published is a fact other
     *     people have written down, not a derivative of the current wording.
     *
     * ── Why a rename no longer moves the address ───────────────────────────
     *
     * It used to rebuild the slug on every rename, with
     * {@see SlugRedirectService} writing a 301 from the old path so
     * nothing 404ed. The redirect worked, but the churn did not: fixing a typo
     * in a title silently relocated a live, indexed page and left a redirect
     * chain behind it, and the editor who corrected one word never asked for
     * that. The owner chose the casino's behaviour instead (Dec 2026) — see
     * `Casino::getSlugOptions()`, which has used `doNotGenerateSlugsOnUpdate()`
     * since the beginning.
     *
     * The address is still movable, but only ON PURPOSE: type a new one in the
     * admin's Link field, or clear the field and case 1 rebuilds it from the
     * current title. Either way the controller still records the 301 through
     * SlugRedirectService, so a deliberate move keeps old links alive.
     *
     * The service is called by the controller, not from here: a model hook
     * cannot see which sites the offer was on BEFORE the save, and a redirect
     * written for the wrong set of sites is worse than none.
     */
    protected static function booted(): void
    {
        static::saving(function (self $offer): void {
            // The ONLY path that writes a slug. A row that already has one keeps
            // it — renaming the offer, re-pointing it at another casino or any
            // other edit leaves the public address exactly where it is.
            if (blank($offer->slug)) {
                $offer->slug = static::generateUniqueSlug(
                    (string) $offer->title,
                    $offer->getKey(),
                    $offer->casinoSlugForSlug(),
                );
            }
        });
    }

    /**
     * Whether this offer's page may be indexed.
     *
     * THE POINT of this living on the model rather than in a page template: the
     * robots tag, the sitemap and anything server-side that needs the same
     * answer all read one definition, so a sitemap can never promise a page
     * that serves noindex — the contradiction Search Console reports.
     *
     * Every offer page is indexable unless an admin set `noindex` on it. It
     * used to also require 80+ words of description or filled bonus terms
     * (wagering, minimum deposit, max cashout), which kept most offers out of
     * the index; the owner chose to index every bonus page instead (Oct 2026).
     *
     * Note what this is NOT: it is not `active`. An inactive offer is hidden
     * for a different reason and its page serves the stricter
     * `index: false, follow: false` — that gate stays where it is.
     */
    /**
     * The kind of free spins this offer gives, or null.
     *
     * Non-null only while {@see $is_free_spin_offer} is true — the Form Requests
     * keep the pair consistent on every write, and the category guard clears
     * both when the offer leaves the Special Offers category.
     */
    public function freeSpinsType(): BelongsTo
    {
        return $this->belongsTo(FreeSpinsType::class);
    }

    /**
     * Is this an offer that gives free spins of a KNOWN kind?
     *
     * Both halves, because either alone is a state the application says cannot
     * exist and neither is safe to act on: a flag with no type would match every
     * free-spin template rather than one, and a type with the flag off is a
     * leftover from an offer that used to give spins.
     *
     * This is what the subscribe snapshot asks before recording anything — see
     * {@see \App\Jobs\ProcessNewsletterSubscription}. An offer that answers
     * false contributes no free-spin data at all, so a subscriber from its page
     * is targeted as somebody WITHOUT a free-spin subscription.
     */
    public function givesKnownFreeSpins(): bool
    {
        return $this->is_free_spin_offer === true && $this->free_spins_type_id !== null;
    }

    public function isIndexable(): bool
    {
        return ! $this->noindex;
    }

    /**
     * This offer's casino slug, for the URL prefix — or null when it cannot be
     * resolved.
     *
     * Reads the loaded relation when there is one and falls back to a single
     * keyed lookup, because this runs inside `saving()` where the relation is
     * usually not loaded (an admin POST sets `casino_id` and nothing else).
     * Null rather than a guess: a prefix we cannot establish is better omitted
     * than invented, and generateUniqueSlug() handles null by using the title
     * alone.
     */
    public function casinoSlugForSlug(): ?string
    {
        $casino = $this->relationLoaded('casino')
            ? $this->getRelation('casino')
            : ($this->casino_id !== null ? Casino::query()->find($this->casino_id, ['id', 'slug']) : null);

        $slug = trim((string) ($casino->slug ?? ''));

        return $slug === '' ? null : $slug;
    }

    /**
     * Build a readable, unique slug: {casino-slug}-{offer-title-slug}.
     *
     * WHAT THIS REPLACED, and why it mattered. The old shape was
     * `{title_with_underscores}_{6 random letters}` — and the random token was
     * appended ALWAYS, not only on collision. Combined with the admin's
     * duplicate action (which suffixes the title with " (Copy)"), it minted
     * URLs like `2nd_deposit_bonus_copy_sagmuq`: underscores Google reads as
     * one word, a meaningless tail, and the word "copy" published to visitors.
     *
     * Three rules now:
     *
     *   1. The CASINO's slug leads, so the URL says whose offer it is and two
     *      operators running a "Welcome Package" do not collide by default.
     *   2. Hyphens throughout — Google treats a hyphen as a word separator and
     *      an underscore as a joiner, so `2nd_deposit_bonus` was one token.
     *   3. A numeric suffix ONLY on a real collision: `-2`, `-3`. A unique slug
     *      stays clean, which is the whole point.
     *
     * `$ignoreId` excludes the row being saved, so re-saving an offer without
     * touching its title does not bump it to `-2`. Trashed rows are included in
     * the check because the slug column is unique across them too.
     */
    public static function generateUniqueSlug(
        string $title,
        int|string|null $ignoreId = null,
        ?string $casinoSlug = null,
    ): string {
        $base = static::slugBase($title, $casinoSlug);

        $slug = $base;
        $suffix = 1;

        while (
            static::withTrashed()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $suffix++;
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }

    /**
     * A HAND-TYPED address, kept as the editor wrote it.
     *
     * Deliberately NOT {@see slugBase()}. That one builds an address out of a
     * title, where every separator is one the generator chose, so turning
     * anything non-alphanumeric into a hyphen is right. A slug an editor types
     * is a decision, and rewriting its separators silently undid it: typing
     * `bitstarz_casino_best` saved `bitstarz-casino-best`, over and over, with
     * nothing on screen to explain why.
     *
     * So underscores and hyphens survive EXACTLY as typed. Everything else is
     * still normalised, because the result has to be a usable URL whatever is
     * pasted into the field: lowercased, transliterated to ASCII, and any other
     * run of characters — spaces above all — collapsed to a single hyphen.
     * Leading and trailing separators are trimmed.
     *
     * Returns '' for input that holds nothing usable, which the Form Request
     * treats as an empty field: the documented "rebuild it from the title"
     * gesture.
     *
     * A NOTE ON SEO, since this changed on request: Google treats a hyphen as a
     * word separator and an underscore as a joiner, so `casino_best` reads to a
     * crawler as one token. Hyphens remain what the generator produces, and
     * what an address built from a title will always use.
     */
    public static function normaliseTypedSlug(string $slug): string
    {
        // One copy of the rule, in App\Support\TypedSlug, because a casino, an
        // offer and a bonus category all let an editor write their own address
        // and must treat what is typed identically.
        return TypedSlug::normalise($slug);
    }

    /**
     * Title (optionally prefixed by the casino) → a hyphenated, a-z0-9 slug.
     *
     * Public because the admin's update request normalises a hand-typed slug
     * through it: a slug an editor writes and a slug this class generates then
     * have the same shape, decided in one place.
     *
     * The substitutions are the ones that would otherwise be destroyed by
     * `ascii()` and lose the meaning a reader needs in a URL:
     *
     *   "25% Cashback"      → cashy-25-percent-cashback
     *   "Slots & Live"      → bitstarz-slots-and-live
     *
     * " (Copy)" is stripped rather than transliterated. The admin's duplicate
     * action puts it in the TITLE, which is right — an editor needs to see
     * which row is the copy — but it has no business in a public URL, and
     * leaving it there is how `..._copy_sagmuq` happened. The duplicate simply
     * collides with its original and takes `-2` from generateUniqueSlug().
     */
    public static function slugBase(string $title, ?string $casinoSlug = null): string
    {
        $slug = Str::of($title)
            ->lower()
            // Before ascii(), which would drop both characters silently.
            ->replace('%', ' percent ')
            ->replace('&', ' and ')
            // The duplicate marker, in the shapes the admin and editors produce.
            ->replaceMatches('/\s*\(\s*cop(?:y|ies)\s*\d*\s*\)\s*$/i', '')
            ->ascii()
            ->replaceMatches('/[^a-z0-9]+/', '-')
            ->trim('-')
            ->value();

        if ($slug === '') {
            $slug = 'offer';
        }

        $prefix = trim((string) $casinoSlug, '-');

        /*
         * Not prefixed when the title ALREADY NAMES the casino, wherever it
         * does so. Checking only the start was not enough: titles in the wild
         * put the operator at either end — "BitStarz Welcome Package" and
         * "Sample Offer 1 — RocketPlay" — and prefixing the second produced
         * `rocketplay-sample-offer-1-rocketplay`.
         *
         * The hyphen padding makes it a WHOLE-TOKEN test, so the prefix `bit`
         * is not considered present in `bitstarz-bonus`. It cannot catch a
         * spelling that differs from the slug ("Bit Starz" against `bitstarz`),
         * which is the right limit: that is a title to fix, not a string to
         * guess at.
         */
        if ($prefix === '' || $slug === $prefix || str_contains('-'.$slug.'-', '-'.$prefix.'-')) {
            return $slug;
        }

        return $prefix.'-'.$slug;
    }

    /**
     * Per-site content overrides — see {@see SpecialOfferSiteContent}. The model's own
     * columns stay the default content; a row here replaces them on one site.
     */
    public function siteContents(): HasMany
    {
        return $this->hasMany(SpecialOfferSiteContent::class);
    }

    /** This site's override row, or null when the site uses the default. */
    public function contentForSite(Site $site): ?SpecialOfferSiteContent
    {
        if ($this->relationLoaded('siteContents')) {
            return $this->siteContents->firstWhere('site_id', $site->id);
        }

        return $this->siteContents()->where('site_id', $site->id)->first();
    }

    public function bonusCategory(): BelongsTo
    {
        return $this->belongsTo(BonusCategory::class);
    }

    public function casino(): BelongsTo
    {
        return $this->belongsTo(Casino::class);
    }

    /**
     * Offers that may still be presented as claimable.
     *
     * An offer past its expiry date is NOT one, and this is a compliance rule
     * rather than a tidiness one: showing a claim button for a bonus that no
     * longer exists sends a player to an operator expecting terms they will not
     * get. `whereNull` is load-bearing — an offer with no expiry never expires,
     * and MySQL drops NULLs from a plain `>=` comparison.
     *
     * The comparison is a PLAIN `>=` rather than `whereDate()`, and that is not
     * a style choice. `expires_at` is a DATE column, so `DATE(expires_at)` is
     * the value itself and both forms select exactly the same offers — but
     * wrapping a column in a function makes the predicate non-sargable, and
     * `special_offers_claimable_index (active, expires_at)` exists for this
     * scope and nothing else. The scope is reached from visibleInBonusArea()
     * and from every public offer surface, inside correlated subqueries on the
     * Bonus area, so an index MySQL could not use was paid for several times in
     * one request.
     */
    public function scopeClaimable(Builder $query): Builder
    {
        return $query->where(static function (Builder $q): void {
            $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()->toDateString());
        });
    }

    /**
     * Offers whose casino a site publishes. See Casino::scopeAttachedToSite().
     */
    public function scopeCasinoAttachedToSite(Builder $query, int $siteId): Builder
    {
        return $query->whereHas('casino', static fn (Builder $casino): Builder => $casino->attachedToSite($siteId));
    }

    /**
     * Offers the Bonus area shows on a site: switched on, claimable, and owned
     * by a casino that is both active and published by that site.
     *
     * Stricter than the /special-offers listing, which does not check the
     * casino's own `active` flag. The two are kept apart on purpose.
     */
    public function scopeVisibleInBonusArea(Builder $query, int $siteId): Builder
    {
        return $query->where('special_offers.active', true)
            ->claimable()
            ->casinoAttachedToSite($siteId)
            ->whereHas('casino', static fn (Builder $casino): Builder => $casino->where('casinos.active', true));
    }

    /** True once the offer's stated end date has passed. */
    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isBefore(now()->startOfDay());
    }

    /**
     * The slug of the category that IS the Special Offers section.
     *
     * A literal rather than config: changing it would silently redefine which
     * offers the public listing and this tracking agree to call a special
     * offer, and those two must never disagree. BonusCategorySeeder creates it
     * at position 0.
     */
    public const string SPECIAL_OFFERS_SLUG = 'special-offers';

    /**
     * Whether this offer belongs on the Special Offers page.
     *
     * UNCATEGORISED COUNTS, and that is the whole subtlety. The admin's own
     * helper text promises it — "Uncategorised offers still show on the
     * Special Offers page — they just have no section on the home page"
     * (admin/src/components/SpecialOfferFormFields.vue) — so an offer with no
     * category is a special offer that simply has no home-page section. Code
     * that tests `bonus_category_id === $specialOffersId` quietly excludes
     * every uncategorised offer and under-reports the busiest page on the site.
     *
     * Expressed once here and once as scopeSpecialOffers() below, so a query
     * and a single-model check can never drift apart.
     */
    public function isSpecialOffer(): bool
    {
        if ($this->bonus_category_id === null) {
            return true;
        }

        return $this->bonusCategory?->slug === self::SPECIAL_OFFERS_SLUG;
    }

    /**
     * The query form of isSpecialOffer(): uncategorised offers, plus those
     * filed under the Special Offers category.
     *
     * `whereNull` sits OUTSIDE the nested closure's orWhereHas on purpose —
     * grouped, so that a caller chaining further `where`s cannot have its own
     * condition swallowed by the `or`.
     */
    public function scopeSpecialOffers(Builder $query): Builder
    {
        return $query->where(static function (Builder $q): void {
            $q->whereNull('special_offers.bonus_category_id')
                ->orWhereHas('bonusCategory', static fn (Builder $c): Builder => $c->where('bonus_categories.slug', self::SPECIAL_OFFERS_SLUG));
        });
    }

    /** Visits recorded on this offer's page. See SpecialOfferVisit. */
    public function visits(): HasMany
    {
        return $this->hasMany(SpecialOfferVisit::class);
    }
}
