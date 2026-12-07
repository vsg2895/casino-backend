<?php

declare(strict_types=1);

namespace Tests\Feature\Perfume;

use App\Models\Site;
use App\Models\Unsubscribe;
use App\Models\User;
use App\Perfume\Mail\PerfumeWelcomeEmail;
use App\Perfume\Models\Subscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Big Glow Day's opt-out, both doors, and the admin section that reports it.
 *
 * Two things are pinned here that nothing else pins:
 *
 *  1. THE ONE-CLICK DOOR IS REAL. The welcome email advertises RFC 8058, and
 *     the URL it advertises has to be something that accepts a POST without a
 *     key. It used to be the storefront PAGE, which answers 405 — the button
 *     Gmail and Apple draw did nothing, and the provider counted the failure
 *     against the sender.
 *  2. THE TWO SETS OF OPT-OUTS NEVER MIX. The shop's live on
 *     `perfume_subscribers`; the casino network's live in `unsubscribes`.
 *     Neither screen may ever show the other's rows.
 */
class PerfumeUnsubscribeTest extends TestCase
{
    use RefreshDatabase;

    private const array HEADERS = ['X-Perfume-Key' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'perfume.api_key'  => 'k',
            'perfume.site_url' => 'https://bigglowday.com',
            'cache.default'    => 'array',
        ]);
    }

    private function subscriber(string $email = 'ani@example.com', bool $active = true): Subscriber
    {
        return Subscriber::create([
            'email'  => $email,
            'name'   => 'Ani',
            'active' => $active,
            'token'  => Subscriber::generateToken(),
        ]);
    }

    /** An opted-out subscriber, left at a known moment. */
    private function optedOut(string $email, string $at = '2026-11-01 09:00:00'): Subscriber
    {
        $s = $this->subscriber($email);
        $s->forceFill(['active' => false, 'unsubscribed_at' => Carbon::parse($at)])->save();

        return $s->refresh();
    }

    // ── The one-click door ──────────────────────────────────────────────────

    public function test_the_email_advertises_a_one_click_url_that_accepts_a_post(): void
    {
        $subscriber = $this->subscriber();
        $headers = (new PerfumeWelcomeEmail($subscriber))->headers();

        $advertised = $headers->text['List-Unsubscribe'] ?? '';

        // The header names the SHOP's domain, not the API host: a message
        // asking someone to trust it must not point elsewhere.
        $this->assertSame(
            '<https://bigglowday.com/api/unsubscribe/' . $subscriber->token . '>',
            $advertised,
        );
        $this->assertSame('List-Unsubscribe=One-Click', $headers->text['List-Unsubscribe-Post'] ?? '');

        // And it is NOT the page the body links to — that one only renders a
        // confirm button and answers 405 to a POST.
        $this->assertStringNotContainsString(
            'https://bigglowday.com/unsubscribe/' . $subscriber->token . '>',
            $advertised,
        );
    }

    public function test_one_click_opts_someone_out_without_any_key(): void
    {
        $subscriber = $this->subscriber();

        // No X-Perfume-Key: a mailbox provider has none and never will.
        $this->postJson('/api/perfume/unsubscribe/' . $subscriber->token)
            ->assertOk()
            ->assertJsonPath('data.unsubscribed', true);

        $subscriber->refresh();
        $this->assertFalse($subscriber->active);
        $this->assertNotNull($subscriber->unsubscribed_at);
    }

    public function test_one_click_says_the_same_for_a_token_that_never_existed(): void
    {
        $this->postJson('/api/perfume/unsubscribe/nonsense')
            ->assertOk()
            ->assertJsonPath('data.unsubscribed', true);
    }

    public function test_a_get_on_the_one_click_url_never_opts_anyone_out(): void
    {
        $subscriber = $this->subscriber();

        // Mail scanners GET every URL in a message. This one must not act.
        $this->get('/api/perfume/unsubscribe/' . $subscriber->token)->assertStatus(405);

        $this->assertTrue($subscriber->refresh()->active);
    }

    public function test_a_retried_one_click_does_not_move_the_date_someone_left(): void
    {
        $subscriber = $this->optedOut('gone@example.com', '2026-11-01 09:00:00');

        $this->postJson('/api/perfume/unsubscribe/' . $subscriber->token)->assertOk();

        // Providers retry. `unsubscribed_at` records when they LEFT.
        $this->assertSame('2026-11-01 09:00:00', $subscriber->refresh()->unsubscribed_at?->toDateTimeString());
    }

    public function test_both_doors_write_the_same_opt_out(): void
    {
        $viaPage = $this->subscriber('page@example.com');
        $viaClick = $this->subscriber('click@example.com');

        $this->postJson('/api/perfume/public/unsubscribe', ['token' => $viaPage->token], self::HEADERS)->assertOk();
        $this->postJson('/api/perfume/unsubscribe/' . $viaClick->token)->assertOk();

        foreach ([$viaPage, $viaClick] as $s) {
            $s->refresh();
            $this->assertFalse($s->active, $s->email . ' should be opted out');
            $this->assertNotNull($s->unsubscribed_at, $s->email . ' should carry a date');
        }
    }

    // ── The admin section ───────────────────────────────────────────────────

    public function test_the_section_lists_only_people_who_left(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->subscriber('still-here@example.com');
        $this->optedOut('gone@example.com');
        // Switched off by hand with no date: never left anything, so not a
        // departure.
        Subscriber::create(['email' => 'never-on@example.com', 'active' => false, 'token' => Subscriber::generateToken()]);

        $emails = $this->getJson('/api/perfume/admin/unsubscribes')->assertOk()->json('data.*.email');

        $this->assertSame(['gone@example.com'], $emails);
    }

    public function test_the_count_matches_the_listing_and_the_search_narrows_both(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->optedOut('ani@example.com');
        $this->optedOut('bela@example.com');
        $this->subscriber('active@example.com');

        $this->getJson('/api/perfume/admin/unsubscribes/count')->assertOk()->assertJsonPath('total', 2);

        $this->getJson('/api/perfume/admin/unsubscribes?search=bela')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'bela@example.com');

        $this->getJson('/api/perfume/admin/unsubscribes/count?search=bela')
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_the_listing_never_carries_a_token(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->optedOut('gone@example.com');

        $this->getJson('/api/perfume/admin/unsubscribes')
            ->assertOk()
            ->assertJsonMissingPath('data.0.token');
    }

    public function test_clearing_an_opt_out_puts_the_address_back_and_keeps_the_subscriber(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $subscriber = $this->optedOut('gone@example.com');

        $this->deleteJson('/api/perfume/admin/unsubscribes/' . $subscriber->id)->assertStatus(204);

        $subscriber->refresh();
        $this->assertTrue($subscriber->active);
        $this->assertNull($subscriber->unsubscribed_at);
        // The row is still there — this clears the OPT-OUT, not the person.
        $this->assertSame(1, Subscriber::count());

        // And it falls out of the section, because it is no longer a departure.
        $this->getJson('/api/perfume/admin/unsubscribes')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_export_carries_the_rows_and_no_token(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $subscriber = $this->optedOut('gone@example.com');

        $response = $this->get('/api/perfume/admin/unsubscribes/export')->assertOk();
        $csv = $response->streamedContent();

        $this->assertStringContainsString('Email address', $csv);
        $this->assertStringContainsString('gone@example.com', $csv);
        $this->assertStringNotContainsString($subscriber->token, $csv);
    }

    public function test_the_section_needs_an_admin(): void
    {
        $this->optedOut('gone@example.com');

        $this->getJson('/api/perfume/admin/unsubscribes')->assertStatus(401);
        $this->getJson('/api/perfume/admin/unsubscribes/count')->assertStatus(401);
    }

    // ── The two sets never mix ──────────────────────────────────────────────

    public function test_the_shop_and_the_casino_network_keep_separate_opt_outs(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $site = Site::factory()->create();
        Unsubscribe::record($site->id, 'casino@example.com', Unsubscribe::TYPE_PROMOTION);
        $this->optedOut('shop@example.com');

        // The shop's section shows only the shop's.
        $this->assertSame(
            ['shop@example.com'],
            $this->getJson('/api/perfume/admin/unsubscribes')->assertOk()->json('data.*.email'),
        );

        // And the network's shows only the network's.
        $this->assertSame(
            ['casino@example.com'],
            $this->getJson('/api/v1/admin/unsubscribes')->assertOk()->json('data.*.email'),
        );

        // Leaving the shop writes nothing to the casino table, and vice versa.
        $this->assertSame(1, Unsubscribe::count());
        $this->assertSame(1, Subscriber::query()->whereNotNull('unsubscribed_at')->count());
    }
}
