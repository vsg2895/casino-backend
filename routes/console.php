<?php

declare(strict_types=1);

use App\Models\SiteRevalidation;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// THE OVERLAP EXPIRY IS NOT COSMETIC. `withoutOverlapping()` with no argument
// holds its cache mutex for 24 HOURS. The mutex is released in a shutdown
// handler, so a run that is killed rather than finished — a deployment mid-tick, an
// OOM, a `kill -9`, a Redis restart that drops the release — leaves the lock
// behind and the command then silently no-ops EVERY MINUTE FOR A DAY. Nothing
// is logged, because the command never enters handle().
//
// Both sweeps finish in well under a second on any realistic list, so an
// explicit few minutes is far above any legitimate run and turns a stranded
// mutex from a day-long outage into a self-healing blip.
//
// If one is stuck right now: `php artisan schedule:clear-cache`.
//
// The 5 is written out at each call rather than hoisted into a constant: this
// file is re-evaluated on every application boot, and a file-scope `const` is
// then redefined on the second one.

// Check every minute for promotion campaigns that are due to run. Requires the
// system cron entry: `* * * * * php artisan schedule:run`.
Schedule::command('promotions:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping(5);

// Queue the global post-verification promotion for subscribers whose
// `newsletters.verified_at + delay_minutes` has elapsed. Every minute so the
// promotion lands close to the intended delay after the subscriber clicked
// their verify link, rather than drifting on a coarse tick.
//
// DELIBERATELY NO `withoutOverlapping()`. This sweep only SELECTS and
// dispatches; every candidate is claimed atomically inside the job with a
// conditional UPDATE on `verification_promotion_sent_at`, so overlapping runs
// cannot double-send — the guarantee is in InnoDB, not in a cache lock.
//
// The mutex therefore bought nothing, while its failure mode was total: a
// stranded lock silently muted this command, and because the lock's TTL is
// fixed WHEN IT IS TAKEN, shipping a shorter expiry does not shorten one that
// is already stuck. Removing it means a killed run costs one missed minute
// instead of needing `schedule:clear-cache` to recover.
/*
 * Bonus Template Builder. HOURLY, and deliberately not every minute like the
 * two sweeps beside it.
 *
 * ── WHY A COARSE TICK IS CORRECT HERE AND WRONG FOR ITS NEIGHBOURS ─────────
 *
 * Nobody is ever skipped by a coarser tick, because the window is open-ended:
 * RecipientFinder asks `anchor <= now - delay_days`, not "is this the minute
 * it came due". A person who became due at 19:30 is still due at 20:00 and is
 * picked up then. The only thing an interval costs is LATENESS, capped at the
 * interval itself.
 *
 * And lateness is cheap at this resolution. `BonusTemplate::MIN_DELAY_DAYS`
 * is 1, so the shortest delay this feature can express is a whole day — an
 * hour is 4% of it, and 2% of the two-day delay in the usual case. Minute
 * precision was buying a tolerance nobody can perceive at the price of 1,440
 * framework boots a day, ~1,439 of which find nobody due.
 *
 * Its neighbours are not like that and must stay on the minute:
 * `promotions:dispatch-due` fires campaigns at an operator-picked wall-clock
 * time (including a one-off set to the minute), and
 * `promotions:dispatch-verification` works in `delay_minutes`, which can be
 * smaller than an hour. A coarse tick there would make the stored time a lie.
 *
 * THE ONE THING TO WATCH is backlog drain rate, not correctness. The sweep
 * queues at most `--limit` (default 500) per delay group per run, so capacity
 * falls from 720,000 a day to 12,000. That is far above this network's list,
 * but a campaign activated with "include the existing backlog" ON turns the
 * whole history due at once — 5,000 people then take ten hourly runs instead
 * of ten minutes. Raise `--limit` here, or run the command by hand once, if
 * that ever matters.
 *
 * NO withoutOverlapping(), for the same reason it was removed from
 * promotions:dispatch-verification below: a stranded cache lock SILENTLY MUTES
 * the command, and because a lock's TTL is fixed when it is taken, shipping a
 * shorter expiry does not shorten one that is already stuck. Without it a
 * killed run costs one missed minute instead of needing schedule:clear-cache.
 *
 * It was never the protection anyway, and now it is not even belt-and-braces.
 * Delivery is once-only because of TWO guards that hold across workers and
 * servers, which a cache mutex does not:
 *
 *   - the unique index on `bonus_template_sends`, which is what stops a second
 *     send, and
 *   - ShouldBeUnique on SendBonusTemplateJob, which stops a second DISPATCH —
 *     so a sweep running while the previous minute's jobs are still queued
 *     queues nobody twice. That is what turned 408 recipients into 10,702 jobs
 *     on 2026-12-28 while the worker was down.
 *
 * onOneServer() stays. It is the one of the two that earns its lock: it is what
 * keeps a second app server from running the same sweep, and unlike the
 * overlap mutex a stranded lock here expires within the minute.
 */
Schedule::command('bonus-templates:dispatch')
    ->hourly()
    ->onOneServer();

Schedule::command('promotions:dispatch-verification')
    ->everyMinute();

// Mailgun receiver sends. Hourly rather than every minute: the cooldown is
// expressed in DAYS, so a finer tick would only re-check a set that cannot have
// changed. No withoutOverlapping() — the command only dispatches, and the
// duplicate guard lives in the database, so a stranded lock would be a bigger
// risk than an overlapping tick.
// Schedule::command('mailgun:dispatch-receivers')->hourly();

// Collect news facts from the configured RSS feeds, then rewrite them.
//
// CONFIG-GUARDED, and off by default: ingestion starts when an operator sets
// NEWS_SCRAPE_SCHEDULED=true, never because a deployment shipped the code. The
// rewrite is under the same switch — with no scrape there is nothing to
// rewrite, and a rewrite schedule alone would be a key spending on nothing.
//
// news:scrape rewrites what it filed itself; the separate news:rewrite ten
// minutes later retries drafts that were rejected or failed. withoutOverlapping()
// with a 50-minute lock rather than the default 24 hours: a run that died
// holding the mutex must not mute the command for a day. A rewrite of ten items
// is bounded by its delay and timeouts well inside that window.
//
// news:rewrite never publishes: everything it writes keeps its `active` value
// until an editor approves it. It is indexable when it clears NewsIndexGate.
if (config('news.scheduled')) {
    Schedule::command('news:scrape')->hourlyAt(7)->withoutOverlapping(50);
    Schedule::command('news:rewrite --limit=30')->hourlyAt(17)->withoutOverlapping(50);
}

// Provision upcoming monthly partitions for the promotion history table.
Schedule::command('promotions:manage-history-partitions')
    ->monthlyOn(1, '04:30')
    ->withoutOverlapping();

// Delete token rows that have already expired. Purely housekeeping: an expired
// token is rejected by Sanctum whether the row still exists, so this
// keeps `personal_access_tokens` from growing without bound and nothing more.
// The 24-hour grace leaves a recently expired token visible long enough to
// answer "was I signed out, or did something else happen?".
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Tombstones of hard-deleted news, once past NEWS_GONE_DAYS: keeps
// deleted_news_slugs to about a year of deletions. See PruneDeletedNewsSlugs.
Schedule::command('news:prune-deleted-slugs')->dailyAt('04:25')->withoutOverlapping();

// Revalidation attempts to accumulate at roughly (sites x saves) per day. Thirty
// days is well past the point where an old attempt tells anyone anything, and
// keeping them forever would make the history query slower every week.
Schedule::call(function (): void {
    SiteRevalidation::where('created_at', '<', now()->subDays(30))->delete();
})->daily()->name('prune-site-revalidations');

// Retire validation logs past their window. These rows carry visitor email
// addresses, so retention is a privacy obligation rather than housekeeping.
// Monthly: the window is expressed in months, so a finer tick would only
// re-check a set that cannot have changed.
Schedule::command('email-validation:prune')->monthlyOn(1, '03:20');

/*
 * Retire every message log past its retention window — two months.
 *
 * One command for all five streams the admin's Email History section shows
 * (promotion, after-verification, warmup, SMS, UniOne runs) plus the UniOne
 * webhook event log behind the last of them. They answer "did this person get
 * this message, and what did the provider say", which nobody asks about last
 * spring, and the rows carry recipients' addresses — so this is a privacy
 * obligation as much as housekeeping.
 *
 * DAILY at 03:00, not monthly: a daily sweep deletes one day's tail at a time,
 * which is a few thousand rows. A monthly one would delete a month's worth in a
 * single run — the same work, except concentrated into the one night it is most
 * likely to collide with something. 03:00 also sits clear of the other
 * scheduled work (validation prune 03:20, search reindex 04:10).
 *
 * `withoutOverlapping` because the first run after a long gap can be long, and a
 * second copy starting on top of it would fight the first for the same rows.
 */
Schedule::command('histories:prune')
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->name('prune-message-histories');

/*
 * Retire Special Offer visitor tracking past thirty days.
 *
 * `special_offer_visits` (+ `special_offer_visit_ips`) is the only table in the
 * schema that VISITORS write to — a row per view of every offer page across
 * every site — and it had no retention story at all. The rows are IP addresses,
 * geography and user agents, so this is a privacy obligation as much as
 * housekeeping, the same argument as the two prunes above.
 *
 * Thirty days because that is the horizon the screen itself has: its tiles are
 * today / 7d / 30d, and nothing in the admin asks about the 31st day.
 *
 * 03:40 sits clear of the other scheduled work (histories 03:00, validation
 * 03:20, search reindex 04:10). `--force` because an unattended run has no one
 * to answer the confirmation prompt, and the command refuses rather than
 * guessing. `withoutOverlapping` because the FIRST run after this deploys
 * clears everything older than a month in one go and may be long; every night
 * after that it is one day's tail.
 */
Schedule::command('special-offer-visits:prune --force')
    ->dailyAt('03:40')
    ->withoutOverlapping()
    ->name('prune-special-offer-visits');

/*
 * Rebuild the search index nightly.
 *
 * The index is derived data: observers keep it current as content is saved, but
 * nothing populates it for content that ALREADY existed. That gap is exactly how
 * production ended up returning an empty result for every search — the migration
 * created the table, the deploy never ran `search:reindex`, and the observers had
 * nothing to react to because nobody edited anything afterward.
 *
 * A nightly rebuild makes the index self-healing: a fresh deploy, a restored
 * database or a missed observer write all correct themselves within a day
 * instead of leaving search silently broken until somebody reports it.
 *
 * Affordable because it is small — a few hundred rows across every site — and
 * idempotent, so a run that overlaps a content edit cannot corrupt anything.
 * `--prune` also drops rows whose source entity has since been deleted.
 */
Schedule::command('search:reindex --prune')->dailyAt('04:10')->withoutOverlapping();

/*
 * ── Community forum ──────────────────────────────────────────────────────────
 */

/*
 * Drain the Redis view buffer into forum_articles.views_count.
 *
 * Every minute, and the window is deliberately short: a view count a minute
 * stale is indistinguishable from a live one to a reader, while a longer window
 * means losing more if Redis goes away.
 *
 * withoutOverlapping because the flush RENAMES the buffer key before reading it
 * — two concurrent runs would have the second find nothing and the first hold a
 * scratch key longer than it needs to.
 */
Schedule::command('forum:flush-views')->everyMinute()->withoutOverlapping();

/*
 * Recompute the Hot Threads ranking.
 *
 * The rank is an expression (views + recent replies), and an ORDER BY over an
 * expression can never use an index — so it is materialized into `hot_score`
 * here and served from forum_articles_hot_idx. Every ten minutes is the trade:
 * the tab is minutes behind, instead of every request paying for a filesort.
 */
Schedule::command('forum:rescore')->hourly()->withoutOverlapping();

/*
 * Nightly counter reconciliation.
 *
 * The observers keep the totals correct in normal operation; this is the safety
 * net for a drift caused by a direct SQL edit, an interrupted deployment or a bug in
 * a future observer. Chunked and idempotent, so it is safe while people post.
 *
 * NOT --dry-run: the point is to repair, and a drift that is only reported is a
 * drift that stays.
 */
Schedule::command('forum:recount')->dailyAt('04:40')->withoutOverlapping();

/*
 * Big Bright Day — the events company's reminder sweep (app/BigBrightDay).
 *
 * DAILY, and the coarse tick is correct rather than a compromise. The window
 * is open-ended — "starts within the next 7 days", not "crossed the line this
 * minute" — so a day-long tick cannot skip an event, only be late about one
 * that is still a week away. The same argument that moved
 * `bonus-templates:dispatch` to an hourly tick, at a scale where a day is the
 * right unit.
 *
 * 09:00 and not midnight: these are queued on `low` and land in inboxes
 * shortly after, and an invitation that arrives at 03:00 reads as machinery.
 *
 * `onOneServer()` because two app servers would otherwise both sweep. The
 * duplicate would be caught — every job claims `(subscriber, event, kind)` on
 * a unique key — but queueing a second full blast to lose it is waste.
 *
 * NOTHING HERE TOUCHES THE CASINO STREAMS. It reads `bbd_*` only.
 */
Schedule::command('bbd:send-reminders')
    ->dailyAt('09:00')
    ->onOneServer();
