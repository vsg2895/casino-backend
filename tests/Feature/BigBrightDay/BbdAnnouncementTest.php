<?php

declare(strict_types=1);

namespace Tests\Feature\BigBrightDay;

use App\BigBrightDay\Jobs\SendBbdMessage;
use App\BigBrightDay\Mail\EventAnnouncedEmail;
use App\BigBrightDay\Models\BbdEmailLog;
use App\BigBrightDay\Models\BbdEvent;
use App\BigBrightDay\Models\BbdSubscriber;
use App\BigBrightDay\Services\Announcer;
use App\BigBrightDay\Services\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Who hears about an event, and the guarantee that nobody hears about it twice.
 */
class BbdAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private BbdEvent $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->event = BbdEvent::create([
            'title'     => 'Spring Picnic Day',
            'slug'      => 'spring-picnic-day',
            'type'      => 'Family',
            'starts_at' => Carbon::now()->addMonths(2),
            'venue'     => 'Riverside Park',
            'status'    => BbdEvent::STATUS_PUBLISHED,
        ]);
    }

    private function subscriber(string $email, array $interests, bool $verified = true): BbdSubscriber
    {
        $row = BbdSubscriber::create([
            'email'        => $email,
            'interests'    => $interests,
            'consent_text' => 'Yes, email me.',
            'consent_at'   => Carbon::now(),
        ]);

        if ($verified) $row->confirm();

        return $row->fresh();
    }

    // ── The interest filter ─────────────────────────────────────────────────

    public function test_only_people_who_asked_about_this_type_are_counted(): void
    {
        $this->subscriber('wants@example.com', ['Family', 'Music']);
        $this->subscriber('also@example.com', ['Family']);
        $this->subscriber('not@example.com', ['Business']);

        $this->assertSame(2, app(Announcer::class)->recipientCount($this->event));
    }

    public function test_the_interest_match_ignores_case_and_whitespace(): void
    {
        // One side comes from a form and the other from an admin field.
        $this->subscriber('a@example.com', ['  family ']);
        $this->subscriber('b@example.com', ['FAMILY']);

        $this->assertSame(2, app(Announcer::class)->recipientCount($this->event));
    }

    public function test_an_unverified_subscriber_is_never_counted_or_queued(): void
    {
        $this->subscriber('pending@example.com', ['Family'], verified: false);

        $this->assertSame(0, app(Announcer::class)->recipientCount($this->event));

        Queue::fake();
        $this->assertSame(0, app(Announcer::class)->announce($this->event));
        Queue::assertNothingPushed();
    }

    public function test_an_unsubscribed_person_is_never_counted(): void
    {
        $row = $this->subscriber('gone@example.com', ['Family']);
        $row->optOut();

        $this->assertSame(0, app(Announcer::class)->recipientCount($this->event));
    }

    public function test_the_count_and_the_send_describe_the_same_set(): void
    {
        $this->subscriber('a@example.com', ['Family']);
        $this->subscriber('b@example.com', ['Family']);
        $this->subscriber('c@example.com', ['Business']);

        Queue::fake();

        // A count that described a different set from the send would be worse
        // than no count — it is what the admin asks the operator to confirm.
        $this->assertSame(
            app(Announcer::class)->recipientCount($this->event),
            app(Announcer::class)->announce($this->event),
        );
    }

    public function test_it_queues_on_the_bulk_queue(): void
    {
        $this->subscriber('a@example.com', ['Family']);

        Queue::fake();
        app(Announcer::class)->announce($this->event);

        // `low`, so a transactional confirmation on `high` is never stuck
        // behind a blast.
        Queue::assertPushedOn('low', SendBbdMessage::class);
    }

    // ── One message per person, ever ────────────────────────────────────────

    public function test_the_claim_admits_exactly_one_caller(): void
    {
        $row = $this->subscriber('a@example.com', ['Family']);

        $first = BbdEmailLog::claim($row->id, $this->event->id, BbdEmailLog::KIND_ANNOUNCEMENT);
        $second = BbdEmailLog::claim($row->id, $this->event->id, BbdEmailLog::KIND_ANNOUNCEMENT);

        $this->assertNotNull($first);
        $this->assertNull($second, 'the unique key is the guarantee, not a read');
    }

    public function test_a_failed_send_releases_the_claim(): void
    {
        $row = $this->subscriber('a@example.com', ['Family']);

        $claim = BbdEmailLog::claim($row->id, $this->event->id, BbdEmailLog::KIND_ANNOUNCEMENT);
        $claim->markFailed('smtp down');

        // One provider outage must not silently cost somebody the only
        // announcement they were due.
        $this->assertNotNull(
            BbdEmailLog::claim($row->id, $this->event->id, BbdEmailLog::KIND_ANNOUNCEMENT),
        );
    }

    public function test_a_reminder_claims_separately_from_the_announcement(): void
    {
        $row = $this->subscriber('a@example.com', ['Family']);

        $this->assertNotNull(BbdEmailLog::claim($row->id, $this->event->id, BbdEmailLog::KIND_ANNOUNCEMENT));
        // A reminder is not a duplicate announcement; keying both the same
        // would make the first silently suppress the second.
        $this->assertNotNull(BbdEmailLog::claim($row->id, $this->event->id, BbdEmailLog::KIND_REMINDER));
    }

    public function test_running_the_job_twice_sends_once(): void
    {
        $row = $this->subscriber('a@example.com', ['Family']);

        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldReceive('send')->once();

        $job = fn (): SendBbdMessage => new SendBbdMessage(
            $row->id,
            new EventAnnouncedEmail($this->event),
            BbdEmailLog::KIND_ANNOUNCEMENT,
            $this->event->id,
        );

        $job()->handle($mailer);
        $job()->handle($mailer);

        $this->assertSame(1, BbdEmailLog::query()->count());
        $this->assertSame(BbdEmailLog::STATUS_SENT, BbdEmailLog::query()->firstOrFail()->status);
    }

    // ── The event's own state ───────────────────────────────────────────────

    public function test_a_draft_or_cancelled_event_is_not_announceable(): void
    {
        $this->event->update(['status' => BbdEvent::STATUS_DRAFT]);
        $this->assertFalse($this->event->fresh()->isAnnounceable());

        $this->event->update(['status' => BbdEvent::STATUS_CANCELLED]);
        $this->assertFalse($this->event->fresh()->isAnnounceable());

        $this->event->update(['status' => BbdEvent::STATUS_PUBLISHED]);
        $this->assertTrue($this->event->fresh()->isAnnounceable());
    }

    public function test_structured_data_needs_a_confirmed_venue(): void
    {
        $this->assertTrue($this->event->hasStructuredData());

        // schema.org requires a location, and "venue to be confirmed" is a
        // real state — so no venue means no Event block rather than one
        // naming a place that does not exist.
        $this->event->update(['venue' => null]);
        $this->assertFalse($this->event->fresh()->hasStructuredData());
    }

    // ── The mailer refuses rather than falling back ─────────────────────────

    public function test_the_mailer_will_not_fall_back_to_a_casino_transport(): void
    {
        config(['bigbrightday.smtp.host' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/does not fall back to a casino mailer/');

        app(Mailer::class)->mailer();
    }

    public function test_the_mailer_refuses_to_send_without_a_company_identity(): void
    {
        config(['bigbrightday.company.name' => '', 'bigbrightday.company.address' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/registered company name or address/');

        app(Mailer::class)->identity();
    }

    public function test_the_from_address_must_be_at_the_company_domain(): void
    {
        config(['bigbrightday.from.address' => 'events@idevaffiliation.com']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/must send from an address at bigbrightday\.com/');

        app(Mailer::class)->from();
    }
}
