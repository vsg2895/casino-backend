<?php

declare(strict_types=1);

namespace App\BigBrightDay\Jobs;

use App\BigBrightDay\Mail\BbdMessage;
use App\BigBrightDay\Models\BbdEmailLog;
use App\BigBrightDay\Models\BbdSubscriber;
use App\BigBrightDay\Services\Mailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Send ONE message to ONE person, claiming the right to do so first.
 *
 * ── WHY ONE JOB PER PERSON AND NOT ONE PER CHUNK ───────────────────────────
 *
 * The chunk is how the recipients are READ (200 at a time, so a 5,000-address
 * list is 25 queries rather than one enormous result set); the job is how they
 * are SENT. A chunk-sized job that threw on recipient 150 would, on retry,
 * either re-send to the first 149 or need its own bookkeeping to avoid it —
 * which is the bookkeeping `bbd_email_logs` already is. One person per job
 * makes a retry exactly one message.
 *
 * ── THE TIMEOUT IS BELOW THE QUEUE'S `retry_after` ─────────────────────────
 *
 * Platform rule, and it is about duplicates rather than tidiness: a job that
 * outlives `retry_after` is handed to a second worker while the first is still
 * sending, and the reader gets the message twice. The claim below would catch
 * it — the second worker loses the insert — but the rule holds anyway, because
 * the claim is written before the send and a half-sent message is already out.
 */
class SendBbdMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    /** Spread retries, in case the provider is rate-limiting rather than down. */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly int $subscriberId,
        public readonly BbdMessage $message,
        public readonly string $kind,
        public readonly ?int $eventId = null,
    ) {}

    public function handle(Mailer $mailer): void
    {
        $subscriber = BbdSubscriber::find($this->subscriberId);

        if ($subscriber === null) {
            return;
        }

        /*
         * RE-CHECKED AT SEND TIME, not trusted from when this was queued.
         * Somebody can unsubscribe while a blast is draining, and the whole
         * promise of the link in the footer is that pressing it stops the
         * mail — including the mail already in the queue.
         *
         * The confirmation is the exception: it is what makes an address
         * verified, so requiring verification to send it would mean nobody
         * ever got one.
         */
        if ($this->kind !== BbdEmailLog::KIND_CONFIRM && ! $this->isMailable($subscriber)) {
            return;
        }

        if ($subscriber->unsubscribed_at !== null) {
            return;
        }

        $log = BbdEmailLog::claim($subscriber->id, $this->eventId, $this->kind);

        if ($log === null) {
            // Somebody else holds this (person, event, kind). The normal
            // outcome of a retry and of two overlapping runs.
            return;
        }

        try {
            $mailer->send($subscriber, $this->message);
            $log->markSent();
        } catch (Throwable $e) {
            $log->markFailed($e->getMessage());

            Log::error('Big Bright Day email failed', [
                'subscriber_id' => $subscriber->id,
                'kind'          => $this->kind,
                'event_id'      => $this->eventId,
                'error'         => $e->getMessage(),
            ]);

            // Rethrown so the queue retries. `markFailed()` has already
            // released the claim, so the retry can take it again.
            throw $e;
        }
    }

    private function isMailable(BbdSubscriber $s): bool
    {
        return $s->verified_at !== null && $s->unsubscribed_at === null;
    }
}
