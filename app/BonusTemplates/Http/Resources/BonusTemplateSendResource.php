<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Resources;

use App\BonusTemplates\Models\BonusTemplateSend;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BonusTemplateSend */
class BonusTemplateSendResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'bonus_template_id' => $this->bonus_template_id,
            'template_name'     => $this->whenLoaded(
                'template',
                fn (): ?string => $this->template?->name,
            ),

            'email' => $this->email,
            /*
             * Which audience this address came from: a newsletter subscriber or
             * a registered member. A person can be both, and only one of the
             * two rows exists — the unique index sees one address — so this is
             * what answers "which list did we mail them from".
             */
            'recipient_type' => $this->recipient_type,
            // Null once the subscriber or member has been deleted. `email`
            // above is the denormalised copy that keeps the row readable.
            'recipient_id'   => $this->recipient_id,

            // Whose brand was on the message...
            'branding_site' => $this->whenLoaded(
                'brandingSite',
                fn (): ?array => $this->brandingSite === null ? null : [
                    'id'   => $this->brandingSite->id,
                    'name' => $this->brandingSite->name,
                ],
            ),
            'branding_site_id' => $this->branding_site_id,

            // ...and which site they had actually signed up to. The two differ
            // for most recipients of a network-wide campaign, which is the
            // whole point of the feature and the first thing an operator
            // double-checks here.
            'source_site' => $this->whenLoaded(
                'sourceSite',
                fn (): ?array => $this->sourceSite === null ? null : [
                    'id'   => $this->sourceSite->id,
                    'name' => $this->sourceSite->name,
                ],
            ),
            'source_site_id' => $this->source_site_id,

            // When they verified, and when the delay made them due. Shown
            // together because "why was this sent today" is answered by the
            // pair, never by either alone.
            'anchor_at' => $this->anchor_at,
            'due_at'    => $this->due_at,

            'status' => $this->status,
            'error'  => $this->error,
            // SendGrid's own id, for looking the message up in the Activity
            // Feed when it does not reach an inbox.
            'provider_message_id' => $this->provider_message_id,

            'sent_at'    => $this->sent_at,
            'created_at' => $this->created_at,
        ];
    }
}
