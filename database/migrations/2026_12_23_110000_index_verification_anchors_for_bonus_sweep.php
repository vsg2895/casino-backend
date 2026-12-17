<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Give `bonus-templates:dispatch` an index it can actually use.
 *
 * ── The defect ──────────────────────────────────────────────────────────────
 *
 * {@see \App\BonusTemplates\Services\RecipientFinder} selects on the
 * verification anchor and nothing else:
 *
 *     newsletters.verified_at        <= now() - delay_days
 *     forum_users.email_verified_at  <= now() - delay_days
 *
 * Both columns were already indexed — but only as the TRAILING member of a
 * composite built for a different sweep:
 *
 *     newsletters_verify_promo_idx  (verification_promotion_sent_at, verified_at)
 *     forum_users_vp_sweep_idx      (site_id, verification_promotion_sent_at, email_verified_at)
 *
 * Those serve `promotions:dispatch-verification`, which filters on the leading
 * column. The bonus sweep does not — it has no `verification_promotion_sent_at`
 * predicate at all, and under the default `all_sites` scope no `site_id` one
 * either — so neither index can be entered and MySQL falls back to a full
 * table scan. `EXPLAIN` says so in as many words: "Table scan on newsletters",
 * "Table scan on forum_users".
 *
 * That scan runs EVERY MINUTE, once per active campaign, over the two largest
 * tables in the application. It is invisible today because the lists are small,
 * and it gets linearly worse with every subscriber — the shape of problem that
 * is cheap now and an incident later.
 *
 * ── Why a single-column index ───────────────────────────────────────────────
 *
 * The anchor is the only predicate the sweep can lead with. The rest of the
 * WHERE is `deleted_at IS NULL`, `verified = 1` and `status <> 'banned'`, each
 * of which matches nearly every row, so putting one in front would make the
 * index unusable for the range all over again. `site_id` is tempting for the
 * `selected_sites` scope, but it is absent in the default scope — and an index
 * that only helps the minority setting is the one that gets blamed for the
 * majority's scan.
 *
 * The range therefore leads, and InnoDB appends the primary key to every
 * secondary index, so each entry already carries the row id the sweep needs.
 *
 * Both are additive, used by exactly one query shape, and neither changes any
 * existing index.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('newsletters') && ! $this->hasIndex('newsletters', 'newsletters_verified_at_idx')) {
            Schema::table('newsletters', function (Blueprint $table): void {
                $table->index('verified_at', 'newsletters_verified_at_idx');
            });
        }

        if (Schema::hasTable('forum_users') && ! $this->hasIndex('forum_users', 'forum_users_email_verified_at_idx')) {
            Schema::table('forum_users', function (Blueprint $table): void {
                $table->index('email_verified_at', 'forum_users_email_verified_at_idx');
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex('newsletters', 'newsletters_verified_at_idx')) {
            Schema::table('newsletters', function (Blueprint $table): void {
                $table->dropIndex('newsletters_verified_at_idx');
            });
        }

        if ($this->hasIndex('forum_users', 'forum_users_email_verified_at_idx')) {
            Schema::table('forum_users', function (Blueprint $table): void {
                $table->dropIndex('forum_users_email_verified_at_idx');
            });
        }
    }

    /**
     * Whether an index of this name exists.
     *
     * Checked by NAME rather than by column: `CREATE INDEX` on an existing name
     * is a hard error, and this migration has to stay re-runnable on a database
     * where somebody added the index by hand after reading the EXPLAIN.
     */
    private function hasIndex(string $table, string $index): bool
    {
        if (! Schema::hasTable($table)) {
            return false;
        }

        return Schema::getConnection()
            ->getSchemaBuilder()
            ->getIndexes($table) !== []
            && collect(Schema::getConnection()->getSchemaBuilder()->getIndexes($table))
                ->contains(static fn (array $row): bool => ($row['name'] ?? '') === $index);
    }
};
