<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The one-off schedule: run at this exact date and time, once, then never
 * again.
 *
 * A FOURTH FREQUENCY, not a new kind of row. `frequency = 'once'` sits beside
 * daily/weekly/monthly and everything downstream of the cadence — the audience,
 * the count per run, the cooldown, the provider, the history — is untouched and
 * does not know the difference. That is the whole design: a one-off campaign is
 * an ordinary campaign with an unusual clock.
 *
 * WHY A COLUMN AND NOT `time` + `specific_date`. There IS an unused
 * `specific_date` column on this table, left from the retired sign-up-date
 * audience, and reusing it would have been free. It is deliberately left alone:
 * it is a DATE, it means something else historically, and a column whose
 * meaning changed halfway through a table's life is how a reporting query ends
 * up quietly wrong. `run_once_at` is a datetime and says what it is.
 *
 * `time` is still written for a one-off schedule, derived from this column.
 * The dispatcher pre-filters on `time LIKE 'HH:MM%'` and that predicate is not
 * being changed for every other schedule in the network just to add this one.
 *
 * Exactly-once is enforced by `last_run_at`, which the dispatcher already
 * claims atomically before fanning out: isDue() refuses a one-off that has
 * ever run. No new state, no new race.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_schedules', function (Blueprint $table): void {
            $table->dateTime('run_once_at')->nullable()->after('day_of_month');
        });
    }

    public function down(): void
    {
        Schema::table('email_schedules', function (Blueprint $table): void {
            $table->dropColumn('run_once_at');
        });
    }
};
