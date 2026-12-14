<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Send me no more bonuses from THIS casino."
 *
 * ── A sixth store, deliberately, rather than a row in `unsubscribes` ────────
 *
 * `unsubscribes` gates by SITE and stops EVERYTHING that site sends
 * ({@see \App\Models\Unsubscribe::hasAny()}). This opt-out is narrower on one
 * axis and wider on another: it stops one CASINO's bonus campaigns, across
 * every site in the network, and leaves the newsletter, promotion and
 * after-verification streams alone. Writing it into `unsubscribes` would
 * silence all four streams — the opposite of what it means.
 *
 * So it follows the rule {@see \App\Services\UnsubscribeFeed} already
 * documents: each store stays authoritative for its own gating, and the admin
 * screen reads across them. Nothing here changes what any other stream sends.
 *
 * ── Scope ───────────────────────────────────────────────────────────────────
 *
 * Unique on `(casino_id, email)` and NOT on site, because the bonus stream
 * crosses sites by design — the same person may be on five of the brands, and
 * a reader who says "no more 21bit offers" does not mean "no more 21bit offers
 * via winpalack". That matches the suppression rule the stream already uses for
 * global opt-outs.
 *
 * `bonus_template_id` and `source_site_id` are ATTRIBUTION ONLY — which
 * campaign produced the opt-out and which list the reader was on. Both are
 * nullable and neither is ever read when deciding whether to send; the gate is
 * `(casino_id, email)` alone. Nulled rather than cascaded on delete so that
 * deleting a campaign can never quietly resurrect somebody's bonus mail.
 */
return new class extends Migration
{
    private const string TABLE = 'bonus_casino_unsubscribes';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();

            $table->foreignId('casino_id')->constrained('casinos')->cascadeOnDelete();

            // Stored normalised (lowercased, trimmed) by the model's mutator,
            // so the unique index below treats " Ani@X.com " and "ani@x.com"
            // as the one person they are.
            $table->string('email');

            // Attribution. Never consulted by the send gate — see the note above.
            $table->foreignId('bonus_template_id')->nullable()
                ->constrained('bonus_templates')->nullOnDelete();
            $table->foreignId('source_site_id')->nullable()
                ->constrained('sites')->nullOnDelete();

            $table->timestamp('unsubscribed_at')->nullable();
            $table->timestamps();

            // THE GATE. One opt-out per person per casino, network-wide.
            $table->unique(['casino_id', 'email'], 'bonus_casino_unsub_unique');

            // "What has this address opted out of?" — the admin feed's read,
            // and the only query that starts from the email.
            $table->index(['email'], 'bonus_casino_unsub_email_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
