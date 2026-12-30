<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Plan an event with us" — the enquiry form's submissions.
 *
 * ── AN ENQUIRY IS NOT A SUBSCRIPTION, AND THE TABLES SAY SO ────────────────
 *
 * The design states it to the reader in as many words: "Sending an enquiry
 * does not subscribe you to event emails." Two separate tables are how that
 * promise is kept structurally rather than remembered. Nothing in the sending
 * path reads this table, and an address here is not on any list — it may only
 * ever be replied to by a person.
 *
 * `handled_at` exists so the admin list has an answer to "has anyone replied
 * to this one?". It is the only thing an operator changes here; the submission
 * itself is a record of what somebody sent and is never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bbd_enquiries', function (Blueprint $table): void {
            $table->id();

            $table->string('name', 120);
            $table->string('email');

            // The design's four options. Free text, not an enum: it is a hint
            // about what they want, not a key anything joins on, and an enum
            // would 422 a perfectly good enquiry the day the list is edited.
            $table->string('event_type', 60)->nullable();

            // A date they already have in mind, which the form says is
            // optional — "Date, if you have one".
            $table->date('preferred_date')->nullable();

            $table->text('message');

            /*
             * Kept for abuse handling, which is the only reason a contact form
             * needs either. Honeypot submissions never reach this table at all,
             * so a run of enquiries from one address is a human to look at.
             */
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            $table->dateTime('handled_at')->nullable();

            $table->timestamps();

            // The admin list: unhandled first, newest first.
            $table->index(['handled_at', 'id'], 'bbd_enquiries_handled_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bbd_enquiries');
    }
};
