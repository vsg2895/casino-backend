<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\WarmupEmail;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin WarmupEmail */
class WarmupEmailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'    => $this->id,
            'email' => $this->email,

            // When this address was last SUCCESSFULLY contacted; null = never.
            // Exposed because it is what the cooldown filter reads — without it
            // the admin cannot tell why an address was skipped by a run.
            'last_sent_at' => $this->last_sent_at,

            // The list gained its own opt-out link in 2026-12. Null = still on
            // the list; a timestamp means this address used it, and every
            // selection path has excluded it since.
            'unsubscribed_at' => $this->unsubscribed_at,

            /*
             * The tags on this address. Present only when the caller eager-
             * loaded them; an address with none is the ordinary case.
             */
            'tags' => ReceiverTagResource::collection($this->whenLoaded('tags')),

            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
