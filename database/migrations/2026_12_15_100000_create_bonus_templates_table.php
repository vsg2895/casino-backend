<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bonus Template Builder — one campaign: a bonus, a brand, an audience, a delay.
 *
 * ── Why branding and recipients are two different columns ───────────────────
 *
 * `site_id` is the BRANDING site. It decides the from name, the from address,
 * the links and the footer, all read from that site's Promotion Emails row. It
 * does NOT decide who receives the message. `recipient_scope` does that, and
 * defaults to every site in the network — so a Winpalack-branded template
 * reaches roulettingo's and nongambles' subscribers under Winpalack's name.
 * Conflating the two is the obvious reading and the wrong one.
 *
 * ── Why the bonus is snapshotted ────────────────────────────────────────────
 *
 * `bonus_snapshot` freezes the offer's fields as they were when the template
 * was built. An operator editing the bonus a month later must not silently
 * rewrite copy that has already been sent to half the list — and must not
 * change what the other half is about to receive either. The editor carries a
 * "Refresh from bonus" button for when that IS what is wanted.
 *
 * ── activated_at ────────────────────────────────────────────────────────────
 *
 * The backfill line. With `include_existing` off, only recipients whose due
 * time falls at or after this instant are eligible, so switching a template on
 * never blasts the historical list. It is re-stamped on every activation, not
 * only the first: pausing and resuming is a deliberate act and should not drag
 * in everyone who became due while it was paused.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('bonus_templates')) {
            return;
        }

        Schema::create('bonus_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('name');

            // The BRANDING site. Restricted, not cascading: deleting a site
            // out from under a live campaign should fail loudly rather than
            // silently delete the campaign and its send history with it.
            $table->foreignId('site_id')->constrained('sites')->restrictOnDelete();

            // The bonus. Nullable + nullOnDelete because the snapshot below is
            // what the email actually renders from — losing the source row
            // must not destroy a template that has already been sent.
            $table->foreignId('bonus_id')->nullable()->constrained('special_offers')->nullOnDelete();

            /*
             * The offer's fields as they were when this template was built or
             * last refreshed. JSON rather than columns: which fields a bonus
             * carries is the bonus module's business, and mirroring them here
             * would mean a migration every time one is added.
             */
            $table->json('bonus_snapshot')->nullable();

            // The message. Same field set and same storage format as
            // `site_promotion_emails`, so the editor is the same editor.
            $table->string('subject');
            $table->string('preheader')->nullable();
            $table->string('from_name');
            $table->string('from_email');
            $table->longText('body')->nullable();

            $table->enum('audience', ['newsletter', 'users', 'both'])->default('newsletter');
            $table->enum('recipient_scope', ['all_sites', 'selected_sites'])->default('all_sites');

            // At least 1, enforced in the Form Request. A delay of 0 would make
            // this a transactional send racing the verify email itself.
            $table->unsignedSmallInteger('delay_days')->default(1);

            $table->boolean('include_existing')->default(false);
            $table->boolean('is_active')->default(false);
            $table->timestamp('activated_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            // The sweep's own filter: active templates, oldest first.
            $table->index(['is_active', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bonus_templates');
    }
};
