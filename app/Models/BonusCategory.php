<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\{Model, Builder};
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A kind of bonus — "Special Offers", "No Deposit", "Free Spins".
 *
 * ONE row drives two surfaces: an entry under the Bonus menu, and a section on
 * the home page listing the offers filed under it. That is deliberate. A menu
 * maintained by hand beside a page built by hand drift apart within weeks, and
 * the first symptom is a menu item leading to a section that no longer exists.
 *
 * Global rather than per-site, like Category: a bonus type is a property of the
 * offer, not of the domain displaying it. Whether a site publishes the Bonus
 * area at all is `sites.bonus_enabled`.
 */
class BonusCategory extends Model
{
    protected $fillable = [
        'name',
        // The public address, editable on purpose — see booted(). Fillable so
        // the admin can write one by hand; blank means "build it for me".
        'slug',
        'description',
        // Path on the public disk to the type's SVG icon — the chip artwork.
        // Same column shape and same resolver as `categories.logo_path`.
        'icon_path',
        'position',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'active'   => 'boolean',
        ];
    }

    /**
     * The one place a slug is ever written.
     *
     * The address is MINTED ONCE and then owned by the admin. A row that
     * already has a slug keeps it: renaming the category, reordering it or any
     * other edit leaves the public address exactly where it is, because
     * `/bonuses/<slug>` is indexed, linked and sitting in sent email, and a
     * rename is a rename rather than a new address.
     *
     * Sending the column EMPTY is therefore the documented "rebuild it from the
     * name" gesture, and the only way an address moves by itself. Typing a new
     * one in the admin is the other way; both leave a 301 behind
     * ({@see \App\Services\SlugRedirectService}).
     *
     * This replaced spatie/laravel-sluggable's HasSlug + doNotGenerateSlugsOnUpdate,
     * which froze the slug but gave no way to rebuild one that had been cleared.
     * Two generators for one column — the trait's and ours — would be two rules
     * to keep in step, so there is now exactly one, and it is the same shape
     * {@see \App\Models\SpecialOffer::booted()} uses.
     */
    protected static function booted(): void
    {
        static::saving(function (self $category): void {
            if (blank($category->slug)) {
                $category->slug = static::generateUniqueSlug((string) $category->name, $category->getKey());
            }
        });
    }

    /**
     * Name → a hyphenated, a-z0-9 slug, unique across the table.
     *
     * Hyphens throughout, matching what spatie generated before it and what
     * every other generated address here uses: Google reads a hyphen as a word
     * separator and an underscore as a joiner. A numeric suffix is added ONLY
     * on a real collision, so a unique name keeps a clean address.
     *
     * `$ignoreId` excludes the row being saved, so re-saving a category does
     * not bump its own slug to `-2`.
     */
    public static function generateUniqueSlug(string $name, int|string|null $ignoreId = null): string
    {
        $base = Str::of($name)
            ->lower()
            // Before ascii(), which would drop both characters silently.
            ->replace('%', ' percent ')
            ->replace('&', ' and ')
            ->ascii()
            ->replaceMatches('/[^a-z0-9]+/', '-')
            ->trim('-')
            ->value();

        if ($base === '') {
            $base = 'bonus';
        }

        $slug = $base;
        $suffix = 1;

        while (
            static::query()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn (Builder $q) => $q->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $suffix++;
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }

    public function specialOffers(): HasMany
    {
        return $this->hasMany(SpecialOffer::class);
    }

    /** Shown on the site. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }

    /** The order the menu and the home page both render in. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('name');
    }
}
