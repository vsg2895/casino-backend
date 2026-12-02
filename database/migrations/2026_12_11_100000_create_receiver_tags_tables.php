<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tags for the three GLOBAL address lists — Mailgun Receivers, SendGrid
 * Receivers and Warmup — and the link from a schedule to the tags it mails.
 *
 * WHY A TAG AND NOT ANOTHER COLUMN. `source_label` already exists on the two
 * receiver lists and answers "whose list did this address come from": a CLOSED
 * set of two values ({@see \App\Support\Mail\ReceiverSource}), one per address,
 * chosen from an enum. A tag is the opposite on every count — open-ended, named
 * by the operator, and MANY per address — because the question it answers is
 * "which batch/campaign/segment is this address part of", and that is not
 * knowable in advance. Neither replaces the other and both narrow a send.
 *
 * ADDITIVE BY CONSTRUCTION. Nothing here touches an existing table's rows: the
 * three receiver tables are not altered at all, and an address with no tags is
 * in exactly the state every address is in today. A schedule with no tags
 * selected mails its whole list, which is what every existing schedule does and
 * must keep doing — see ScheduleRecipientService.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receiver_tags', function (Blueprint $table): void {
            $table->id();

            $table->string('name', 64);

            /*
             * The identity, not the name. An operator renaming "Q4 push" to
             * "Q4 campaign" must not create a second tag or orphan the first,
             * so uniqueness lives on a normalised slug and the name is free to
             * change. 64 chars keeps the unique index inside InnoDB's limit
             * with room to spare under utf8mb4.
             */
            $table->string('slug', 64)->unique();

            $table->string('description', 255)->nullable();

            $table->timestamps();
        });

        Schema::create('receiver_taggables', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('receiver_tag_id')->constrained('receiver_tags')->cascadeOnDelete();

            /*
             * A hand-rolled morph, with a SHORT STABLE DISCRIMINATOR rather
             * than a class name: 'mailgun_receiver', 'sendgrid_receiver',
             * 'warmup_email', written by each model's getMorphClass(). Storing
             * `App\Models\MailgunReceiver` would make a namespace change a data
             * migration, and there is no global morph map in this application
             * to protect against that.
             *
             * No foreign key on taggable_id — it points at three different
             * tables, which is the one thing a polymorphic link cannot
             * constrain. Deletion is handled by the models' own cleanup; see
             * HasReceiverTags.
             */
            $table->string('taggable_type', 32);
            $table->unsignedBigInteger('taggable_id');

            $table->timestamps();

            // Integrity: one tag on one address, once. Also the index behind
            // "how many addresses carry this tag", which leads with the tag.
            $table->unique(['receiver_tag_id', 'taggable_type', 'taggable_id'], 'receiver_taggables_unique');

            /*
             * THE SEND-TIME INDEX, and the reason it exists separately from
             * the unique above. The audience filter asks, once per candidate
             * row: "does THIS address carry any of these tags" — taggable
             * first, tag last. The unique index leads with receiver_tag_id and
             * a B-tree is only usable from its leftmost column, so it cannot
             * serve that question at all.
             */
            $table->index(['taggable_type', 'taggable_id', 'receiver_tag_id'], 'receiver_taggables_lookup_idx');
        });

        Schema::create('email_schedule_receiver_tag', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('email_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('receiver_tag_id')->constrained('receiver_tags')->cascadeOnDelete();

            $table->timestamps();

            $table->unique(['email_schedule_id', 'receiver_tag_id'], 'email_schedule_tag_unique');
        });

        /*
         * The tags an upload applies to every address in its file.
         *
         * Stored on the IMPORT ROW beside `source_label`, and for the same
         * reason: the upload and the processing are two separate requests, so
         * the choice has to survive the gap. JSON rather than its own pivot —
         * these are the import's parameters, not a relation anything queries.
         */
        foreach (['mailgun_receiver_imports', 'sendgrid_receiver_imports'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->json('tag_ids')->nullable()->after('source_label');
            });
        }
    }

    public function down(): void
    {
        foreach (['mailgun_receiver_imports', 'sendgrid_receiver_imports'] as $table) {
            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->dropColumn('tag_ids');
            });
        }

        Schema::dropIfExists('email_schedule_receiver_tag');
        Schema::dropIfExists('receiver_taggables');
        Schema::dropIfExists('receiver_tags');
    }
};
