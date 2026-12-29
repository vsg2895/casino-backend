<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Write the send history that the CLAIM COLUMNS already imply.
 *
 * ── WHY THIS EXISTS ────────────────────────────────────────────────────────
 *
 * The sibling migration moves this section's gate from
 * `newsletters.verification_promotion_sent_at` (and the member column beside
 * it) onto rows in `verification_promotion_sends`. That is only safe if the
 * rows agree with the columns — and they do not, for a reason that is nobody's
 * mistake: the claim columns existed first, and the history table was added
 * later. Every person mailed before that day has a stamped column and no row.
 *
 * Switch the gate without this, and the first sweep after deploying would look
 * at those people, find no row at this delay, and mail them all a second time.
 * That is precisely the failure the brief names — "deploying or activating must
 * never email the old subscriber base" — and it would be irreversible by the
 * time anybody saw it.
 *
 * So this is not an optimisation and not a tidy-up: it is the half of the gate
 * migration that carries the existing history forward.
 *
 * ── WHAT IT ASSERTS, AND WHY THAT IS TRUE ──────────────────────────────────
 *
 * One row per address, `status = success`, `sent_at` = the claim timestamp.
 * The claim column means "this person's one send has been accounted for", and
 * the overwhelming majority of them were accounted for by an actual delivery —
 * the timestamp is when the job took the claim, which is seconds before the
 * message left.
 *
 * A small number were stamped WITHOUT a send, by the cross-audience gate: a
 * person on both lists has both columns stamped and was mailed once. Those are
 * covered by the `NOT EXISTS` below, which skips any address that ALREADY has a
 * row — the twin that really was mailed wrote one. Where neither has a row, one
 * is written, which is the truthful statement: that address received this
 * promotion.
 *
 * ── REVERSIBILITY ──────────────────────────────────────────────────────────
 *
 * `down()` is deliberately a no-op, and that is the safe direction. Deleting
 * these rows would hand the whole verified back-catalogue back to the sweep,
 * which is the one outcome this migration exists to prevent; the schema
 * migration beside it reverses cleanly, and with its columns gone these rows
 * are simply history again, which is what they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        $legacy = DB::table('verification_promotion_emails')
            ->select('id', 'delay_minutes')
            ->orderBy('id')
            ->first();

        if ($legacy === null) {
            return;
        }

        $templateId = (int) $legacy->id;
        $delay = max(0, (int) $legacy->delay_minutes);

        $this->carryForward('newsletters', 'newsletter_id', 'newsletter', $templateId, $delay);
        $this->carryForward('forum_users', 'forum_user_id', 'registration', $templateId, $delay);
    }

    public function down(): void
    {
        // See the class docblock: removing these rows would re-open the door
        // this migration closed.
    }

    /**
     * Everyone on one list whose claim is stamped and who has no history row.
     *
     * Chunked, and the existing-row check is made PER CHUNK rather than per row
     * — one `whereIn` for up to 500 addresses instead of 500 `exists()` calls —
     * and again against the rows this loop has already written, so two
     * subscriber rows sharing an address produce one history row rather than
     * two.
     */
    private function carryForward(string $table, string $foreignKey, string $source, int $templateId, int $delay): void
    {
        $written = [];

        DB::table($table)
            ->select('id', 'site_id', 'email', 'verification_promotion_sent_at')
            ->whereNotNull('verification_promotion_sent_at')
            ->orderBy('id')
            ->chunkById(500, function ($people) use ($table, $foreignKey, $source, $templateId, $delay, &$written): void {
                $emails = $people
                    ->map(static fn (object $p): string => mb_strtolower(trim((string) $p->email)))
                    ->unique()
                    ->values();

                // Addresses that already have history, compared case-insensitively
                // the way the column's own collation compares them.
                $existing = DB::table('verification_promotion_sends')
                    ->whereIn('email', $emails->all())
                    ->pluck('email')
                    ->map(static fn (string $e): string => mb_strtolower(trim($e)))
                    ->flip();

                $rows = [];

                foreach ($people as $person) {
                    $email = mb_strtolower(trim((string) $person->email));

                    if ($email === '' || $existing->has($email) || isset($written[$email])) {
                        continue;
                    }

                    $written[$email] = true;

                    $rows[] = [
                        'site_id'       => (int) $person->site_id,
                        'template_id'   => $templateId,
                        $foreignKey     => (int) $person->id,
                        'source'        => $source,
                        'delay_minutes' => $delay,
                        // Left NULL on purpose: several of these rows may share
                        // an (address, delay), and the exclusion the sweep runs
                        // reads that pair rather than the key.
                        'send_key'      => null,
                        'email'         => (string) $person->email,
                        'status'        => 'success',
                        'error'         => null,
                        'is_test'       => 0,
                        'sent_at'       => $person->verification_promotion_sent_at,
                        'created_at'    => $person->verification_promotion_sent_at,
                    ];
                }

                if ($rows !== []) {
                    DB::table('verification_promotion_sends')->insert($rows);
                }
            });
    }
};
