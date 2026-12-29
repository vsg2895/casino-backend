<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Models\ForumUser;
use App\Models\VerificationPromotionSend;
use App\Support\EffectiveCountry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who is due a post-verification promotion at one delay.
 *
 * The Promotion After Verification twin of
 * {@see \App\BonusTemplates\Services\RecipientFinder}. Same shape, same reason
 * for it — several campaigns may share a delay and exactly one may reach a
 * person, so the question has to be asked person by person — and the same merge
 * of an address that is on both lists.
 *
 * ── WHAT IS DELIBERATELY DIFFERENT FROM THE BONUS SIDE ─────────────────────
 *
 *  - THE DELAY IS IN MINUTES. This stream is measured from the click and may
 *    be a couple of minutes; the bonus stream is measured in days.
 *
 *  - SUPPRESSION IS PER SITE, not network-wide. `unsubscribes` is matched on
 *    address AND site, which is what this section has always done: the
 *    post-verification promotion is sent per site, so an opt-out recorded for
 *    one brand has never silenced another. The bonus stream crosses sites by
 *    design and therefore suppresses across them. Neither rule is changed here.
 *
 *  - MEMBERS MUST HAVE CONSENTED. `marketing_consent_at` is required of a
 *    registered member, because registering an account is not agreeing to be
 *    marketed to. The bonus stream deliberately does not require it (a product
 *    decision of 2026-12-08). Again: unchanged, in both places.
 *
 * ── THE WINDOW IS EXPRESSED ON THE ANCHOR ──────────────────────────────────
 *
 * `due = anchor + delay`, so `due <= now` is `anchor <= now - delay`. The
 * second form leaves the indexed column bare; a computed
 * `DATE_ADD(verified_at, …) <= NOW()` would read every row in the table.
 *
 * ── SOFT DELETES ───────────────────────────────────────────────────────────
 *
 * Both source tables soft-delete and this builds on `DB::table()`, which applies
 * no global scopes — hence the explicit `whereNull('deleted_at')` on each.
 */
final class VerificationRecipientFinder
{
    /** The values the send table stores for the two audiences. */
    public const string TYPE_NEWSLETTER = 'newsletter';

    public const string TYPE_MEMBER = 'registration';

    /**
     * One batch of people due at this delay, earliest anchor first.
     *
     * @return list<DueRecipient>
     */
    public function dueForDelay(int $delayMinutes, int $limit, ?Carbon $now = null): array
    {
        if ($limit < 1) {
            return [];
        }

        $now ??= Carbon::now();
        $delayMinutes = max(0, $delayMinutes);

        // A subscriber who verified at or before this instant has served their
        // delay. `<=`, never an exact match: a cron that ran late must still
        // find everybody it missed.
        $cutoff = $now->copy()->subMinutes($delayMinutes);

        /*
         * TWICE THE LIMIT IN ROWS, FOR AT MOST THE LIMIT IN PEOPLE — a person on
         * both lists is two rows and one recipient. See the bonus side's finder
         * for the full reasoning; anything beyond `$limit` people is dropped and
         * picked up by the next run, which is every minute.
         */
        $rows = DB::query()
            ->fromSub($this->stream($cutoff, $delayMinutes), 'candidates')
            ->orderBy('anchor_at')
            ->orderBy('recipient_id')
            ->limit($limit * 2)
            ->get();

        return $this->merge($this->completeHalves($cutoff, $delayMinutes, $rows), $limit);
    }

    /** The two audiences as one ordered stream. */
    private function stream(Carbon $cutoff, int $delayMinutes, ?array $onlyEmails = null): Builder
    {
        return $this->newsletters($cutoff, $delayMinutes, $onlyEmails)
            ->unionAll($this->members($cutoff, $delayMinutes, $onlyEmails));
    }

    /**
     * Pull in the rows the WINDOW cut off, so a batch boundary cannot split a
     * person in half.
     *
     * The twin of the bonus finder's method of the same name — read that one for
     * why: a subscriber row just outside the window makes its owner look like a
     * member alone, and a member carries no free-spin signup. One extra query
     * over the same stream, restricted to the addresses already in hand,
     * makes the result independent of where the cut fell. Nothing new becomes
     * eligible.
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object>
     */
    private function completeHalves(Carbon $cutoff, int $delayMinutes, Collection $rows): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $emails = $rows
            ->map(static fn (object $row): string => mb_strtolower(trim((string) $row->email)))
            ->unique()
            ->values()
            ->all();

        return DB::query()
            ->fromSub($this->stream($cutoff, $delayMinutes, $emails), 'candidates')
            ->orderBy('anchor_at')
            ->orderBy('recipient_id')
            ->get();
    }

    /**
     * Fold the ordered rows into people, keeping both halves of anybody on both
     * lists — the subscriber row carries the free-spin snapshot and either row
     * may carry the chosen country.
     *
     * @param  Collection<int, object>  $rows
     * @return list<DueRecipient>
     */
    private function merge(Collection $rows, int $limit): array
    {
        /** @var array<string, array{newsletter: ?DueRow, member: ?DueRow, subscriber: ?PromotionRecipient, person: ?PromotionRecipient}> $byEmail */
        $byEmail = [];

        foreach ($rows as $row) {
            $email = mb_strtolower(trim((string) $row->email));

            $byEmail[$email] ??= ['newsletter' => null, 'member' => null, 'subscriber' => null, 'person' => null];

            $isNewsletter = (string) $row->recipient_type === self::TYPE_NEWSLETTER;
            $slot = $isNewsletter ? 'newsletter' : 'member';

            // Only the first row of each kind — the stream is ordered by anchor,
            // so that is the earliest, which is the one a person is anchored to.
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

            $byEmail[$email][$isNewsletter ? 'subscriber' : 'person'] = $person;
        }

        $out = [];

        foreach ($byEmail as $parts) {
            if (count($out) >= $limit) {
                break;
            }

            $person = match (true) {
                $parts['subscriber'] !== null && $parts['person'] !== null
                    => PromotionRecipient::merged($parts['subscriber'], $parts['person']),
                $parts['subscriber'] !== null => $parts['subscriber'],
                default                       => $parts['person'],
            };

            if ($person === null) {
                continue;
            }

            $out[] = new DueRecipient($person, $parts['newsletter'], $parts['member']);
        }

        return $out;
    }

    /** @param  list<string>|null  $onlyEmails */
    private function newsletters(Carbon $cutoff, int $delayMinutes, ?array $onlyEmails = null): Builder
    {
        $query = DB::table('newsletters')
            ->selectRaw(
                "'" . self::TYPE_NEWSLETTER . "' as recipient_type, "
                . 'newsletters.id as recipient_id, '
                . 'newsletters.site_id as site_id, '
                . 'LOWER(TRIM(newsletters.email)) as email, '
                . 'newsletters.verified_at as anchor_at, '
                // Kept SEPARATE to EffectiveCountry, which is the one place that
                // decides a chosen country beats a detected one — and the only
                // place that can report WHICH it used, as the brief requires.
                . 'newsletters.declared_country_code as selected_country, '
                . 'newsletters.country_code as detected_country, '
                // Both halves or neither — a type without the flag is a leftover
                // from an offer edited after the signup, and a flag without a
                // type would match every free-spin campaign instead of one.
                . 'CASE WHEN newsletters.signup_is_free_spin_offer = 1 '
                . 'THEN newsletters.signup_free_spins_type_id ELSE NULL END as free_spins_type_id',
            )
            ->whereNull('newsletters.deleted_at')
            ->whereNotNull('newsletters.verified_at')
            // Defensive: the flag and the timestamp must agree.
            ->where('newsletters.verified', true)
            ->where('newsletters.verified_at', '<=', $cutoff)
            ->whereNotExists(function (Builder $sub): void {
                $sub->from('unsubscribes')
                    ->whereColumn('unsubscribes.email', 'newsletters.email')
                    ->whereColumn('unsubscribes.site_id', 'newsletters.site_id');
            });

        return $this->excludeAlreadySent($query, 'newsletters.email', $delayMinutes, $onlyEmails);
    }

    /** @param  list<string>|null  $onlyEmails */
    private function members(Carbon $cutoff, int $delayMinutes, ?array $onlyEmails = null): Builder
    {
        $query = DB::table('forum_users')
            ->selectRaw(
                "'" . self::TYPE_MEMBER . "' as recipient_type, "
                . 'forum_users.id as recipient_id, '
                . 'forum_users.site_id as site_id, '
                . 'LOWER(TRIM(forum_users.email)) as email, '
                . 'forum_users.email_verified_at as anchor_at, '
                . 'forum_users.declared_country_code as selected_country, '
                . 'forum_users.registration_country_code as detected_country, '
                // Always null: the free-spin snapshot is taken at SUBSCRIBE
                // time from an offer page, and registering has no such moment.
                . 'NULL as free_spins_type_id',
            )
            ->whereNull('forum_users.deleted_at')
            ->whereNotNull('forum_users.email_verified_at')
            ->where('forum_users.email_verified_at', '<=', $cutoff)
            /*
             * CONSENT. Registering an account is not agreeing to be marketed
             * to, so the member has to have ticked the box on the registration
             * form. NULL — the default, and the state of every member who
             * registered before the box existed — is never eligible.
             */
            ->whereNotNull('forum_users.marketing_consent_at')
            // Marketing to somebody thrown off the site is the kind of thing
            // nobody notices until it is screenshotted.
            ->where('forum_users.status', '!=', ForumUser::STATUS_BANNED)
            ->whereNotExists(function (Builder $sub): void {
                $sub->from('unsubscribes')
                    ->whereColumn('unsubscribes.email', 'forum_users.email')
                    ->whereColumn('unsubscribes.site_id', 'forum_users.site_id');
            });

        return $this->excludeAlreadySent($query, 'forum_users.email', $delayMinutes, $onlyEmails);
    }

    /**
     * Already mailed by this section at this delay, by any campaign and either
     * audience.
     *
     * This is what replaced `verification_promotion_sent_at IS NULL` as the
     * gate. That column is one timestamp per person and so can only ever say
     * "this person has had the promotion" — true while the section held one
     * template, and unable to express the rule now that several templates at
     * several delays may each legitimately reach somebody once.
     *
     * It reads `(email, delay_minutes)` rather than `send_key`: history carried
     * forward from the claim columns has no key, and a FAILED row has had its
     * key released. Only queued and successful rows count — a failure must
     * leave the address eligible, which is this section's long-standing
     * behaviour and the reason the key is released at all.
     */
    private function excludeAlreadySent(Builder $query, string $emailColumn, int $delayMinutes, ?array $onlyEmails = null): Builder
    {
        if ($onlyEmails !== null) {
            // Compared on the normalised form of BOTH sides, as every other
            // address comparison in this class is.
            $query->whereIn(DB::raw('LOWER(TRIM(' . $emailColumn . '))'), $onlyEmails);
        }

        return $query->whereNotExists(function (Builder $sub) use ($emailColumn, $delayMinutes): void {
            $sub->from('verification_promotion_sends')
                ->where('verification_promotion_sends.delay_minutes', $delayMinutes)
                ->whereIn('verification_promotion_sends.status', [
                    VerificationPromotionSend::STATUS_QUEUED,
                    VerificationPromotionSend::STATUS_SUCCESS,
                ])
                ->whereRaw('LOWER(TRIM(verification_promotion_sends.email)) = LOWER(TRIM(' . $emailColumn . '))');
        });
    }
}
