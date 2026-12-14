<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\Models\ForumUser;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Who is due this template right now.
 *
 * ── One ordered stream, not two sweeps ──────────────────────────────────────
 *
 * Newsletter subscribers and registered members are UNIONed into a single
 * stream ordered by anchor time ascending, rather than swept one audience
 * after the other. That ordering is load-bearing: the brief requires an
 * address that exists in several places to be anchored to its EARLIEST
 * verification, and with a globally ordered stream the earliest row is simply
 * the first one seen. Two separate sweeps would anchor a person to whichever
 * audience happened to run first.
 *
 * Dedupe itself is left to the unique index on `bonus_template_sends`: the
 * first row to claim an address wins, and by construction that is the one with
 * the earliest anchor. {@see self::due()} also folds duplicates within a single
 * batch so a run does not queue three jobs that will discard two of them.
 *
 * ── The window is expressed on the ANCHOR, not on the due time ──────────────
 *
 * `due = anchor + delay_days`, so `due <= now` is `anchor <= now - delay_days`.
 * The second form leaves the indexed column bare, which is the same reason
 * `promotions:dispatch-verification` precomputes its cut-off. A computed
 * `DATE_ADD(verified_at, …) <= NOW()` would read every row in the table.
 *
 * ── Suppression is network-wide ─────────────────────────────────────────────
 *
 * An address that has opted out on ANY site is excluded, not just one that
 * opted out on the site it is being selected from. This template crosses sites
 * by design — a Winpalack-branded message reaching roulettingo's list — so a
 * per-site check would mail somebody who had opted out of four of the five
 * brands they are on, which is not a distinction they would recognise. The
 * send job re-checks before delivering.
 *
 * TWO stores are consulted, not one. `unsubscribes` is the global gate and
 * stops everything, as it always did. `bonus_casino_unsubscribes` is this
 * stream's own and stops ONE casino's campaigns — it is what a bonus email's
 * unsubscribe link writes, and it is deliberately narrow: a reader saying "no
 * more offers from this brand" has not asked to leave the newsletter.
 *
 * ── Soft deletes ────────────────────────────────────────────────────────────
 *
 * Both source tables use SoftDeletes and this builds on `DB::table()`, which
 * applies no global scopes — hence the explicit `whereNull('deleted_at')` on
 * each. Dropping either one mails deleted people.
 */
final class RecipientFinder
{
    /**
     * One batch of recipients who are due, earliest anchor first.
     *
     * @return list<array{recipient_type: string, recipient_id: int, site_id: int, email: string, anchor_at: string}>
     */
    public function due(BonusTemplate $template, int $limit, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();

        // The newest anchor that has served its delay. Anything later than this
        // is not due yet.
        $ceiling = $now->copy()->subDays(max(BonusTemplate::MIN_DELAY_DAYS, (int) $template->delay_days));

        // The backfill line, expressed on the anchor for the same reason.
        $floor = $template->eligibilityFloor();
        $floorAnchor = $floor?->copy()->subDays(max(BonusTemplate::MIN_DELAY_DAYS, (int) $template->delay_days));

        $query = $this->stream($template, $ceiling, $floorAnchor);

        if ($query === null) {
            return [];
        }

        $rows = DB::query()
            ->fromSub($query, 'candidates')
            // Earliest anchor first — this is what makes the earliest
            // verification the one an address is anchored to.
            ->orderBy('anchor_at')
            ->orderBy('recipient_id')
            ->limit($limit)
            ->get();

        $seen = [];
        $out = [];

        foreach ($rows as $row) {
            $email = (string) $row->email;

            // Fold duplicates inside this batch. The unique index would catch
            // them anyway; this just saves queueing jobs that cannot win.
            if (isset($seen[$email])) {
                continue;
            }

            $seen[$email] = true;
            $out[] = [
                'recipient_type' => (string) $row->recipient_type,
                'recipient_id'   => (int) $row->recipient_id,
                'site_id'        => (int) $row->site_id,
                'email'          => $email,
                'anchor_at'      => (string) $row->anchor_at,
            ];
        }

        return $out;
    }

    /**
     * The UNION of whichever audiences this template targets, or null when it
     * targets none that can produce rows.
     */
    private function stream(BonusTemplate $template, Carbon $ceiling, ?Carbon $floorAnchor): ?Builder
    {
        $siteIds = $template->recipientSiteIds();

        // An explicit empty selection means nobody, and must not be confused
        // with `all_sites` (which is null).
        if ($siteIds !== null && $siteIds === []) {
            return null;
        }

        $parts = [];

        if ($template->sendsToNewsletters()) {
            $parts[] = $this->newsletters($template, $ceiling, $floorAnchor, $siteIds);
        }

        if ($template->sendsToUsers()) {
            $parts[] = $this->members($template, $ceiling, $floorAnchor, $siteIds);
        }

        if ($parts === []) {
            return null;
        }

        $first = array_shift($parts);

        foreach ($parts as $part) {
            $first->unionAll($part);
        }

        return $first;
    }

    /** @param  list<int>|null  $siteIds */
    private function newsletters(BonusTemplate $template, Carbon $ceiling, ?Carbon $floorAnchor, ?array $siteIds): Builder
    {
        // ONE selectRaw, not addSelect(['alias' => DB::raw(...)]) — that form
        // aliases SUBQUERIES, and silently produces unusable column names for
        // raw expressions, which is how this union first returned rows nothing
        // could read.
        $query = DB::table('newsletters')
            ->selectRaw(
                "'" . BonusTemplateSend::TYPE_NEWSLETTER . "' as recipient_type, "
                . 'newsletters.id as recipient_id, '
                . 'newsletters.site_id as site_id, '
                . 'LOWER(TRIM(newsletters.email)) as email, '
                . 'newsletters.verified_at as anchor_at',
            )
            ->whereNull('newsletters.deleted_at')
            ->whereNotNull('newsletters.verified_at')
            // Defensive, exactly as the post-verification sweep does it: the
            // flag and the timestamp must agree.
            ->where('newsletters.verified', true)
            ->where('newsletters.verified_at', '<=', $ceiling);

        return $this->constrain($query, $template, 'newsletters', $floorAnchor, $siteIds);
    }

    /** @param  list<int>|null  $siteIds */
    private function members(BonusTemplate $template, Carbon $ceiling, ?Carbon $floorAnchor, ?array $siteIds): Builder
    {
        $query = DB::table('forum_users')
            ->selectRaw(
                "'" . BonusTemplateSend::TYPE_USER . "' as recipient_type, "
                . 'forum_users.id as recipient_id, '
                . 'forum_users.site_id as site_id, '
                . 'LOWER(TRIM(forum_users.email)) as email, '
                . 'forum_users.email_verified_at as anchor_at',
            )
            ->whereNull('forum_users.deleted_at')
            ->whereNotNull('forum_users.email_verified_at')
            ->where('forum_users.email_verified_at', '<=', $ceiling)
            /*
             * Banned accounts are excluded, as in the post-verification sweep.
             * Marketing to somebody thrown off the site is the kind of thing
             * nobody notices until it is screenshotted.
             *
             * `marketing_consent_at` is deliberately NOT required here, unlike
             * that sweep — an explicit product decision taken on 2026-12-08.
             * It means this stream reaches verified members who never ticked
             * the marketing box, including every member who registered before
             * the box existed.
             */
            ->where('forum_users.status', '!=', ForumUser::STATUS_BANNED);

        return $this->constrain($query, $template, 'forum_users', $floorAnchor, $siteIds);
    }

    /**
     * The three conditions both audiences share: the backfill floor, the site
     * scope, and the two exclusions.
     *
     * @param  list<int>|null  $siteIds
     */
    private function constrain(Builder $query, BonusTemplate $template, string $table, ?Carbon $floorAnchor, ?array $siteIds): Builder
    {
        $anchorColumn = $table === 'newsletters' ? 'newsletters.verified_at' : 'forum_users.email_verified_at';
        $emailColumn = $table . '.email';

        if ($floorAnchor !== null) {
            $query->where($anchorColumn, '>=', $floorAnchor);
        }

        if ($siteIds !== null) {
            $query->whereIn($table . '.site_id', $siteIds);
        }

        // Opted out ANYWHERE in the network. Compared normalised on both
        // sides: `unsubscribes.email` is written as supplied.
        $query->whereNotExists(function (Builder $sub) use ($emailColumn): void {
            $sub->from('unsubscribes')
                ->whereRaw('LOWER(TRIM(unsubscribes.email)) = LOWER(TRIM(' . $emailColumn . '))');
        });

        /*
         * Opted out of THIS CASINO's bonus campaigns.
         *
         * Separate from the global exclusion above, and narrower: this one is
         * what a bonus email's own unsubscribe link writes. It stops this
         * casino across every site in the network — the stream crosses sites
         * by design, and "no more 21bit offers" does not mean "no more 21bit
         * offers via winpalack" — while leaving the newsletter, promotion and
         * after-verification streams untouched.
         *
         * A campaign with no casino attached cannot be opted out of this way,
         * so the clause is omitted rather than matching every row.
         */
        if ($template->casino_id !== null) {
            $query->whereNotExists(function (Builder $sub) use ($emailColumn, $template): void {
                $sub->from('bonus_casino_unsubscribes')
                    ->where('bonus_casino_unsubscribes.casino_id', $template->casino_id)
                    ->whereRaw('bonus_casino_unsubscribes.email = LOWER(TRIM(' . $emailColumn . '))');
            });
        }

        // Already claimed for this template, by either audience.
        $query->whereNotExists(function (Builder $sub) use ($emailColumn, $template): void {
            $sub->from('bonus_template_sends')
                ->where('bonus_template_sends.bonus_template_id', $template->id)
                ->whereRaw('bonus_template_sends.email = LOWER(TRIM(' . $emailColumn . '))');
        });

        return $query;
    }
}
