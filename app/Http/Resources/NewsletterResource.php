<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\Countries;
use App\Support\DeviceProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NewsletterResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'site_id'    => $this->site_id,
            'site'       => new SiteResource($this->whenLoaded('site')),
            'email'      => $this->email,
            'full_name'  => $this->full_name,
            'verified'   => (bool) $this->verified,
            // When they clicked the verify link. NULL for anyone who never did,
            // and for rows that predate the column. The post-verification
            // promotion delay is measured from this.
            'verified_at' => $this->verified_at,
            /*
             * WHERE they signed up from.
             *
             * `ip_source` travels WITH the address because it is what makes the
             * country readable: `site_reported` means the site named the
             * visitor's own address, anything else — `remote_addr` above all —
             * means the value is a hop of ours and the country beside it is a
             * datacentre. The admin table says which, rather than printing a
             * flag it cannot stand behind. NULL on every row that predates the
             * columns, and null is honest there: nothing was recorded.
             */
            'ip_address'   => $this->ip_address,
            'ip_source'    => $this->ip_source,
            'country_code' => $this->country_code,
            'country'      => $this->country,

            /*
             * What the SUBSCRIBER said, beside what their address resolved to.
             *
             * Published as a separate pair rather than folded into the two
             * above, because the interesting case is when they DISAGREE: an
             * address in Frankfurt under a subscriber who chose Austria is a
             * traveller or a VPN, and collapsing the two would hide exactly
             * that. Null on most rows and that is normal — the field is
             * optional on the form.
             *
             * The NAME is derived here rather than stored, so a country that
             * gets renamed is renamed on every row at once. Null code gives a
             * null name, never an empty string, so the client can tell "not
             * stated" from "stated as nothing".
             */
            'declared_country_code' => $this->declared_country_code,
            'declared_country'      => Countries::name($this->declared_country_code),
            /*
             * WHERE ON THE SITE they subscribed, and what that page promised.
             *
             * `source_path` is on every row the client told us about; the other
             * three are a SNAPSHOT of the offer, taken at the moment of signup
             * and never refreshed. Editing that offer afterwards does not change
             * them, by instruction — what somebody was offered when they handed
             * over their address is a historical fact.
             *
             * The offer's TITLE travels with its id so the list can name it
             * without a second request. `whenLoaded`, because only the admin
             * listing eager-loads the relation and the offer may since have been
             * deleted (the foreign key is nullOnDelete, so the snapshot survives
             * a deleted offer and the title does not).
             *
             * The free-spin TYPE is the field the whole targeting chain compares,
             * so its name is resolved here rather than left as an id for a client
             * to look up.
             */
            'source_path'               => $this->source_path,
            'special_offer_id'          => $this->special_offer_id === null ? null : (int) $this->special_offer_id,
            'special_offer_title'       => $this->whenLoaded('specialOffer', fn () => $this->specialOffer?->title),
            'signup_is_free_spin_offer' => (bool) $this->signup_is_free_spin_offer,
            'signup_free_spins_type_id' => $this->signup_free_spins_type_id === null
                ? null
                : (int) $this->signup_free_spins_type_id,
            'signup_free_spins_type'    => $this->whenLoaded(
                'signupFreeSpinsType',
                fn () => $this->signupFreeSpinsType?->name,
            ),
            'region'       => $this->region,
            'city'         => $this->city,
            /*
             * WHAT they signed up from, beside where.
             *
             * The whole normalised profile, plus a one-line summary built by
             * the same class that wrote it — so the list cell, a detail panel
             * and any future export all say the same thing rather than each
             * assembling their own sentence from the parts.
             *
             * NULL on every row that predates the column, and on any signup
             * whose client sent nothing (JavaScript off, a cached page, a
             * direct API call). Null is honest there: nothing was recorded, as
             * distinct from an empty object, which would claim we asked.
             */
            'device'         => $this->signup_device,
            'device_summary' => DeviceProfile::summary($this->signup_device),
            'created_at' => $this->created_at,
            'deleted_at' => $this->deleted_at,
        ];
    }
}
