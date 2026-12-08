<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per address per template — the claim, the log and the opt-out
 * credential in one place.
 *
 * ── THE UNIQUE INDEX IS THE DUPLICATE PROTECTION ────────────────────────────
 *
 * `(bonus_template_id, email)` is UNIQUE, and `email` is written normalised
 * (trimmed, lowercased) by the model. The row is inserted BEFORE the message
 * is handed to the transport, so the insert itself is the claim: two
 * overlapping sweeps, a re-queued job, several workers and a queue retry all
 * collapse onto one integrity error, which the job treats as "somebody else
 * has this one". That is a database-level guarantee rather than a check in
 * application code, which is the same reason the post-verification flow claims
 * with a conditional UPDATE.
 *
 * It is also what makes CROSS-AUDIENCE dedupe free: a person who is both a
 * newsletter subscriber and a registered member is two source rows but one
 * address, so the second insert loses the race and no second email goes out.
 *
 * ── There is deliberately NO token column here ──────────────────────────────
 *
 * A `bonus_template` opt-out stream of its own would need one, and there is no
 * way to get one without altering `newsletters` (a fixed token-column map) or
 * `forum_users` (whose `unsubscribeTokenFor()` ignores its argument). Both are
 * existing tables. So this module reuses each recipient's EXISTING token and
 * the existing public endpoint, exactly as the brief's own line asks — the
 * opt-out is recorded against the source site under that token's own stream.
 *
 * ── source_site_id vs branding_site_id ──────────────────────────────────────
 *
 * `branding_site_id` is whose name is on the email. `source_site_id` is the
 * site the recipient actually signed up to, which is the one their opt-out is
 * recorded against — unsubscribing from a Winpalack-branded email you received
 * because you subscribed to roulettingo removes you from roulettingo, which is
 * the list you are actually on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bonus_template_sends')) {
            return;
        }

        Schema::create('bonus_template_sends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bonus_template_id')->constrained('bonus_templates')->cascadeOnDelete();

            // 'newsletter' | 'user'. A string, not a foreign key: the two
            // audiences live in different tables and neither owns this row.
            $table->string('recipient_type', 16);
            $table->unsignedBigInteger('recipient_id')->nullable();

            // Normalised on write. Part of the unique index below.
            $table->string('email');

            $table->foreignId('branding_site_id')->constrained('sites')->restrictOnDelete();
            // Nullable: a source site can be deleted while the log of what was
            // sent to its subscribers must survive.
            $table->foreignId('source_site_id')->nullable()->constrained('sites')->nullOnDelete();

            // verified_at / email_verified_at, and anchor + delay_days.
            $table->timestamp('anchor_at')->nullable();
            $table->timestamp('due_at')->nullable();

            $table->string('status', 16)->default('queued');
            $table->string('provider_message_id')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('sent_at')->nullable();

            $table->timestamps();

            // EXACTLY ONCE per address per template. See the note above.
            $table->unique(['bonus_template_id', 'email'], 'bonus_template_send_email_unique');

            // The history screen: newest first within a template, filtered by
            // status and source site.
            $table->index(['bonus_template_id', 'status', 'id'], 'bonus_template_send_status_index');
            $table->index(['bonus_template_id', 'source_site_id'], 'bonus_template_send_source_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bonus_template_sends');
    }
};
