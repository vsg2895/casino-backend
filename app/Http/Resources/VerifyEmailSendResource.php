<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\EmailSchedule;
use App\Models\VerifyEmailSend;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin VerifyEmailSend */
class VerifyEmailSendResource extends JsonResource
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

            'status' => $this->status,
            'error'  => $this->error,
            // A "Send test" from the Verify Email screen rather than a real
            // subscriber's confirmation. Both belong here; only one is evidence
            // that somebody was asked to verify.
            'is_test' => (bool) $this->is_test,

            /*
             * WHICH TEMPLATE SENT IT.
             *
             * This stream has no choice to record: every send renders the
             * SITE'S verify template, of which there is exactly one, so unlike
             * the campaign streams beside it there is no id on the row to
             * resolve. The label is therefore a constant — but it is read from
             * `EmailSchedule::TEMPLATE_LABELS` rather than typed here, because
             * a Schedule Setting can send this same template and the two logs
             * must not name it two different ways.
             */
            'template_label' => EmailSchedule::TEMPLATE_LABELS[EmailSchedule::TEMPLATE_VERIFY],

            /*
             * That template's subject — the one thing that tells one site's
             * verify email from another's, since the template carries no name.
             *
             * READ LIVE, NOT FROZEN AT SEND TIME. The row has no subject column
             * and never did, so this is the template as it stands NOW: a
             * template edited since will report its current subject against old
             * rows. That is the honest limit of what this table can answer, and
             * it is still worth showing — it names the thing an operator would
             * open to change what these rows sent. The admin labels it as
             * current rather than historic for the same reason the schedule
             * history labels its tags as live.
             *
             * Null for a site whose template has never been materialised
             * (`verifyEmailOrDefault()` creates it on first access) and for a
             * send whose site has since been deleted.
             */
            'template_subject' => $this->whenLoaded(
                'site',
                fn (): ?string => $this->site?->relationLoaded('verifyEmail')
                    ? $this->site->verifyEmail?->subject
                    : null,
            ),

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
