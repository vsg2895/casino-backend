<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\ValidatesFreeSpinOffer;
use Illuminate\Foundation\Http\FormRequest;

class StoreSpecialOfferRequest extends FormRequest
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
            'casino_id'          => ['required', 'integer', 'exists:casinos,id'],
            'bonus_category_id' => ['nullable', 'integer', 'exists:bonus_categories,id'],
            'title'              => ['required', 'string', 'max:255'],
            // The admin's own label for the row — optional, never published.
            // Blank is stored as NULL so "no name" is one value, not two, and
            // the admin's fallback to the title is a single check.
            'name'               => ['nullable', 'string', 'max:255'],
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

    /** @return array<string, string> */
    public function messages(): array
    {
        return $this->freeSpinMessages();
    }

    /**
     * An all-whitespace internal name is no name.
     *
     * Stored as NULL rather than "", so the admin's "name, else title" fallback
     * is one check and a row cannot be half-named.
     */
    protected function prepareForValidation(): void
    {
        // No existing row on a create, so the effective category and flag are
        // whatever the payload says.
        $this->normaliseFreeSpinInput();

        if (! $this->has('name')) {
            return;
        }

        $name = trim((string) $this->input('name'));

        $this->merge(['name' => $name === '' ? null : $name]);
    }
}
