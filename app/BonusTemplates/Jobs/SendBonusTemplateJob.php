<?php

declare(strict_types=1);

namespace App\BonusTemplates\Jobs;

use App\BonusTemplates\Models\BonusCasinoUnsubscribe;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\BonusTemplates\Services\BonusTemplateEmailService;
use App\Models\{EmailSchedule, ForumUser, Newsletter, Unsubscribe};
use App\Services\Mail\PromotionMailerFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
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
class SendBonusTemplateJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /*
     * THE `timed` QUEUE, NOT `low`.
     *
     * This message carries a PROMISE ABOUT WHEN it arrives — the operator sets
     * a delay in minutes and the sweep honours it to the minute. `low` cannot
     * keep that promise: it also carries campaign fan-outs at 900s a job and
     * batches at 240s, so a message due two minutes after a signup waited
     * behind whatever bulk send happened to be running. On 2026-12-28 it
     * waited behind 10,702 of them.
     *
     * `timed` is for per-recipient sends whose SCHEDULE is the point. It is
     * drained by its own worker pool, with the bulk pool as a fallback, and
     * nothing long-running is ever queued on it.
     */
    public const string ON_QUEUE = 'timed';

    /** Seconds the address is held across the send. */
    public const int SEND_LOCK_SECONDS = 120;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** Below the queue's retry_after (1200 s), per the project rule. */
    public int $timeout = 60;

    /*
     * ONE JOB PER RECIPIENT IN FLIGHT, NOT ONE PER SWEEP.
     *
     * The sweep that queues this runs EVERY MINUTE and selects on a marker the
     * JOB writes, not one the sweep writes. That is deliberate — a job lost
     * before it runs is simply picked up by the next sweep, which is what makes
     * the stream self-healing — but it means that while the queue is not
     * draining, every sweep queues the same people again. On 2026-12-28 that
     * turned 408 recipients into 10,702 jobs in under an hour.
     *
     * ShouldBeUnique closes that without giving up the self-healing: the lock is
     * taken at DISPATCH and released when the job finishes, so a sweep running
     * while the previous job is still queued adds nothing. If the job is lost
     * outright the lock expires after `uniqueFor` and the next sweep re-queues
     * it, exactly as before.
     *
     * `uniqueFor` is 30 minutes: long enough that a backlog draining at a few
     * sends a second never re-queues itself, short enough that a genuinely lost
     * job is retried within the half hour rather than never.
     *
     * It needs a cache store with locks. This project runs CACHE_STORE=redis
     * everywhere; on a store without them Laravel would fall back to dispatching
     * every time, which is the behaviour this replaces, not a new failure.
     */
    public int $uniqueFor = 1800;

    /**
     * Keyed on (ADDRESS, DELAY) — the same pair the unique index is keyed on.
     *
     * Not on the campaign, and the difference matters: several campaigns share
     * a delay and exactly one of them may reach a person, so two jobs for two
     * sibling campaigns and one address are the duplicate this whole phase is
     * about. Keyed per campaign they would both be queued and the loser would
     * discover it only when its claim was refused; keyed per delay the second
     * one is never dispatched at all.
     *
     * Falls back to the campaign for a job queued before `delayDays` existed —
     * one still sitting in Redis across the deploy — so nothing in flight
     * changes shape.
     */
    public function uniqueId(): string
    {
        $scope = $this->delayDays === null ? 'template:' . $this->templateId : 'delay:' . $this->delayDays;

        return 'bonus-template:' . $scope . ':' . sha1(mb_strtolower(trim($this->email)));
    }

    public function __construct(
        public readonly int $templateId,
        public readonly string $recipientType,
        public readonly int $recipientId,
        public readonly string $email,
        public readonly int $sourceSiteId,
        public readonly ?string $anchorAt,
        /**
         * The delay this send belongs to — the second half of the idempotency
         * key. Nullable, and read off the campaign when absent, so a job queued
         * by the previous version of the sweep still runs correctly.
         */
        public readonly ?int $delayDays = null,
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

        /*
         * ── 1b. This casino's own opt-out. ──────────────────────────────────
         *
         * Pressing unsubscribe in a bonus email stops THIS casino's campaigns
         * and leaves every other stream alone, so it is recorded in its own
         * store and checked separately from the global gate above. Re-checked
         * here for the same reason that one is: the sweep that queued this job
         * cannot know about an opt-out that landed since.
         */
        if ($template->casino_id !== null && BonusCasinoUnsubscribe::has((int) $template->casino_id, $email)) {
            return;
        }

        $recipient = $this->recipient();

        if ($recipient === null) {
            // Deleted since the sweep.
            return;
        }

        // ── 2. The claim. ───────────────────────────────────────────────────
        $delay = $this->delayDays ?? max(BonusTemplate::MIN_DELAY_DAYS, (int) $template->delay_days);

        $send = BonusTemplateSend::claim([
            'bonus_template_id' => $template->id,
            'recipient_type'    => $this->recipientType,
            'recipient_id'      => $this->recipientId,
            'email'             => $email,
            'branding_site_id'  => $template->site_id,
            'source_site_id'    => $this->sourceSiteId,
            'anchor_at'         => $this->anchorAt,
            'due_at'            => $this->anchorAt === null ? null : $template->dueAtFor(Carbon::parse($this->anchorAt)),
            'delay_days'        => $delay,
            // The one-per-address-per-delay key. Unique across the table, so
            // whichever sibling campaign gets here first is the only one that
            // ever sends at this delay.
            'send_key'          => BonusTemplateSend::sendKeyFor($email, $delay),
        ]);

        if ($send === null) {
            /*
             * Somebody already holds this address. TWO indexes can say so and
             * they mean different things:
             *
             *   this campaign already has a row — possibly this job's own
             *   earlier attempt, so look at what state it is in and finish it;
             *
             *   a SIBLING campaign at this delay has one — the person has
             *   already had their one email for this point in their life cycle,
             *   and there is nothing here to finish.
             */
            $send = BonusTemplateSend::query()
                ->where('bonus_template_id', $template->id)
                ->where('email', $email)
                ->first();

            if ($send === null || $send->status === BonusTemplateSend::STATUS_SENT) {
                // Already delivered — never twice.
                Log::debug('Bonus template send skipped', [
                    'bonus_template_id' => $template->id,
                    'email'             => $email,
                    'delay'             => $delay,
                    'reason'            => $send === null
                        ? 'another campaign at this delay has already mailed this address'
                        : 'this campaign has already mailed this address',
                ]);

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
             * THIS SEND'S OWN TOKEN, because the opt-out is PER CASINO.
             *
             * The recipient's promotion token used to be used here. It
             * resolves to a person and nothing else, which was enough while a
             * bonus opt-out was global — "no more mail for this person" needs
             * no further context. It is not enough now: the endpoint has to
             * know which casino the reader was looking at, and only this row
             * knows that, because it is the claim for exactly one (campaign,
             * address) pair.
             *
             * Switching the token also stops a bonus unsubscribe from being
             * mistaken for a promotion one: the old token WAS the promotion
             * stream's, so pressing unsubscribe in a bonus email silenced the
             * newsletter too. See BonusCasinoUnsubscribe.
             */
            $token = $send->ensureUnsubscribeToken();

            // Hosted on the BRANDING site, so the link's domain matches the
            // From domain and the brand the reader just saw. The token still
            // resolves to the recipient's own row, so the opt-out lands on the
            // source site either way.
            $url = BonusTemplateEmailService::unsubscribeUrl($template->site, $token);

            /*
             * THE ONE-CLICK TARGET IS A DIFFERENT URL FROM THE BODY LINK, and
             * that is not a tidy-up — passing $url for both was a silent
             * opt-out failure.
             *
             * `$url` is the human confirmation PAGE: it renders a form and
             * records nothing until somebody presses the button. That is
             * correct for the body link — mail scanners fetch every URL in a
             * message, and an acting GET would unsubscribe people who never
             * clicked.
             *
             * But it is the wrong thing to advertise in `List-Unsubscribe`
             * alongside `List-Unsubscribe-Post`. RFC 8058 says a provider may
             * POST that URL directly, with no page interaction; Gmail, Yahoo
             * and Apple Mail do exactly that for their native "Unsubscribe"
             * button. A bare POST to a Next.js page does not run its server
             * action, so the page answered 200 with the un-pressed form, the
             * provider reported success to the reader, and NO `unsubscribes`
             * row was ever written — the one opt-out state that must not
             * exist, and the reader kept receiving this campaign.
             *
             * `siteOneClickUrl()` is the POST-acting pass-through
             * (`/api/unsubscribe/{token}`), still on the BRANDING domain so
             * the header matches the From domain the reader just saw. This is
             * the same split every other stream already makes — see
             * SendPromotionBatchJob and VerifyEmailService.
             */
            $oneClick = Unsubscribe::siteOneClickUrl($template->site, $token);

            $mailable = $emails->mailFor($template, $email, $url, $oneClick);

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

            // The other end of the sweep's decision line: that one says which
            // campaign was chosen and why, this one says it actually arrived.
            // One address, two lines, the same keys.
            Log::info('Bonus template sent', [
                'bonus_template_id' => $template->id,
                'email'             => $email,
                'delay'             => $send->delay_days,
                'status'            => BonusTemplateSend::STATUS_SENT,
            ]);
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
