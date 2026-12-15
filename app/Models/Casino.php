<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\SchemaGuard;
use App\Http\Requests\Admin\UpdateCasinoRequest;
use Database\Factories\CasinoFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\{BelongsToMany, BelongsTo, HasMany, HasOne};
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Sluggable\{HasSlug, SlugOptions};

class Casino extends Model
{
    /** @use HasFactory<CasinoFactory> */
    use HasFactory, HasSlug, SoftDeletes;

    protected $fillable = [
        'name',
        'slug',
        'image_path',
        'banner_image',
        'bonuses',
        'affiliate_url',
        'description',
        'rating',
        'sort_order',
        'featured_special_offer_id',
        'meta_title',
        'meta_description',
        'canonical_url',
        'noindex',
        'bonuses_intro',
        'reviewed_at',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'noindex' => 'boolean',
            'reviewed_at' => 'date',
            'rating' => 'integer',
            'sort_order' => 'integer',
            'active' => 'boolean',
        ];
    }

    /**
     * The slug is generated from the name only when one is not supplied, and is
     * never regenerated afterwards.
     *
     * `doNotGenerateSlugsOnUpdate()` is what makes the slug ADMIN-OWNED rather
     * than immutable: an admin may edit it deliberately (validated for format
     * and uniqueness in {@see UpdateCasinoRequest}),
     * but simply renaming a casino must never move its public URL out from under
     * the pages already indexed against it.
     *
     * When an admin DOES change it, {@see \App\Services\SlugRedirectService}
     * — called from `CasinoController::update()` — leaves a 301 behind on every
     * attached site, for the detail page, the bonuses page and the `/go`
     * click-out alike. That is what keeps a link in an email sent last month
     * arriving somewhere.
     */
    public function getSlugOptions(): SlugOptions
    {
        return SlugOptions::create()
            ->generateSlugsFrom('name')
            ->saveSlugsTo('slug')
            ->doNotGenerateSlugsOnUpdate();
    }

    public function sites(): BelongsToMany
    {
        $pivot = ['affiliate_url', 'position', 'featured', 'active'];

        // The byline columns are per attachment because authors are per site
        // and casinos are not — see the 2026_11_20 byline migration. Selected
        // only once that migration has run: naming them earlier fails every
        // query that loads this relation (SchemaGuard).
        if (SchemaGuard::hasColumn('casino_site', 'author_id')) {
            array_push($pivot, 'author_id', 'reviewed_by_id', 'last_reviewed_at');
        }

        // This site's own review text (2026_11_26); null = the shared one.
        if (SchemaGuard::hasColumn('casino_site', 'description')) {
            $pivot[] = 'description';
        }

        return $this->belongsToMany(Site::class)
            ->withPivot($pivot)
            ->withTimestamps()
            ->orderByPivot('position');
    }

    /**
     * Casinos a site publishes: attached to it, with the attachment active.
     *
     * The tenancy predicate every public reader shares. It checks the PIVOT
     * only. A casino's own `active` flag is a separate gate that callers add
     * where they want it, because not every caller does: affiliate click
     * counting deliberately does not.
     */
    public function scopeAttachedToSite(Builder $query, int $siteId): Builder
    {
        return $query->whereHas('sites', static function (Builder $sites) use ($siteId): void {
            $sites->where('sites.id', $siteId)->where('casino_site.active', true);
        });
    }

    /**
     * Per-site content overrides — see {@see CasinoSiteContent}. The model's own
     * columns stay the default content; a row here replaces them on one site.
     */
    public function siteContents(): HasMany
    {
        return $this->hasMany(CasinoSiteContent::class);
    }

    /** This site's override row, or null when the site uses the default. */
    public function contentForSite(Site $site): ?CasinoSiteContent
    {
        if ($this->relationLoaded('siteContents')) {
            return $this->siteContents->firstWhere('site_id', $site->id);
        }

        return $this->siteContents()->where('site_id', $site->id)->first();
    }

    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class);
    }

    /**
     * Countries this casino accepts players from.
     *
     * No pivot payload, for the same reason categories have none: the fact is a
     * property of the casino itself and does not vary by site.
     */
    /**
     * Replace this casino's countries, collapsing Worldwide to itself.
     *
     * Worldwide MEANS every country, so holding it alongside a list of specific
     * ones states the same fact twice — and the two copies then rot apart: the
     * operator removes Austria, the casino still shows in Austria through the
     * wildcard, and the admin screen says otherwise. One of them has to win, and
     * the broader claim is the one the operator just made.
     *
     * Enforced HERE rather than in the controller so no caller can skip it. The
     * admin form mirrors the rule for immediate feedback, but the form is not
     * what guarantees it.
     */
    public function syncCountries(?array $countryIds): void
    {
        if ($countryIds === null) {
            return;
        }

        $this->countries()->sync(Country::collapseWorldwide($countryIds));
    }

    /**
     * The countries eager-load every PUBLIC surface must use.
     *
     * Active only, in the order the /countries hub uses. Active-only is not
     * cosmetic: a country's detail route resolves with
     * ->where('active', true)->firstOrFail(), so linking to an inactive one from
     * a casino card would point every card at a 404.
     *
     * Shared because three endpoints render the same CasinoCard — the casinos
     * list, a category catalog and a country listing — and a flag strip that
     * appears on one of them and not the others reads as a bug.
     *
     * @return array<string, \Closure>
     */
    public static function publicCountriesEagerLoad(): array
    {
        return [
            'countries' => static fn ($query) => $query
                ->where('active', true)
                ->orderBy('position')
                ->orderBy('name'),
        ];
    }

    public function countries(): BelongsToMany
    {
        return $this->belongsToMany(Country::class);
    }

    /**
     * The factual profile — licence, payments, support, safer-play tools.
     *
     * A separate row rather than columns here, so the hot listing query that
     * reads `casinos` through `casino_site` never carries fields only the detail
     * page uses. See the migration for the full reasoning.
     */
    public function detail(): HasOne
    {
        return $this->hasOne(CasinoDetail::class);
    }

    public function specialOffers(): HasMany
    {
        return $this->hasMany(SpecialOffer::class)->orderBy('sort_order');
    }

    /**
     * Visitor-written reviews. Unscoped by site and unscoped by status — every
     * caller narrows it, and a relation that silently hid rows would make the
     * admin's moderation queue impossible to build from it.
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(CasinoReview::class);
    }

    public function featuredSpecialOffer(): BelongsTo
    {
        return $this->belongsTo(SpecialOffer::class, 'featured_special_offer_id');
    }
}
