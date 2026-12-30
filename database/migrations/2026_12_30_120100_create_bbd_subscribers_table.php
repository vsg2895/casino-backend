<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Big Bright Day's event list — A TABLE OF ITS OWN, and that is the point.
 *
 * ── WHY NOT `newsletters` ──────────────────────────────────────────────────
 *
 * These people consented to Big Bright Day EVENT emails and to nothing else.
 * `newsletters` cannot express that, and the reason is not stylistic:
 *
 *  - `VerificationRecipientFinder::newsletters()` carries NO `site_id`
 *    condition at all. Every verified row in that table, whichever site it
 *    belongs to, is a candidate for the post-verification promotion — which is
 *    a Winpalack-branded casino offer, by construction (its branding is fixed
 *    in config and does not resolve against the subscriber's site).
 *  - `BonusTemplate::SCOPE_ALL` — the DEFAULT in the campaign editor — reaches
 *    every site in the network for the same reason.
 *
 * So an events subscriber sitting in `newsletters` would receive casino
 * marketing automatically, with nobody choosing it, the first time either
 * sweep ran. Fixing that by adding exclusions to those two finders would mean
 * changing casino sending logic, which this work is forbidden to touch and
 * which would leave one `WHERE` clause between a consent promise and a breach.
 *
 * A separate table makes it structural: no casino query names `bbd_*`, so no
 * casino stream can reach these addresses however the queries are edited
 * later. The test suite asserts it rather than trusting it.
 *
 * NOTHING IS MIGRATED INTO THIS TABLE. The existing bigbrightday rows in
 * `newsletters` signed up for casino news and stay where they are.
 *
 * ── CONSENT IS EVIDENCE, NOT A FLAG ────────────────────────────────────────
 *
 * `consent_text` stores the exact sentence the person ticked, verbatim, and
 * `consent_at` / `consent_ip` say when and from where. A boolean would record
 * that somebody agreed to something without recording WHAT, which is worth
 * nothing the day it is questioned. The wording will be edited; the evidence
 * of what each person actually agreed to must not change with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bbd_subscribers', function (Blueprint $table): void {
            $table->id();

            // One row per address. There is one company and one list, so there
            // is no site to scope uniqueness by.
            $table->string('email')->unique();

            /*
             * Which event types they asked about, as the design's own four
             * buckets. JSON rather than a pivot: it is a short set read whole
             * on every send and never joined or aggregated, and a pivot would
             * add a table and two queries for a value that is always used in
             * full. Filtering happens in PHP over a chunk, not in SQL.
             */
            $table->json('interests');

            $table->text('consent_text');
            $table->dateTime('consent_at');
            // 45 chars holds an IPv6 address.
            $table->string('consent_ip', 45)->nullable();

            /*
             * DOUBLE OPT-IN. Until `verified_at` is set this row receives
             * exactly one message — the confirmation — and nothing else.
             */
            $table->dateTime('verified_at')->nullable();
            $table->dateTime('unsubscribed_at')->nullable();

            /*
             * Both tokens are SECRETS: `$hidden` on the model, never logged,
             * never exported, never in a resource. They are the whole of the
             * authorisation for confirming and for opting out, so anybody
             * holding one can act for this person.
             */
            $table->string('verify_token', 64)->unique();
            $table->string('unsubscribe_token', 64)->unique();

            $table->timestamps();

            /*
             * The mailable set, which is the only query that runs at volume:
             * verified AND not unsubscribed. Both columns are mostly NULL, so
             * this is small and highly selective.
             */
            $table->index(['verified_at', 'unsubscribed_at'], 'bbd_subscribers_mailable_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bbd_subscribers');
    }
};
