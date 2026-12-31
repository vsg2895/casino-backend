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
            /*
             * The template IN WORDS, resolved exactly as `audience_label` above
             * is and from the same catalogue the schedule form, the send path
             * and the refusal messages read — so one template means one phrase
             * everywhere it is named.
             *
             * The raw key ships beside it and still does the work: it is what
             * the daily unique index and the cooldown lookup are keyed on. The
             * label is for reading, and the screen was capitalising the key
             * instead, which showed "Subscribe" for the Subscription email and
             * "Custom" for a Custom HTML send.
             *
             * Falls back to the key itself rather than to a default label: a
             * row written by an older build with a template this version does
             * not know should say what it actually holds, not quietly claim to
             * be a promotion.
             */
            'template_label'    => EmailSchedule::TEMPLATE_LABELS[$this->template] ?? $this->template,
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
