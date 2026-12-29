<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\VerificationPromotionEmail;
use App\Services\PostVerificationPromotionEmailService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin VerificationPromotionEmail
 *
 * Mirrors {@see SitePromotionEmailResource} (minus site_id, which this global
 * template has no concept of) and adds the settings.
 *
 * No credential VALUE is ever exposed here — only the id of the selected key and
 * its display name. The API keys themselves are `encrypted` casts hidden on
 * their own models and must never reach an admin response.
 */
class VerificationPromotionEmailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'from_name'         => $this->from_name,
            'from_email'        => $this->from_email,
            'subject'           => $this->subject,
            'preheader'         => $this->preheader,
            'hero_image_url'    => $this->hero_image_url,
            'hero_url'          => $this->hero_url,
            'top_button_text'   => $this->top_button_text,
            'top_button_url'    => $this->top_button_url,
            'heading'           => $this->heading,
            'intro_text'        => $this->intro_text,
            'intro_text_font_size'        => $this->intro_text_font_size,
            'intro_text_background_color' => $this->intro_text_background_color,
            // Bounds, so the admin's number input takes them from the server.
            'intro_text_min_size'         => VerificationPromotionEmail::INTRO_TEXT_MIN_SIZE,
            'intro_text_max_size'         => VerificationPromotionEmail::INTRO_TEXT_MAX_SIZE,
            'intro_text_default_size'     => VerificationPromotionEmail::INTRO_TEXT_DEFAULT_SIZE,
            'button_text_font_size'       => $this->button_text_font_size,
            'button_text_min_size'        => VerificationPromotionEmail::BUTTON_TEXT_MIN_SIZE,
            'button_text_max_size'        => VerificationPromotionEmail::BUTTON_TEXT_MAX_SIZE,
            'button_text_default_size'    => VerificationPromotionEmail::BUTTON_TEXT_DEFAULT_SIZE,
            'secondary_text'    => $this->secondary_text,
            'cta_button_text'   => $this->cta_button_text,
            'cta_button_url'    => $this->cta_button_url,
            'disclaimer_text'   => $this->disclaimer_text,
            'unsubscribe_label' => $this->unsubscribe_label,
            // Blocks currently switched off. Their text is still stored, so the
            // admin restores one by removing it from this list — nothing to retype.
            'hidden_blocks'     => array_values(array_keys(array_filter(
                $this->visibleBlocks(),
                static fn (bool $visible): bool => ! $visible,
            ))),
            // The full catalogue, so the editor knows what is hideable without
            // duplicating the list on the client.
            'optional_blocks'   => VerificationPromotionEmail::OPTIONAL_BLOCKS,
            // The remembered preview site, so the editor reopens on the one the
            // admin last chose instead of resetting to the first registered site.
            // No site field of any kind: this template always renders with the
            // fixed Winpalack branding from config, so the editor has no site
            // picker and the `preview_site_id` column that backed it is gone.

            // ── New design components ─────────────────────────────────────
            'header_brand_text'         => $this->header_brand_text,
            'eyebrow_text'              => $this->eyebrow_text,

            'confirmation_text'         => $this->confirmation_text,
            'highlight_text'            => $this->highlight_text,
            // Always an array so the admin editor can bind to it directly.
            'offer_terms'               => $this->offer_terms ?? [],
            'responsible_notice_text'   => $this->responsible_notice_text,
            'footer_tagline'            => $this->footer_tagline,
            // Always an array so the admin editor can bind to it directly.
            'footer_links'              => $this->footer_links ?? [],
            // Read-only: the brand site's active Social Links the Follow row
            // shows. Managed on the admin's Social Links page, not here.
            'social_links'              => app(PostVerificationPromotionEmailService::class)->socialLinks(),
            // Read-only: the public origin this email is SENT AS — the fixed
            // brand's, never the subscriber's site, exactly as {{site_url}}
            // resolves here. The editor writes an uploaded hero image under it
            // (`<brand_site_url>/media/<path>`) so the artwork is served from
            // the sending domain rather than from the shared API host.
            'brand_site_url'            => PostVerificationPromotionEmailService::brand()['site_url'],
            'affiliate_disclosure_text' => $this->affiliate_disclosure_text,
            // Footer legal / contact lines
            'reason_text'               => $this->reason_text,
            'age_disclaimer_text'       => $this->age_disclaimer_text,
            'postal_address'            => $this->postal_address,
            'contact_email'             => $this->contact_email,
            'email_preferences_label'   => $this->email_preferences_label,
            'email_preferences_url'     => $this->email_preferences_url,
            'copyright_text'            => $this->copyright_text,

            ...collect(VerificationPromotionEmail::COLOR_DEFAULTS)
                ->map(fn (string $default, string $field): string => (string) ($this->{$field} ?: $default))
                ->all(),

            // ── Settings ─────────────────────────────────────────────────
            'active'            => $this->active,
            'delay_minutes'     => (int) $this->delay_minutes,

            /*
             * WHAT A LIST NEEDS. This table held one row until 2026-12-28.
             *
             * `activated_at` is the backfill line: with `include_existing` off,
             * nobody whose due time fell before this instant is ever mailed.
             * Re-stamped on every activation, and read-only from the client —
             * only the activate endpoint writes it.
             */
            /*
             * ANOTHER campaign aimed at exactly the same people, by name, or
             * null.
             *
             * Not an error — both campaigns are valid and the selector is
             * deterministic. What it warns about is that one of the two
             * SILENTLY NEVER SENDS: the tie is broken by lowest id, and nothing
             * else on the screen would reveal it.
             *
             * Computed per row. The lists here are a handful of campaigns, and
             * the alternative — a map threaded through the controller — could
             * go stale between the listing and the save.
             */
            'overlaps_with' => $this->overlappingCampaignName(),
            'name'             => $this->name,
            'include_existing' => (bool) $this->include_existing,
            'activated_at'     => $this->activated_at?->toISOString(),

            /*
             * TARGETING — which countries and which free spins. Identical in
             * shape to BonusTemplateResource, because one selector reads both
             * sections and the two editors share a panel.
             *
             * `default_country` and `country_ids` are mutually exclusive by
             * validation; the ids are sent even when empty so the editor can
             * tell "the default campaign" from "a country campaign whose list
             * failed to load". The two pseudo-rows (`europe`, `worldwide`) are
             * ordinary members of `countries` and each is a TIER of its own.
             */
            'default_country' => (bool) $this->default_country,
            'country_ids'     => $this->whenLoaded(
                'countries',
                fn (): array => $this->countries->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all(),
            ),
            'countries' => $this->whenLoaded(
                'countries',
                fn (): array => $this->countries->map(static fn ($c): array => [
                    'id'         => (int) $c->id,
                    'name'       => $c->name,
                    'slug'       => $c->slug,
                    'code'       => $c->code,
                    'image_path' => $c->image_path,
                ])->all(),
            ),
            'for_free_spin_offer'  => (bool) $this->for_free_spin_offer,
            'all_free_spins_types' => (bool) $this->all_free_spins_types,
            'free_spins_type_id'   => $this->free_spins_type_id === null ? null : (int) $this->free_spins_type_id,
            'free_spins_type'      => $this->whenLoaded('freeSpinsType', fn () => $this->freeSpinsType?->name),
            'provider'          => $this->provider,
            'sendgrid_key_id'   => $this->sendgrid_key_id,
            'mailgun_key_id'    => $this->mailgun_key_id,
            'max_delay_minutes' => VerificationPromotionEmail::MAX_DELAY_MINUTES,

            // Whether SENDGRID_API_KEY is set on this server, so the admin can
            // hide the SendGrid option when there is nothing to send with —
            // the same rule the UI applies to a provider with no stored keys.
            // A boolean only: it reveals that a key exists, never its value.
            'sendgrid_env_available' => trim((string) config('mail.mailers.sendgrid.key', '')) !== '',

            'from_domain'       => (string) config('services.sendgrid.from_domain', 'example.com'),
            'created_at'        => $this->created_at,
            'updated_at'        => $this->updated_at,
        ];
    }
}
