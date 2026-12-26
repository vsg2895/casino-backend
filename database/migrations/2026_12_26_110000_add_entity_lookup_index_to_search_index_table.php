<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finding one entity's rows in the search index WITHOUT knowing its site.
 *
 * `SearchIndexer` does this three times per write:
 *
 *   - `remove()` deletes every row for a hard-deleted entity;
 *   - `write()` reads which sites currently hold the entity, to know which ones
 *     it may be dropping it from;
 *   - `write()` then deletes the rows for the sites it is no longer writing to.
 *
 * All three are `WHERE searchable_type = ? AND searchable_id = ?` with NO
 * `site_id`, and until now not one index in the table began with
 * `searchable_type`:
 *
 *   - `search_index_entity_unique (site_id, searchable_type, searchable_id)` —
 *     the right columns in the wrong order for these queries. It leads with the
 *     one column they do not filter, so it cannot be used as a left prefix;
 *   - `search_index_scope_idx (site_id, is_active, section, weight)` and
 *     `search_index_title_prefix_idx (site_id, is_active, title)` — same
 *     problem;
 *   - the two FULLTEXT indexes — wrong kind of lookup entirely.
 *
 * So each of the three was a full scan. They run from six observers, meaning on
 * every admin save and every scraped or rewritten entity, and `search:reindex`
 * walks every entity nightly — which made the rebuild quadratic in the size of
 * the index.
 *
 * Both columns are equalities, so either order would serve; `searchable_type`
 * leads because it is the more selective of the two in practice (one class name
 * per entity kind, many ids). InnoDB appends the primary key.
 *
 * Schema only. No data is read, written or moved, and on MySQL the index is
 * built with `ALGORITHM=INPLACE, LOCK=NONE`, so indexing keeps working while it
 * is created.
 */
return new class extends Migration
{
    private const string TABLE = 'search_index';

    private const string INDEX = 'search_index_entity_lookup_idx';

    /** @var list<string> */
    private const array COLUMNS = ['searchable_type', 'searchable_id'];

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
