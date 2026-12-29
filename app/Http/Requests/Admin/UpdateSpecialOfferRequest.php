<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ValidatesFreeSpinOffer;
use App\Models\SpecialOffer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSpecialOfferRequest extends FormRequest
{
    use ValidatesFreeSpinOffer;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'casino_id'          => ['sometimes', 'required', 'integer', 'exists:casinos,id'],
            'bonus_category_id' => ['nullable', 'integer', 'exists:bonus_categories,id'],
            'title'              => ['sometimes', 'required', 'string', 'max:255'],
            // The admin's own label for the row — optional, never published.
            // Blank is stored as NULL so "no name" is one value, not two, and
            // the admin's fallback to the title is a single check.
            'name'               => ['nullable', 'string', 'max:255'],
            /*
             * The public address, editable on purpose.
             *
             * A slug is minted once, from the casino and the title, and never
             * regenerated: renaming an offer must not move a URL that is
             * already indexed, linked, or sitting in an email that has been
             * sent (see SpecialOffer::booted()). This field is therefore the
             * only thing that can move it — which is why it is editable, and
             * why what an editor types here is kept as typed.
             *
             * Sending it EMPTY is the documented "rebuild it from the current
             * title" gesture: the model's saving hook builds a fresh slug
             * whenever the column is blank. That is what the admin's
             * "Build the link from the title" checkbox posts. Either way the
             * controller leaves a 301 behind (SlugRedirectService).
             *
             * Normalised in prepareForValidation() by
             * SpecialOffer::normaliseTypedSlug(), which lowercases and makes
             * the string URL-safe but LEAVES THE SEPARATORS ALONE: type
             * `bitstarz_casino_best` and that is what is stored. Unique across
             * every row INCLUDING soft-deleted ones, matching
             * SpecialOffer::generateUniqueSlug() — a trashed offer still owns
             * its address until it is purged, and may yet be restored.
             */
            'slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
                /*
                 * Hyphens AND underscores, both as typed.
                 *
                 * This was hyphens only, on the SEO argument that Google reads
                 * an underscore as a joiner rather than a word separator. That
                 * is still true and the generator still produces hyphens — but
                 * it was being applied to an address an editor typed on
                 * purpose, which is theirs to decide. The rule accepts what
                 * SpecialOffer::normaliseTypedSlug() emits, so it can never
                 * reject its own normaliser's output.
                 */
                'regex:/^[a-z0-9]+(?:[-_]+[a-z0-9]+)*$/',
                // `special_offer` — the parameter name apiResource derives from
                // the `special-offers` URI, NOT the camelCase one the duplicate
                // route spells out. Getting it wrong returns null, ignore(null)
                // ignores nothing, and an offer then collides with its own
                // slug on every save that does not change it.
                Rule::unique('special_offers', 'slug')->ignore($this->route('special_offer')),
            ],
            'image_path'         => ['nullable', 'string', 'max:500'],
            'banner_image'       => ['nullable', 'string', 'max:500'],
            'bonuses'            => ['nullable', 'string', 'max:255'],
            'affiliate_url'      => ['nullable', 'url', 'max:500'],
            'description'        => ['nullable', 'string'],
            'rating'             => ['nullable', 'integer', 'min:0', 'max:5'],
            'sort_order'         => ['nullable', 'integer', 'min:0'],
            'active'             => ['boolean'],
            // Default-site (winpalack) SEO, also every other site's fallback.
            // Empty keeps the page's title coming from the site's pattern.
            'meta_title'         => ['nullable', 'string', 'max:255'],
            'meta_description'   => ['nullable', 'string', 'max:500'],
            // Structured bonus terms. All optional — an offer with none renders
            // exactly as it does today.
            'wagering_requirement' => ['nullable', 'string', 'max:120'],
            'min_deposit'          => ['nullable', 'string', 'max:120'],
            'max_cashout'          => ['nullable', 'string', 'max:120'],
            'bonus_code'           => ['nullable', 'string', 'max:60'],
            // A date already past would publish an offer that is expired the
            // moment it is saved, which is never what someone means.
            'expires_at'           => ['nullable', 'date', 'after_or_equal:today'],
            'terms_url'            => ['nullable', 'string', 'max:500', 'regex:#^https?://#'],
            'canonical_url' => ['nullable', 'string', 'max:500', 'regex:#^https?://#'],
            'noindex'       => ['sometimes', 'boolean'],
            // "Is Free Spin Offer" and the type it demands. Only meaningful in
            // the Special Offers category; the trait clears the pair everywhere
            // else before these rules run.
            ...$this->freeSpinRules(),
        ];
    }

    /**
     * Let an editor type words and still get a valid address.
     *
     * Same transformation the generator applies to a title, so a hand-written
     * slug and a generated one have the same shape. A field left empty stays
     * empty — that is the "regenerate it for me" gesture, not an error.
     */
    protected function prepareForValidation(): void
    {
        /*
         * The offer being edited is passed in, because an update may omit
         * `bonus_category_id` or `is_free_spin_offer` and then the effective
         * value is the one already on the row. Without it, a partial save from
         * another screen would read as "uncategorised, box unticked" and wipe a
         * free-spin type nobody touched.
         */
        $this->normaliseFreeSpinInput($this->offerBeingEdited());

        // An all-whitespace internal name is no name: NULL, so the admin's
        // "name, else title" fallback stays a single check.
        if ($this->has('name')) {
            $name = trim((string) $this->input('name'));

            $this->merge(['name' => $name === '' ? null : $name]);
        }

        if (! $this->has('slug')) {
            return;
        }

        $slug = SpecialOffer::normaliseTypedSlug((string) $this->input('slug'));

        $this->merge(['slug' => $slug === '' ? null : $slug]);
    }

    /**
     * The offer this request is editing, or null if the route carries none.
     *
     * Read from the ROUTE rather than re-queried: Laravel has already resolved
     * the binding by the time prepareForValidation() runs, so this is the same
     * instance the controller will act on and costs no query.
     *
     * BOTH SPELLINGS ARE TRIED, and that is not belt-and-braces — the two
     * genuinely differ in this application. `Route::apiResource('special-offers')`
     * names its parameter `special_offer` (Laravel's own snake_case default),
     * while the bespoke routes declared beside it — `/duplicate`,
     * `/site-contents` — were written by hand as `{specialOffer}`. Checking only
     * the camelCase one returned null on every PUT, so every update read as
     * "uncategorised, box unticked" and silently cleared the free-spin pair.
     * Found by test_a_partial_update_does_not_wipe_the_pair on 2026-12-28.
     *
     * The null branch covers a request constructed outside routing, which the
     * test suite does.
     */
    private function offerBeingEdited(): ?SpecialOffer
    {
        foreach (['special_offer', 'specialOffer'] as $parameter) {
            $offer = $this->route($parameter);

            if ($offer instanceof SpecialOffer) {
                return $offer;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slug.unique' => 'Another offer already uses that link. Pick a different one.',
            'slug.regex'  => 'A link may only contain lowercase letters, numbers, hyphens and underscores.',
            ...$this->freeSpinMessages(),
        ];
    }
}
