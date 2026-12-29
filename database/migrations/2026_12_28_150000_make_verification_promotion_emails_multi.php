<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Turns the post-verification promotion from ONE template into MANY.
 *
 * ── WHAT IT WAS ────────────────────────────────────────────────────────────
 *
 * `verification_promotion_emails` held exactly one row, fetched by
 * `VerificationPromotionEmail::current()` — a `firstOrCreate([])` with no
 * conditions. One subject, one delay, one on/off switch for the whole network.
 *
 * It becomes a list, so a campaign can be written per country and per free-spin
 * type, exactly as bonus templates already are. Nothing is dropped and no
 * column changes type: the table gains the three things a list needs and the
 * four targeting columns its sibling migration adds.
 *
 * ── THE EXISTING ROW KEEPS BEHAVING EXACTLY AS IT DOES TODAY ───────────────
 *
 * That is the hard requirement of this migration, and each column is chosen for
 * it:
 *
 *   `name`              defaults to 'Default', so the one row that exists gets a
 *                       name without a second statement and without a nullable
 *                       column the form would then have to defend against.
 *
 *   `activated_at`      NULL. It is the backfill line — only people whose due
 *                       time falls at or after it are eligible — and NULL means
 *                       "no line", which is what the current sweep does.
 *
 *   `include_existing`  DEFAULT 0, then set to 1 ON THE ROWS THAT ALREADY EXIST.
 *                       This is the only statement in the migration that writes
 *                       data, and it is the whole safety argument:
 *
 *                         - The template running today has NO activation floor.
 *                           Giving it one would mean the people it was about to
 *                           mail silently stop being eligible.
 *                         - A NEW template must have one, or switching a
 *                           campaign on would blast the entire historical list —
 *                           which the brief forbids in as many words.
 *
 *                       Two different correct answers for two different rows, so
 *                       the default serves new templates and the UPDATE serves
 *                       the old one. Same semantics `bonus_templates` already
 *                       uses, so the selector has one rule to read.
 *
 * ── THE INDEX ──────────────────────────────────────────────────────────────
 *
 * `(active, delay_minutes, id)` is the selector's query — the ACTIVE templates
 * of this section with the SAME DELAY, lowest id first on a tie. All three
 * columns in that order, so the candidate set is read from the index already in
 * the tie-break order. The table had no index at all beyond its primary key,
 * because it had one row.
 *
 * ── REVERSIBILITY ──────────────────────────────────────────────────────────
 *
 * down() drops only what up() added. It does NOT delete the extra rows an
 * operator may have created in the meantime: a rollback is for undoing a
 * schema change, and silently destroying campaigns is not something a `down`
 * should ever do. With the columns gone, `current()`'s firstOrCreate picks the
 * first row again, which is the old behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verification_promotion_emails', function (Blueprint $table): void {
            // The operator's own label for the campaign — what the list screen
            // shows. 120 to match `bonus_templates.name`, which is the field it
            // sits beside on every screen that lists both.
            $table->string('name', 120)->default('Default')->after('id');

            // When the campaign was switched on. The backfill line; NULL means
            // there is none.
            $table->timestamp('activated_at')->nullable()->after('active');

            // Whether people already past the delay when it was activated are
            // eligible. See the class docblock for why the default and the
            // backfill disagree.
            $table->boolean('include_existing')->default(false)->after('activated_at');

            $table->index(['active', 'delay_minutes', 'id'], 'verification_promotion_selector_idx');
        });

        /*
         * The one data statement. Every row that exists NOW predates the
         * concept of an activation floor and must keep running without one.
         *
         * Written with the query builder rather than the model: a model here
         * would fire observers and casts against a half-migrated table, and
         * this has to be true of the rows as they are on disk.
         */
        DB::table('verification_promotion_emails')->update(['include_existing' => true]);
    }

    public function down(): void
    {
        Schema::table('verification_promotion_emails', function (Blueprint $table): void {
            $table->dropIndex('verification_promotion_selector_idx');
            $table->dropColumn(['include_existing', 'activated_at', 'name']);
        });
    }
};
