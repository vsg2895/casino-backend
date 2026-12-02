<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One receiver tag, with how many addresses of each list carry it.
 *
 * The counts are attached by the controller as a plain attribute rather than
 * loaded per row: three COUNT queries per tag would make a page of twenty tags
 * sixty queries.
 */
class ReceiverTagResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array<string, int> $counts */
        $counts = is_array($this->resource->getAttribute('list_counts'))
            ? $this->resource->getAttribute('list_counts')
            : [];

        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'slug'        => $this->slug,
            'description' => $this->description,

            // Per list, and the total across all three. Zero is reported, not
            // omitted: a tag with no addresses is a normal state — it was just
            // created, or its import is still running.
            'counts'      => [
                'mailgun_receivers'  => (int) ($counts['mailgun_receiver'] ?? 0),
                'sendgrid_receivers' => (int) ($counts['sendgrid_receiver'] ?? 0),
                'warmup_emails'      => (int) ($counts['warmup_email'] ?? 0),
                'total'              => array_sum(array_map('intval', $counts)),
            ],

            'created_at'  => $this->created_at?->toIso8601String(),
            'updated_at'  => $this->updated_at?->toIso8601String(),
        ];
    }
}
