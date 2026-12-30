<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Big Bright Day — the events this company is putting on.
 *
 * ── WHY THIS IS NOT A `casinos`-SHAPED TABLE ───────────────────────────────
 *
 * bigbrightday.com stopped being a casino affiliate site on 2026-12-30 and is
 * an event organisation company. Nothing here attaches to a site, a category
 * or an operator: there is ONE company, it runs events, and the public site is
 * its own shop window. A pivot to `sites` would be an invitation to attach
 * these to a casino site later, which is exactly what must never happen.
 *
 * ── `status` IS THREE STATES AND NOT A BOOLEAN ─────────────────────────────
 *
 * `draft` is being written and is invisible; `published` is public and
 * announceable; `cancelled` is public AND MUST STAY SO — somebody has the date
 * in their calendar because we emailed it to them, and a cancelled event that
 * vanished from the site would leave them turning up. The public listing
 * therefore shows `published` and `cancelled` and hides only `draft`.
 *
 * `announced_at` is the stamp the announcement sweep writes. It is NOT the
 * duplicate guard — that is the unique key on `bbd_email_logs` — it is what
 * tells an operator at a glance whether the mail has gone, and what stops the
 * admin offering "Announce" twice by accident.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bbd_events', function (Blueprint $table): void {
            $table->id();

            $table->string('title', 160);
            // In the public path, so it never changes once published — the same
            // rule `sites.slug` follows, and for the same reason.
            $table->string('slug', 180)->unique();

            /*
             * The interest bucket, and the ONLY thing that decides who is
             * mailed about it. A free string rather than a foreign key: the
             * four buckets come from the design's own subscribe form (Public,
             * Family, Music, Business) and are a short, stable editorial list,
             * not data an operator curates. A lookup table would buy a join
             * and an admin screen for four rows that change once a year.
             */
            $table->string('type', 40)->index();

            $table->text('description')->nullable();

            $table->dateTime('starts_at');

            /*
             * Nullable because the design says so in as many words — an event
             * is announced as "venue to be confirmed" and the room is booked
             * later. It is also what gates the `Event` JSON-LD: schema.org
             * requires a location, so a confirmed venue is the condition for
             * emitting it rather than an optional extra.
             */
            $table->string('venue', 200)->nullable();

            $table->string('image_path', 255)->nullable();

            $table->enum('status', ['draft', 'published', 'cancelled'])->default('draft');

            $table->dateTime('announced_at')->nullable();

            $table->timestamps();
            $table->softDeletes();

            /*
             * The public listing's exact query: "published or cancelled, and
             * starting from now, soonest first". Leading with `status` lets
             * MySQL range-scan `starts_at` inside each status.
             */
            $table->index(['status', 'starts_at'], 'bbd_events_status_starts_idx');
            $table->index('announced_at', 'bbd_events_announced_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bbd_events');
    }
};
