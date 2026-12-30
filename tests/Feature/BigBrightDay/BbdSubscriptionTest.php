<?php

declare(strict_types=1);

namespace Tests\Feature\BigBrightDay;

use App\BigBrightDay\Jobs\SendBbdMessage;
use App\BigBrightDay\Models\BbdEmailLog;
use App\BigBrightDay\Models\BbdSubscriber;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Big Bright Day — subscribing, and the double opt-in that makes the list
 * consent-based rather than a list of addresses somebody typed in.
 */
class BbdSubscriptionTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Site $site;

    private string $key;

    private const string CONSENT =
        'Yes, email me about new and upcoming Big Bright Day events. I can unsubscribe at any time.';

    protected function setUp(): void
    {
        parent::setUp();

        [$this->site, $this->key] = $this->siteWithKey([
            'slug'   => 'bigbrightday',
            'domain' => 'bigbrightday.test',
        ]);

        Queue::fake();
    }

    private function url(string $path = '/subscribe'): string
    {
        return "/api/v1/public/sites/{$this->site->slug}/bbd{$path}";
    }

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return [
            'email'        => 'reader@example.com',
            'interests'    => ['Family', 'Music'],
            'consent'      => true,
            'consent_text' => self::CONSENT,
            ...$overrides,
        ];
    }

    private function subscribe(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson($this->url(), $this->payload($overrides), $this->siteHeaders($this->key));
    }

    // ── Double opt-in ───────────────────────────────────────────────────────

    public function test_subscribing_creates_an_unverified_row_and_queues_one_confirmation(): void
    {
        $this->subscribe()->assertOk()->assertJsonPath('ok', true);

        $row = BbdSubscriber::query()->where('email', 'reader@example.com')->firstOrFail();

        $this->assertNull($row->verified_at, 'nothing is mailable until the link is pressed');
        $this->assertNull($row->unsubscribed_at);
        $this->assertSame(['Family', 'Music'], $row->interests);

        Queue::assertPushed(
            SendBbdMessage::class,
            static fn (SendBbdMessage $job): bool => $job->kind === BbdEmailLog::KIND_CONFIRM,
        );
    }

    /*
     * THE WHOLE POINT OF DOUBLE OPT-IN. Anybody can type somebody else's
     * address into a public form; the only thing that makes this a
     * consent-based list is that the address itself answered.
     */
    public function test_an_unverified_row_is_not_mailable(): void
    {
        $this->subscribe()->assertOk();

        $this->assertSame(0, BbdSubscriber::query()->mailable()->count());

        $row = BbdSubscriber::query()->firstOrFail();
        $row->confirm();

        $this->assertSame(1, BbdSubscriber::query()->mailable()->count());
    }

    public function test_the_confirmation_link_verifies_and_is_idempotent(): void
    {
        $this->subscribe()->assertOk();
        $row = BbdSubscriber::query()->firstOrFail();

        /*
         * THIS ASSERTION FOUND A BUG THAT MADE EVERY CONFIRMATION LINK DEAD.
         * Laravel fills scalar controller arguments from the route's
         * parameters positionally, so `verify(string $token)` on a route with
         * `{site}` before `{token}` received the SITE SLUG — see the note on
         * SubscriptionController::verify.
         */
        $this->postJson($this->url("/verify/{$row->verify_token}"), [], $this->siteHeaders($this->key))
            ->assertOk()
            ->assertJsonPath('ok', true);

        $first = $row->fresh()->verified_at;
        $this->assertNotNull($first);

        // Pressing it twice is not an error, and must not move the timestamp.
        $this->postJson($this->url("/verify/{$row->verify_token}"), [], $this->siteHeaders($this->key))
            ->assertOk();

        $this->assertEquals($first, $row->fresh()->verified_at);
    }

    public function test_an_unknown_verify_token_is_a_404_and_confirms_nothing(): void
    {
        $this->subscribe()->assertOk();

        $this->postJson($this->url('/verify/' . str_repeat('a', 64)), [], $this->siteHeaders($this->key))
            ->assertNotFound();

        $this->assertNull(BbdSubscriber::query()->firstOrFail()->verified_at);
    }

    // ── The answer never differs ────────────────────────────────────────────

    /*
     * A form that said "you are already subscribed" would be an oracle: anyone
     * could test, one address at a time, who is on the list. So the response
     * is byte-identical and only the SIDE EFFECT differs.
     */
    public function test_subscribing_an_existing_address_answers_identically(): void
    {
        $first = $this->subscribe()->assertOk();

        $row = BbdSubscriber::query()->firstOrFail();
        $row->confirm();

        Queue::fake();

        $second = $this->subscribe(['interests' => ['Business']])->assertOk();

        $this->assertSame($first->json(), $second->json(), 'the two answers must be the same');
        $this->assertSame(1, BbdSubscriber::query()->count(), 'and still one row');

        // No second confirmation to somebody who already confirmed.
        Queue::assertNotPushed(SendBbdMessage::class);
    }

    public function test_re_subscribing_replaces_the_interests_rather_than_merging(): void
    {
        $this->subscribe(['interests' => ['Family', 'Music']])->assertOk();
        $this->subscribe(['interests' => ['Business']])->assertOk();

        // The form shows every bucket with its own tick, so what arrives is
        // the complete answer. Merging would make a cleared tick impossible.
        $this->assertSame(['Business'], BbdSubscriber::query()->firstOrFail()->interests);
    }

    public function test_addresses_are_matched_case_insensitively(): void
    {
        $this->subscribe(['email' => 'Reader@Example.com'])->assertOk();
        $this->subscribe(['email' => 'reader@example.com'])->assertOk();

        $this->assertSame(1, BbdSubscriber::query()->count());
        $this->assertSame('reader@example.com', BbdSubscriber::query()->firstOrFail()->email);
    }

    // ── Consent is evidence ─────────────────────────────────────────────────

    public function test_the_consent_sentence_is_stored_verbatim(): void
    {
        $this->subscribe()->assertOk();

        $row = BbdSubscriber::query()->firstOrFail();

        $this->assertSame(self::CONSENT, $row->consent_text);
        $this->assertNotNull($row->consent_at);
    }

    public function test_an_unticked_consent_box_is_refused(): void
    {
        $this->subscribe(['consent' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors('consent');

        $this->assertSame(0, BbdSubscriber::query()->count());
    }

    public function test_no_interests_is_refused(): void
    {
        // A subscriber who wants nothing would be on the list and never
        // mailed, which is worse than being told to pick something.
        $this->subscribe(['interests' => []])
            ->assertStatus(422)
            ->assertJsonValidationErrors('interests');
    }

    public function test_an_interest_outside_the_configured_buckets_is_refused(): void
    {
        $this->subscribe(['interests' => ['Poker']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('interests.0');
    }

    // ── The honeypot ────────────────────────────────────────────────────────

    public function test_a_filled_honeypot_is_refused_and_writes_nothing(): void
    {
        $this->subscribe(['website' => 'http://spam.example'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('website');

        $this->assertSame(0, BbdSubscriber::query()->count());
        Queue::assertNotPushed(SendBbdMessage::class);
    }

    // ── Tokens are secrets ──────────────────────────────────────────────────

    public function test_neither_token_is_ever_serialised(): void
    {
        $this->subscribe()->assertOk();

        $array = BbdSubscriber::query()->firstOrFail()->toArray();

        $this->assertArrayNotHasKey('verify_token', $array);
        $this->assertArrayNotHasKey('unsubscribe_token', $array);
    }

    public function test_both_tokens_are_minted_on_creation(): void
    {
        $this->subscribe()->assertOk();

        $row = BbdSubscriber::query()->firstOrFail();

        // A row with a null token is one nobody can confirm or leave.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->verify_token);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $row->unsubscribe_token);
        $this->assertNotSame($row->verify_token, $row->unsubscribe_token);
    }
}
