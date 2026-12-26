<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The moderation queue and its badges with NO site chosen.
 *
 * `site_id` is nullable on all three of `ForumModerationController`'s entry
 * points — `counts()`, the queue listing and its `/count` — and "All sites" is
 * the state the screen opens in. With a site, `forum_posts_feed_idx (site_id,
 * status, id)` serves every one of them. Without one, nothing does: no index in
 * the table begins with `status`, so
 *
 *   - the two badge counts (`pending`, `spam`) are full `COUNT(*)` scans on
 *     every load of the screen, and
 *   - the listing degenerates into a reverse primary-key scan that reads the
 *     whole table whenever the queue is empty — which is the normal state, and
 *     therefore the common case rather than the rare one.
 *
 * `forum_posts` is the fastest-growing table in the forum by construction: one
 * row per reply on every site.
 *
 * Column order: the equality, then the sort column the listing orders by
 * (`id DESC`). InnoDB would append the primary key anyway; naming it matches
 * `forum_posts_feed_idx`, which spells it out for the same reason.
 *
 * Schema only. No data is read, written or moved, and on MySQL the index is
 * built with `ALGORITHM=INPLACE, LOCK=NONE`, so posting keeps working while it
 * is created.
 */
return new class extends Migration
{
    private const string TABLE = 'forum_posts';

    private const string INDEX = 'forum_posts_status_idx';

    /** @var list<string> */
    private const array COLUMNS = ['status', 'id'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || $this->indexExists()) {
            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(sprintf(
                'ALTER TABLE `%s` ADD INDEX `%s` (`%s`), ALGORITHM=INPLACE, LOCK=NONE',
                self::TABLE,
                self::INDEX,
                implode('`, `', self::COLUMNS),
            ));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->index(self::COLUMNS, self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! $this->indexExists()) {
            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement(sprintf('ALTER TABLE `%s` DROP INDEX `%s`, ALGORITHM=INPLACE, LOCK=NONE', self::TABLE, self::INDEX));

            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }

    private function indexExists(): bool
    {
        foreach (Schema::getIndexes(self::TABLE) as $index) {
            if (strcasecmp((string) ($index['name'] ?? ''), self::INDEX) === 0) {
                return true;
            }
        }

        return false;
    }
};
