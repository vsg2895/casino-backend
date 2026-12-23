<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\DeviceProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One visit.
 *
 * The list and the detail view share this resource; the heavier fields are
 * gated on the route so a page of 50 rows does not carry 50 raw header blobs.
 */
class SpecialOfferVisitResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $detail = $request->routeIs('*.show');
        $primary = $this->primaryIpRow();

        return [
            'id'               => $this->id,
            'visit_uuid'       => $this->visit_uuid,
            'created_at'       => $this->created_at?->toIso8601String(),

            'special_offer_id' => $this->special_offer_id,
            'special_offer'    => $this->whenLoaded('specialOffer', fn (): array => [
                'id'    => $this->specialOffer->id,
                'title' => $this->specialOffer->title,
                'slug'  => $this->specialOffer->slug,
                'casino' => $this->specialOffer->relationLoaded('casino') && $this->specialOffer->casino !== null
                    ? ['id' => $this->specialOffer->casino->id, 'name' => $this->specialOffer->casino->name]
                    : null,
            ]),

            'site'             => $this->whenLoaded('site', fn (): array => [
                'id'   => $this->site->id,
                'name' => $this->site->name,
                'slug' => $this->site->slug,
            ]),

            'primary_ip'       => $this->primary_ip,

            // Flattened onto the row so the list can show a country and an ISP
            // without the client walking the ips relation for every row.
            'country_code'     => $primary?->country_code,
            'country'          => $primary?->country,
            'city'             => $primary?->city,
            'isp'              => $primary?->isp,

            'ip_mismatch'      => $this->ip_mismatch,
            'vpn_suspected'    => $this->vpn_suspected,
            'is_proxy'         => $primary?->is_proxy ?? false,
            'is_hosting'       => $primary?->is_hosting ?? false,
            'unique_ip_count'  => $this->unique_ip_count,

            /*
             * HOW OFTEN THE LINK WAS OPENED.
             *
             * `open_count` is this row's own: the first open plus every repeat
             * the 30-minute dedup window folded into it. `ip_offer_opens` is
             * the same address against the same offer across ALL rows — the
             * number the screen's "Opens" column shows — and
             * `ip_offer_visits` says how many rows those opens are spread
             * over, which separates one person reloading from one person
             * coming back on four days.
             *
             * The two totals are added by SpecialOfferVisit::withIpOfferOpens()
             * and are absent on any query that does not apply it, so they fall
             * back to this row alone rather than silently reporting 0. A row
             * with no primary_ip gets the same fallback: an unknown address is
             * not an identity and is never grouped with other unknowns.
             */
            'open_count'       => (int) ($this->open_count ?? 1),
            // Phase three. 0 is a real answer — the page was opened and the
            // button was not pressed — so it is published rather than hidden.
            'claim_clicks'        => (int) ($this->claim_clicks ?? 0),
            'last_claim_click_at' => $this->last_claim_click_at?->toIso8601String(),
            'ip_offer_opens'   => $this->ipOfferTotal('ip_offer_opens', (int) ($this->open_count ?? 1)),

            /*
             * Clicks by THIS ADDRESS on THIS offer, across every visit it
             * made — the click counterpart of `ip_offer_opens`, so the two
             * read as one sentence about one visitor.
             *
             * Falls back to this row's own count, which is also what a row
             * with no resolvable address gets: an unknown address is not an
             * identity and must never be summed with other unknown ones.
             */
            'ip_offer_clicks'  => $this->ipOfferTotal('ip_offer_clicks', (int) ($this->claim_clicks ?? 0)),
            'ip_offer_visits'  => $this->ipOfferTotal('ip_offer_visits', 1),

            // The LAST open, not the first: created_at opened the row and
            // every repeat since has touched this.
            'last_opened_at'   => $this->updated_at?->toIso8601String(),

            // The two client probes, pulled out for their own columns.
            'client_ipv4'      => $this->typedIp('client_ipv4'),
            'client_ipv6'      => $this->typedIp('client_ipv6'),

            'device_type'      => $this->device_type,
            'browser'          => $this->browser,
            'os'               => $this->os,

            /*
             * The browser's OWN report, and a one-line summary of it, exactly
             * as NewsletterResource exposes a signup's device.
             *
             * The three fields above are parsed from the User-Agent and stay
             * where they are — the screen's filters query them. These two are
             * what the browser actually answered, which is a different and
             * better-founded fact, and the summary is built on the SERVER so
             * the table, the popover and any export cannot word it three ways.
             *
             * `device` is null for a row written before the column existed; the
             * admin renders that as a dash rather than as an empty table.
             */
            'device'           => $this->device,
            'device_summary'   => DeviceProfile::summary($this->device),
            'consent'          => $this->consent,

            // Soft signal: the browser's own zone against the one its address
            // geolocates to. Null means one of the two is unknown, which the
            // client must render differently from "they agree".
            'timezone_mismatch' => $this->timezoneMismatch(),

            'page_url'         => $this->when($detail, $this->page_url),
            'referer'          => $this->when($detail, $this->referer),
            'user_agent'       => $this->when($detail, $this->user_agent),
            'accept_language'  => $this->when($detail, $this->accept_language),
            'browser_timezone' => $this->when($detail, $this->browser_timezone),
            'screen_size'      => $this->when($detail, $this->screen_size),
            'platform'         => $this->when($detail, $this->platform),
            'headers_raw'      => $this->when($detail, $this->headers_raw),

            'ips'              => SpecialOfferVisitIpResource::collection($this->whenLoaded('ips')),
        ];
    }

    /**
     * One of the aggregates from withIpOfferOpens(), or the fallback when the
     * query did not add it or the row has no address to group by.
     */
    private function ipOfferTotal(string $attribute, int $fallback): int
    {
        $value = $this->resource->getAttribute($attribute);

        if ($this->primary_ip === null || $value === null) {
            return $fallback;
        }

        return (int) $value;
    }

    private function typedIp(string $type): ?string
    {
        if (! $this->relationLoaded('ips')) {
            return null;
        }

        return $this->ips->firstWhere('type', $type)?->ip;
    }
}
