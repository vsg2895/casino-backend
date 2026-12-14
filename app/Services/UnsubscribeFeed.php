<?php

declare(strict_types=1);

namespace App\Services;

use App\BonusTemplates\Models\BonusCasinoUnsubscribe;
use App\Models\MailgunReceiver;
use App\Models\MailgunSuppression;
use App\Models\SendgridReceiver;
use App\Models\Site;
use App\Models\UniOne\UniOneReceiver;
use App\Models\Unsubscribe;
use App\Models\WarmupEmail;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ONE READ over every opt-out this platform records.
 *
 * ── The problem it solves ───────────────────────────────────────────────────
 *
 * An opt-out is stored by the list it belongs to, and there are six lists:
 *
 * | Store                           | Who is on it                           |
 * |---------------------------------|----------------------------------------|
 * | `unsubscribes`                  | a site's subscribers and members — one  |
 * |                                 | row per TEMPLATE they opted out through |
 * | `bonus_casino_unsubscribes`     | the same people, but per CASINO — see   |
 * |                                 | the note below                          |
 * | `warmup_emails`                 | seed mailboxes for mailbox warmup       |
 * | `mailgun_receivers`             | operator-entered Custom Receivers       |
 * | `sendgrid_receivers`            | the same, on the SendGrid credential    |
 * | `unione_receivers`              | the same, on the UniOne credential      |
 *
 * ── The one that is not "stop everything" ───────────────────────────────────
 *
 * Every store above answers "this address wants no more mail from this list".
 * `bonus_casino_unsubscribes` does not: it says "no more offers from THIS
 * casino", stops that brand's bonus campaigns across every site, and leaves
 * the newsletter, promotion, verify and after-verification streams running.
 * It is reported here because an operator asking "did this person opt out?"
 * needs to see it — but clearing one resumes only that casino's campaigns, and
 * an address can hold several.
 *
 * The admin's Unsubscribes screen read the FIRST of those and called itself
 * "Unsubscribes". Everything on a global list was therefore invisible there —
 * most visibly a warmup address, which shows "Unsubscribed" on the warmup list
 * and appeared nowhere in the section whose whole job is answering "who opted
 * out?". An operator reading that screen concluded nobody had.
 *
 * ── Why a UNION and not a shared table ──────────────────────────────────────
 *
 * The obvious alternative is to write every opt-out into `unsubscribes` as
 * well. It was rejected twice over:
 *
 *  1. Each list GATES ITS OWN SENDS from its own column —
 *     {@see WarmupEmail::scopeSendable()}, {@see \App\Models\CampaignReceiver::scopeSendable()},
 *     {@see UniOneReceiver::scopeSendable()}, {@see Unsubscribe::hasAny()}.
 *     A second copy of the same decision is a second thing to keep true, and
 *     the failure mode is silent: clear one copy and the person is opted out
 *     in a table nobody is looking at, or opted IN in a table that still mails.
 *  2. `unsubscribes` rows gate by SITE, and a global-list address belongs to
 *     no site. Writing one would change who receives mail, which is not what
 *     making a screen honest should do.
 *
 * So each store stays authoritative and this class only reads across them. The
 * send-gating behaviour of every stream is exactly what it was.
 *
 * ── Site attribution ────────────────────────────────────────────────────────
 *
 * Only `unsubscribes` names a site directly. A warmup address is attributed to
 * the site whose template it was last sent — real data from
 * `warmup_send_recipients`, not `config('warmup.site_slug')`, so the answer
 * stays right if the pinned site ever changes. The three receiver lists belong
 * to a CREDENTIAL rather than a site and are reported with none; a site filter
 * therefore excludes them, because claiming they are "not that site's" would be
 * as wrong as claiming they are.
 */
final class UnsubscribeFeed
{
    /** The per-template opt-outs of a site's own subscribers and members. */
    public const string SOURCE_SUBSCRIBER = 'subscriber';

    /**
     * The bonus stream's PER-CASINO opt-outs.
     *
     * The one source here that is not "this person wants no more mail". A row
     * says "no more offers from this casino", stops that brand's bonus
     * campaigns across every site, and leaves every other stream running — so
     * it is gated by its own store and appears here only to be read.
     */
    public const string SOURCE_BONUS_CASINO = 'bonus_casino';

    public const string SOURCE_WARMUP = 'warmup';
    public const string SOURCE_MAILGUN = 'mailgun_receiver';
    public const string SOURCE_SENDGRID = 'sendgrid_receiver';
    public const string SOURCE_UNIONE = 'unione_receiver';

    /**
     * Filter alias for "any operator-entered receiver list".
     *
     * The three receiver lists differ only in which credential mails them, and
     * an operator looking for an opt-out does not think in credentials. Not a
     * source: nothing is ever LABELLED `receivers`.
     */
    public const string FILTER_RECEIVERS = 'receivers';

    /**
     * Every value the `type` column of this feed can hold: the four templates a
     * subscriber can opt out through, then one per global list.
     *
     * @var list<string>
     */
    public const array TYPES = [
        ...Unsubscribe::TYPES,
        self::SOURCE_BONUS_CASINO,
        self::SOURCE_WARMUP,
        self::SOURCE_MAILGUN,
        self::SOURCE_SENDGRID,
        self::SOURCE_UNIONE,
    ];

    /** @var list<string> */
    private const array RECEIVER_SOURCES = [self::SOURCE_MAILGUN, self::SOURCE_SENDGRID, self::SOURCE_UNIONE];

    /**
     * The site a warmup address was last mailed as.
     *
     * Correlated, and cheap where it matters: it is evaluated only for rows
     * that already passed `unsubscribed_at is not null`, and served by the
     * `warmup_email_id` foreign-key index.
     */
    private const string WARMUP_SITE_SQL = '(select r.site_id from warmup_send_recipients r'
        . ' where r.warmup_email_id = warmup_emails.id and r.site_id is not null'
        . ' order by r.id desc limit 1)';

    /**
     * The feed, newest opt-out first.
     *
     * @param  array{site_id?: int|null, type?: string|null, search?: string|null}  $filters
     */
    public function query(array $filters): Builder
    {
        $branches = $this->branches($filters);

        // Nothing can match (a receiver list filtered by site, say). An empty
        // UNION is not expressible, so answer with a query that selects no rows
        // rather than with a null the three callers would each have to handle.
        if ($branches === []) {
            return DB::query()->fromSub($this->empty(), 'feed');
        }

        $union = array_shift($branches);

        foreach ($branches as $branch) {
            $union->unionAll($branch);
        }

        return DB::query()
            ->fromSub($union, 'feed')
            ->orderByDesc('unsubscribed_at')
            ->orderByDesc('source_id');
    }

    /**
     * How many opt-outs match.
     *
     * Summed per branch rather than counted over the UNION: counting the union
     * builds the whole merged result as a temporary table first, and the total
     * of five counts is the same number for none of that work.
     *
     * @param  array{site_id?: int|null, type?: string|null, search?: string|null}  $filters
     */
    public function count(array $filters): int
    {
        return array_sum(array_map(
            static fn (Builder $branch): int => $branch->count(),
            $this->branches($filters, forCounting: true),
        ));
    }

    /**
     * Clear one opt-out, by the store it lives in.
     *
     * Returns false for an id that is not there — already cleared by another
     * operator, or a stale row on a screen that has not reloaded. The callers
     * treat that as success, because the end state the operator asked for is
     * the state the row is in.
     */
    public function clear(string $source, int $id): bool
    {
        return match ($source) {
            self::SOURCE_SUBSCRIBER   => Unsubscribe::query()->whereKey($id)->delete() > 0,
            // Deleting the row IS the reinstatement: the gate is the row's
            // existence, so this casino's campaigns resume for the address.
            self::SOURCE_BONUS_CASINO => BonusCasinoUnsubscribe::query()->whereKey($id)->delete() > 0,
            self::SOURCE_WARMUP     => WarmupEmail::query()->whereKey($id)->update(['unsubscribed_at' => null]) > 0,
            self::SOURCE_MAILGUN    => $this->reinstateReceiver(MailgunReceiver::query()->find($id)),
            self::SOURCE_SENDGRID   => $this->reinstateReceiver(SendgridReceiver::query()->find($id)),
            self::SOURCE_UNIONE     => $this->reinstateUniOne($id),
            default                 => false,
        };
    }

    /**
     * Clear many at once, grouped so each store is written in ONE statement.
     *
     * @param  array<string, list<int>>  $idsBySource
     */
    public function clearMany(array $idsBySource): int
    {
        $cleared = 0;

        foreach ($idsBySource as $source => $ids) {
            $ids = array_values(array_unique(array_filter($ids)));

            if ($ids === []) {
                continue;
            }

            $cleared += match ($source) {
                self::SOURCE_SUBSCRIBER   => Unsubscribe::query()->whereIn('id', $ids)->delete(),
                self::SOURCE_BONUS_CASINO => BonusCasinoUnsubscribe::query()->whereIn('id', $ids)->delete(),
                self::SOURCE_WARMUP     => WarmupEmail::query()->whereIn('id', $ids)->update(['unsubscribed_at' => null]),
                self::SOURCE_MAILGUN    => $this->reinstateReceivers(MailgunReceiver::query()->whereIn('id', $ids)->get()),
                self::SOURCE_SENDGRID   => $this->reinstateReceivers(SendgridReceiver::query()->whereIn('id', $ids)->get()),
                self::SOURCE_UNIONE     => $this->reinstateUniOneMany($ids),
                default                 => 0,
            };
        }

        return $cleared;
    }

    /**
     * Every id the filters match, grouped by store — what "clear all matching"
     * is built from.
     *
     * Reads the ids first instead of issuing five filtered writes, so the rows
     * cleared are exactly the rows the operator was shown a count of, and so a
     * receiver clear can go through {@see reinstateReceiver()} rather than
     * skipping the suppression release.
     *
     * @param  array{site_id?: int|null, type?: string|null, search?: string|null}  $filters
     * @return array<string, list<int>>
     */
    public function idsMatching(array $filters): array
    {
        $grouped = [];

        foreach ($this->query($filters)->select('source', 'source_id')->cursor() as $row) {
            $grouped[(string) $row->source][] = (int) $row->source_id;
        }

        return $grouped;
    }

    /**
     * Sites by id, for naming the rows of a page.
     *
     * The whole table: there are a few dozen sites and the alternative is one
     * lookup per row of a union that cannot eager-load a relation.
     *
     * @return array<int, Site>
     */
    public function siteMap(): array
    {
        return Site::query()->get(['id', 'name', 'slug', 'domain'])->keyBy('id')->all();
    }

    /**
     * One SELECT per store, each shaped (source, source_id, email, type,
     * site_id, unsubscribed_at) so they can be UNIONed.
     *
     * @param  array{site_id?: int|null, type?: string|null, search?: string|null}  $filters
     * @return list<Builder>
     */
    private function branches(array $filters, bool $forCounting = false): array
    {
        $site = $filters['site_id'] ?? null;
        $type = $filters['type'] ?? null;
        $search = $filters['search'] ?? null;

        $branches = [];

        if ($this->wants(self::SOURCE_SUBSCRIBER, $type)) {
            $branches[] = $this->shape(
                DB::table('unsubscribes')
                    ->when($site !== null, fn (Builder $q) => $q->where('site_id', $site))
                    ->when(
                        in_array((string) $type, Unsubscribe::TYPES, true),
                        fn (Builder $q) => $q->where('type', $type),
                    ),
                self::SOURCE_SUBSCRIBER,
                'unsubscribes',
                'type',
                'site_id',
                $search,
                $forCounting,
            );
        }

        if ($this->wants(self::SOURCE_BONUS_CASINO, $type)) {
            /*
             * Attributed to the site the reader was actually on
             * (`source_site_id`), not to the brand on the message. The opt-out
             * itself is network-wide for that casino — the site is reported so
             * the admin's site filter has an honest answer, and a row whose
             * source site was deleted simply drops out of a filtered view
             * rather than claiming a site it no longer has.
             */
            $branches[] = $this->shape(
                DB::table('bonus_casino_unsubscribes')
                    ->when($site !== null, fn (Builder $q) => $q->where('source_site_id', $site)),
                self::SOURCE_BONUS_CASINO,
                'bonus_casino_unsubscribes',
                null,
                'bonus_casino_unsubscribes.source_site_id',
                $search,
                $forCounting,
            );
        }

        if ($this->wants(self::SOURCE_WARMUP, $type)) {
            $branches[] = $this->shape(
                DB::table('warmup_emails')
                    ->whereNotNull('unsubscribed_at')
                    ->when($site !== null, fn (Builder $q) => $q->whereRaw(self::WARMUP_SITE_SQL . ' = ?', [$site])),
                self::SOURCE_WARMUP,
                'warmup_emails',
                null,
                self::WARMUP_SITE_SQL,
                $search,
                $forCounting,
            );
        }

        // A receiver list belongs to a credential, not a site, so a site filter
        // removes it from the feed entirely.
        if ($site === null) {
            foreach ([
                self::SOURCE_MAILGUN  => 'mailgun_receivers',
                self::SOURCE_SENDGRID => 'sendgrid_receivers',
            ] as $source => $table) {
                if ($this->wants($source, $type)) {
                    $branches[] = $this->shape(
                        DB::table($table)->whereNotNull('unsubscribed_at'),
                        $source,
                        $table,
                        null,
                        null,
                        $search,
                        $forCounting,
                    );
                }
            }

            if ($this->wants(self::SOURCE_UNIONE, $type)) {
                $branches[] = $this->shape(
                    DB::table('unione_receivers')->whereNotNull('unsubscribed_at')->whereNull('deleted_at'),
                    self::SOURCE_UNIONE,
                    'unione_receivers',
                    null,
                    null,
                    $search,
                    $forCounting,
                );
            }
        }

        return $branches;
    }

    /**
     * Give a store's query the feed's six columns.
     *
     * `$typeColumn` null means the store has one kind of opt-out and the source
     * key IS the type. `$siteExpression` may be a column or raw SQL.
     */
    private function shape(
        Builder $query,
        string $source,
        string $table,
        ?string $typeColumn,
        ?string $siteExpression,
        ?string $search,
        bool $forCounting,
    ): Builder {
        if ($search !== null) {
            $query->where($table . '.email', 'like', '%' . $search . '%');
        }

        // A COUNT needs no columns, and selecting the warmup site subquery for
        // one would run it per row for a number it cannot change.
        if ($forCounting) {
            return $query;
        }

        return $query->selectRaw(
            "'" . $source . "' as source, "
            . $table . '.id as source_id, '
            . $table . '.email as email, '
            . ($typeColumn === null ? "'" . $source . "'" : $table . '.' . $typeColumn) . ' as type, '
            . ($siteExpression ?? 'null') . ' as site_id, '
            . $table . '.unsubscribed_at as unsubscribed_at',
        );
    }

    /** Whether a filter value asks for this source. */
    private function wants(string $source, ?string $type): bool
    {
        if ($type === null) {
            return true;
        }

        if ($type === self::FILTER_RECEIVERS) {
            return in_array($source, self::RECEIVER_SOURCES, true);
        }

        // The subscriber store answers to four type values, every other store
        // to its own key.
        return $source === self::SOURCE_SUBSCRIBER
            ? in_array($type, Unsubscribe::TYPES, true)
            : $type === $source;
    }

    /** A UNION branch that matches nothing, with the right six columns. */
    private function empty(): Builder
    {
        return DB::table('unsubscribes')
            ->whereRaw('1 = 0')
            ->selectRaw("'' as source, id as source_id, email, type, site_id, unsubscribed_at");
    }

    /**
     * Undo a receiver opt-out COMPLETELY.
     *
     * The opt-out wrote three things — the timestamp, `is_active = false` and a
     * shared suppression row (see {@see \App\Http\Controllers\Api\Public\MailgunUnsubscribeController}).
     * Clearing only the timestamp would show the address as reinstated in the
     * admin while the suppression list quietly kept it out of every send: the
     * operator would be told the opposite of what happens.
     *
     * Only an UNSUBSCRIBE suppression is released. A bounce or a complaint is a
     * different fact, recorded by the provider, and is none of this screen's
     * business.
     */
    private function reinstateReceiver(MailgunReceiver|SendgridReceiver|null $receiver): bool
    {
        if ($receiver === null) {
            return false;
        }

        return $this->reinstateReceivers(collect([$receiver])) > 0;
    }

    /** @param Collection<int, MailgunReceiver|SendgridReceiver> $receivers */
    private function reinstateReceivers(Collection $receivers): int
    {
        if ($receivers->isEmpty()) {
            return 0;
        }

        return DB::transaction(static function () use ($receivers): int {
            $model = $receivers->first()::class;
            $cleared = $model::query()
                ->whereIn('id', $receivers->pluck('id')->all())
                ->update(['unsubscribed_at' => null, 'is_active' => true]);

            MailgunSuppression::query()
                ->whereIn('email', $receivers->pluck('email')->map(
                    static fn (mixed $email): string => mb_strtolower(trim((string) $email)),
                )->all())
                ->where('reason', MailgunSuppression::REASON_UNSUBSCRIBE)
                ->delete();

            return $cleared;
        });
    }

    /**
     * Put a UniOne receiver back on the list.
     *
     * `unsubscribed_at` alone would leave it off every send: UniOne gates on
     * `status`, so the status is what has to move back to active.
     */
    private function reinstateUniOne(int $id): bool
    {
        return $this->reinstateUniOneMany([$id]) > 0;
    }

    /** @param list<int> $ids */
    private function reinstateUniOneMany(array $ids): int
    {
        return UniOneReceiver::query()
            ->whereIn('id', $ids)
            ->update([
                'unsubscribed_at' => null,
                'status'          => UniOneReceiver::STATUS_ACTIVE,
                'retry_after'     => null,
            ]);
    }
}
