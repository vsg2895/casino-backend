<?php

declare(strict_types=1);

namespace App\Http\Resources;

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
            'region'       => $this->region,
            'city'         => $this->city,
            'created_at' => $this->created_at,
            'deleted_at' => $this->deleted_at,
        ];
    }
}
