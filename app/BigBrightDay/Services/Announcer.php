<?php

declare(strict_types=1);

namespace App\BigBrightDay\Services;

use App\BigBrightDay\Jobs\SendBbdMessage;
use App\BigBrightDay\Mail\EventAnnouncedEmail;
use App\BigBrightDay\Mail\EventReminderEmail;
use App\BigBrightDay\Models\BbdEmailLog;
use App\BigBrightDay\Models\BbdEvent;
use App\BigBrightDay\Models\BbdSubscriber;
use Illuminate\Support\Collection;

/**
 * Who hears about an event, and how the sending is paced.
 *
 * ── THE INTEREST FILTER IS APPLIED IN PHP, NOT IN SQL ──────────────────────
 *
 * `interests` is a JSON column, and a `JSON_CONTAINS` predicate cannot use an
 * index — so filtering in the query would read every row anyway AND tie this
 * to MySQL's JSON functions. The mailable set is small and highly selective
 * already (verified AND not unsubscribed), so it is chunked and filtered in
 * memory, where the comparison can also be case-insensitive and trimmed, which
 * matters because one side comes from a form and the other from an admin field.
 *
 * ── COUNTING AND SENDING USE THE SAME METHOD ───────────────────────────────
 *
 * The admin shows a recipient count before asking for confirmation, and a
 * count that describes a different set from the send is worse than no count.
 * Both go through `eachRecipient()`.
 */
final class Announcer
{
    /**
     * Every mailable subscriber who asked about this event's type, in chunks.
     *
     * @param  callable(Collection<int, BbdSubscriber>): void  $handle
     */
    public function eachRecipient(BbdEvent $event, callable $handle): void
    {
        $chunk = max(1, (int) config('bigbrightday.chunk', 200));

        BbdSubscriber::query()
            ->mailable()
            // Ordered by key so chunkById is stable while rows are being
            // written underneath it — somebody subscribing mid-blast must not
            // shift the window and make a page be skipped.
            ->chunkById($chunk, function (Collection $rows) use ($event, $handle): void {
                $wanted = $rows->filter(
                    static fn (BbdSubscriber $s): bool => $s->wants($event->type),
                );

                if ($wanted->isNotEmpty()) {
                    $handle($wanted);
                }
            });
    }

    /** How many people this event's announcement would reach, right now. */
    public function recipientCount(BbdEvent $event): int
    {
        $n = 0;

        $this->eachRecipient($event, static function (Collection $rows) use (&$n): void {
            $n += $rows->count();
        });

        return $n;
    }

    /**
     * How many have ALREADY had this message — so the admin can say "480 of
     * 500 have had it" rather than offering a blast that mostly does nothing.
     */
    public function alreadySent(BbdEvent $event, string $kind): int
    {
        return BbdEmailLog::query()
            ->where('bbd_event_id', $event->id)
            ->where('kind', $kind)
            ->whereIn('status', [BbdEmailLog::STATUS_QUEUED, BbdEmailLog::STATUS_SENT])
            ->count();
    }

    /**
     * Queue the announcement. Returns how many jobs were dispatched.
     *
     * Nothing here checks whether a given person has had it: that is the
     * claim's job, inside the worker, where it is a database constraint rather
     * than a read that two workers can both pass. Queueing a job for somebody
     * who already had the message costs one no-op.
     */
    public function announce(BbdEvent $event): int
    {
        return $this->blast($event, BbdEmailLog::KIND_ANNOUNCEMENT);
    }

    /** The second message the subscribe form promises, before the day itself. */
    public function remind(BbdEvent $event): int
    {
        return $this->blast($event, BbdEmailLog::KIND_REMINDER);
    }

    private function blast(BbdEvent $event, string $kind): int
    {
        $queue = (string) config('bigbrightday.queues.bulk', 'low');
        $queued = 0;

        $this->eachRecipient($event, function (Collection $rows) use ($event, $kind, $queue, &$queued): void {
            foreach ($rows as $subscriber) {
                $message = $kind === BbdEmailLog::KIND_REMINDER
                    ? new EventReminderEmail($event)
                    : new EventAnnouncedEmail($event);

                SendBbdMessage::dispatch($subscriber->id, $message, $kind, $event->id)
                    ->onQueue($queue);

                $queued++;
            }
        });

        return $queued;
    }
}
