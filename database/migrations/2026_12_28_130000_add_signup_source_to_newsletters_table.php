<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WHERE ON THE SITE somebody subscribed from, and what they were promised there.
 *
 * ── THE FOUR COLUMNS ───────────────────────────────────────────────────────
 *
 *   source_path                 the page they were on, for EVERY subscription
 *   special_offer_id            the offer, when that page was an offer's page
 *   signup_is_free_spin_offer   whether that offer gave free spins
 *   signup_free_spins_type_id   which kind
 *
 * The last three are a SNAPSHOT and the first is a fact about the request.
 *
 * ── WHY THE LAST THREE ARE A SNAPSHOT AND NOT A JOIN ───────────────────────
 *
 * `special_offer_id` alone would answer "which offer", and reading the free-spin
 * data back through that relation would be smaller. It would also be WRONG, by
 * instruction: an operator who edits the offer next month — unticking the box,
 * changing 100 spins to 50 — would retroactively change what every past
 * subscriber is deemed to have been promised, and the promotion they then
 * receive. What somebody was offered at the moment they handed over their
 * address is a historical fact, so it is recorded as one.
 *
 * The offer reference is kept BESIDE the snapshot, not instead of it, because
 * "which offer was this" is a question the admin asks and the snapshot cannot
 * answer.
 *
 * ── THE CLIENT SENDS A PATH, NOT FREE-SPIN DATA ────────────────────────────
 *
 * `source_path` is the only one of the four a request can state. The backend
 * parses `/special-offers/{slug}` out of it, LOADS the offer and derives the
 * other three itself — see {@see \App\Jobs\ProcessNewsletterSubscription}. A
 * client that posts `is_free_spin_offer` or a type id is ignored: none of those
 * columns is mass-assignable, and the subscribe Form Request does not accept the
 * fields at all.
 *
 * That is also why the subscribe form did not need an offer id added to it. The
 * form is mounted from `layout.tsx` on every one of 32 sites and has no idea
 * which page it is on; the path it already has to send for `source_path` is
 * strictly MORE trustworthy than an id it would have to be told.
 *
 * ── nullOnDelete ON THE OFFER, restrictOnDelete ON THE TYPE ────────────────
 *
 * Different, and deliberately so.
 *
 * An offer is editorial and gets deleted; losing the reference then is
 * acceptable, because the SNAPSHOT survives — the subscriber is still on record
 * as having been promised 100 free spins, which is the part the targeting needs.
 *
 * A free-spin TYPE is referenced by that snapshot, and nulling it would destroy
 * the fact itself: the row would say "this person had a free-spin offer" with no
 * way to say which, and would then match every free-spin template instead of
 * one. So a type cannot be deleted while any subscriber's snapshot names it.
 * {@see \App\Models\FreeSpinsType::deletionBlocker()} turns that into a sentence.
 *
 * ── NO INDEXES ON ANY OF THE FOUR ──────────────────────────────────────────
 *
 * Nothing queries BY them. The selector reads the snapshot per recipient from a
 * row it already has, and the admin renders all four in cells. An index on a
 * column that is NULL on most rows, serving no query, is paid on every signup
 * for nothing — the same call `declared_country_code` made three days ago.
 *
 * 255 for the path: long enough for every route this application serves, short
 * enough to stay a plain varchar. A query string is deliberately not stored —
 * see the job, which strips it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->string('source_path', 255)->nullable()->after('declared_country_code');

            $table->foreignId('special_offer_id')
                ->nullable()
                ->after('source_path')
                ->constrained('special_offers')
                ->nullOnDelete();

            $table->boolean('signup_is_free_spin_offer')->default(false)->after('special_offer_id');

            $table->foreignId('signup_free_spins_type_id')
                ->nullable()
                ->after('signup_is_free_spin_offer')
                ->constrained('free_spins_types')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('newsletters', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('signup_free_spins_type_id');
            $table->dropColumn('signup_is_free_spin_offer');
            $table->dropConstrainedForeignId('special_offer_id');
            $table->dropColumn('source_path');
        });
    }
};
