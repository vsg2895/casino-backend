<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Switching the rest period OFF, as a decision of its own.
 *
 * `cooldown_days` could not express it. It is clamped to at least one day in
 * two places — {@see App\Models\EmailSchedule::cooldownDays()} and
 * {@see App\Models\ScheduleSendHistory::cooldownCutoff()} — deliberately, so
 * that a 0 typed into the field, or a legacy NULL, could never silently remove
 * the protection. That clamp stays; this column is the explicit way past it, so
 * "no rest period" is something an operator CHOSE and can be seen to have
 * chosen, rather than a number that happens to round to nothing.
 *
 * It exists for warmup above all: a seed list is meant to be contacted again
 * and again, and a cooldown there means the newest addresses are mailed once
 * and then the run walks off the end of a short list.
 *
 * FALSE for every existing row — the behaviour they have today. Nothing is
 * backfilled, and `cooldown_days` is left exactly as it is, so unchecking the
 * box restores the window the schedule already had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('email_schedules', function (Blueprint $table): void {
            if (! Schema::hasColumn('email_schedules', 'ignore_cooldown')) {
                $table->boolean('ignore_cooldown')->default(false)->after('cooldown_days');
            }
        });
    }

    public function down(): void
    {
        Schema::table('email_schedules', function (Blueprint $table): void {
            if (Schema::hasColumn('email_schedules', 'ignore_cooldown')) {
                $table->dropColumn('ignore_cooldown');
            }
        });
    }
};
