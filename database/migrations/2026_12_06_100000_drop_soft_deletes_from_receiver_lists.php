<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Takes `deleted_at` off both Custom Receivers lists.
 *
 * ── Why ─────────────────────────────────────────────────────────────────────
 *
 * A soft-deleted receiver still held the unique index on `email`, so
 * {@see \App\Services\MailgunReceiverImportService} had to read those rows —
 * otherwise its INSERT would throw — and counted each of them as a DUPLICATE.
 * The listing and the `/count` endpoint, meanwhile, both hid them. An operator
 * who cleared a list in the panel and re-uploaded the same spreadsheet was told
 * "Receivers 0 / Imported 0 / Duplicates 52", and nothing in the admin could
 * explain it or undo it. Delete now means delete, on the button and here alike.
 *
 * ── The rows go FIRST, and that is the whole risk in this file ──────────────
 *
 * Dropping the column on its own would not free those addresses — it would
 * RESURRECT them. Every row an operator ever deleted would lose the one marker
 * that hid it and reappear on the list, in the panel and in the next campaign's
 * audience. So `up()` deletes them before the column goes, in this order:
 *
 *   1. opt-outs to `mailgun_suppressions` (insertOrIgnore, so an existing
 *      bounce or complaint keeps its stronger reason). `unsubscribed_at` lives
 *      on the row; without this step a deleted opt-out would be mailable again
 *      the moment someone re-imported them.
 *   2. their tag links in `receiver_taggables`, which is polymorphic and so has
 *      no FK to cascade.
 *   3. the rows, in chunks. `receiver_daily_claims` /
 *      `sendgrid_receiver_daily_claims` CASCADE with them; the send histories
 *      are SET NULL and keep their denormalised `email`, so the delivery log
 *      survives intact.
 *
 * This is exactly what {@see \App\Services\CampaignReceiverPurger} does, spelled
 * out in the query builder instead of calling it: a migration is a historical
 * record and must keep working when that class changes or goes.
 *
 * ── The indexes ─────────────────────────────────────────────────────────────
 *
 * `mg_receivers_sendable_order_idx` and `sg_receivers_sendable_order_idx` both
 * LEAD with `deleted_at`, which MySQL will not let us drop while they exist.
 * Each is rebuilt without it — `(unsubscribed_at, created_at, id)` — which is
 * the same index minus a column that is about to be always-NULL, so the
 * campaign audience keeps its index lookup and its sort-free order.
 *
 * On MySQL every DDL statement is issued `ALGORITHM=INPLACE, LOCK=NONE`, as in
 * `2026_11_05_100000_tune_hot_path_indexes`: the point of saying it is that a
 * server which could only do it by copying FAILS rather than silently locking a
 * live table. Other drivers (the SQLite the suite uses) go through the schema
 * builder.
 *
 * `down()` restores the column and the old indexes. It cannot restore the rows:
 * they were deleted, which is what this migration is for.
 */
return new class extends Migration
{
    /** The two lists, and the selection index each one leads with `deleted_at`. */
    private const array LISTS = [
        'mailgun_receivers'  => 'mg_receivers_sendable_order_idx',
        'sendgrid_receivers' => 'sg_receivers_sendable_order_idx',
    ];

    /** Short morph keys for `receiver_taggables` — see ReceiverTag::TAGGABLES. */
    private const array MORPH_KEYS = [
        'mailgun_receivers'  => 'mailgun_receiver',
        'sendgrid_receivers' => 'sendgrid_receiver',
    ];

    /** Rows removed per round-trip. */
    private const int CHUNK = 1000;

    public function up(): void
    {
        foreach (self::LISTS as $table => $index) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'deleted_at')) {
                continue;
            }

            $this->purgeTrashed($table);

            $this->dropIndex($table, $index);
            $this->addIndex($table, $index, ['unsubscribed_at', 'created_at', 'id']);

            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropColumn('deleted_at');
            });
        }
    }

    public function down(): void
    {
        foreach (self::LISTS as $table => $index) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'deleted_at')) {
                continue;
            }

            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->softDeletes();
            });

            $this->dropIndex($table, $index);
            $this->addIndex($table, $index, ['deleted_at', 'unsubscribed_at', 'created_at', 'id']);
        }
    }

    /**
     * Delete every already-soft-deleted row, preserving what must outlive it.
     *
     * Chunked by id so a list with a large recycle bin neither loads into
     * memory nor holds one long transaction.
     */
    private function purgeTrashed(string $table): void
    {
        $morphKey = self::MORPH_KEYS[$table];

        while (true) {
            $rows = DB::table($table)
                ->whereNotNull('deleted_at')
                ->orderBy('id')
                ->limit(self::CHUNK)
                ->get(['id', 'email', 'unsubscribed_at']);

            if ($rows->isEmpty()) {
                return;
            }

            $this->preserveOptOuts($rows);

            $ids = $rows->pluck('id')->all();

            DB::table($table)->whereIn('id', $ids)->delete();

            DB::table('receiver_taggables')
                ->where('taggable_type', $morphKey)
                ->whereIn('taggable_id', $ids)
                ->delete();
        }
    }

    /**
     * Carry opted-out addresses to the shared suppression list.
     *
     * insertOrIgnore: an address already suppressed keeps the reason it has. A
     * recorded bounce or complaint says more about deliverability than "the row
     * was deleted", and overwriting it would hide why the address went
     * unmailable in the first place.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $rows
     */
    private function preserveOptOuts(\Illuminate\Support\Collection $rows): void
    {
        $now = now();

        $records = $rows
            ->filter(static fn (object $row): bool => $row->unsubscribed_at !== null)
            ->map(static fn (object $row): array => [
                // 'unsubscribe' — the literal MailgunSuppression::REASON_UNSUBSCRIBE
                // holds today, repeated because a migration is a historical record.
                'email'      => $row->email,
                'reason'     => 'unsubscribe',
                'detail'     => 'Receiver row permanently deleted on ' . $now->toDateString(),
                'created_at' => $now,
                'updated_at' => $now,
            ])
            ->values()
            ->all();

        if ($records === []) {
            return;
        }

        DB::table('mailgun_suppressions')->insertOrIgnore($records);
    }

    /** @param  list<string>  $columns */
    private function addIndex(string $table, string $name, array $columns): void
    {
        if ($this->indexExists($table, $name)) {
            return;
        }

        if ($this->onMysql()) {
            DB::statement(sprintf(
                'ALTER TABLE `%s` ADD INDEX `%s` (%s), ALGORITHM=INPLACE, LOCK=NONE',
                $table,
                $name,
                collect($columns)->map(static fn (string $c): string => "`{$c}`")->implode(', '),
            ));

            return;
        }

        Schema::table($table, static function (Blueprint $blueprint) use ($columns, $name): void {
            $blueprint->index($columns, $name);
        });
    }

    private function dropIndex(string $table, string $name): void
    {
        if (! $this->indexExists($table, $name)) {
            return;
        }

        if ($this->onMysql()) {
            DB::statement(sprintf('ALTER TABLE `%s` DROP INDEX `%s`, ALGORITHM=INPLACE, LOCK=NONE', $table, $name));

            return;
        }

        Schema::table($table, static function (Blueprint $blueprint) use ($name): void {
            $blueprint->dropIndex($name);
        });
    }

    /** Driver-agnostic "does this index exist", so the migration runs on SQLite too. */
    private function indexExists(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (strcasecmp((string) ($index['name'] ?? ''), $name) === 0) {
                return true;
            }
        }

        return false;
    }

    private function onMysql(): bool
    {
        return DB::connection()->getDriverName() === 'mysql';
    }
};
