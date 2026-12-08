<?php

declare(strict_types=1);

namespace App\BonusTemplates\Jobs;

use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\BonusTemplates\Services\BonusTemplateEmailService;
use App\Models\{EmailSchedule, ForumUser, Newsletter, Unsubscribe};
use App\Services\Mail\PromotionMailerFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, Log};
use Throwable;

/**
 * Sends ONE bonus template to ONE address.
 *
 * ── Three guards, in order ──────────────────────────────────────────────────
 *
 *  1. SUPPRESSION, re-checked here and not only in the sweep. A sweep that ran
 *     a minute ago cannot know about an opt-out that landed since, and this is
 *     the last point before the message leaves.
 *  2. THE CLAIM — a row in `bonus_template_sends`, whose unique index on
 *     (template, email) is what makes delivery once-only. Winning the insert
 *     is the right to send. An address already claimed by the other audience,
 *     by another site's copy of the same person, or by an overlapping sweep
 *     loses here.
 *  3. A LOCK on (template, address) held across the send, so two jobs that
 *     both find an existing non-sent row cannot both deliver it.
 *
 * A row whose status is already `sent` is never sent again, whatever happens
 * above it — that is the rule the brief states and the one the retry path
 * depends on.
 *
 * ── Failure ─────────────────────────────────────────────────────────────────
 *
 * The claim row is KEPT and marked `failed`, unlike the post-verification job
 * which hands its claim back. There the claim lives on the subscriber row and
 * releasing it is the only way to ever retry; here the queue retries this job
 * against the row it already owns, and keeping it is what puts the failure on
 * the history screen instead of silently re-queuing the address forever.
 *
 * Runs on the LOW queue with the rest of the marketing mail.
 */
class SendBonusTemplateJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const string ON_QUEUE = 'low';

    /** Seconds the address is held across the send. */
    public const int SEND_LOCK_SECONDS = 120;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Below the queue's retry_after (1200 s), per the project rule. */
    public int $timeout = 60;

    public function __construct(
        public readonly int $templateId,
        public readonly string $recipientType,
        public readonly int $recipientId,
        public readonly string $email,
        public readonly int $sourceSiteId,
        public readonly ?string $anchorAt,
    ) {
        $this->onQueue(self::ON_QUEUE);
    }

    public function handle(BonusTemplateEmailService $emails, PromotionMailerFactory $mailers): void
    {
        $template = BonusTemplate::query()->with('site')->find($this->templateId);

        if ($template === null || ! $template->is_active) {
            // Paused or deleted between the sweep and this job. Not an error:
            // pausing a campaign has to stop the mail already in flight too.
            return;
        }

        $email = BonusTemplateSend::normalise($this->email);

        // ── 1. Suppression, network-wide. ───────────────────────────────────
        // ANY site's opt-out excludes the address, which is the rule chosen
        // for this feature: it crosses sites by design, and somebody who left
        // one of the five brands they are on would not recognise a
        // distinction between them.
        if ($this->optedOutAnywhere($email)) {
            return;
        }

        $recipient = $this->recipient();

        if ($recipient === null) {
            // Deleted since the sweep.
            return;
        }

        // ── 2. The claim. ───────────────────────────────────────────────────
        $send = BonusTemplateSend::claim([
            'bonus_template_id' => $template->id,
            'recipient_type'    => $this->recipientType,
            'recipient_id'      => $this->recipientId,
            'email'             => $email,
            'branding_site_id'  => $template->site_id,
            'source_site_id'    => $this->sourceSiteId,
            'anchor_at'         => $this->anchorAt,
            'due_at'            => $this->anchorAt === null ? null : $template->dueAtFor(Carbon::parse($this->anchorAt)),
        ]);

        if ($send === null) {
            // Somebody already holds this address for this template. It may be
            // this job's own earlier attempt, so look at what state it is in.
            $send = BonusTemplateSend::query()
                ->where('bonus_template_id', $template->id)
                ->where('email', $email)
                ->first();

            if ($send === null || $send->status === BonusTemplateSend::STATUS_SENT) {
                // Already delivered — never twice.
                return;
            }
        }

        // ── 3. The lock, held across the send. ──────────────────────────────
        Cache::lock('bonus-template-send:' . $template->id . ':' . sha1($email), self::SEND_LOCK_SECONDS)
            ->get(function () use ($template, $send, $recipient, $email, $emails, $mailers): void {
                // Re-read inside the lock: the holder we queued behind may have
                // just sent it.
                if ($send->refresh()->status === BonusTemplateSend::STATUS_SENT) {
                    return;
                }

                $this->deliver($template, $send, $recipient, $email, $emails, $mailers);
            });
    }

    /**
     * Build and hand off the message.
     *
     * @param  Newsletter|ForumUser  $recipient
     */
    private function deliver(
        BonusTemplate $template,
        BonusTemplateSend $send,
        Newsletter|ForumUser $recipient,
        string $email,
        BonusTemplateEmailService $emails,
        PromotionMailerFactory $mailers,
    ): void {
        try {
            /*
             * SendGrid on the .env SENDGRID_API_KEY, as the brief specifies.
             *
             * PROVIDER_SENDGRID_ENV, not PROVIDER_SENDGRID — the latter is the
             * STORED-key provider and resolving it with a null credential id
             * fails with "SendGrid key # is missing or inactive", which is how
             * this was first written and what the tests caught.
             *
             * Resolved through the existing factory, called as-is.
             */
            $resolved = $mailers->resolve(EmailSchedule::PROVIDER_SENDGRID_ENV, null);
        } catch (Throwable $e) {
            // A missing or broken credential is not transient: failing loudly
            // on the history screen beats three retries and a silent give-up.
            $send->markFailed('Transport unavailable: ' . $e->getMessage());

            Log::warning('Bonus template transport unavailable', [
                'bonus_template_id' => $template->id,
                'error'             => $e->getMessage(),
            ]);

            return;
        }

        try {
            /*
             * THE RECIPIENT'S EXISTING TOKEN, and the existing endpoint.
             *
             * A stream of this module's own would need a token column on
             * `newsletters` and on `forum_users`, both existing tables. So the
             * opt-out is attributed to the subscriber's promotion stream (or
             * the member's, which is the only one they have) and is recorded
             * against the site they actually signed up to — which is what the
             * brief asks for, and what makes the link work unchanged on all
             * 31 sites today.
             */
            $token = $recipient instanceof Newsletter
                ? $recipient->unsubscribeTokenFor(Unsubscribe::TYPE_PROMOTION)
                : $recipient->unsubscribeTokenFor();

            // Hosted on the BRANDING site, so the link's domain matches the
            // From domain and the brand the reader just saw. The token still
            // resolves to the recipient's own row, so the opt-out lands on the
            // source site either way.
            $url = BonusTemplateEmailService::unsubscribeUrl($template->site, $token);

            $mailable = $emails->mailFor($template, $email, $url, $url);

            /*
             * NO usingFromAddress(), deliberately — the same decision the
             * post-verification job records.
             *
             * The brief is explicit that the From name and address are the
             * values saved on the template, pre-filled from the branding
             * site's Promotion Emails row. Overriding them with
             * config('mail.from.address') would silently ignore what the
             * operator typed into those two fields, which is the one thing
             * this feature exists to control.
             */
            $resolved->mailer->to($email)->send($mailable);

            $send->markSent();
        } catch (Throwable $e) {
            $send->markFailed($e->getMessage());

            Log::warning('Bonus template send failed', [
                'bonus_template_id' => $template->id,
                'email'             => $email,
                'error'             => $e->getMessage(),
            ]);

            // Rethrow so the queue's own retry gets a turn. The row stays, so
            // a later attempt resends against it rather than re-claiming.
            throw $e;
        }
    }

    /** Any site's opt-out, compared normalised on both sides. */
    private function optedOutAnywhere(string $email): bool
    {
        return Unsubscribe::query()
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->exists();
    }

    private function recipient(): Newsletter|ForumUser|null
    {
        return $this->recipientType === BonusTemplateSend::TYPE_NEWSLETTER
            ? Newsletter::query()->find($this->recipientId)
            : ForumUser::query()->find($this->recipientId);
    }
}
