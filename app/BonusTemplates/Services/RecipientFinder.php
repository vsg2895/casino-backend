<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\Models\ForumUser;
use App\Services\Promotions\DueRecipient;
use App\Services\Promotions\DueRow;
use App\Services\Promotions\PromotionRecipient;
use App\Support\EffectiveCountry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is due RIGHT NOW at one delay — people, not campaign-and-person pairs.
 *
 * ── THE SHAPE CHANGED, AND THAT IS THE POINT ───────────────────────────────
 *
 * This used to answer "who is due THIS campaign", once per campaign. It now
 * answers "who is due at THIS DELAY", once per delay, and the campaign is
 * chosen afterwards by {@see \App\Services\Promotions\TemplateSelector}.
 *
 * The old shape cannot express the rule the brief states. Several campaigns may
 * share a delay — a German one, a Europe one, a default one — and exactly ONE
 * of them may reach a given person, chosen by country tier and then by how
 * closely it matches their free-spin signup. Asked campaign by campaign, each
 * one answers "yes, this person is due me", and the person receives three
 * emails; the question has to be asked person by person or there is nothing to
 * choose BETWEEN.
 *
 * So the per-campaign conditions move out of the SQL and into the candidate
 * filter the sweep applies per person — the campaign's own audience, its site
 * scope, its activation floor, its casino's opt-out and whether it has already
 * mailed this address. The conditions that are TRUE OF THE PERSON stay here,
 * where one query can answer them for a whole batch.
 *
 * ── THE WINDOW IS EXPRESSED ON THE ANCHOR, NOT ON THE DUE TIME ─────────────
 *
 * `due = anchor + delay_days`, so `due <= now` is `anchor <= now - delay_days`.
 * The second form leaves the indexed column bare, which is the same reason
 * `promotions:dispatch-verification` precomputes its cut-off. A computed
 * `DATE_ADD(verified_at, …) <= NOW()` would read every row in the table.
 *
 * ── ONE ORDERED STREAM, AND NOW A MERGE ────────────────────────────────────
 *
 * Newsletter subscribers and registered members are UNIONed into a single
 * stream ordered by anchor time ascending, so an address on both lists is
 * anchored to its EARLIEST verification. It is no longer FOLDED to the first
 * row seen: both rows are carried into {@see DueRecipient}, because the
 * free-spin snapshot lives only on the subscriber row and the chosen country
 * may be on either. Folding threw both away — see that class.
 *
 * ── SUPPRESSION IS NETWORK-WIDE ────────────────────────────────────────────
 *
 * An address that has opted out on ANY site is excluded, not just one that
 * opted out on the site it is being selected from. This stream crosses sites by
 * design — a Winpalack-branded message reaching roulettingo's list — so a
 * per-site check would mail somebody who had opted out of four of the five
 * brands they are on, which is not a distinction they would recognise. The send
 * job re-checks before delivering.
 *
 * The CASINO-level opt-out (`bonus_casino_unsubscribes`) used to be here too.
 * It cannot be: it is a property of the campaign, and the campaign is not known
 * yet. It is applied per candidate by the sweep, which loads it for the whole
 * batch in one query — see DispatchBonusTemplates.
 *
 * ── SOFT DELETES ───────────────────────────────────────────────────────────
 *
 * Both source tables use SoftDeletes and this builds on `DB::table()`, which
 * applies no global scopes — hence the explicit `whereNull('deleted_at')` on
 * each. Dropping either one mails deleted people.
 */
final class RecipientFinder
{
    /**
     * One batch of people who are due at this delay, earliest anchor first.
     *
     * @param  Collection<int, BonusTemplate>  $group  the ACTIVE campaigns sharing this delay
     * @return list<DueRecipient>
     */
    public function dueForDelay(Collection $group, int $delayDays, int $limit, ?Carbon $now = null): array
    {
        if ($group->isEmpty() || $limit < 1) {
            return [];
        }

        $now ??= Carbon::now();
        $delayDays = max(BonusTemplate::MIN_DELAY_DAYS, $delayDays);

        // The newest anchor that has served its delay. Anything later than this
        // is not due yet.
        $ceiling = $now->copy()->subDays($delayDays);

        $query = $this->stream($group, $delayDays, $ceiling);

        if ($query === null) {
            return [];
        }

        /*
         * TWICE THE LIMIT IN ROWS, FOR AT MOST THE LIMIT IN PEOPLE.
         *
         * A person on both lists is two rows and one recipient, so a batch of
         * `$limit` rows can be as few as `$limit / 2` people. Reading twice as
         * many keeps a full batch full in the worst case; anything beyond
         * `$limit` PEOPLE is then dropped, so the cap the operator set is still
         * the cap. The next run picks up where this one stopped — nothing is
         * lost, the batch is simply smaller.
         */
        $rows = DB::query()
            ->fromSub($query, 'candidates')
            // Earliest anchor first — this is what makes the earliest
            // verification the one an address is anchored to.
            ->orderBy('anchor_at')
            ->orderBy('recipient_id')
            ->limit($limit * 2)
            ->get();

        return $this->merge($this->completeHalves($group, $delayDays, $ceiling, $rows), $limit);
    }

    /**
     * Pull in the rows the WINDOW cut off, so a batch boundary cannot split a
     * person in half.
     *
     * The window is a fixed number of rows ordered by anchor. Somebody whose
     * member row sits inside it and whose subscriber row sits just outside
     * would arrive here looking like a member alone — and a member carries no
     * free-spin signup, so a person who signed up for 100 spins would be judged
     * as somebody who never signed up for any, quietly and only under a backlog.
     *
     * One extra query fixes it: the SAME stream, under the same ceiling, floor,
     * site scope and exclusions, restricted to the addresses already in hand and
     * with no limit. Nothing new becomes eligible — these are exactly the rows
     * the window would have contained had it been one row longer — and the
     * result stops depending on where the cut happened to fall.
     *
     * @param  Collection<int, BonusTemplate>  $group
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function completeHalves(Collection $group, int $delayDays, Carbon $ceiling, Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $emails = $rows
            ->map(static fn (object $row): string => BonusTemplateSend::normalise((string) $row->email))
            ->unique()
            ->values()
            ->all();

        $stream = $this->stream($group, $delayDays, $ceiling, $emails);

        if ($stream === null) {
            return $rows;
        }

        return DB::query()
            ->fromSub($stream, 'candidates')
            ->orderBy('anchor_at')
            ->orderBy('recipient_id')
            ->get();
    }

    /**
     * Fold the ordered rows into people, keeping both halves of anybody who is
     * on both lists.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     * @return list<DueRecipient>
     */
    private function merge(Collection $rows, int $limit): array
    {
        /** @var array<string, array{newsletter: ?DueRow, member: ?DueRow, person: ?PromotionRecipient, memberPerson: ?PromotionRecipient}> $byEmail */
        $byEmail = [];

        foreach ($rows as $row) {
            // The one definition of "the same person", shared with the unique
            // index and with PromotionRecipient.
            $email = BonusTemplateSend::normalise((string) $row->email);

            $byEmail[$email] ??= ['newsletter' => null, 'member' => null, 'person' => null, 'memberPerson' => null];

            // Only the FIRST row of each kind is kept: the stream is ordered by
            // anchor, so that is the earliest, which is the one the brief
            // anchors to. A second subscriber row with the same address (two
            // sites) is the same person for every purpose this stream has.
            $isNewsletter = (string) $row->recipient_type === BonusTemplateSend::TYPE_NEWSLETTER;
            $slot = $isNewsletter ? 'newsletter' : 'member';

            if ($byEmail[$email][$slot] !== null) {
                continue;
            }

            $byEmail[$email][$slot] = new DueRow(
                (string) $row->recipient_type,
                (int) $row->recipient_id,
                (int) $row->site_id,
                $row->anchor_at === null ? null : (string) $row->anchor_at,
            );

            $person = PromotionRecipient::of(
                (string) $row->email,
                EffectiveCountry::resolve(
                    $row->selected_country === null ? null : (string) $row->selected_country,
                    $row->detected_country === null ? null : (string) $row->detected_country,
                ),
                $row->free_spins_type_id === null ? null : (int) $row->free_spins_type_id,
            );

            // The subscriber's view is authoritative for free spins; the two
            // countries are reconciled by EffectiveCountry::best() inside
            // merged(). Both are kept until then.
            if ($isNewsletter) {
                $byEmail[$email]['person'] = $person;
            } else {
                $byEmail[$email]['memberPerson'] = $person;
            }
        }

        $out = [];

        foreach ($byEmail as $parts) {
            if (count($out) >= $limit) {
                break;
            }

            $person = match (true) {
                $parts['person'] !== null && $parts['memberPerson'] !== null
                    => PromotionRecipient::merged($parts['person'], $parts['memberPerson']),
                $parts['person'] !== null => $parts['person'],
                default                   => $parts['memberPerson'],
            };

            if ($person === null) {
                continue;
            }

            $out[] = new DueRecipient($person, $parts['newsletter'], $parts['member']);
        }

        return $out;
    }

    /**
     * The UNION of whichever audiences this delay's campaigns target, or null
     * when none of them can produce rows.
     *
     * `$onlyEmails` narrows it to addresses already in hand — see
     * {@see completeHalves()}. Null means "no address filter", which is the
     * ordinary sweep.
     *
     * @param  Collection<int, BonusTemplate>  $group
     * @param  list<string>|null  $onlyEmails
     */
    private function stream(Collection $group, int $delayDays, Carbon $ceiling, ?array $onlyEmails = null): ?Builder
    {
        $siteIds = $this->scope($group);

        // An explicit empty selection means nobody, and must not be confused
        // with `all_sites` (which is null).
        if ($siteIds !== null && $siteIds === []) {
            return null;
        }

        $floorAnchor = $this->floorAnchor($group, $delayDays);

        $parts = [];

        if ($group->contains(static fn (BonusTemplate $t): bool => $t->sendsToNewsletters())) {
            $parts[] = $this->newsletters($delayDays, $ceiling, $floorAnchor, $siteIds, $onlyEmails);
        }

        if ($group->contains(static fn (BonusTemplate $t): bool => $t->sendsToUsers())) {
            $parts[] = $this->members($delayDays, $ceiling, $floorAnchor, $siteIds, $onlyEmails);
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

    /**
     * The sites this delay's campaigns can reach between them, or null for all.
     *
     * The UNION of the group's scopes rather than one campaign's, because the
     * query now serves all of them. Null — "every site" — the moment any one
     * campaign says so, since a narrower list would hide people that campaign
     * is entitled to reach.
     *
     * It is an OPTIMISATION, not the rule: each campaign's own scope is applied
     * again per person, against the row that campaign would actually be
     * delivered against. Without it a group of site-scoped campaigns would read
     * the whole network's list and discard most of it, spending the batch limit
     * on people nobody can mail.
     *
     * @param  Collection<int, BonusTemplate>  $group
     * @return list<int>|null
     */
    private function scope(Collection $group): ?array
    {
        $ids = [];

        foreach ($group as $template) {
            $scope = $template->recipientSiteIds();

            if ($scope === null) {
                return null;
            }

            foreach ($scope as $id) {
                $ids[(int) $id] = true;
            }
        }

        return array_map('intval', array_keys($ids));
    }

    /**
     * The earliest backfill line in the group, expressed on the anchor.
     *
     * Null — no floor at all — as soon as any campaign has none, for the same
     * reason the site scope widens to null: this is a bound on the QUERY, and a
     * tighter one would hide people a campaign without a floor is entitled to
     * reach. Each campaign's own floor is then applied per person against their
     * due time, which is the rule the brief states.
     *
     * @param  Collection<int, BonusTemplate>  $group
     */
    private function floorAnchor(Collection $group, int $delayDays): ?Carbon
    {
        $earliest = null;

        foreach ($group as $template) {
            $floor = $template->eligibilityFloor();

            if ($floor === null) {
                return null;
            }

            if ($earliest === null || $floor->lt($earliest)) {
                $earliest = $floor->copy();
            }
        }

        return $earliest?->subDays($delayDays);
    }

    /**
     * @param  list<int>|null  $siteIds
     * @param  list<string>|null  $onlyEmails
     */
    private function newsletters(int $delayDays, Carbon $ceiling, ?Carbon $floorAnchor, ?array $siteIds, ?array $onlyEmails = null): Builder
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
                . 'newsletters.verified_at as anchor_at, '
                // The two country values, kept SEPARATE all the way to
                // EffectiveCountry — which is the one place that decides that a
                // chosen country beats a detected one. Collapsing them in SQL
                // would be a second opinion, and it would also lose the SOURCE,
                // which the brief requires in the log.
                . 'newsletters.declared_country_code as selected_country, '
                . 'newsletters.country_code as detected_country, '
                /*
                 * BOTH HALVES, OR NEITHER — the same rule
                 * PromotionRecipient::fromNewsletter() states. A type without
                 * the flag is a leftover from an offer that was edited after
                 * the signup; a flag without a type would match EVERY
                 * free-spin campaign instead of one.
                 */
                . 'CASE WHEN newsletters.signup_is_free_spin_offer = 1 '
                . 'THEN newsletters.signup_free_spins_type_id ELSE NULL END as free_spins_type_id',
            )
            ->whereNull('newsletters.deleted_at')
            ->whereNotNull('newsletters.verified_at')
            // Defensive, exactly as the post-verification sweep does it: the
            // flag and the timestamp must agree.
            ->where('newsletters.verified', true)
            ->where('newsletters.verified_at', '<=', $ceiling);

        return $this->constrain($query, 'newsletters', $delayDays, $floorAnchor, $siteIds, $onlyEmails);
    }

    /**
     * @param  list<int>|null  $siteIds
     * @param  list<string>|null  $onlyEmails
     */
    private function members(int $delayDays, Carbon $ceiling, ?Carbon $floorAnchor, ?array $siteIds, ?array $onlyEmails = null): Builder
    {
        $query = DB::table('forum_users')
            ->selectRaw(
                "'" . BonusTemplateSend::TYPE_USER . "' as recipient_type, "
                . 'forum_users.id as recipient_id, '
                . 'forum_users.site_id as site_id, '
                . 'LOWER(TRIM(forum_users.email)) as email, '
                . 'forum_users.email_verified_at as anchor_at, '
                . 'forum_users.declared_country_code as selected_country, '
                . 'forum_users.registration_country_code as detected_country, '
                /*
                 * ALWAYS NULL, and not an oversight. The free-spin snapshot is
                 * taken at SUBSCRIBE time from the offer page a newsletter
                 * signup came from; registering an account has no such moment.
                 * A member therefore matches only campaigns that are not for
                 * free-spin signups — unless the same address is also on a
                 * newsletter list, which is what the merge is for.
                 */
                . 'NULL as free_spins_type_id',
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

        return $this->constrain($query, 'forum_users', $delayDays, $floorAnchor, $siteIds, $onlyEmails);
    }

    /**
     * The conditions both audiences share: the backfill floor, the site scope,
     * the network-wide opt-out and the one-per-delay exclusion.
     *
     * @param  list<int>|null  $siteIds
     * @param  list<string>|null  $onlyEmails
     */
    private function constrain(Builder $query, string $table, int $delayDays, ?Carbon $floorAnchor, ?array $siteIds, ?array $onlyEmails = null): Builder
    {
        $anchorColumn = $table === 'newsletters' ? 'newsletters.verified_at' : 'forum_users.email_verified_at';
        $emailColumn = $table . '.email';

        if ($floorAnchor !== null) {
            $query->where($anchorColumn, '>=', $floorAnchor);
        }

        if ($siteIds !== null) {
            $query->whereIn($table . '.site_id', $siteIds);
        }

        if ($onlyEmails !== null) {
            // Compared on the normalised form of BOTH sides, as every other
            // address comparison in this class is.
            $query->whereIn(DB::raw('LOWER(TRIM(' . $emailColumn . '))'), $onlyEmails);
        }

        // Opted out ANYWHERE in the network. Compared normalised on both
        // sides: `unsubscribes.email` is written as supplied.
        $query->whereNotExists(function (Builder $sub) use ($emailColumn): void {
            $sub->from('unsubscribes')
                ->whereRaw('LOWER(TRIM(unsubscribes.email)) = LOWER(TRIM(' . $emailColumn . '))');
        });

        /*
         * ALREADY MAILED AT THIS DELAY, by any campaign and either audience.
         *
         * This replaced the per-campaign exclusion, and it is strictly wider:
         * the rule is one email per address per delay, so a send made by a
         * SIBLING campaign at this delay retires the address here too. That is
         * the duplicate the idempotency key exists to stop, caught a step
         * earlier so the batch limit is not spent on jobs that would lose the
         * claim anyway.
         *
         * Reads `(email, delay_days)` rather than `send_key` because history
         * carried forward by the idempotency migration has a key only where it
         * was the first row for its pair. The pair is always there.
         */
        $query->whereNotExists(function (Builder $sub) use ($emailColumn, $delayDays): void {
            $sub->from('bonus_template_sends')
                ->where('bonus_template_sends.delay_days', $delayDays)
                ->whereRaw('bonus_template_sends.email = LOWER(TRIM(' . $emailColumn . '))');
        });

        return $query;
    }
}
