<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Promotion After Verification half of the idempotency key.
 *
 * The twin of the migration that does this to `bonus_template_sends`; read that
 * one for why a per-campaign guarantee stops being enough once several
 * campaigns compete for the same person at the same delay. This side has two
 * differences worth stating, both of which come from the table's history.
 *
 * ── THIS TABLE WAS A LOG, AND BECOMES A CLAIM ──────────────────────────────
 *
 * `verification_promotion_sends` was written AFTER a send, as a record of what
 * happened; the claim lived on `newsletters.verification_promotion_sent_at` and
 * `forum_users.verification_promotion_sent_at`. One timestamp per person can
 * only ever express "this person has had the promotion", which was the whole
 * rule while the section held exactly one template.
 *
 * It cannot express the rule the section now has. With several templates at
 * several delays, one person may legitimately receive the 1-hour one and the
 * 3-day one — a drip sequence is the point of multiple templates — and a single
 * column cannot say which of them has already gone out. So the row moves in
 * front of the send and becomes the claim, with `status = queued` while it is
 * in flight, exactly as the bonus stream has always worked.
 *
 * The claim columns are still STAMPED, for everything that reads them: the
 * diagnosis command's funnel, the admin's subscriber screens, and any operator
 * who has learned what that column means. They are simply no longer the gate.
 *
 * ── `template_id` IS NOT ONLY FOR THE LOG ──────────────────────────────────
 *
 * It is the second exclusion, and it is what keeps a DELAY CHANGE from
 * re-mailing people. `send_key` is per (address, delay), so raising a
 * template's delay from 60 minutes to a day moves everybody into a group they
 * have no key in — and without a per-template record they would all be mailed
 * again by the same campaign. The bonus stream gets this for free from its
 * existing `(bonus_template_id, email)` unique index; this table had no such
 * column, so it gains one.
 *
 * `nullOnDelete`, matching `newsletter_id` beside it: deleting a campaign must
 * not erase the record that its mail went out.
 *
 * ── NULLABLE UNIQUE ────────────────────────────────────────────────────────
 *
 * As on the bonus side: historic rows are keyed only where they are the FIRST
 * row for their (address, delay), later duplicates keep NULL, and the sweep's
 * exclusion reads `(email, delay_minutes)` rather than the key — so a
 * duplicated history row still counts as "already mailed".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('verification_promotion_sends', function (Blueprint $table): void {
            if (! Schema::hasColumn('verification_promotion_sends', 'template_id')) {
                $table->unsignedBigInteger('template_id')->nullable()->after('site_id');
            }

            if (! Schema::hasColumn('verification_promotion_sends', 'delay_minutes')) {
                $table->unsignedInteger('delay_minutes')->nullable()->after('source');
            }

            if (! Schema::hasColumn('verification_promotion_sends', 'send_key')) {
                // sha1, 40 hex characters — the same hash the bonus side uses.
                $table->char('send_key', 40)->nullable()->after('delay_minutes');
            }
        });

        Schema::table('verification_promotion_sends', function (Blueprint $table): void {
            /*
             * DELIBERATELY NOT HAND-NAMED, unlike the indexes below.
             *
             * `verification_promotion_sends_template_id_foreign` is 48
             * characters, comfortably inside MySQL's 64, and the generated name
             * is what `dropConstrainedForeignId()` looks for. That matters
             * because dropping a foreign key BY NAME is the one schema
             * operation SQLite refuses — and the test suite rolls every recent
             * migration back and forward on SQLite, so a hand-named FK here
             * makes `down()` unrunnable there.
             */
            $table->foreign('template_id')
                ->references('id')
                ->on('verification_promotion_emails')
                ->nullOnDelete();

            $table->unique('send_key', 'vps_send_key_unique');
            $table->index(['email', 'delay_minutes'], 'vps_delay_idx');
            $table->index(['email', 'template_id'], 'vps_template_idx');
        });

        $this->backfillLegacyRows();
        $this->backfillKeys();
    }

    public function down(): void
    {
        Schema::table('verification_promotion_sends', function (Blueprint $table): void {
            $table->dropUnique('vps_send_key_unique');
            $table->dropIndex('vps_delay_idx');
            $table->dropIndex('vps_template_idx');
            // Drops the constraint and the column together, by the GENERATED
            // name — see up() for why the name is not ours to choose.
            $table->dropConstrainedForeignId('template_id');
            $table->dropColumn(['send_key', 'delay_minutes']);
        });
    }

    /**
     * Attribute every existing row to the one template that could have sent it.
     *
     * Before today this section held a single settings row, so every send in
     * this table came from it, at whatever delay it is configured with now. That
     * delay is the best available answer and it is the RIGHT one for the purpose
     * it serves: the exclusion asks "has this address already been mailed at
     * this delay", and for the single live template the answer must be yes.
     *
     * A database with no settings row at all (a fresh install, a test) has
     * nothing to attribute and leaves the columns null; the rows are then
     * honoured by `template_id IS NULL` nowhere and by nothing — which is
     * correct, because there are no rows.
     */
    private function backfillLegacyRows(): void
    {
        $legacy = DB::table('verification_promotion_emails')
            ->select('id', 'delay_minutes')
            ->orderBy('id')
            ->first();

        if ($legacy === null) {
            return;
        }

        DB::table('verification_promotion_sends')
            ->whereNull('template_id')
            ->update([
                'template_id'   => (int) $legacy->id,
                'delay_minutes' => max(0, (int) $legacy->delay_minutes),
            ]);
    }

    /**
     * The key, on the EARLIEST row of each (address, delay) only.
     *
     * Identical in shape and reasoning to the bonus side's backfill — see that
     * migration for why this is a loop rather than one statement.
     */
    private function backfillKeys(): void
    {
        $seen = [];

        DB::table('verification_promotion_sends')
            ->select('id', 'email', 'delay_minutes')
            ->whereNotNull('delay_minutes')
            ->whereNull('send_key')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$seen): void {
                foreach ($rows as $row) {
                    $key = mb_strtolower(trim((string) $row->email)) . ':' . (int) $row->delay_minutes;

                    if (isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key] = true;

                    DB::table('verification_promotion_sends')
                        ->where('id', $row->id)
                        ->update(['send_key' => sha1($key)]);
                }
            });
    }
};
