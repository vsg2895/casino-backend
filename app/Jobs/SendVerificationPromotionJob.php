<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\PromotionMailerException;
use App\Models\{VerificationPromotionSend, PromotionEmailHistory, VerificationPromotionEmail, Newsletter, Unsubscribe};
use App\Services\Mail\{PromotionMailerFactory, WarmupRateLimiter};
use App\Services\PostVerificationPromotionEmailService;
use App\Support\Mail\{PacedDelivery, SendingAccount};
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Cache, Log};
use Throwable;

/**
 * Sends ONE post-verification promotion to ONE subscriber.
 *
 * One job per subscriber rather than a batch (as {@see SendPromotionBatchJob}
 * does): these trickle in a few at a time as people verify, so there is no batch
 * to amortise, and per-subscriber jobs keep one bad address from touching
 * anyone else.
 *
 * WHICH promotion is decided by the sweep, not here — the section holds a list
 * of campaigns now and {@see \App\Services\Promotions\TemplateSelector} picks
 * one by country tier and free-spin targeting. This job is told the id and
 * re-reads the campaign at send time, so a pause or a rewrite while it sat in
 * the queue is honoured.
 *
 * ── ONCE-ONLY DELIVERY: THE KEY, NOT THE COLUMN ────────────────────────────
 *
 * `(address, delay)` is unique on `verification_promotion_sends`, and the row
 * is written BEFORE the message leaves. Winning that insert is the right to
 * send. Every duplication route collapses onto it: an overlapping cron, a
 * re-queued job, a queue retry, several workers, repeated clicks on the verify
 * link, and the same address arriving as both a subscriber and a registered
 * member. It is a database-level guarantee, not an application-level check.
 *
 * The guard used to be a conditional UPDATE on
 * `newsletters.verification_promotion_sent_at`, which was exactly as atomic and
 * could say exactly one thing: "this person has had the promotion". That was
 * the whole rule while the section held one template. It cannot express a list
 * of campaigns at different delays, where one person may legitimately receive
 * the 1-hour one and the 3-day one — so the column became a record of the first
 * send rather than the gate, and is still stamped for everything that reads it.
 *
 * TWO MORE GUARDS, both shared with {@see SendRegistrationPromotionJob} so the
 * two sides cannot disagree:
 *
 *   - {@see VerificationPromotionSend::alreadySentForTemplate()} — has THIS
 *     campaign already mailed this address, at any delay? The key cannot see
 *     that, and without it raising a campaign's delay would re-mail everybody
 *     it has already reached;
 *   - a lock on the address, held across the claim, the send and the history
 *     write.
 *
 * The KEY is released if the send fails, so a transient SendGrid outage does
 * not permanently consume the subscriber's chance; the next sweep picks them up
 * again. The failure is kept as a row and shown on the history screen, and the
 * subscriber is never marked as successfully sent.
 *
 * Transport comes from the feature's own saved provider via
 * {@see PromotionMailerFactory}. Choosing SendGrid here means the .env
 * SENDGRID_API_KEY (the same key the public verify emails use) — that is the
 * configured behaviour, not a fallback: an unset key throws rather than
 * silently switching transport. Mailgun and stored-key SendGrid rows still
 * resolve their own admin-managed credential.
 *
 * PACED PER SENDING ACCOUNT since 2026-11-30. One message per person looks
 * transactional, but the sweep queues up to
 * `promotions.verification_dispatch_limit` of them a minute through the same
 * mailbox Schedule Setting uses, so in aggregate this is a bulk stream and is
 * counted in the same window. {@see hasRateSlot()} for why the slot is taken
 * without blocking, unlike a paced batch.
 *
 * Runs on the `timed` queue: its delay is a promise, not a best effort.
 */
class SendVerificationPromotionJob implements ShouldBeUnique, ShouldQueue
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

    /** One retry for transient infrastructure failures. */
    public int $tries = 2;

    public int $backoff = 60;

    /**
     * Below the queue's retry_after (1200 s). 60 is the worker default production
     * already applied; declared so the job no longer depends on worker flags.
     */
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
     * Keyed on the subscriber AND the delay.
     *
     * The delay is there because the section now holds a list of campaigns and
     * one subscriber may legitimately be due at two of them — an hour after
     * verifying and again three days later. Keyed on the subscriber alone, the
     * second of those two jobs would be silently dropped as a duplicate of the
     * first and the drip would never arrive.
     *
     * It is NOT keyed on the campaign: several campaigns share a delay and
     * exactly one of them may reach a person, so two jobs for two siblings and
     * one subscriber are precisely the duplicate this is here to prevent.
     */
    public function uniqueId(): string
    {
        return 'verification-promotion:' . $this->newsletterId . ':' . ($this->delayMinutes ?? 'any');
    }

    public function __construct(
        public readonly int $newsletterId,
        /**
         * WHICH campaign the sweep chose. Nullable, falling back to
         * {@see VerificationPromotionEmail::current()}, so a job queued by the
         * previous single-template sweep — one still sitting in Redis across the
         * deploy — still runs and still sends the right thing.
         */
        public readonly ?int $templateId = null,
        /** The delay group, i.e. the second half of the idempotency key. */
        public readonly ?int $delayMinutes = null,
    ) {
        $this->onQueue(self::ON_QUEUE);
    }

    /**
     * The campaign this job is for, or null when it has been deleted.
     *
     * Re-read at send time rather than carried in the payload: the operator may
     * have paused or rewritten it while the job sat in the queue, and the copy
     * that goes out has to be the current one.
     */
    private function template(): ?VerificationPromotionEmail
    {
        if ($this->templateId === null) {
            return VerificationPromotionEmail::current();
        }

        return VerificationPromotionEmail::query()
            ->with('countries:id,slug,code')
            ->find($this->templateId);
    }

    /** The delay this send belongs to: the sweep's, else the campaign's own. */
    private function delay(VerificationPromotionEmail $config): int
    {
        return max(0, $this->delayMinutes ?? (int) $config->delay_minutes);
    }

    public function handle(PostVerificationPromotionEmailService $promotions, PromotionMailerFactory $mailers): void
    {
        $config = $this->template();

        if ($config === null) {
            $this->skipped('the campaign was deleted after this job was queued');

            return;
        }

        // EVERY gate below logs WHY it stopped.
        //
        // They used to return silently, which made "the promotion is not
        // sending" undiagnosable in production: the sweep would report a job
        // queued, the worker would report it processed, and the subscriber would
        // get nothing, with no line anywhere saying which check refused. Five
        // different causes looked identical from the outside. Each is now
        // distinguishable from the log alone.
        //
        // Debug level, not warning: on a healthy system the "already claimed"
        // branch is the normal outcome of a retry, and warning-level noise for
        // expected behaviour trains people to ignore the channel.

        // Re-checked at send time, not just at dispatch: the admin may have
        // switched the feature off while this job sat in the queue.
        if (! $config->active) {
            $this->skipped('the feature was switched off after this job was queued');

            return;
        }

        $newsletter = Newsletter::with('site')->find($this->newsletterId);

        if ($newsletter === null) {
            $this->skipped('the subscriber row no longer exists');

            return;
        }

        if ($newsletter->site === null) {
            // Sites soft-delete, so this is reachable without the row vanishing.
            $this->skipped('the subscriber\'s site is missing or deleted', $newsletter->email);

            return;
        }

        // Re-verify every precondition here rather than trusting the sweep that
        // queued us — the row may have changed in between.
        if (! $newsletter->verified) {
            $this->skipped('the subscriber is not verified', $newsletter->email);

            return;
        }

        /*
         * HAS THIS CAMPAIGN ALREADY MAILED THIS ADDRESS?
         *
         * This replaced `verification_promotion_sent_at IS NOT NULL`, and the
         * replacement is not a loosening. That column is one timestamp per
         * person: it could say "this person has had the promotion", which was
         * the whole rule while the section held one template, and it cannot say
         * WHICH of several campaigns at several delays has gone out. Read as the
         * gate it would silently kill every drip after the first.
         *
         * The send table answers both questions, and this is the one the
         * idempotency key cannot: raising a campaign's delay moves everybody it
         * has already reached into a group they hold no key in. The key itself —
         * one address, one delay — is enforced by the claim below.
         *
         * The column is still STAMPED on a successful send, for the diagnosis
         * funnel and the admin screens that read it.
         */
        if (VerificationPromotionSend::alreadySentForTemplate((string) $newsletter->email, (int) $config->id)) {
            // The normal outcome of a retry, and of two sweeps overlapping.
            $this->skipped('this campaign has already mailed this address', $newsletter->email);

            return;
        }

        if ($this->delayNotElapsed($newsletter, $config)) {
            $this->skipped(sprintf(
                'the %d-minute delay has not elapsed (verified_at %s)',
                $this->delay($config),
                $newsletter->verified_at?->toDateTimeString() ?? 'null',
            ), $newsletter->email);

            return;
        }

        // Global opt-out: any unsubscribe, of any template, stops this send.
        if (Unsubscribe::hasAny($newsletter->site_id, $newsletter->email)) {
            $this->skipped('the address has opted out of at least one stream', $newsletter->email);

            return;
        }

        /*
         * ── ONE ADDRESS, ONE SENDER AT A TIME ───────────────────────────────
         *
         * Everything from here on — the cross-audience check, the send and the
         * history write — runs while holding a lock on this ADDRESS, not on
         * this subscriber row.
         *
         * The row-level claims cannot do this job. A subscriber and a member
         * with the same address are two rows in two tables, so both claims
         * succeed; and the record the cross-audience gate reads is only written
         * after the mail goes out, so two jobs starting together both look,
         * both see nothing, and both send. The sweep queues exactly that pair
         * in a single run, and production runs two queue workers.
         *
         * `Cache::lock()->get(Closure)` releases in a `finally`, so a thrown
         * send failure still frees the address — the throw is deliberate (it
         * hands the queue its retry) and must not leave the lock stranded.
         *
         * Not acquiring is NOT an error and NOT a claim: the other job holds
         * the address right now. We leave this subscriber unclaimed, so the
         * next sweep reconsiders them — by which time the winner's send record
         * exists and the gate below settles it properly.
         */
        $delivered = Cache::lock(
            VerificationPromotionSend::lockKeyFor((int) $newsletter->site_id, (string) $newsletter->email),
            VerificationPromotionSend::SEND_LOCK_SECONDS,
        )->get(fn (): bool => $this->deliver($newsletter, $config, $promotions, $mailers));

        if ($delivered === false) {
            $this->skipped('another promotion job is working on this address right now', $newsletter->email);
        }
    }

    /**
     * The critical section: decide, send, record — holding the address lock.
     *
     * Split out of {@see self::handle()} only so the lock can wrap it as one
     * closure. The order of the checks and the send is byte-for-byte what it
     * was when they sat inline.
     *
     * Always returns true. The value exists so the caller can tell "the lock
     * was not acquired" (Laravel's `Lock::get()` returns false) from "this
     * ran" — a void closure would make the two indistinguishable.
     */
    private function deliver(
        Newsletter $newsletter,
        VerificationPromotionEmail $config,
        PostVerificationPromotionEmailService $promotions,
        PromotionMailerFactory $mailers,
    ): bool {
        /*
         * ── THE CROSS-AUDIENCE GATE IS NOW THE CLAIM ─────────────────────────
         *
         * One person, one promotion per delay. The same human can reach this
         * campaign by two completely separate routes — subscribing to the
         * newsletter and registering an account — and those are rows in two
         * tables that know nothing about each other.
         *
         * This used to be a READ (`alreadySentTo`) placed here, which could only
         * see sends that had already finished: two jobs starting at the same
         * instant both looked, both saw nothing, and both sent. The lock around
         * this closure was what closed that window.
         *
         * It is now the unique `send_key` taken below — one address, one delay,
         * whichever audience gets there first — so the guarantee is the
         * database's rather than the lock's. The sweep also merges an address
         * that is on both lists into ONE recipient before dispatching, so the
         * two jobs are no longer queued as a pair in the first place. The lock
         * stays as the belt to that pair of braces.
         */

        // Resolve the transport BEFORE claiming. A missing/disabled credential
        // must not burn the subscriber's single claim — log it and leave them
        // eligible for the next sweep, once an admin has fixed the setting.
        try {
            $resolved = $mailers->resolve($config->provider, $config->credentialId());
        } catch (PromotionMailerException $e) {
            Log::error('Post-verification promotion skipped: mail transport unavailable', [
                'newsletter_id' => $newsletter->id,
                'provider'      => $config->provider,
                'error'         => $e->getMessage(),
            ]);

            return true;
        }

        /*
         * ── THE SEND-RATE WINDOW ─────────────────────────────────────────────
         *
         * Checked HERE, after the transport is resolved and before anything is
         * written, because a refusal has to cost nothing: there is no claim to
         * hand back, no history row, and WarmupRateLimiter::attempt() records a
         * timestamp only when it allows the send. Nothing below it moved — the
         * gates, the claim, the send and the recording are in the order they
         * were.
         */
        if (! $this->hasRateSlot($config)) {
            $this->skipped('the sending account has no free send-rate slot right now', $newsletter->email);

            return true;
        }

        /*
         * ── THE CLAIM. Exactly one caller wins. ──────────────────────────────
         *
         * A row with `status = queued` and the unique `(address, delay)` key,
         * written BEFORE the message leaves. Losing the insert means somebody
         * else holds this address at this delay — another worker, an
         * overlapping sweep, the member job for the same person, or this job's
         * own earlier attempt — and there is nothing left to do.
         *
         * Taken AFTER the transport resolve and the rate slot, which is where
         * the old claim sat for the same reason: a missing credential or a full
         * send window must cost nothing, so that the next sweep can offer this
         * subscriber again once an admin has fixed the setting.
         */
        $delay = $this->delay($config);

        $send = VerificationPromotionSend::claim([
            'site_id'       => $newsletter->site_id,
            'template_id'   => $config->id,
            'newsletter_id' => $newsletter->id,
            // Explicit, even though it is the column default: the sibling job
            // writes the other value, and a reader of either should not have to
            // know which default applies.
            'source'        => VerificationPromotionSend::SOURCE_NEWSLETTER,
            'delay_minutes' => $delay,
            'send_key'      => VerificationPromotionSend::sendKeyFor((string) $newsletter->email, $delay),
            'email'         => $newsletter->email,
        ]);

        if ($send === null) {
            $this->skipped('another job already holds this address at this delay', $newsletter->email);

            return true;
        }

        try {
            // No usingFromAddress() on purpose: PromotionEmail::envelope() falls
            // back to the template's own from_email, which is the address
            // configured in the Promotion After Verification section — the
            // sender this feature is specified to use. Overriding it here (with
            // the SMTP mailbox, or the shared public sender) would silently
            // ignore what the admin typed into that field.
            $mailable = $promotions->mailFor(
                $newsletter->site,
                $config,
                $newsletter->email,
                // This template's own token, so an opt-out it produces is
                // attributed to the "promotion after verification" stream.
                $newsletter->unsubscribeTokenFor(Unsubscribe::TYPE_PROMOTION_AFTER_VERIFICATION),
                $newsletter->full_name,
            );

            $resolved->mailer->to($newsletter->email)->send($mailable);
        } catch (Throwable $e) {
            /*
             * Mark the attempt failed, WHICH RELEASES THE KEY.
             *
             * This section's long-standing behaviour: a transient SendGrid
             * outage must not consume somebody's one send, so the address stays
             * eligible and the next sweep offers it again. The row is kept and
             * shown as a failure on the history screen, and the claim column is
             * deliberately NOT stamped.
             *
             * The opposite of the bonus stream, where a failed row keeps its
             * claim and the operator decides. Both are recorded, in both places.
             */
            $send->markFailed($e->getMessage());
            $this->history($newsletter, PromotionEmailHistory::STATUS_FAILED, $e->getMessage());

            Log::warning('Post-verification promotion send failed', [
                'newsletter_id' => $newsletter->id,
                'email'         => $newsletter->email,
                'template_id'   => $config->id,
                'delay'         => $delay,
                'status'        => PromotionEmailHistory::STATUS_FAILED,
                'error'         => $e->getMessage(),
            ]);

            // Rethrow so the queue's own retry gets a turn; the key is already
            // released, so the retry re-runs every precondition cleanly.
            throw $e;
        }

        $send->markSent();
        $this->stampClaimColumn($newsletter);

        // Names the credential this actually went out with, so "is production
        // using the right SendGrid key?" is answerable from the log. Carries a
        // prefix and a fingerprint, never key material — see MailCredential.
        $this->history($newsletter, PromotionEmailHistory::STATUS_SUCCESS);

        Log::info('Post-verification promotion sent', [
            'newsletter_id' => $newsletter->id,
            'email'         => $newsletter->email,
            'template_id'   => $config->id,
            'delay'         => $delay,
            'status'        => PromotionEmailHistory::STATUS_SUCCESS,
        ]);

        return true;
    }

    /**
     * Has `verified_at + delay_minutes` passed?
     *
     * The same rule the sweep applies, re-evaluated here because the delay may
     * have been raised while this job was queued. Measured from the moment the
     * subscriber clicked the verify link — never from when they subscribed.
     *
     * A NULL verified_at (never confirmed, or a row predating the column) is
     * treated as "not elapsed", so it can never be sent to.
     */
    /**
     * Take a slot in this account's rolling send window, or report that none is
     * free.
     *
     * The SAME window every bulk stream shares — Schedule Setting, receiver
     * campaigns, warmup — keyed by {@see SendingAccount} on the transport this
     * feature is configured with. So a sweep and a campaign going out through
     * one mailbox cannot between them put more than WARMUP_EMAILS_PER_MINUTE
     * into a minute, which is the whole point: one message per person reads as
     * transactional, but the sweep queues up to
     * `promotions.verification_dispatch_limit` of them every minute.
     *
     * NON-BLOCKING, where a paced batch waits ({@see PacedDelivery}). A batch
     * has more addresses coming and can afford to sleep for its next slot; this
     * job is inside the address lock, and parking there for up to a whole
     * window could outlast VerificationPromotionSend::SEND_LOCK_SECONDS
     * and let a second worker mail the same person. So a refusal means "not
     * this run", not "not at all": the subscriber keeps no claim and
     * the sweep, which runs every minute, offers them again.
     */
    private function hasRateSlot(VerificationPromotionEmail $config): bool
    {
        return app(WarmupRateLimiter::class)
            ->forAccount(SendingAccount::forProvider($config->provider, $config->credentialId()))
            ->attempt()
            ->allowed;
    }

    /**
     * Record why this subscriber was not sent to.
     *
     * One line, one reason, always naming the subscriber — so "why did MY
     * address get nothing" is answerable from the log without reproducing it.
     */
    private function skipped(string $reason, ?string $email = null): void
    {
        Log::debug('Post-verification promotion skipped', [
            'newsletter_id' => $this->newsletterId,
            'email'         => $email,
            'reason'        => $reason,
        ]);
    }

    private function delayNotElapsed(Newsletter $newsletter, VerificationPromotionEmail $config): bool
    {
        if ($newsletter->verified_at === null) {
            return true;
        }

        // The EFFECTIVE delay — the sweep's group when it named one, the
        // campaign's own otherwise. Reading the column directly would let a
        // delay raised while this job sat in the queue silently move the line
        // the sweep had already judged this person against.
        $eligibleAt = Carbon::parse($newsletter->verified_at)
            ->addMinutes($this->delay($config));

        return $eligibleAt->isFuture();
    }

    /**
     * Stamp `newsletters.verification_promotion_sent_at` — a RECORD now, not a
     * claim.
     *
     * It was the claim, and it is kept because a lot reads it: the diagnosis
     * command's funnel, the admin's subscriber screens, and operators who have
     * learned what it means. What it can no longer be is the gate — one
     * timestamp cannot say which of several campaigns at several delays has
     * gone out, and read as the gate it would kill every drip after the first.
     * {@see \App\Models\VerificationPromotionSend} is the gate.
     *
     * Written only on a SUCCESSFUL send, and only when still empty, so it keeps
     * meaning "when this subscriber first received a promotion from this
     * section". Best-effort: the mail has already gone out, so a failure here
     * is logged and never fails the job, which would re-send.
     */
    private function stampClaimColumn(Newsletter $newsletter): void
    {
        try {
            Newsletter::whereKey($newsletter->id)
                ->whereNull('verification_promotion_sent_at')
                ->update(['verification_promotion_sent_at' => Carbon::now()]);
        } catch (Throwable $e) {
            Log::warning('Could not stamp post-verification promotion timestamp', [
                'newsletter_id' => $newsletter->id,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    /**
     * Append the outcome to the SHARED promotion history, so this feature's
     * sends appear in the existing admin history view alongside campaign sends.
     *
     * One write now, where there used to be two. The second one created this
     * stream's own row in `verification_promotion_sends`, and that row is
     * written earlier — it is the claim, taken before the message leaves, and
     * resolved to sent or failed by the caller. Writing it again here would be
     * a second row for one send.
     *
     * The shared table is still load-bearing: the 24-hour dedup reads it, so a
     * campaign and this stream cannot both reach an address on the same day.
     *
     * Best-effort: the mail has already gone out, so a history write failure is
     * logged but never fails the job (which would re-send).
     */
    private function history(Newsletter $newsletter, string $status, ?string $error = null): void
    {
        try {
            PromotionEmailHistory::recordAttempts(
                $newsletter->site_id,
                [$newsletter->email => $status],
                $error === null ? [] : [$newsletter->email => $error],
                // Labelled, so the shared dedup still sees this send while the
                // admin's Promotion tab does not: this stream has its own tab,
                // fed by the claim row.
                PromotionEmailHistory::STREAM_POST_VERIFICATION,
            );
        } catch (Throwable $e) {
            Log::warning('Post-verification promotion history write failed', [
                'newsletter_id' => $newsletter->id,
                'error'         => $e->getMessage(),
            ]);
        }
    }

    public function failed(Throwable $e): void
    {
        Log::error('Post-verification promotion job failed', [
            'newsletter_id' => $this->newsletterId,
            'error'         => $e->getMessage(),
        ]);
    }
}
