<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessNewsletterSubscription;
use App\Models\ForumUser;
use App\Models\Newsletter;
use App\Services\VisitorIpResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * WHERE a signup came from.
 *
 * The property worth pinning hardest is not "a country gets stored" — it is
 * that the address is BELIEVED ONLY FROM A TRUSTED CONNECTION. `X-Visitor-IP`
 * and `X-Visitor-Country` are headers anyone can send; a test that only
 * checked the happy path would pass while every visitor could choose their own
 * recorded country, which is the exact forgery config/proxies.php exists to
 * close.
 *
 * The second property is the one that made this feature necessary at all: both
 * the subscribe and the forum-register endpoints are called by the site's own
 * Next.js server, through Cloudflare, so the address Laravel SEES is ours. A
 * row filed under it must say so rather than name a datacentre as a person's
 * country — hence the `…ip_source` column, asserted here beside the address.
 */
class SignupOriginTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    /** A site's own report wins over every other claim in the chain. */
    public function test_the_sites_own_report_wins_and_is_labelled_as_such(): void
    {
        $request = Request::create('/api/v1/public/sites/x/newsletter', 'POST');
        $request->server->set('REMOTE_ADDR', '127.0.0.1');
        $request->headers->set('X-Visitor-IP', '203.0.113.42');
        $request->headers->set('CF-Connecting-IP', '198.51.100.9');

        $origin = app(VisitorIpResolver::class)->resolveOrigin($request);

        $this->assertSame('203.0.113.42', $origin['ip']);
        $this->assertSame('site_reported', $origin['source']);
    }

    /**
     * The country the SITE states beats the one Cloudflare states at this hop.
     *
     * `CF-IPCountry` on a request from a site's server describes that server,
     * because Cloudflare re-states every CF-* header for whoever called it. A
     * stated `X-Visitor-Country` is the visitor's own, so it has to win — and
     * `XX` (Cloudflare for "could not place") must NOT fall back to the CF
     * header, or a request with no usable country acquires the datacentre's.
     */
    public function test_the_stated_country_wins_over_the_hops_own(): void
    {
        $request = Request::create('/x', 'POST');
        $request->server->set('REMOTE_ADDR', '127.0.0.1');
        $request->headers->set('X-Visitor-Country', 'de');
        $request->headers->set('CF-IPCountry', 'SG');

        $this->assertSame('DE', app(VisitorIpResolver::class)->resolveOrigin($request)['country_hint']);

        $unplaceable = Request::create('/x', 'POST');
        $unplaceable->server->set('REMOTE_ADDR', '127.0.0.1');
        $unplaceable->headers->set('X-Visitor-Country', 'XX');
        $unplaceable->headers->set('CF-IPCountry', 'SG');

        $this->assertNull(app(VisitorIpResolver::class)->resolveOrigin($unplaceable)['country_hint']);
    }

    /**
     * A DIRECT caller cannot choose its own recorded address.
     *
     * The connection does not come from one of our proxies, so every claim in
     * it is ignored and the unforgeable transport peer is what gets recorded —
     * labelled `remote_addr`, which is what tells the admin the country beside
     * it is not a person's.
     */
    public function test_a_forged_header_from_an_untrusted_connection_is_ignored(): void
    {
        $request = Request::create('/x', 'POST');
        $request->server->set('REMOTE_ADDR', '198.51.100.9');
        $request->headers->set('X-Visitor-IP', '203.0.113.42');
        $request->headers->set('X-Visitor-Country', 'DE');

        $origin = app(VisitorIpResolver::class)->resolveOrigin($request);

        $this->assertSame('198.51.100.9', $origin['ip']);
        $this->assertSame('remote_addr', $origin['source']);
        $this->assertNull($origin['country_hint']);
    }

    /** The subscribe endpoint carries the origin into the job. */
    public function test_subscribing_carries_the_origin_into_the_queued_job(): void
    {
        Bus::fake();
        [$site, $key] = $this->siteWithKey();

        $this->withHeaders($this->siteHeaders($key) + [
            'X-Visitor-IP'      => '203.0.113.42',
            'X-Visitor-Country' => 'DE',
        ])->postJson($this->publicBase($site) . '/newsletter', ['email' => 'located@example.test'])
            ->assertAccepted();

        Bus::assertDispatched(
            ProcessNewsletterSubscription::class,
            fn (ProcessNewsletterSubscription $job): bool => $job->signupIp === '203.0.113.42'
                && $job->signupIpSource === 'site_reported'
                && $job->signupCountryHint === 'DE',
        );
    }

    /**
     * And the job writes it, with the free country already in place.
     *
     * The country hint matters on its own: it is the ONLY geography there is
     * until the lookup job runs, and the only geography there is at all when
     * no paid provider is configured — which is the state of every environment
     * without an IPINFO_TOKEN.
     */
    public function test_processing_a_subscription_stores_the_origin(): void
    {
        Queue::fake();
        [$site] = $this->siteWithKey();

        (new ProcessNewsletterSubscription(
            siteId: $site->id,
            email: 'located@example.test',
            signupIp: '203.0.113.42',
            signupIpSource: 'site_reported',
            signupCountryHint: 'DE',
        ))->handle();

        $this->assertDatabaseHas('newsletters', [
            'site_id'      => $site->id,
            'email'        => 'located@example.test',
            'ip_address'   => '203.0.113.42',
            'ip_source'    => 'site_reported',
            'country_code' => 'DE',
        ]);

        // Not resolved yet — the stamp is what stops a retry re-buying the
        // lookup, so it must still be open after a signup.
        $subscriber = Newsletter::where('email', 'located@example.test')->sole();
        $this->assertNull($subscriber->geo_resolved_at);
        $this->assertFalse($subscriber->signupGeoAttempted());
    }

    /** A re-subscribe from somewhere else re-files the subscriber. */
    public function test_a_later_subscribe_from_a_new_address_clears_the_old_verdict(): void
    {
        Queue::fake();
        [$site] = $this->siteWithKey();

        $subscriber = Newsletter::create(['site_id' => $site->id, 'email' => 'moved@example.test']);
        $subscriber->recordSignupOrigin('203.0.113.42', 'site_reported', 'DE');
        $subscriber->applySignupGeo([
            'country_code' => 'DE', 'country' => 'Germany', 'region' => 'Berlin', 'city' => 'Berlin',
        ]);

        (new ProcessNewsletterSubscription(
            siteId: $site->id,
            email: 'moved@example.test',
            signupIp: '203.0.113.77',
            signupIpSource: 'site_reported',
            signupCountryHint: 'FR',
        ))->handle();

        $subscriber->refresh();

        $this->assertSame('203.0.113.77', $subscriber->ip_address);
        // The whole previous verdict is gone, not just the parts the new hint
        // happens to cover: Berlin against a French address would be worse
        // than no city at all, because nothing on the row says which half is
        // stale.
        $this->assertSame('FR', $subscriber->country_code);
        $this->assertNull($subscriber->country);
        $this->assertNull($subscriber->city);
        $this->assertNull($subscriber->geo_resolved_at);
    }

    /** The same subscribe twice buys one lookup, not two. */
    public function test_resubmitting_from_the_same_address_changes_nothing(): void
    {
        [$site] = $this->siteWithKey();

        $subscriber = Newsletter::create(['site_id' => $site->id, 'email' => 'twice@example.test']);

        $this->assertTrue($subscriber->recordSignupOrigin('203.0.113.42', 'site_reported', 'DE'));
        $this->assertFalse($subscriber->recordSignupOrigin('203.0.113.42', 'site_reported', 'DE'));
    }

    /** Registering records where the member was, not where our server is. */
    public function test_registering_records_the_members_own_address(): void
    {
        Queue::fake();
        [$site, $key] = $this->siteWithKey(['forum_enabled' => true]);

        $this->withHeaders($this->siteHeaders($key) + [
            'X-Visitor-IP'      => '203.0.113.42',
            'X-Visitor-Country' => 'NL',
        ])->postJson($this->publicBase($site) . '/forum/members/register', [
            'display_name' => 'New Member',
            'email' => 'new@example.test',
            'password' => 'Correct-Horse-9!battery',
            'password_confirmation' => 'Correct-Horse-9!battery',
            'website' => '',
        ])->assertCreated();

        $member = ForumUser::where('email', 'new@example.test')->sole();

        // Read back through the model, because the column is varbinary(16).
        $this->assertSame('203.0.113.42', $member->registrationIpText());
        $this->assertSame('site_reported', $member->registration_ip_source);
        $this->assertSame('NL', $member->registration_country_code);
    }

    /** An IPv6 registration survives the pack / unpack round trip. */
    public function test_an_ipv6_registration_round_trips(): void
    {
        Queue::fake();
        [$site] = $this->siteWithKey(['forum_enabled' => true]);

        $member = ForumUser::create([
            'site_id' => $site->id,
            'display_name' => 'Six',
            'email' => 'six@example.test',
            'password' => 'Correct-Horse-9!battery',
        ]);

        $member->recordRegistrationOrigin('2001:db8::1', 'site_reported', 'NL');

        $this->assertSame('2001:db8::1', $member->fresh()->registrationIpText());
    }

    /**
     * An address with nothing behind it is not presented as the person's.
     *
     * `remote_addr` is the fallback the resolver returns when no claim was
     * made, and on these endpoints that is our own infrastructure. The row
     * still stores it — hiding it would make a site that stopped forwarding
     * the header look exactly like a site with no signups — but the source
     * column is what keeps the admin from reading it as a subscriber.
     */
    public function test_an_unattributed_address_is_stored_and_labelled(): void
    {
        Queue::fake();
        [$site] = $this->siteWithKey();

        (new ProcessNewsletterSubscription(
            siteId: $site->id,
            email: 'ours@example.test',
            signupIp: '198.51.100.9',
            signupIpSource: 'remote_addr',
            signupCountryHint: null,
        ))->handle();

        $this->assertDatabaseHas('newsletters', [
            'email'        => 'ours@example.test',
            'ip_address'   => '198.51.100.9',
            'ip_source'    => 'remote_addr',
            'country_code' => null,
        ]);
    }

    /** An imported or legacy subscriber keeps an empty origin, not a guess. */
    public function test_a_subscription_with_no_observed_address_records_nothing(): void
    {
        Queue::fake();
        [$site] = $this->siteWithKey();

        (new ProcessNewsletterSubscription($site->id, 'blank@example.test'))->handle();

        $this->assertDatabaseHas('newsletters', [
            'email'      => 'blank@example.test',
            'ip_address' => null,
            'ip_source'  => null,
        ]);
    }

    /** The backfill never re-resolves a row that already has a verdict. */
    public function test_only_rows_without_a_verdict_are_awaiting_geo(): void
    {
        [$site] = $this->siteWithKey();

        $pending = Newsletter::create(['site_id' => $site->id, 'email' => 'pending@example.test']);
        $pending->recordSignupOrigin('203.0.113.42', 'site_reported', 'DE');

        $resolved = Newsletter::create(['site_id' => $site->id, 'email' => 'resolved@example.test']);
        $resolved->recordSignupOrigin('203.0.113.43', 'site_reported', 'DE');
        $resolved->applySignupGeo(null);

        Newsletter::create(['site_id' => $site->id, 'email' => 'addressless@example.test']);

        $this->assertSame(
            ['pending@example.test'],
            Newsletter::awaitingSignupGeo()->pluck('email')->all(),
        );
    }
}
