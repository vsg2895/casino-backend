<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSiteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $siteId = $this->route('site')?->id;

        return [
            'name'             => ['sometimes', 'string', 'max:255'],
            'domain'           => ['sometimes', 'string', 'max:253', Rule::unique('sites', 'domain')->ignore($siteId)->withoutTrashed()],
            // One short sentence saying what makes this brand different. It is
            // woven into every generated legal page's meta description, so the
            // eleven standard pages stop reading identically across domains.
            'positioning'      => ['nullable', 'string', 'max:200'],
            'revalidation_url' => ['nullable', 'url', 'max:500'],
            'settings'         => ['nullable', 'array'],
            'active'           => ['sometimes', 'boolean'],
            // Off keeps the signup form and the stored subscriber; only the
            // outbound mail stops.
            'newsletter_emails_enabled' => ['sometimes', 'boolean'],
            // Whether this site's email carries the "operated by" line:
            // inherit the network switch, or pin it on or off. See
            // App\Models\Site::OPERATOR_LINE_MODES.
            'operator_line_mode' => ['sometimes', Rule::in(Site::OPERATOR_LINE_MODES)],
            'countries_enabled' => ['sometimes', 'boolean'],
            // The countries whose page this site marks `noindex` and leaves
            // out of its sitemap. The whole set: what is sent replaces it.
            'noindex_country_ids'   => ['sometimes', 'array'],
            'noindex_country_ids.*' => ['integer', 'distinct', Rule::exists('countries', 'id')],
            'reviews_enabled'   => ['sometimes', 'boolean'],
            'review_auto_publish' => ['sometimes', 'boolean'],
            'operator_profile_enabled' => ['sometimes', 'boolean'],
            // Editorial identity. The switch and the name validate
            // independently, but Site::editorialAuthor() refuses to publish a
            // byline without a name.
            'byline_enabled'    => ['sometimes', 'boolean'],
            'guides_enabled'    => ['sometimes', 'boolean'],
            'news_enabled'      => ['sometimes', 'boolean'],
            'bonus_enabled'     => ['sometimes', 'boolean'],
            'noindex_without_override' => ['sometimes', 'boolean'],
            'forum_enabled'     => ['sometimes', 'boolean'],
            'accounts_enabled'  => ['sometimes', 'boolean'],
            'author_name'       => ['nullable', 'string', 'max:120'],
            'author_role'       => ['nullable', 'string', 'max:120'],
            'author_bio'        => ['nullable', 'string', 'max:2000'],
            'author_avatar_path' => ['nullable', 'string', 'max:500'],
            'methodology_page_slug' => ['nullable', 'string', 'max:120'],
            // Legal identity. All optional: an empty field hides its line on
            // the public site and shows a warning in the admin, so nothing has
            // to be invented to save the form.
            'legal_entity_name'  => ['nullable', 'string', 'max:200'],
            'registered_address' => ['nullable', 'string', 'max:500'],
            'company_number'     => ['nullable', 'string', 'max:60'],
            'governing_law'      => ['nullable', 'string', 'max:120'],
            'contact_email'      => ['nullable', 'email', 'max:190'],
            'support_email'      => ['nullable', 'email', 'max:190'],
            'privacy_email'      => ['nullable', 'email', 'max:190'],
            // By name, e.g. "Google Analytics" — printed in the Privacy and
            // Cookie policies. Empty = the site runs none, and says so.
            'analytics_provider' => ['nullable', 'string', 'max:120'],
        ];
        // api_key is intentionally absent — it can only change via rotateKey
    }
}
