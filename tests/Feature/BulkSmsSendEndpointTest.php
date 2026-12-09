<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendBulkSmsJob;
use App\Models\NewsletterBasedOnPhone;
use App\Models\TwilioConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * The exact bodies and status codes of `POST newsletter-phones/send`.
 *
 * The fan-out job is faked throughout: no request in this file can reach Twilio.
 */
class BulkSmsSendEndpointTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
    }

    private function config(array $attrs = []): TwilioConfig
    {
        return TwilioConfig::create([
            'name' => 'Main',
            'account_sid' => 'AC'.str_repeat('0', 32),
            'auth_token' => 'token',
            'from_number' => '+15005550006',
            'status' => 'active',
            ...$attrs,
        ]);
    }

    /** @param array<string, mixed> $payload */
    private function send(TwilioConfig $config, array $payload = [])
    {
        return $this->postJson('/api/v1/admin/newsletter-phones/send', [
            'twilio_config_id' => $config->id,
            'body' => 'Hello',
            ...$payload,
        ]);
    }

    public function test_a_config_without_a_sender_is_refused(): void
    {
        $this->actingAsAdmin();
        NewsletterBasedOnPhone::create(['phone' => '+15005550001']);

        $this->send($this->config(['from_number' => null]))->assertStatus(422)->assertExactJson([
            'ok' => false,
            'message' => '"Main" has no sender configured. Add a Twilio phone number or a Messaging Service SID first.',
        ]);
        Bus::assertNotDispatched(SendBulkSmsJob::class);
    }

    public function test_an_empty_audience_is_refused(): void
    {
        $this->actingAsAdmin();

        $this->send($this->config())->assertStatus(422)->assertExactJson([
            'ok' => false,
            'message' => 'No numbers match the selected filters, so nothing was queued.',
        ]);
        Bus::assertNotDispatched(SendBulkSmsJob::class);
    }

    public function test_a_second_run_is_refused_while_the_lock_is_held(): void
    {
        $this->actingAsAdmin();
        NewsletterBasedOnPhone::create(['phone' => '+15005550001']);
        Cache::lock(SendBulkSmsJob::runLockKey(), 900)->get();

        $this->send($this->config())->assertStatus(409)->assertExactJson([
            'ok' => false,
            'message' => 'A bulk SMS run is already in progress. Wait for it to finish before starting another.',
        ]);
        Bus::assertNotDispatched(SendBulkSmsJob::class);
    }

    public function test_a_run_is_queued(): void
    {
        $this->actingAsAdmin();
        NewsletterBasedOnPhone::create(['phone' => '+15005550001']);
        NewsletterBasedOnPhone::create(['phone' => '+15005550002']);
        NewsletterBasedOnPhone::create(['phone' => '+15005550003', 'opted_out' => true]);

        $this->send($this->config(), ['limit' => 5])->assertStatus(202)->assertExactJson([
            'ok' => true,
            'recipients' => 2,
            'filters' => 'all numbers, newest 5',
            'message' => 'Queued an SMS to 2 number(s) (all numbers, newest 5).',
        ]);
        Bus::assertDispatched(SendBulkSmsJob::class);
        $this->assertFalse(Cache::lock(SendBulkSmsJob::runLockKey(), 900)->get());
    }

    public function test_a_window_may_name_a_minute_in_the_operators_zone(): void
    {
        $this->actingAsAdmin();

        // 19:15 and 19:20 UTC are 23:15 and 23:20 for an operator in Yerevan.
        $added = function (string $phone, string $utc): void {
            NewsletterBasedOnPhone::create(['phone' => $phone])
                ->forceFill(['created_at' => Carbon::parse($utc, 'UTC')])->save();
        };

        $added('+15005550001', '2026-12-09 19:15:40');
        $added('+15005550002', '2026-12-09 19:20:00');

        /*
         * One batch, not one day. The confirmation string is asserted too,
         * because it is what the admin reads before pressing send and what the
         * log keeps afterwards — it has to name the zone the window was
         * resolved in, or two people can read the same line and disagree about
         * who was messaged.
         */
        $this->send($this->config(), [
            'mode'      => 'on',
            'date_from' => '2026-12-09T23:15',
            'tz'        => 'Asia/Yerevan',
        ])
            ->assertStatus(202)
            ->assertJsonPath('recipients', 1)
            ->assertJsonPath('filters', 'added on 2026-12-09 23:15 (Asia/Yerevan)');
    }

    public function test_a_date_with_no_time_still_selects_the_whole_local_day(): void
    {
        $this->actingAsAdmin();

        // 20:30 UTC on the 9th is 00:30 on the 10th for the operator.
        NewsletterBasedOnPhone::create(['phone' => '+15005550001'])
            ->forceFill(['created_at' => Carbon::parse('2026-12-09 20:30:00', 'UTC')])->save();

        $this->send($this->config(), ['mode' => 'on', 'date_from' => '2026-12-10', 'tz' => 'Asia/Yerevan'])
            ->assertStatus(202)
            ->assertJsonPath('recipients', 1);
    }

    public function test_a_date_that_is_not_one_is_refused_before_anything_is_queued(): void
    {
        $this->actingAsAdmin();
        NewsletterBasedOnPhone::create(['phone' => '+15005550001']);

        // The send path refuses what the listing merely ignores: here a bad
        // value would otherwise degrade to "no date constraint", which is the
        // whole list.
        $this->send($this->config(), ['mode' => 'on', 'date_from' => 'next tuesday'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_from');

        $this->send($this->config(), ['mode' => 'on', 'date_from' => '2026-12-09', 'tz' => 'Mars/Olympus'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('tz');

        Bus::assertNotDispatched(SendBulkSmsJob::class);
    }
}
