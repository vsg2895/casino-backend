<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ONE EMAIL PER ADDRESS PER DELAY — enforced by the database, not by the sweep.
 *
 * ── WHY THE EXISTING UNIQUE INDEX IS NO LONGER ENOUGH ──────────────────────
 *
 * `bonus_template_send_email_unique` is `(bonus_template_id, email)`: one send
 * per address PER CAMPAIGN. That was the whole rule while every campaign was
 * judged on its own. It stops being the whole rule the moment several
 * campaigns compete for the same person at the same delay, which is exactly
 * what template targeting introduced:
 *
 *   day 1  campaign A (Germany, 3-day delay) is chosen for a German and sent
 *   day 2  the operator pauses A and activates B (Europe, 3-day delay)
 *   day 2  the sweep reconsiders the same person — a DIFFERENT campaign id, so
 *          the old index has nothing to say, and they are mailed twice at the
 *          same point in their life cycle
 *
 * The brief's rule is "at most one email per normalised address, section and
 * delay", and this is that rule as a constraint: `send_key` is
 * `sha1(email : delay_days)`, unique across the table.
 *
 * STRICTER THAN THE BRIEF ASKS, deliberately. The brief allows the key to carry
 * a site as well; this one does not, so an address that signed up on four of
 * the network's sites still gets ONE bonus email per delay. That is the
 * behaviour the `(template, email)` index already produced — it never carried a
 * site either — so tightening here changes nothing an operator has seen, while
 * a per-site key would have LOOSENED a live guarantee.
 *
 * THE OLD INDEX STAYS. It answers a different question that is still asked:
 * "has this campaign already been sent to this address", which is what keeps a
 * delay CHANGE from re-mailing the people that campaign has already reached.
 * Both exclusions run; see RecipientFinder.
 *
 * ── NULLABLE UNIQUE, WHICH IS THE POINT ────────────────────────────────────
 *
 * MySQL allows any number of NULLs in a unique index. That is what makes this
 * migration safe on production history: rows written before today are
 * backfilled only where they are the FIRST row for their (address, delay), and
 * every later duplicate keeps `send_key = NULL` rather than failing the
 * migration. Those rows are still honoured — the sweep excludes on
 * `(email, delay_days)`, not on the key — so nobody who has already been
 * mailed is mailed again.
 *
 * `delay_days` is denormalised onto the row ON PURPOSE. The campaign's own
 * delay is a setting an operator may change at any time, and this table is the
 * permanent record of what was actually promised; reading the delay back off
 * the template would make yesterday's history change meaning tonight.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_template_sends', function (Blueprint $table): void {
            if (! Schema::hasColumn('bonus_template_sends', 'delay_days')) {
                $table->unsignedSmallInteger('delay_days')->nullable()->after('due_at');
            }

            if (! Schema::hasColumn('bonus_template_sends', 'send_key')) {
                // 40 hex characters — sha1, which is what the application
                // computes. Wider would invite a second opinion about the hash.
                $table->char('send_key', 40)->nullable()->after('delay_days');
            }
        });

        Schema::table('bonus_template_sends', function (Blueprint $table): void {
            $table->unique('send_key', 'bonus_template_send_key_unique');
            // Serves the sweep's "has this address already been mailed at this
            // delay" exclusion — the query every run makes for every candidate,
            // which must never degrade into a scan.
            $table->index(['email', 'delay_days'], 'bonus_template_send_delay_idx');
        });

        $this->backfillDelays();
        $this->backfillKeys();
    }

    public function down(): void
    {
        Schema::table('bonus_template_sends', function (Blueprint $table): void {
            $table->dropUnique('bonus_template_send_key_unique');
            $table->dropIndex('bonus_template_send_delay_idx');
            $table->dropColumn(['send_key', 'delay_days']);
        });
    }

    /**
     * The delay each historic row was actually sent at.
     *
     * Grouped by DISTINCT DELAY rather than updated row by row: there are a
     * handful of delays across every campaign that has ever existed, so this is
     * a handful of statements whatever the size of the history.
     *
     * Reads the campaign through a plain query builder, which applies no global
     * scopes — deliberate, because campaigns soft-delete and a deleted one's
     * history rows still have to carry a delay or the new exclusion cannot see
     * them.
     */
    private function backfillDelays(): void
    {
        $byDelay = DB::table('bonus_templates')
            ->select('id', 'delay_days')
            ->get()
            ->groupBy(static fn (object $t): int => max(1, (int) $t->delay_days));

        foreach ($byDelay as $delay => $templates) {
            DB::table('bonus_template_sends')
                ->whereNull('delay_days')
                ->whereIn('bonus_template_id', $templates->pluck('id')->all())
                ->update(['delay_days' => (int) $delay]);
        }
    }

    /**
     * The key, on the EARLIEST row of each (address, delay) only.
     *
     * Walked in id order so "earliest" needs no second definition, and written
     * one row at a time because every row gets a DIFFERENT value — there is no
     * set-based form of that which is also portable (MySQL has SHA1(), SQLite
     * does not, and the two must produce byte-identical keys or the constraint
     * means nothing).
     *
     * A later duplicate is skipped, not failed: it keeps `send_key = NULL`,
     * which the unique index permits, and the sweep still sees it through the
     * `(email, delay_days)` exclusion.
     */
    private function backfillKeys(): void
    {
        $seen = [];

        DB::table('bonus_template_sends')
            ->select('id', 'email', 'delay_days')
            ->whereNotNull('delay_days')
            ->whereNull('send_key')
            ->orderBy('id')
            ->chunkById(500, function ($rows) use (&$seen): void {
                foreach ($rows as $row) {
                    $key = mb_strtolower(trim((string) $row->email)) . ':' . (int) $row->delay_days;

                    if (isset($seen[$key])) {
                        continue;
                    }

                    $seen[$key] = true;

                    DB::table('bonus_template_sends')
                        ->where('id', $row->id)
                        ->update(['send_key' => sha1($key)]);
                }
            });
    }
};
