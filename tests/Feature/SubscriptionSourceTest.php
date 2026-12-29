<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessNewsletterSubscription;
use App\Models\BonusCategory;
use App\Models\FreeSpinsType;
use App\Models\Newsletter;
use App\Models\Site;
use App\Models\SpecialOffer;
use App\Support\SignupSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * WHERE a subscription came from, and what that page promised.
 *
 * ── THE PROPERTY THAT MATTERS MOST ─────────────────────────────────────────
 *
 * A CLIENT CANNOT STATE WHAT SOMEBODY WAS PROMISED. It states a path; the
 * backend parses the offer out of it, loads the offer and copies the free-spin
 * data itself. Every "tampered" test below is about that one guarantee, because
 * the alternative — trusting a posted type id — would let anyone put themselves
 * in the 100-free-spins segment.
 *
 * ── AND THE ONE AFTER IT ───────────────────────────────────────────────────
 *
 * IT IS A SNAPSHOT. Editing the offer next month must not retroactively change
 * what a past subscriber is deemed to have been promised, or the promotion they
 * receive. A join would get this wrong and look right.
 *
 * ── REPEAT SUBSCRIPTIONS ───────────────────────────────────────────────────
 *
 * A fresh opt-in is a fresh attribution — but a subscription carrying NO page
 * learns nothing and clears nothing. Those two tests are the ones that would
 * catch somebody "simplifying" recordSource() into an unconditional write.
 */
class SubscriptionSourceTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Site $site;

    private string $key;

    private FreeSpinsType $hundred;

    private SpecialOffer $spinOffer;

    private SpecialOffer $plainOffer;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->site, $this->key] = $this->siteWithKey();

        $this->hundred = FreeSpinsType::create(['name' => '100 free spins']);

        $specialOffers = BonusCategory::firstOrCreate(
            ['slug' => SpecialOffer::SPECIAL_OFFERS_SLUG],
            ['name' => 'Special Offers'],
        );

        $this->spinOffer = SpecialOffer::factory()->create([
            'slug'              => 'welcome-spins',
            'bonus_category_id' => $specialOffers->id,
        ]);
        $this->spinOffer->forceFill([
            'is_free_spin_offer' => true,
            'free_spins_type_id' => $this->hundred->id,
        ])->save();

        $this->plainOffer = SpecialOffer::factory()->create([
            'slug'              => 'cashback-deal',
            'bonus_category_id' => $specialOffers->id,
        ]);
    }

    /** Subscribe through the real endpoint, then run the queued job inline. */
    private function subscribe(string $email, ?string $sourcePath = null): void
    {
        Queue::fake();

        $this->withHeaders($this->siteHeaders($this->key))
            ->postJson($this->publicBase($this->site) . '/newsletter', array_filter([
                'email'       => $email,
                'website'     => '',
                'source_path' => $sourcePath,
            ], static fn ($v): bool => $v !== null))
            ->assertStatus(202);

        Queue::assertPushed(ProcessNewsletterSubscription::class, function (ProcessNewsletterSubscription $job): bool {
            // The job runs the string through SignupSource; the endpoint only
            // forwards it.
            $job->handle();

            return true;
        });
    }

    private function subscriber(string $email): Newsletter
    {
        return Newsletter::where('email', $email)->sole();
    }

    public function test_it_records_the_page_for_an_ordinary_subscription(): void
    {
        $this->subscribe('plain@example.test', '/casinos/bitstarz');

        $row = $this->subscriber('plain@example.test');

        $this->assertSame('/casinos/bitstarz', $row->source_path);
        $this->assertNull($row->special_offer_id);
        $this->assertFalse($row->signup_is_free_spin_offer);
        $this->assertNull($row->signup_free_spins_type_id);
    }

    public function test_it_snapshots_a_free_spin_offer_from_the_path_alone(): void
    {
        // The client said only where it was. Everything else was derived.
        $this->subscribe('spins@example.test', '/special-offers/welcome-spins');

        $row = $this->subscriber('spins@example.test');

        $this->assertSame('/special-offers/welcome-spins', $row->source_path);
        $this->assertSame($this->spinOffer->id, $row->special_offer_id);
        $this->assertTrue($row->signup_is_free_spin_offer);
        $this->assertSame($this->hundred->id, $row->signup_free_spins_type_id);
    }

    public function test_an_offer_that_gives_no_free_spins_records_the_offer_and_no_spins(): void
    {
        $this->subscribe('cashback@example.test', '/special-offers/cashback-deal');

        $row = $this->subscriber('cashback@example.test');

        // The offer IS recorded — it is still where they subscribed from.
        $this->assertSame($this->plainOffer->id, $row->special_offer_id);
        $this->assertFalse($row->signup_is_free_spin_offer);
        $this->assertNull($row->signup_free_spins_type_id);
    }

    public function test_a_tampered_body_cannot_claim_free_spins(): void
    {
        /*
         * THE GUARANTEE. A client posting free-spin fields directly gets
         * nothing: the Form Request does not accept them, the columns are not
         * mass-assignable, and the job reads the offer rather than the body.
         */
        Queue::fake();

        $this->withHeaders($this->siteHeaders($this->key))
            ->postJson($this->publicBase($this->site) . '/newsletter', [
                'email'                     => 'tampered@example.test',
                'website'                   => '',
                'source_path'               => '/casinos/bitstarz',
                'is_free_spin_offer'        => true,
                'signup_is_free_spin_offer' => true,
                'signup_free_spins_type_id' => $this->hundred->id,
                'special_offer_id'          => $this->spinOffer->id,
            ])
            ->assertStatus(202);

        Queue::assertPushed(ProcessNewsletterSubscription::class, function ($job): bool {
            $job->handle();

            return true;
        });

        $row = $this->subscriber('tampered@example.test');

        $this->assertNull($row->special_offer_id, 'A body must not be able to attach an offer.');
        $this->assertFalse($row->signup_is_free_spin_offer);
        $this->assertNull($row->signup_free_spins_type_id);
    }

    public function test_a_path_naming_an_offer_that_does_not_exist_records_the_path_only(): void
    {
        $this->subscribe('ghost@example.test', '/special-offers/never-existed');

        $row = $this->subscriber('ghost@example.test');

        $this->assertSame('/special-offers/never-existed', $row->source_path);
        $this->assertNull($row->special_offer_id);
        $this->assertFalse($row->signup_is_free_spin_offer);
    }

    public function test_a_deleted_offer_contributes_no_snapshot(): void
    {
        // The page does not exist any more, so there is nothing honest to
        // snapshot from it. The path is still a fact about the request.
        $this->spinOffer->delete();

        $this->subscribe('late@example.test', '/special-offers/welcome-spins');

        $row = $this->subscriber('late@example.test');

        $this->assertSame('/special-offers/welcome-spins', $row->source_path);
        $this->assertNull($row->special_offer_id);
        $this->assertFalse($row->signup_is_free_spin_offer);
    }

    public function test_editing_the_offer_afterwards_does_not_change_the_snapshot(): void
    {
        /*
         * THE WHOLE REASON THE DATA IS COPIED AND NOT JOINED.
         *
         * A join would read "50 free spins" here, retroactively changing what
         * this subscriber was promised — and which promotion they receive.
         */
        $this->subscribe('snapshot@example.test', '/special-offers/welcome-spins');

        $fifty = FreeSpinsType::create(['name' => '50 free spins']);
        $this->spinOffer->forceFill(['free_spins_type_id' => $fifty->id])->save();

        $row = $this->subscriber('snapshot@example.test');

        $this->assertSame($this->hundred->id, $row->signup_free_spins_type_id);
    }

    public function test_unticking_the_offer_afterwards_does_not_change_the_snapshot(): void
    {
        $this->subscribe('snapshot2@example.test', '/special-offers/welcome-spins');

        $this->spinOffer->forceFill([
            'is_free_spin_offer' => false,
            'free_spins_type_id' => null,
        ])->save();

        $row = $this->subscriber('snapshot2@example.test');

        $this->assertTrue($row->signup_is_free_spin_offer);
        $this->assertSame($this->hundred->id, $row->signup_free_spins_type_id);
    }

    public function test_a_repeat_subscription_from_another_offer_re_attributes(): void
    {
        // A fresh opt-in is a fresh attribution — somebody subscribing again
        // from a different offer is saying what interests them NOW.
        $this->subscribe('repeat@example.test', '/special-offers/welcome-spins');
        $this->subscribe('repeat@example.test', '/special-offers/cashback-deal');

        $row = $this->subscriber('repeat@example.test');

        $this->assertSame($this->plainOffer->id, $row->special_offer_id);
        $this->assertFalse($row->signup_is_free_spin_offer);
        $this->assertNull($row->signup_free_spins_type_id);
    }

    public function test_a_repeat_subscription_with_no_page_clears_nothing(): void
    {
        /*
         * "We were not told this time" is not evidence that the earlier answer
         * was wrong. A visitor who subscribed from an offer page in March and
         * again from a cached page in June keeps the March attribution — the
         * same rule recordSignupDevice() follows.
         */
        $this->subscribe('kept@example.test', '/special-offers/welcome-spins');
        $this->subscribe('kept@example.test');

        $row = $this->subscriber('kept@example.test');

        $this->assertSame($this->spinOffer->id, $row->special_offer_id);
        $this->assertTrue($row->signup_is_free_spin_offer);
        $this->assertSame($this->hundred->id, $row->signup_free_spins_type_id);
    }

    public function test_a_repeat_subscription_from_a_plain_page_does_clear_the_offer(): void
    {
        // The mirror of the test above: this time we WERE told where they were,
        // and it was not an offer. That is an answer, not an absence.
        $this->subscribe('moved@example.test', '/special-offers/welcome-spins');
        $this->subscribe('moved@example.test', '/');

        $row = $this->subscriber('moved@example.test');

        $this->assertSame('/', $row->source_path);
        $this->assertNull($row->special_offer_id);
        $this->assertFalse($row->signup_is_free_spin_offer);
    }

    public function test_a_subscription_with_no_page_at_all_still_works(): void
    {
        // An old cached page, JavaScript off, or a direct API call.
        $this->subscribe('nopage@example.test');

        $row = $this->subscriber('nopage@example.test');

        $this->assertNull($row->source_path);
        $this->assertNull($row->special_offer_id);
    }

    public function test_the_query_string_is_not_stored(): void
    {
        /*
         * Tracking parameters are PER VISITOR. Storing them would turn a column
         * about which page into a column holding a different value for every
         * subscriber on the same page, and would file identifiers from
         * third-party ad platforms against an email address.
         */
        $this->subscribe('tracked@example.test', 'https://winpalack.com/special-offers/welcome-spins?utm_source=mail&fbclid=abc#top');

        $row = $this->subscriber('tracked@example.test');

        $this->assertSame('/special-offers/welcome-spins', $row->source_path);
        $this->assertSame($this->spinOffer->id, $row->special_offer_id);
    }

    public function test_the_admin_list_shows_the_offer_and_the_spins(): void
    {
        $this->subscribe('listed@example.test', '/special-offers/welcome-spins');

        $this->actingAsAdmin();

        $row = collect($this->getJson('/api/v1/admin/newsletters')->assertOk()->json('data'))
            ->firstWhere('email', 'listed@example.test');

        $this->assertNotNull($row);
        $this->assertSame('/special-offers/welcome-spins', $row['source_path']);
        $this->assertSame($this->spinOffer->id, $row['special_offer_id']);
        $this->assertSame($this->spinOffer->title, $row['special_offer_title']);
        $this->assertTrue($row['signup_is_free_spin_offer']);
        $this->assertSame('100 free spins', $row['signup_free_spins_type']);
    }

    public function test_a_long_path_is_truncated_rather_than_refused(): void
    {
        // The path is context for a reader. A subscription must never fail over
        // it, and a cut-off path still names the section.
        $long = '/casinos/' . str_repeat('a', 400);

        $this->subscribe('long@example.test', $long);

        $row = $this->subscriber('long@example.test');

        $this->assertSame(SignupSource::MAX_LENGTH, mb_strlen((string) $row->source_path));
    }
}
