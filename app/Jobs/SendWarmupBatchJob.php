<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\{WarmupSendRecipient, WarmupSend, WarmupEmail, Site};
use App\Services\Mail\{RateLimitDecision, WarmupMailResolver, WarmupCustomContent, WarmupRateLimiter};
use App\Support\Mail\PacedDelivery;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{DB, Log, Mail};
use Throwable;

/**
 * Sends ONE BATCH of warmup addresses a rendered site template, and records the
 * per-address outcome.
 *
 * TRANSPORT IS UNCHANGED. Still pinned to config('warmup.mailer') — a literal
 * 'smtp' — so warmup keeps going out over the credentials in MAIL_HOST /
 * MAIL_USERNAME / MAIL_PASSWORD. Routing warmup through a per-site or
 * per-schedule provider would warm that provider's shared infrastructure instead
 * of this mailbox and silently defeat the feature. The From address still comes
 * from config('mail.from.address').
 *
 * A single bad address never stops the batch — it is logged, recorded as a failed
 * history row, and the loop continues, matching how promotion batches behave.
 *
 * TWO WRITES PER FLUSH, and the difference between them matters:
 *
 *  - every attempt, delivered or not, becomes a {@see WarmupSendRecipient} row.
 *    That is the audit: it answers which address, which site, which template, when.
 *  - only DELIVERED addresses advance `warmup_emails.last_sent_at`. That column is
 *    what the cooldown filter reads, so a permanently broken address stays eligible
 *    for the next run instead of serving an N-day cooldown it never earned.
 *
 * Both happen in the same buffered flush, so the two can only ever disagree by
 * whatever was in flight when a worker was killed.
 *
 * RATE LIMITED. Every send waits for a slot in the shared rolling window first
 * (see {@see WarmupRateLimiter}) — at most `warmup.rate_limit.max_emails` in any
 * `window_seconds` stretch, counted across all workers, not per batch and not
 * per process. The limiter sits immediately before the send attempt and nowhere
 * else, so retries, failures and every other path through this loop are bound by
 * it too.
 *
 * THAT MAKES A BATCH SLOW, which changes one thing about this job's lifetime: 100
 * addresses at eight a minute need roughly 12.5 minutes, and `send_timeout` is 240
 * seconds. A job killed by its timeout is retried, and this job's retry re-sends
 * its WHOLE payload — so the limit would have bought deliverability at the price
 * of duplicate mail. Instead the loop watches a time budget derived from that
 * timeout and, when it is nearly spent, re-queues the addresses it has not
 * reached as another batch of the same run. Same class, same queue, same run id;
 * no new retry mechanism, and no address is attempted twice.
 *
 * TEMPORARY FAILURES ARE RETRIED ONCE, the way a sending provider treats a soft
 * bounce. A 4xx SMTP reply (421 "try again later", 450/451/452 greylisting and
 * resource limits) or a dropped connection is not the address's fault: the
 * transport is reconnected and the same message goes again once, after its own
 * rate-limit slot. A 5xx, or a second temporary failure, is recorded as failed
 * as before — and a failed address stays eligible for the next run anyway.
 *
 * A DAILY CEILING, as well as the per-minute one. When the mailbox has spent
 * its allowance for the day the batch stops where it is and re-queues the rest
 * for just after midnight — the same hand-off the time budget uses, pointed at
 * tomorrow. Nothing fails and no address is dropped.
 *
 * IDEMPOTENT ACROSS A RETRY. The budget above is what normally keeps this job
 * inside its timeout, but a worker can still die mid-batch (OOM, a deploy, a
 * killed container), and `$tries = 2` then re-runs the SAME payload. Nothing in
 * this job used to re-read what the first attempt had already done — the
 * cooldown filter runs at fan-out, not here — so every address it had reached
 * was mailed a second time. A retry now reads the run's own
 * `warmup_send_recipients` rows first and skips the addresses already recorded
 * against this run. Only on a retry: the first attempt pays no query.
 *
 * It is a best-effort guard, not a transaction: attempts are flushed to that
 * table in blocks (`history_flush_size`), so a kill can still lose up to one
 * block of records and re-send those. Narrowing that window means a smaller
 * flush size and more INSERTs — the trade the flush size exists to make.
 *
 * Runs on the LOW queue, like the fan-out that dispatched it.
 */
class SendWarmupBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const string ON_QUEUE = 'low';

    /** One retry for transient infrastructure, as promotion batches use. */
    public int $tries = 2;

    public int $backoff = 30;

    /** Fallback when config is unavailable. */
    private const int HISTORY_FLUSH_SIZE = 25;

    /**
     * Seconds held back from the time budget, on top of one rate-limit window.
     *
     * The budget is tested BEFORE a send, and that send may then wait up to a
     * whole window for its slot; this covers the final history flush and the
     * re-queue after it, so an invocation that decides to continue still returns
     * before the queue kills it.
     */
    private const int BUDGET_MARGIN_SECONDS = 20;

    /** Sending is sequential and network-bound; must stay below `retry_after`. */
    public int $timeout;

    /** @param list<string> $emails */
    public function __construct(
        public readonly array $emails,
        public readonly int $siteId,
        public readonly string $template,
        public readonly int $warmupSendId,
    ) {
        $this->onQueue(self::ON_QUEUE);
        $this->timeout = (int) config('warmup.send_timeout', 240);
    }

    public function handle(WarmupMailResolver $resolver, WarmupRateLimiter $limiter): void
    {
        if ($this->emails === []) {
            return;
        }

        // A queue worker is a long-lived process: anything retained here outlives
        // the job. If the query log is on — a debug package, APP_DEBUG tooling, an
        // earlier job that enabled it — every statement is kept in memory for the
        // worker's whole life. Cheap insurance rather than a fix for a known leak.
        DB::connection()->disableQueryLog();

        // The run may have been stopped after this batch was queued. Checked
        // here rather than only at dispatch time, because a queue can hold work
        // for far longer than the decision to stop takes.
        if (WarmupSend::isCancelled($this->warmupSendId)) {
            Log::info('Warmup batch skipped: the run was cancelled', [
                'warmup_send_id' => $this->warmupSendId,
                'batch_size'     => count($this->emails),
            ]);

            return;
        }

        $site = Site::find($this->siteId);

        if ($site === null || ! WarmupMailResolver::supports($this->template)) {
            Log::warning('Warmup batch skipped: site missing or template not permitted', [
                'site_id'    => $this->siteId,
                'template'   => $this->template,
                'batch_size' => count($this->emails),
            ]);

            return;
        }

        // A "Custom HTML" run's subject and body, read ONCE for the whole batch
        // from the run row. Missing content is a broken run, not something to
        // discover once per address.
        $custom = null;

        if ($this->template === WarmupMailResolver::TYPE_CUSTOM) {
            $custom = WarmupCustomContent::fromSend(WarmupSend::query()->find($this->warmupSendId));

            if ($custom === null) {
                Log::warning('Warmup batch skipped: the custom run has no subject or HTML', [
                    'warmup_send_id' => $this->warmupSendId,
                    'batch_size'     => count($this->emails),
                ]);

                return;
            }
        }

        // Resolved HERE rather than carried in the payload: an address can be
        // deleted between fan-out and delivery, and a stale id would make the
        // history INSERT violate its foreign key and lose the whole buffer. A
        // missing address simply yields a null id — the denormalised `email`
        // column keeps the row readable either way. One indexed query per batch.
        $rows = $this->resolveRows();

        // Pinned to SMTP by config, never to whatever admin_mailer happens to be.
        $mailer = Mail::mailer(config('warmup.mailer', 'smtp'));
        $fromAddress = config('mail.from.address') ?: null;

        $flushSize = $this->flushSize();
        $sent = 0;
        $failed = 0;
        $attempted = 0;
        $dayExhausted = false;

        // Wall-clock budget for THIS invocation, not for the batch: whatever is
        // left over when it runs out goes back on the queue. Measured from the
        // same Carbon clock the limiter uses, so a test that fakes time fakes
        // both consistently.
        $budget = $this->timeBudgetSeconds($limiter);
        $startedAtMs = (int) Carbon::now()->getPreciseTimestamp(3);

        /** @var list<string> $deferred Addresses handed to a follow-up batch. */
        $deferred = [];
        $cancelled = false;

        // What a previous attempt of THIS job already reached. Empty on the
        // first attempt, which is every normal run and every continuation
        // batch — those are fresh jobs, not retries, so they pay no query.
        $alreadyAttempted = $this->alreadyAttempted();
        $duplicatesSkipped = 0;

        /** @var list<array<string, mixed>> $buffer */
        $buffer = [];

        foreach ($this->emails as $index => $email) {
            // Skipped on the first address, so every invocation attempts at least
            // one send. Without that, a batch could hand itself straight back to
            // the queue forever and the run would never advance.
            if ($attempted > 0 && $this->budgetSpent($startedAtMs, $budget)) {
                // Everything from here on, INCLUDING this address: nothing was
                // attempted for it and no slot was taken for it.
                $deferred = array_values(array_slice($this->emails, (int) $index));

                break;
            }

            // A retry of a batch that died part way through: this address is
            // already in the run's history, so it has already had its message.
            // Checked before the limiter, so a skip costs no slot.
            if (isset($alreadyAttempted[(string) $email])) {
                $duplicatesSkipped++;

                continue;
            }

            // Out of allowance for the day. Everything from here on waits for
            // tomorrow rather than failing — checked before the limiter so no
            // slot is taken for an address that is not going out.
            if ($limiter->dayExhausted()) {
                $dayExhausted = true;
                $deferred = array_values(array_slice($this->emails, (int) $index));

                break;
            }

            // THE RATE LIMIT. Immediately before the attempt and nowhere else, so
            // there is exactly one place in the send path that can consume a slot
            // and no path around it. Blocks until the rolling window has room.
            $decision = $limiter->acquire(
                function (RateLimitDecision $refused, float $wait): void {
                    Log::info('[Warmup] Rate limit reached. Waiting '.$this->seconds($wait).' seconds.', [
                        'warmup_send_id' => $this->warmupSendId,
                        'rate_window'    => $refused->occupancy(),
                        'wait_seconds'   => round($wait, 2),
                    ]);
                },
            );

            // acquire() waits out a MINUTE's refusal itself; it returns
            // unallowed only when the DAY is spent, which another worker may
            // have done since the check above. Midnight is not something to
            // sleep through inside a job, so the rest is deferred.
            if (! $decision->allowed) {
                $dayExhausted = true;
                $deferred = array_values(array_slice($this->emails, (int) $index));

                Log::info('[Warmup] Daily send quota reached; the rest of the batch waits for tomorrow.', [
                    'warmup_send_id' => $this->warmupSendId,
                    'daily'          => $decision->dailyOccupancy(),
                    'deferred'       => count($deferred),
                ]);

                break;
            }

            // Cancellation, checked AFTER the wait rather than before it.
            //
            // A rate-limited batch spends nearly all of its time waiting, so the
            // stop an operator issues almost always arrives DURING a wait — and
            // the message that wait was for is then the one that must not go out.
            // The slot the limiter just granted is forfeited, which is the right
            // way round: a wasted slot costs nothing, one more message after
            // "stop" is exactly what the button is for.
            //
            // The check at the top of this method still covers a batch that was
            // already cancelled when the worker picked it up.
            if (WarmupSend::isCancelled($this->warmupSendId)) {
                $cancelled = true;

                break;
            }

            $attempted++;
            $email = (string) $email;
            $error = null;
            $mailable = null;

            try {
                $mailable = $resolver
                    ->build($this->template, $site, $email, $custom, $rows[$email]['unsubscribe_url'] ?? null)
                    ->usingFromAddress($fromAddress);

                $this->deliver($mailer, $mailable, $email, $limiter);
                $sent++;

                // Debug, not info: at the configured rate this is one line every
                // few seconds for the length of a run, and the batch summary
                // below is what an operator reads normally. No address here —
                // the window occupancy is the operational fact, and the failure
                // warning below is the one place an address is worth naming.
                Log::debug('[Warmup] Email sent. Rate window: '.$decision->occupancy().'.', [
                    'warmup_send_id' => $this->warmupSendId,
                ]);
            } catch (Throwable $e) {
                // One unroutable address must not abort the rest of the batch.
                $failed++;
                $error = $e->getMessage();

                Log::warning('Warmup send failed for a recipient', [
                    'email' => $email,
                    'error' => $error,
                ]);
            } finally {
                // Drop the rendered message before building the next one. Each
                // mailable holds a fully rendered HTML body — tens of kilobytes
                // for these templates — and without this the previous recipient's
                // copy stays reachable for the whole of the next iteration, so
                // peak memory carries two bodies instead of one. In `finally` so a
                // failed send releases it too.
                unset($mailable);
            }

            $buffer[] = $this->row($email, $rows[$email]['id'] ?? null, $error);

            if (count($buffer) >= $flushSize) {
                $this->flush($buffer);
                $buffer = [];
            }
        }

        // History before the hand-off, always: the follow-up batch must never be
        // in flight while the attempts that preceded it are still only in memory.
        $this->flush($buffer);

        // Release what the loop no longer needs before the batch returns. A queue
        // worker keeps this process alive across many jobs, so anything still
        // referenced here is memory the NEXT batch starts with.
        unset($buffer, $rows, $mailer);
        $resolver->flushTemplates();

        if ($cancelled) {
            Log::info('[Warmup] Chunk stopped: the run was cancelled', [
                'warmup_send_id' => $this->warmupSendId,
                'sent'           => $sent,
                'failed'         => $failed,
                'not_attempted'  => count($this->emails) - $attempted,
            ]);

            return;
        }

        // One line per batch, not per recipient.
        Log::info('[Warmup] Chunk completed.', [
            'warmup_send_id'     => $this->warmupSendId,
            'site_id'            => $site->id,
            'template'           => $this->template,
            'sent'               => $sent,
            'failed'             => $failed,
            'total'              => count($this->emails),
            'attempted'          => $attempted,
            'deferred'           => count($deferred),
            // Non-zero only on a retry, and worth seeing when it happens: it
            // is the count of duplicate messages this guard prevented.
            'already_attempted'  => $duplicatesSkipped,
            'rate_window'        => $limiter->max().' per '.$limiter->windowSeconds().'s',
            'daily'              => $limiter->usedToday().'/'.$limiter->maxPerDay(),
        ]);

        if ($deferred !== []) {
            $this->requeue($deferred, $dayExhausted ? $limiter->resumesAt() : null);

            // Deliberately no completion line here: the run is not finished, it is
            // continuing in another job.
            return;
        }

        $this->logRunCompletion();
    }

    /**
     * Send one message, retrying ONCE when the failure is temporary.
     *
     * The retry reconnects the transport first (a 421 usually closes the session,
     * and a dead socket fails every later send too) and takes a fresh slot from
     * the limiter, so the rate holds for retries as it does for first attempts.
     * A run stopped during that wait does not retry: the original failure is
     * rethrown and recorded. Anything else is rethrown for the caller to record
     * as failed.
     */
    private function deliver(Mailer $mailer, Mailable $mailable, string $email, WarmupRateLimiter $limiter): void
    {
        try {
            $mailer->to($email)->send($mailable);

            return;
        } catch (Throwable $e) {
            if (! self::isTemporaryFailure($e)) {
                throw $e;
            }

            Log::info('[Warmup] Temporary SMTP failure; retrying once.', [
                'warmup_send_id' => $this->warmupSendId,
                'error'          => mb_substr($e->getMessage(), 0, 300),
            ]);

            $temporary = $e;
        }

        $this->resetTransport($mailer);
        $limiter->acquire();

        if (WarmupSend::isCancelled($this->warmupSendId)) {
            throw $temporary;
        }

        $mailer->to($email)->send($mailable);
    }

    /**
     * Whether a send failure is worth one retry: a 4xx SMTP reply or a
     * connection-level error. 5xx replies are permanent and never retried.
     */
    public static function isTemporaryFailure(Throwable $e): bool
    {
        // One definition for every paced sender, warmup included.
        return PacedDelivery::isTemporaryFailure($e);
    }

    /** Drop the SMTP session so the retry opens a fresh one. Best effort. */
    private function resetTransport(Mailer $mailer): void
    {
        PacedDelivery::resetTransport($mailer);
    }

    /**
     * Hand the addresses this invocation did not reach back to the queue.
     *
     * The SAME job class, queue and run id — this is a continuation, not a retry
     * and not a new mechanism. `queued_count` on the run is untouched, because
     * these addresses were already counted when the fan-out queued them.
     *
     * `$resumeAt` is set when the DAY'S allowance ran out rather than the
     * invocation's clock: the continuation then waits for just past midnight
     * instead of starting at once and immediately deferring again.
     *
     * @param  list<string>  $emails
     */
    private function requeue(array $emails, ?Carbon $resumeAt = null): void
    {
        $pending = self::dispatch($emails, $this->siteId, $this->template, $this->warmupSendId);

        if ($resumeAt !== null) {
            $pending->delay($resumeAt);
        }

        Log::info($resumeAt !== null
            ? '[Warmup] Daily quota reached; remaining addresses deferred to tomorrow.'
            : '[Warmup] Time budget reached; remaining addresses re-queued.', [
            'warmup_send_id' => $this->warmupSendId,
            'requeued'       => count($emails),
            'resume_at'      => $resumeAt?->toDateTimeString(),
        ]);
    }

    /**
     * Addresses of THIS payload that a previous attempt of THIS job already
     * recorded against the run — keyed for an O(1) lookup in the loop.
     *
     * Only on a retry. `attempts()` is 1 the first time a job runs, and a
     * continuation batch is a NEW job that starts at 1 again, so the normal
     * path never issues this query. A retry issues exactly one, indexed on
     * `warmup_send_id`.
     *
     * Status is not considered: a FAILED attempt was still an attempt, and the
     * address is eligible for the next run anyway because only delivered rows
     * advance `last_sent_at`. Retrying it inside the same run would mean a
     * second message to someone the server has just rejected.
     *
     * @return array<string, true>
     */
    private function alreadyAttempted(): array
    {
        if ($this->attempts() < 2 || $this->emails === []) {
            return [];
        }

        try {
            $seen = WarmupSendRecipient::query()
                ->where('warmup_send_id', $this->warmupSendId)
                ->whereIn('email', $this->emails)
                ->pluck('email')
                ->all();
        } catch (Throwable $e) {
            // Fail CLOSED is not an option — it would stop the run — so fail
            // open and say so: at worst the retry re-sends what it already did,
            // which is the behaviour this guard replaced.
            Log::warning('[Warmup] Could not read the run history before a retry; duplicate protection is off for this batch', [
                'warmup_send_id' => $this->warmupSendId,
                'error'          => $e->getMessage(),
            ]);

            return [];
        }

        if ($seen !== []) {
            Log::info('[Warmup] Retry of a part-finished batch; addresses already attempted will be skipped.', [
                'warmup_send_id' => $this->warmupSendId,
                'attempt'        => $this->attempts(),
                'already_sent'   => count($seen),
                'payload'        => count($this->emails),
            ]);
        }

        return array_fill_keys(array_map(static fn ($e): string => (string) $e, $seen), true);
    }

    /**
     * Seconds this invocation may spend before deferring the rest.
     *
     * Derived from the job's own timeout rather than configured separately, so the
     * two can never drift into the combination that kills a batch mid-send.
     */
    private function timeBudgetSeconds(WarmupRateLimiter $limiter): float
    {
        $reserve = $limiter->windowSeconds() + self::BUDGET_MARGIN_SECONDS;

        // At least one second, so a nonsensically small timeout still sends the
        // one address every invocation is guaranteed to attempt.
        return max((float) $this->timeout - $reserve, 1.0);
    }

    /**
     * Milliseconds, from the same clock the limiter uses — so faking time in a
     * test moves the window and the budget together.
     */
    private function budgetSpent(int $startedAtMs, float $budget): bool
    {
        $elapsed = ((int) Carbon::now()->getPreciseTimestamp(3) - $startedAtMs) / 1000;

        return $elapsed >= $budget;
    }

    /** A wait rendered for a log line: "6" and "0.4", never "6.0000001". */
    private function seconds(float $wait): string
    {
        return rtrim(rtrim(number_format($wait, 1, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * Log once when the LAST batch of a run finishes.
     *
     * There is no completion hook to hang this on: the fan-out returns long before
     * the batches it queued, and the batches do not know about each other. The
     * count of recorded attempts reaching the run's `queued_count` is the one
     * signal available, and it is exact — every attempt writes a history row,
     * delivered or not.
     *
     * Best-effort by design. `queued_count` is written when the fan-out finishes,
     * so a run whose batches all complete before that (an inline `sync` queue, for
     * instance) simply gets no line, and a retried batch can push the count past
     * the total — hence `>=`. Never allowed to fail a batch that has sent.
     */
    private function logRunCompletion(): void
    {
        try {
            $queued = (int) (WarmupSend::query()->whereKey($this->warmupSendId)->value('queued_count') ?? 0);

            if ($queued <= 0) {
                return;
            }

            $recorded = WarmupSendRecipient::query()
                ->where('warmup_send_id', $this->warmupSendId)
                ->count();

            if ($recorded < $queued) {
                return;
            }

            Log::info('[Warmup] Warmup completed.', [
                'warmup_send_id' => $this->warmupSendId,
                'attempts'       => $recorded,
                'queued'         => $queued,
            ]);
        } catch (Throwable $e) {
            Log::warning('[Warmup] Could not determine whether the run finished', [
                'warmup_send_id' => $this->warmupSendId,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    /**
     * Address → its list row: the id the history links to, and the opt-out URL
     * the message carries.
     *
     * Resolved HERE rather than carried in the job payload for the id's sake —
     * an address can be deleted between fan-out and delivery, and a stale id
     * would make the history INSERT violate its foreign key and lose the whole
     * buffer. The TOKEN rides along in the same indexed query, and it must not
     * travel in a payload anyway: it is a bearer credential, and a queue
     * payload is stored, logged and retried.
     *
     * `ensureUnsubscribeToken()` is deliberately NOT called here — it writes,
     * and this runs once per batch rather than once per address. A row with no
     * token yields no URL and its message falls back to the generic header,
     * which is the pre-existing behaviour; ReceiverUnsubscribeTokenSeeder is
     * what makes a tokenless row a non-state.
     *
     * @return array<string, array{id: int, unsubscribe_url: string|null}>
     */
    private function resolveRows(): array
    {
        try {
            return WarmupEmail::query()
                ->whereIn('email', $this->emails)
                ->get(['id', 'email', 'unsubscribe_token'])
                ->mapWithKeys(static fn (WarmupEmail $row): array => [
                    (string) $row->email => [
                        'id'              => (int) $row->id,
                        'unsubscribe_url' => (string) $row->unsubscribe_token === ''
                            ? null
                            : $row->unsubscribeUrl(),
                    ],
                ])
                ->all();
        } catch (Throwable $e) {
            // Never block a send over this. History rows are still written,
            // just without the link back to the list row, and the message
            // falls back to the generic header rather than a broken link.
            Log::warning('Could not resolve warmup list rows; history will be unlinked and opt-out links generic', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /** One buffered history row. @return array<string, mixed> */
    private function row(string $email, ?int $warmupEmailId, ?string $error): array
    {
        $now = Carbon::now();

        return [
            'warmup_send_id'  => $this->warmupSendId,
            'warmup_email_id' => $warmupEmailId,
            'site_id'         => $this->siteId,
            'email'           => $email,
            'template'        => $this->template,
            'status'          => $error === null
                ? WarmupSendRecipient::STATUS_SENT
                : WarmupSendRecipient::STATUS_FAILED,
            // Truncated: a transport can return a multi-kilobyte SMTP transcript,
            // and the admin only ever reads the first line of it.
            'error'      => $error === null ? null : mb_substr($error, 0, 1000),
            'sent_at'    => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Write the buffered history rows and advance the cooldown for the delivered
     * ones, in that order.
     *
     * History first on purpose: if the second write fails, the audit still shows
     * the send happened and the address is merely eligible again sooner. The
     * reverse ordering would lose the evidence and keep the cooldown.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function flush(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        try {
            DB::table((new WarmupSendRecipient())->getTable())->insert($rows);
        } catch (Throwable $e) {
            // The mail is already out. Losing an audit row must never fail — and
            // never retry — a batch that has physically sent.
            Log::warning('Could not write warmup history rows', [
                'warmup_send_id' => $this->warmupSendId,
                'rows'           => count($rows),
                'error'          => $e->getMessage(),
            ]);
        }

        $delivered = [];
        $latest = null;

        foreach ($rows as $row) {
            if ($row['status'] !== WarmupSendRecipient::STATUS_SENT) {
                continue;
            }

            $delivered[] = $row['email'];

            if ($latest === null || $row['sent_at']->greaterThan($latest)) {
                $latest = $row['sent_at'];
            }
        }

        $this->markContacted($delivered, $latest);

        // Mailables and their Symfony Email graphs contain reference cycles that
        // refcounting alone cannot reclaim, so they sit in the GC root buffer
        // until PHP decides to collect. Running it once per flush (every 25
        // recipients by default) bounds how many accumulate, at a cost that is
        // negligible beside 25 SMTP round-trips.
        gc_collect_cycles();
    }

    /**
     * @param  list<string>  $emails
     *
     * One UPDATE stamps the whole buffer with the newest attempt time in it, so
     * `last_sent_at` is accurate to within one flush — seconds — against a filter
     * whose smallest unit is a day.
     */
    private function markContacted(array $emails, ?Carbon $at): void
    {
        if ($emails === []) {
            return;
        }

        try {
            WarmupEmail::markContacted($emails, $at);
        } catch (Throwable $e) {
            // The mail is already out; losing the stamp only means these addresses
            // become eligible again sooner. Never fail a sent batch here.
            Log::warning('Could not stamp warmup cooldown timestamps', [
                'addresses' => count($emails),
                'error'     => $e->getMessage(),
            ]);
        }
    }

    private function flushSize(): int
    {
        $size = (int) config('warmup.history_flush_size', self::HISTORY_FLUSH_SIZE);

        return $size > 0 ? $size : self::HISTORY_FLUSH_SIZE;
    }

    public function failed(Throwable $e): void
    {
        Log::error('Warmup batch job failed', [
            'warmup_send_id' => $this->warmupSendId,
            'site_id'        => $this->siteId,
            'template'       => $this->template,
            'batch_size'     => count($this->emails),
            'error'          => $e->getMessage(),
        ]);
    }
}
