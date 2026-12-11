<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\UnsubscribeEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin UnsubscribeEntry */
class UnsubscribeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            // Unique across the feed; `id` alone is not (see UnsubscribeEntry).
            'key'     => $this->resource->key(),
            'source'  => $this->source,
            'id'      => $this->id,
            'site_id' => $this->site?->id,
            // Four fields, not a SiteResource: the feed loads sites with a
            // narrow column list, and that resource reads two dozen of them.
            'site'    => $this->site === null ? null : [
                'id'     => $this->site->id,
                'name'   => $this->site->name,
                'slug'   => $this->site->slug,
                'domain' => $this->site->domain,
            ],
            'email'           => $this->email,
            'type'            => $this->type,
            'unsubscribed_at' => $this->unsubscribedAt,
        ];
    }
}
