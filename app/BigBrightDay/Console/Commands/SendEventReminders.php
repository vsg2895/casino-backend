<?php

declare(strict_types=1);

namespace App\BigBrightDay\Console\Commands;

use App\BigBrightDay\Models\BbdEmailLog;
use App\BigBrightDay\Models\BbdEvent;
use App\BigBrightDay\Services\Announcer;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * "…and again before it takes place" — the second message the subscribe form
 * promises, sent once per event.
 *
 * ── THE WINDOW IS OPEN-ENDED, SO A COARSE TICK SKIPS NOBODY ────────────────
 *
 * The question asked is "does this event start within the next N days", not
 * "did it cross the N-day line in the last minute". An event that qualified
 * yesterday still qualifies today, so a daily sweep cannot miss one — it can
 * only be late, bounded by a day, on a message about something days away.
 * That is the same reasoning `bonus-templates:dispatch` moved to an hourly
 * tick on, and it is why this runs daily rather than every minute.
 *
 * ── SENDING TWICE IS IMPOSSIBLE, NOT UNLIKELY ──────────────────────────────
 *
 * Nothing here reads "has this event been reminded about": re-running the
 * command re-queues the jobs, and each job loses its claim on the unique key
 * `(subscriber, event, kind)` and returns. Running this by hand is therefore
 * safe at any time, which is what makes it usable while debugging.
 */
class SendEventReminders extends Command
{
    protected $signature = 'bbd:send-reminders
                            {--days=7 : Remind about events starting within this many days}
                            {--dry-run : Report what would be queued and send nothing}';

    protected $description = 'Queue Big Bright Day reminders for events that are nearly here';

    public function handle(Announcer $announcer): int
    {
        $days = max(1, (int) $this->option('days'));
        $dry = (bool) $this->option('dry-run');

        $events = BbdEvent::query()
            // Published only. A cancelled event must not be reminded about —
            // that would be telling people to come to something called off —
            // and a draft is not public at all.
            ->where('status', BbdEvent::STATUS_PUBLISHED)
            ->whereBetween('starts_at', [Carbon::now(), Carbon::now()->addDays($days)])
            ->orderBy('starts_at')
            ->get();

        if ($events->isEmpty()) {
            // Said out loud: "the sweep ran and nothing is due" and "the sweep
            // never ran" look identical from the outside otherwise.
            $this->info("No published events start in the next {$days} day(s).");

            return self::SUCCESS;
        }

        $total = 0;

        foreach ($events as $event) {
            $due = $announcer->recipientCount($event);
            $had = $announcer->alreadySent($event, BbdEmailLog::KIND_REMINDER);

            $this->line(sprintf(
                '  %s — %s · %d interested, %d already reminded',
                $event->starts_at->format('D j M H:i'),
                $event->title,
                $due,
                $had,
            ));

            if ($dry) {
                continue;
            }

            $total += $announcer->remind($event);
        }

        if ($dry) {
            $this->comment('Dry run — nothing was queued.');

            return self::SUCCESS;
        }

        $this->info("Queued {$total} reminder job(s). Already-reminded addresses are dropped by the claim.");

        return self::SUCCESS;
    }
}
