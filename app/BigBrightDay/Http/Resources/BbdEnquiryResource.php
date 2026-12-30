<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Resources;

use App\BigBrightDay\Models\BbdEnquiry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One "Plan an event with us" submission, for the admin list. @mixin BbdEnquiry */
class BbdEnquiryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'email'          => $this->email,
            'event_type'     => $this->event_type,
            'preferred_date' => $this->preferred_date?->toDateString(),
            'message'        => $this->message,
            'handled_at'     => $this->handled_at?->toIso8601String(),
            'created_at'     => $this->created_at?->toIso8601String(),
            // `ip` and `user_agent` are kept for abuse handling only and are
            // $hidden on the model; an operator reading enquiries has no use
            // for them and a resource is the wrong place to start leaking them.
        ];
    }
}
