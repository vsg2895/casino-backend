<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per message this feature sends — and the duplicate guard itself.
 *
 * ── THE UNIQUE KEY IS THE WHOLE POINT ──────────────────────────────────────
 *
 * The brief's requirement is "log each send so nobody gets the same
 * announcement twice", and a log that is only READ to decide that has a race
 * in it: two workers draining one chunk both look, both see nothing and both
 * send. So the row is written BEFORE the message leaves and the uniqueness is
 * the DATABASE's — winning the insert is the right to send. That is the same
 * mechanism `verification_promotion_sends` uses, and it was adopted there
 * after exactly this failure.
 *
 * `event_id` is nullable because not every message is about an event: the
 * subscription confirmation is about the subscription. NULLs do not collide in
 * a MySQL unique index, which would let a confirmation send twice — so the
 * confirmation is keyed by `kind` ALONE being unique per subscriber, which the
 * `KIND_CONFIRM` rows get for free: one subscriber has one confirmation and
 * re-subscribing does not create a second row (see BbdSubscriber::remember()).
 *
 * A FAILED send keeps its row, marked `failed`, and RELEASES the claim by
 * being excluded from the uniqueness check at the application level — the
 * post-verification stream's rule, chosen for the same reason: one provider
 * outage must not silently cost somebody the only announcement they were due.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bbd_email_logs', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('bbd_subscriber_id')->constrained()->cascadeOnDelete();
            // Set null, not cascade: deleting an event must not erase the
            // record that we mailed people about it.
            $table->foreignId('bbd_event_id')->nullable()->constrained()->nullOnDelete();

            // confirm | announcement | reminder
            $table->string('kind', 20);
            // queued | sent | failed
            $table->string('status', 12)->default('queued');
            $table->text('error')->nullable();

            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            /*
             * THE CLAIM. One message of one kind about one event per person,
             * ever. Named so a constraint violation in a log says what it was.
             */
            $table->unique(
                ['bbd_subscriber_id', 'bbd_event_id', 'kind'],
                'bbd_email_logs_one_per_person_idx',
            );

            $table->index(['bbd_event_id', 'status'], 'bbd_email_logs_event_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bbd_email_logs');
    }
};
