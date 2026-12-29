<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Resources;

use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\BonusSnapshot;
use App\BonusTemplates\Services\BonusTemplateEmailService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BonusTemplate */
class BonusTemplateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'   => $this->id,
            'name' => $this->name,

            /*
             * Which SHAPE this campaign is: `single` (one casino, through the
             * `{{bonus_*}}` placeholders) or `multi` (the offer list below).
             *
             * Coalesced rather than sent as stored: a campaign written before
             * the column existed has no layout, and the editor binds a radio
             * to this — null would select neither and the first save would
             * send null back.
             */
            'layout' => $this->layout ?? BonusTemplate::LAYOUT_SINGLE,

            /*
             * THE BRANDING SITE, and only that. It decides the from name, the
             * from address, the palette, the links and the footer. It does not
             * decide who receives the message — `recipient_scope` below does,
             * and defaults to the whole network. Two fields, deliberately, and
             * the admin screen labels them apart for the same reason.
             */
            'site_id' => $this->site_id,
            'site'    => $this->whenLoaded(
                'site',
                fn (): ?array => $this->site === null ? null : [
                    'id'     => $this->site->id,
                    'name'   => $this->site->name,
                    'slug'   => $this->site->slug,
                    'domain' => $this->site->domain,
                ],
            ),

            'casino_id' => $this->casino_id,
            // Null once the offer has been deleted. The snapshot below is what
            // the email renders from, so losing this does not break the
            // template — it only removes the "Refresh from bonus" source.
            'casino'   => $this->whenLoaded(
                'casino',
                fn (): ?array => $this->casino === null ? null : [
                    'id'   => $this->casino->id,
                    'name' => $this->casino->name,
                    'slug' => $this->casino->slug,
                    // The headline bonus, which is what the campaign is
                    // about — the list screen names both.
                    'bonuses' => $this->casino->bonuses,
                ],
            ),

            /*
             * The frozen offer. Sent in full so the editor can show exactly
             * what each `{{bonus_*}}` placeholder will resolve to, rather than
             * making the operator guess from the offer page.
             */
            'bonus_snapshot' => $this->bonus_snapshot ?? [],

            /*
             * The offer list of a multi campaign, as stored — every row with
             * its frozen name, logo and link beside the lines the operator
             * wrote, because the editor shows all of them.
             *
             * Always a list, never null: the screen iterates it.
             */
            'bonus_rows' => $this->rows(),

            /*
             * Whether the live offer has moved on since the snapshot was taken
             * — what the "Refresh from bonus" button is for. Only computed when
             * the bonus is loaded; absent is not "fresh", it is "not asked".
             */
            'bonus_is_stale' => $this->whenLoaded('casino', fn (): bool => $this->snapshotIsStale()),

            'from_name'  => $this->from_name,
            'from_email' => $this->from_email,

            /*
             * The message, block by block — the same structure the
             * post-verification promotion has. An empty block is sent as
             * empty, not omitted: the editor binds a field to each one and a
             * missing key would bind to undefined.
             */
            ...$this->blocks(),

            /*
             * What the campaign would render if it overrode nothing.
             *
             * The new footer, disclaimer and palette columns are nullable, and
             * null means INHERIT the branding site — so the editor cannot show
             * a bare empty input and call it the truth. This is what the
             * placeholder text and the colour pickers display, and it is why
             * clearing a field in the admin is a safe thing to do: it returns
             * the campaign to the brand rather than blanking the email.
             *
             * Recomputed per branding site, so switching the Brand picker
             * changes what the editor offers to fall back to.
             */
            'inherited' => $this->inherited(),

            'audience'        => $this->audience,
            'recipient_scope' => $this->recipient_scope,
            /*
             * The chosen sites, or an empty list under `all_sites`.
             *
             * Empty rather than "every site's id" on purpose: `all_sites` keeps
             * meaning all sites as the network grows, and sending today's ids
             * would invite the screen to persist them as a selection.
             */
            'recipient_site_ids' => $this->whenLoaded(
                'recipientSites',
                fn (): array => $this->recipientSites->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all(),
            ),

            /*
             * TARGETING — which countries and which free spins.
             *
             * `default_country` and `country_ids` are mutually exclusive by
             * validation, and the ids are sent even when empty so the editor can
             * tell "the default campaign" from "a country campaign whose list
             * failed to load".
             *
             * `countries` carries the whole rows the panel renders — name, flag
             * and code — so the editor need not hold its own copy of the grid to
             * print a selection. The two pseudo-rows (`europe`, `worldwide`) are
             * ordinary members of it; each is a TIER of its own in the selector,
             * so a campaign for Germany still beats a Worldwide one for a German.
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
            // The NAME too, so a list row can say what it is aimed at without
            // holding its own copy of the types table.
            'free_spins_type'      => $this->whenLoaded('freeSpinsType', fn () => $this->freeSpinsType?->name),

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
            'delay_days'       => (int) $this->delay_days,
            'include_existing' => (bool) $this->include_existing,

            'is_active'    => (bool) $this->is_active,
            // The backfill line: with `include_existing` off, nobody whose due
            // time fell before this instant is ever mailed. Re-stamped on every
            // activation.
            'activated_at' => $this->activated_at,

            /*
             * Delivery so far, when the controller counted it. One query for
             * the whole listing rather than a count per row — see the
             * controller's `withCount`.
             */
            'sent_count'   => $this->whenCounted('sentSends', fn (): int => (int) $this->sent_sends_count),
            'failed_count' => $this->whenCounted('failedSends', fn (): int => (int) $this->failed_sends_count),
            'queued_count' => $this->whenCounted('queuedSends', fn (): int => (int) $this->queued_sends_count),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * Every editable block, from the model's own list.
     *
     * Enumerated from `MESSAGE_FIELDS` rather than written out: the editor
     * binds an input to each key, and a block added to the model but forgotten
     * here would save correctly, render correctly in the email, and be
     * invisible in the form that is supposed to control it — the quietest of
     * the three possible bugs.
     *
     * The JSON blocks are coalesced to `[]` and never null, because the screen
     * iterates them; everything else is sent as stored, null included, since
     * null is a meaningful value here (inherit) and `''` is not the same thing.
     *
     * @return array<string, mixed>
     */
    private function blocks(): array
    {
        $out = [];

        foreach (BonusTemplate::MESSAGE_FIELDS as $field) {
            $value = $this->resource->getAttribute($field);

            $out[$field] = match ($field) {
                'offer_terms', 'footer_links', 'hidden_blocks' => $value ?? [],
                default => $value,
            };
        }

        return $out;
    }

    /**
     * The branding site's values for every field a null column falls back to.
     *
     * Read-only and derived — the editor shows these as placeholders and as the
     * colour pickers' starting values, and saves nothing from them unless the
     * operator actually changes one.
     *
     * Built through the SAME service the mailer uses, so what the editor calls
     * "inherited" is literally what the email will contain. A second
     * implementation here would be a second source of truth, and the two would
     * drift the first time a fallback changed.
     *
     * @return array<string, mixed>
     */
    private function inherited(): array
    {
        $site = $this->resource->site;

        if ($site === null) {
            return [];
        }

        $branding = app(BonusTemplateEmailService::class)->branding($site);

        $out = [];

        foreach (['postal_address', 'contact_email', 'copyright_text', 'disclaimer_text', 'unsubscribe_label'] as $field) {
            $out[$field] = (string) $branding->getAttribute($field);
        }

        // The resolved palette for a campaign that overrides nothing — which is
        // what the pickers must show, since a null column is not a colour.
        $blank = new BonusTemplate(['site_id' => $site->id]);
        $blank->setRelation('site', $site);

        $out['colors'] = app(BonusTemplateEmailService::class)->paletteFor($blank, $branding);

        return $out;
    }

    /**
     * Does the live offer differ from what was frozen?
     *
     * Compared field by field against a freshly taken snapshot rather than on a
     * timestamp: an offer saved with no changes bumps `updated_at` and would
     * otherwise light this up for nothing, which trains the operator to ignore
     * it.
     */
    private function snapshotIsStale(): bool
    {
        if ($this->casino === null) {
            return false;
        }

        $stored = $this->bonus_snapshot ?? [];
        // The branding site, because it decides the offer link: a campaign
        // moved to another brand IS stale until the link is re-resolved.
        $live = BonusSnapshot::take($this->casino, (int) $this->site_id);

        foreach ($live as $field => $value) {
            if (trim((string) ($stored[$field] ?? '')) !== $value) {
                return true;
            }
        }

        return false;
    }
}
