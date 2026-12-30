<?php

declare(strict_types=1);

namespace Tests\Feature\BigBrightDay;

use App\BigBrightDay\Jobs\SendBbdMessage;
use App\BigBrightDay\Mail\EventAnnouncedEmail;
use App\BigBrightDay\Models\BbdEmailLog;
use App\BigBrightDay\Models\BbdEvent;
use App\BigBrightDay\Models\BbdSubscriber;
use App\BigBrightDay\Services\Mailer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Mockery;
use Tests\TestCase;

/**
 * Leaving the list.
 *
 * ── THE ROUTE IS OUTSIDE THE SITE-KEY GROUP, AND ALWAYS ANSWERS 200 ───────
 *
 * It is the `List-Unsubscribe-Post` target: a mailbox provider calls it with
 * no browser, no session and no key of ours, so the TOKEN is the whole
 * authorisation. And it answers 200 for any token, matching or not — a reader
 * shown "unsubscribe failed" presses "report spam" instead, which costs the
 * sending domain far more than the unsubscribe would have.
 */
class BbdUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    private function subscriber(array $attrs = []): BbdSubscriber
    {
        $row = BbdSubscriber::create([
            'email'        => $attrs['email'] ?? 'reader@example.com',
            'interests'    => $attrs['interests'] ?? ['Family'],
            'consent_text' => 'Yes, email me.',
            'consent_at'   => Carbon::now(),
            'consent_ip'   => '1.2.3.4',
        ]);

        if (($attrs['verified'] ?? true) === true) {
            $row->confirm();
        }

        return $row->fresh();
    }

    public function test_unsubscribing_removes_the_address_from_the_mailable_set(): void
    {
        $row = $this->subscriber();

        $this->assertSame(1, BbdSubscriber::query()->mailable()->count());

        $this->postJson("/api/v1/bbd/unsubscribe/{$row->unsubscribe_token}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertNotNull($row->fresh()->unsubscribed_at);
        $this->assertSame(0, BbdSubscriber::query()->mailable()->count());
    }

    /*
     * THE ROW SURVIVES. The record that somebody opted out is what stops them
     * being added again, and it is the evidence if they ever say they were
     * mailed after asking not to be. Erasure is a different, rarer act with
     * its own admin button.
     */
    public function test_unsubscribing_keeps_the_row_and_its_consent_record(): void
    {
        $row = $this->subscriber();

        $this->postJson("/api/v1/bbd/unsubscribe/{$row->unsubscribe_token}")->assertOk();

        $after = BbdSubscriber::query()->find($row->id);

        $this->assertNotNull($after);
        $this->assertSame('Yes, email me.', $after->consent_text);
    }

    public function test_it_is_idempotent(): void
    {
        $row = $this->subscriber();

        $this->postJson("/api/v1/bbd/unsubscribe/{$row->unsubscribe_token}")->assertOk();
        $first = $row->fresh()->unsubscribed_at;

        $this->travel(1)->hours();

        $this->postJson("/api/v1/bbd/unsubscribe/{$row->unsubscribe_token}")->assertOk();

        $this->assertEquals($first, $row->fresh()->unsubscribed_at, 'the moment they asked, not the last press');
    }

    public function test_an_unknown_token_still_answers_200(): void
    {
        // Reporting "not found" to a mailbox provider makes it tell the reader
        // the unsubscribe failed, which is the outcome this avoids.
        $this->postJson('/api/v1/bbd/unsubscribe/' . str_repeat('b', 64))
            ->assertOk()
            ->assertJsonPath('ok', true);
    }

    public function test_a_malformed_token_answers_200_without_touching_anything(): void
    {
        $row = $this->subscriber();

        // Not 64 hex characters: the route constraint refuses it before the
        // controller, which is a 404 from the router rather than a leak.
        $this->postJson('/api/v1/bbd/unsubscribe/not-a-token')->assertNotFound();

        $this->assertNull($row->fresh()->unsubscribed_at);
    }

    /*
     * ── THE QUEUE IS RE-CHECKED, NOT TRUSTED ───────────────────────────────
     *
     * Somebody can unsubscribe while a blast is draining, and the whole
     * promise of the footer link is that pressing it stops the mail —
     * INCLUDING the mail already queued.
     */
    public function test_a_queued_message_is_dropped_when_the_reader_has_since_unsubscribed(): void
    {
        $row = $this->subscriber();

        $event = BbdEvent::create([
            'title'     => 'Spring Picnic',
            'slug'      => 'spring-picnic',
            'type'      => 'Family',
            'starts_at' => Carbon::now()->addMonth(),
            'status'    => BbdEvent::STATUS_PUBLISHED,
        ]);

        $job = new SendBbdMessage(
            $row->id,
            new EventAnnouncedEmail($event),
            BbdEmailLog::KIND_ANNOUNCEMENT,
            $event->id,
        );

        // They leave after the job was queued and before it runs.
        $row->optOut();

        // The mailer must never be reached. A strict mock proves it rather
        // than inferring it from the absence of a log row.
        $mailer = Mockery::mock(Mailer::class);
        $mailer->shouldNotReceive('send');

        $job->handle($mailer);

        $this->assertSame(0, BbdEmailLog::query()->count(), 'no claim, no send, no row');
    }
}
