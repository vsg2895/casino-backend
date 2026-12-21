<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every editable string on a special-offer page, per site AND per casino.
 *
 * Replaces `site_claim_guides`, which held nine fixed columns for one site.
 * Two things forced the shape to change:
 *
 *   1. ONE WORDING PER SITE WAS NOT ENOUGH. BitStarz on betpulsehq and Winbolt
 *      on betpulsehq are different operators with different sign-up flows, and
 *      an operator who writes "Enter the code at the cashier" for one of them
 *      should not be writing it for all of them. The scope is therefore
 *      (site, casino), with a (site, null) row as that site's own default.
 *
 *   2. IT IS NOT JUST THE CLAIM STEPS. Button labels, section headings, the
 *      closing 18+ line — the whole page is copy, and a column per string
 *      means a migration every time a page grows a sentence.
 *
 * KEY/VALUE, therefore, and the catalogue of keys lives in
 * {@see App\Support\OfferPageCopy} where adding a string is one constant.
 *
 * ── Why `casino_scope` exists ───────────────────────────────────────────────
 *
 * A UNIQUE index does not constrain NULLs: in MySQL and SQLite alike,
 * (1, NULL, 'claim_heading') may be inserted twice, because NULL is never
 * equal to NULL. The site-wide row — the one every casino falls back to — is
 * exactly the row that carries a NULL casino_id, so the obvious index would
 * have protected every scope EXCEPT the important one, and a race between two
 * admin saves could leave two site defaults with no way to tell which one the
 * page reads.
 *
 * `casino_scope` is a generated column, `COALESCE(casino_id, 0)`, and the
 * unique index is built on that instead. It cannot drift from casino_id
 * because the database computes it.
 *
 * VIRTUAL and not STORED, and that word is load-bearing: MySQL refuses a
 * foreign key with ON DELETE CASCADE on the base column of a STORED generated
 * column — "Cannot add foreign key constraint", error 1215 — so the stored
 * form forced a choice between the index and `casino_id` cleaning itself up
 * when a casino is deleted. A virtual column carries no such restriction, is
 * indexable just the same, and costs nothing to compute on a column that is
 * already being read.
 *
 * `value` is TEXT and never NULL: "not overridden" is the ABSENCE of a row,
 * which is one representation rather than two. The admin deletes a row when a
 * field is cleared.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * NO `if (! Schema::hasTable(...))` GUARD, deliberately.
         *
         * Laravel creates the table and then ALTERs the indexes and foreign
         * keys on, and MySQL DDL is not transactional — so a failure on one of
         * those ALTERs leaves the table behind with its columns and none of
         * its constraints. A guard then turns the retry into a silent success
         * on a half-built table: it happened while this migration was being
         * written, and the result was a table with no unique index and no
         * casino foreign key that reported DONE. Without the guard the retry
         * says "table already exists", which is the truth and is fixable.
         */
        Schema::create('offer_page_texts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            // NULL = this site's own default, used by every casino with no
            // row of its own.
            $table->foreignId('casino_id')->nullable()->constrained()->cascadeOnDelete();
            // See the class docblock — this is what the unique index is on.
            $table->unsignedBigInteger('casino_scope')->virtualAs('COALESCE(casino_id, 0)');
            $table->string('key', 64);
            $table->text('value');
            $table->timestamps();

            $table->unique(['site_id', 'casino_scope', 'key'], 'offer_page_texts_scope_key_unique');
            // The read: "every string for this site and this casino", which
            // the resolver asks once per offer page.
            $table->index(['site_id', 'casino_id']);
        });

        // Carry over anything the nine-column table already held. It is a
        // site-wide scope by definition, and an empty column was never an
        // override, so only non-blank values become rows.
        if (Schema::hasTable('site_claim_guides')) {
            $columns = [
                'heading' => 'claim_heading',
                'step_one_title' => 'step_one_title',
                'step_one_body' => 'step_one_body',
                'step_two_title' => 'step_two_title',
                'step_two_body' => 'step_two_body',
                'step_three_title' => 'step_three_title',
                'step_three_body' => 'step_three_body',
                'code_step_title' => 'code_step_title',
                'code_step_body' => 'code_step_body',
            ];

            $now = now();
            $rows = [];

            foreach (DB::table('site_claim_guides')->get() as $guide) {
                foreach ($columns as $column => $key) {
                    $value = trim((string) ($guide->{$column} ?? ''));

                    if ($value === '') {
                        continue;
                    }

                    $rows[] = [
                        'site_id'    => $guide->site_id,
                        'casino_id'  => null,
                        'key'        => $key,
                        'value'      => $value,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if ($rows !== []) {
                DB::table('offer_page_texts')->insertOrIgnore($rows);
            }

            Schema::dropIfExists('site_claim_guides');
        }
    }

    /**
     * Rebuilds the nine-column table and puts the site-wide rows back.
     *
     * Casino-scoped wording CANNOT be represented there and is dropped — the
     * old shape has nowhere to put it. Anything outside the nine claim keys is
     * dropped for the same reason.
     */
    public function down(): void
    {
        if (! Schema::hasTable('site_claim_guides')) {
            Schema::create('site_claim_guides', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('site_id')->unique()->constrained()->cascadeOnDelete();
                $table->string('heading')->nullable();
                $table->string('step_one_title')->nullable();
                $table->text('step_one_body')->nullable();
                $table->string('step_two_title')->nullable();
                $table->text('step_two_body')->nullable();
                $table->string('step_three_title')->nullable();
                $table->text('step_three_body')->nullable();
                $table->string('code_step_title')->nullable();
                $table->text('code_step_body')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('offer_page_texts')) {
            $keys = [
                'claim_heading' => 'heading',
                'step_one_title' => 'step_one_title',
                'step_one_body' => 'step_one_body',
                'step_two_title' => 'step_two_title',
                'step_two_body' => 'step_two_body',
                'step_three_title' => 'step_three_title',
                'step_three_body' => 'step_three_body',
                'code_step_title' => 'code_step_title',
                'code_step_body' => 'code_step_body',
            ];

            $bySite = [];

            foreach (DB::table('offer_page_texts')->whereNull('casino_id')->get() as $row) {
                if (! isset($keys[$row->key])) {
                    continue;
                }

                $bySite[$row->site_id][$keys[$row->key]] = $row->value;
            }

            $now = now();

            foreach ($bySite as $siteId => $values) {
                DB::table('site_claim_guides')->insertOrIgnore(
                    $values + ['site_id' => $siteId, 'created_at' => $now, 'updated_at' => $now],
                );
            }

            Schema::dropIfExists('offer_page_texts');
        }
    }
};
