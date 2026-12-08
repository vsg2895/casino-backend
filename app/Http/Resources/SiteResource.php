<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\LegalIdentity;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'name'             => $this->name,
            'slug'             => $this->slug,
            'domain'           => $this->domain,
            'positioning'      => $this->positioning,
            'revalidation_url' => $this->revalidation_url,
            'settings'         => $this->settings,
            'active'           => $this->active,
            'newsletter_emails_enabled' => (bool) $this->newsletter_emails_enabled,
            // Coalesced, never the raw column: a legacy NULL means "inherit",
            // and the admin's dropdown must be able to select what it is given.
            'operator_line_mode' => $this->resource->operatorLineMode(),
            // Feature switches. Both default false — a new feature never
            // switches itself on for a live domain.
            'countries_enabled' => (bool) $this->countries_enabled,
            // Countries whose page this site keeps out of search engines.
            // Loaded by the admin SiteController only.
            'noindex_country_ids' => $this->whenLoaded('noindexCountries', fn (): array => $this->noindexCountries->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all()),
            'reviews_enabled'   => (bool) $this->reviews_enabled,
            'review_auto_publish' => (bool) $this->review_auto_publish,
            'operator_profile_enabled' => (bool) $this->operator_profile_enabled,
            'byline_enabled'    => (bool) $this->byline_enabled,
            'guides_enabled'    => (bool) $this->guides_enabled,
            'news_enabled'      => (bool) $this->news_enabled,
            'bonus_enabled'     => (bool) $this->bonus_enabled,
            // Casino/offer pages without this site's own description are noindexed
            // and left out of its sitemap (SiteContentResolver).
            'noindex_without_override' => (bool) $this->noindex_without_override,
            // The site whose casino/offer text is the shared default; it never
            // carries per-site overrides (config/site_content.php).
            'is_default_content_site' => $this->slug === config('site_content.default_site_slug'),
            // The discussion board at /forum, and the member area that /login
            // and /register belong to. Both were previously absent from this
            // resource, which left `forum_enabled` unreachable from the admin
            // and settable only by a seeder that refuses to run in production.
            'forum_enabled'     => (bool) $this->forum_enabled,
            'accounts_enabled'  => (bool) $this->accounts_enabled,
            'author_name'       => $this->author_name,
            'author_role'       => $this->author_role,
            'author_bio'        => $this->author_bio,
            'author_avatar_path' => $this->author_avatar_path,
            'methodology_page_slug' => $this->methodology_page_slug,
            'legal_entity_name'  => $this->legal_entity_name,
            'registered_address' => $this->registered_address,
            'company_number'     => $this->company_number,
            'governing_law'      => $this->governing_law,
            'contact_email'      => $this->contact_email,
            'support_email'      => $this->support_email,
            'privacy_email'      => $this->privacy_email,
            'analytics_provider' => $this->analytics_provider,
            // Required identity fields still empty — the admin's warning. The
            // public site hides the matching lines meanwhile.
            'legal_identity_missing' => LegalIdentity::missingFor($this->resource),
            // Cache health, for the sites list. Null until the first attempt.
            'last_revalidated_at'      => $this->last_revalidated_at,
            'last_revalidation_status' => $this->last_revalidation_status,
            'last_revalidation_error'  => $this->last_revalidation_error,
            'created_at'       => $this->created_at,
            'updated_at'       => $this->updated_at,
            // api_key is never included — $hidden on the model is the last line of defence,
            // but we keep it explicit here so a reviewer can audit the contract in one place.
        ];
    }
}
