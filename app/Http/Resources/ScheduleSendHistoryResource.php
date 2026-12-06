<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\EmailSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One row of Email History → Schedules. */
class ScheduleSendHistoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'email_schedule_id' => $this->email_schedule_id,
            // The name at send time, so a renamed or deleted schedule still reads.
            'schedule_name'     => $this->schedule_name,
            'site_id'           => $this->site_id,
            'site_name'         => $this->whenLoaded('site', fn () => $this->site?->name),
            'audience'          => $this->audience,
            'audience_label'    => EmailSchedule::AUDIENCE_LABELS[$this->audience] ?? $this->audience,

            /*
             * The tags the recipient carries RIGHT NOW — id, name and slug
             * only, attached per page by
             * {@see \App\Models\ScheduleSendHistory::attachRecipientTags()}.
             *
             * Not ReceiverTagResource: that one reports how many addresses
             * carry each tag, which this screen neither needs nor has loaded,
             * and would publish as three zeroes.
             *
             * Always an array. Empty means the recipient carries no tag, or is
             * a newsletter subscriber, which is not taggable at all.
             */
            'tags'              => $this->resource->getAttribute('recipient_tags') ?? [],
            'email'             => $this->email,
            'template'          => $this->template,
            'provider'          => $this->provider,
            'credential_label'  => $this->credential_label,
            'from_address'      => $this->from_address,
            'status'            => $this->status,
            'error'             => $this->error,
            'sent_at'           => $this->sent_at,
            'sent_date'         => $this->sent_date?->toDateString(),
        ];
    }
}
