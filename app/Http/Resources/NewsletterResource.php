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
