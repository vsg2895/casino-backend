<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Resources;

use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\BonusSnapshot;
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

            'bonus_id' => $this->bonus_id,
            // Null once the offer has been deleted. The snapshot below is what
            // the email renders from, so losing this does not break the
            // template — it only removes the "Refresh from bonus" source.
            'bonus'    => $this->whenLoaded(
                'bonus',
                fn (): ?array => $this->bonus === null ? null : [
                    'id'    => $this->bonus->id,
                    'title' => $this->bonus->title,
                    'slug'  => $this->bonus->slug,

                    // WHICH casino's bonus. Titles repeat across brands —
                    // "Daily Cashback" exists on half of them — so a title on
                    // its own does not identify the offer a campaign carries.
                    'casino' => $this->bonus->relationLoaded('casino') && $this->bonus->casino !== null
                        ? ['id' => $this->bonus->casino->id, 'name' => $this->bonus->casino->name]
                        : null,
                ],
            ),

            /*
             * The frozen offer. Sent in full so the editor can show exactly
             * what each `{{bonus_*}}` placeholder will resolve to, rather than
             * making the operator guess from the offer page.
             */
            'bonus_snapshot' => $this->bonus_snapshot ?? [],

            /*
             * Whether the live offer has moved on since the snapshot was taken
             * — what the "Refresh from bonus" button is for. Only computed when
             * the bonus is loaded; absent is not "fresh", it is "not asked".
             */
            'bonus_is_stale' => $this->whenLoaded('bonus', fn (): bool => $this->snapshotIsStale()),

            'from_name'  => $this->from_name,
            'from_email' => $this->from_email,

            /*
             * The message, block by block — the same structure the
             * post-verification promotion has. An empty block is sent as
             * empty, not omitted: the editor binds a field to each one and a
             * missing key would bind to undefined.
             */
            'subject'         => $this->subject,
            'preheader'       => $this->preheader,
            'eyebrow_text'    => $this->eyebrow_text,
            'heading'         => $this->heading,
            'intro_text'      => $this->intro_text,
            'hero_image_url'  => $this->hero_image_url,
            'hero_url'        => $this->hero_url,
            'cta_button_text' => $this->cta_button_text,
            'cta_button_url'  => $this->cta_button_url,
            'highlight_text'  => $this->highlight_text,
            'offer_terms'     => $this->offer_terms ?? [],
            'secondary_text'  => $this->secondary_text,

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
     * Does the live offer differ from what was frozen?
     *
     * Compared field by field against a freshly taken snapshot rather than on a
     * timestamp: an offer saved with no changes bumps `updated_at` and would
     * otherwise light this up for nothing, which trains the operator to ignore
     * it.
     */
    private function snapshotIsStale(): bool
    {
        if ($this->bonus === null) {
            return false;
        }

        $stored = $this->bonus_snapshot ?? [];
        // The branding site, because it decides the offer link: a campaign
        // moved to another brand IS stale until the link is re-resolved.
        $live = BonusSnapshot::take($this->bonus, (int) $this->site_id);

        foreach ($live as $field => $value) {
            if (trim((string) ($stored[$field] ?? '')) !== $value) {
                return true;
            }
        }

        return false;
    }
}
