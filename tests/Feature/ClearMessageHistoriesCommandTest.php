<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ScheduleSendHistory;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * `histories:clear` — the deliberate one, as opposed to the nightly prune.
 *
 * It exists as a SEPARATE command rather than `histories:prune --months=0`
 * precisely so that the gentle, scheduled thing and the total, manual thing
 * cannot be confused for one another by a missing flag. These tests hold that
 * line: it does nothing without a `--type`, nothing on a typo, and nothing at
 * all under `--dry-run`.
 */
class ClearMessageHistoriesCommandTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private int $siteId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siteId = (int) Site::factory()->create()->id;
    }

    private function seedBoth(): void
    {
        // Two streams, both well INSIDE the retention window — the point of
        // this command is that recency does not save a row.
        DB::table('promotion_email_histories')->insert([
            'site_id'    => $this->siteId,
            'email'      => 'player@example.test',
            'sent_date'  => Carbon::now()->toDateString(),
            'status'     => 'success',
            'created_at' => Carbon::now(),
        ]);

        DB::table('phone_sms_histories')->insert([
            'phone'      => '+37255555555',
            'status'     => 'sent',
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    /** One row of the Schedule tab, delivered today. */
    private function seedScheduleSend(string $email = 'rested@example.test'): void
    {
        DB::table('schedule_send_histories')->insert([
            'site_id'          => $this->siteId,
            'audience'         => 'newsletters',
            'email'            => $email,
            'template'         => 'promotion',
            'provider'         => 'smtp',
            'credential_label' => 'SMTP',
            'status'           => ScheduleSendHistory::STATUS_SENT,
            'sent_at'          => Carbon::now(),
            'sent_date'        => Carbon::now()->toDateString(),
        ]);
    }

    public function test_it_clears_the_schedule_tab(): void
    {
        $this->seedBoth();
        $this->seedScheduleSend();

        $this->artisan('histories:clear --type=schedule --force')->assertSuccessful();

        $this->assertSame(0, DB::table('schedule_send_histories')->count());
        $this->assertSame(1, DB::table('promotion_email_histories')->count(), 'promotion was not asked for');
        $this->assertSame(1, DB::table('phone_sms_histories')->count(), 'sms was not asked for');
    }

    public function test_clearing_the_schedule_tab_really_does_un_rest_the_address(): void
    {
        /*
         * The reason this stream carries a warning the others do not: these
         * rows are not only the Schedule tab, they are what the cooldown reads.
         * This test is the behaviour the warning describes — before the clear
         * the address is resting, after it the next run may mail it again.
         */
        $this->seedScheduleSend();

        $this->assertSame(
            ['rested@example.test'],
            ScheduleSendHistory::restingAmong($this->siteId, 'promotion', 30, ['rested@example.test']),
            'the address must be resting to begin with, or this proves nothing',
        );

        $this->artisan('histories:clear --type=schedule --force')->assertSuccessful();

        $this->assertSame(
            [],
            ScheduleSendHistory::restingAmong($this->siteId, 'promotion', 30, ['rested@example.test']),
        );
    }

    public function test_it_says_the_cooldown_is_being_reset_before_deleting(): void
    {
        $this->seedScheduleSend();

        $this->artisan('histories:clear --type=schedule --force')
            ->expectsOutputToContain('is also what the schedule COOLDOWN reads')
            ->assertSuccessful();
    }

    public function test_it_does_not_mention_cooldowns_for_another_stream(): void
    {
        // The warning has to mean something; printing it on every run would
        // train an operator to scroll past it.
        $this->seedBoth();

        $this->artisan('histories:clear --type=sms --force')
            ->doesntExpectOutputToContain('is also what the schedule COOLDOWN reads')
            ->assertSuccessful();
    }

    public function test_a_dry_run_spares_the_schedule_tab_and_still_warns(): void
    {
        $this->seedScheduleSend();

        $this->artisan('histories:clear --type=schedule --dry-run')
            ->expectsOutputToContain('is also what the schedule COOLDOWN reads')
            ->assertSuccessful();

        $this->assertSame(1, DB::table('schedule_send_histories')->count());
    }

    public function test_it_clears_one_stream_and_leaves_the_others_alone(): void
    {
        $this->seedBoth();

        $this->artisan('histories:clear --type=sms --force')->assertSuccessful();

        $this->assertSame(0, DB::table('phone_sms_histories')->count());
        $this->assertSame(1, DB::table('promotion_email_histories')->count(), 'promotion was not asked for');
    }

    public function test_all_clears_every_stream(): void
    {
        $this->seedBoth();

        $this->seedScheduleSend();

        $this->artisan('histories:clear --type=all --force')->assertSuccessful();

        $this->assertSame(0, DB::table('phone_sms_histories')->count());
        $this->assertSame(0, DB::table('promotion_email_histories')->count());
        $this->assertSame(0, DB::table('schedule_send_histories')->count(), 'the Schedule tab is part of "all"');
    }

    public function test_a_dry_run_deletes_nothing(): void
    {
        $this->seedBoth();

        $this->artisan('histories:clear --type=all --dry-run')->assertSuccessful();

        $this->assertSame(1, DB::table('phone_sms_histories')->count());
        $this->assertSame(1, DB::table('promotion_email_histories')->count());
    }

    public function test_it_refuses_without_a_type(): void
    {
        // No type is not "everything": a command this destructive must never
        // have a default.
        $this->seedBoth();

        $this->artisan('histories:clear --force')->assertFailed();

        $this->assertSame(1, DB::table('phone_sms_histories')->count());
    }

    public function test_it_refuses_an_unknown_type(): void
    {
        $this->seedBoth();

        $this->artisan('histories:clear --type=smss --force')->assertFailed();

        $this->assertSame(1, DB::table('phone_sms_histories')->count());
    }
}
