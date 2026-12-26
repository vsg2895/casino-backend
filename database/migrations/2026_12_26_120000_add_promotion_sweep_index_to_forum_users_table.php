<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The after-verification promotion sweep over forum members, which runs EVERY
 * MINUTE.
 *
 * `DispatchVerificationPromotions::eligibleMembers()` asks for members who have
 * never been claimed and verified long enough ago:
 *
 *     WHERE verification_promotion_sent_at IS NULL
 *       AND email_verified_at IS NOT NULL
 *       AND email_verified_at <= ?
 *
 * There is no `site_id` in it — the sweep is network-wide — and that is what
 * made the existing indexes unusable:
 *
 *   - `forum_users_vp_sweep_idx (site_id, verification_promotion_sent_at,
 *     email_verified_at)` has exactly the right columns and its own docblock
 *     says it exists for this sweep, but it leads with the one column the sweep
 *     never filters;
 *   - `forum_users_email_verified_at_idx (email_verified_at)` can range-scan the
 *     anchor, but then every verified member has to be read and thrown away for
 *     already being claimed — and after the first sweep almost all of them are,
 *     so the steady-state cost is the whole verified-member set, once a minute,
 *     for ever.
 *
 * The subscriber side has had the equivalent index since August:
 * `newsletters_verify_promo_idx (verification_promotion_sent_at, verified_at)`.
 * This is the mirror of it that forum members never got.
 *
 * Column order: the IS NULL equality first, then the range column. InnoDB
 * appends the primary key.
 *
 * Schema only. No data is read, written or moved, and on MySQL the index is
 * built with `ALGORITHM=INPLACE, LOCK=NONE`, so registrations and logins keep
 * working while it is created.
 */
return new class extends Migration
{
    private const string TABLE = 'forum_users';

    private const string INDEX = 'forum_users_vp_global_sweep_idx';

    /** @var list<string> */
    private const array COLUMNS = ['verification_promotion_sent_at', 'email_verified_at'];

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
