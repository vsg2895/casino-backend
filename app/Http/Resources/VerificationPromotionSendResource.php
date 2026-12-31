<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\VerificationPromotionSend;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin VerificationPromotionSend */
class VerificationPromotionSendResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'    => $this->id,
            'email' => $this->email,

            // Null once the subscriber has been deleted. `email` above is the
            // denormalised copy that keeps the row readable when they are —
            // which is the whole reason the FK nulls rather than cascades.
            'newsletter_id' => $this->newsletter_id,
            /*
             * Which audience this went to: a newsletter subscriber who verified
             * their address, or a member who verified their account
             * registration. Both receive the same template, so without this the
             * history cannot answer "why did this person get marketing from us"
             * — and that is the question the screen exists for.
             */
            'source'        => $this->source ?? 'newsletter',
            'forum_user_id' => $this->forum_user_id,

            'status' => $this->status,
            'error'  => $this->error,
            // A "Send test" from this section rather than a real subscriber's
            // send. Both belong in the log; only one is evidence of a mailing.
            'is_test' => (bool) $this->is_test,

            /*
             * WHICH CAMPAIGN SENT IT.
             *
             * The section held exactly one template until 2026-12-28, so "which
             * one" was not a question anybody could ask; it is a list now, and
             * several campaigns may be live at once at different delays and for
             * different countries. Without this the history can say an address
             * was mailed but not what it was mailed, which is the first thing
             * asked when a recipient complains or a campaign is suspected of
             * double-sending.
             *
             * `template_id` is given RAW beside the eager-loaded name, because
             * the FK nulls on delete: a deleted campaign leaves a row that still
             * happened, and the screen says so rather than inventing a name.
             */
            'template_id' => $this->template_id,
            'template'    => $this->whenLoaded(
                'template',
                fn (): ?array => $this->template === null ? null : [
                    'id'   => $this->template->id,
                    'name' => $this->template->name,
                ],
            ),
            /*
             * The delay THIS send was made at, denormalised on the row when it
             * was written. Not read from the campaign: an operator may change a
             * campaign's delay, and yesterday's history must not change meaning
             * tonight. It is what distinguishes two rows of one drip sequence.
             */
            'delay_minutes' => $this->delay_minutes,

            // Only present when eager-loaded; this stream renders one site's
            // template, so which site it was is part of the record.
            'site' => $this->whenLoaded(
                'site',
                fn (): ?array => $this->site === null ? null : [
                    'id'     => $this->site->id,
                    'name'   => $this->site->name,
                    'domain' => $this->site->domain,
                ],
            ),
            'site_id' => $this->site_id,

            // When the attempt happened. `created_at` is when the row was
            // written, which is the same instant here — kept for symmetry with
            // the warmup history, where the two can differ by a buffer flush.
            'sent_at'    => $this->sent_at,
            'created_at' => $this->created_at,
        ];
    }
}
