<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MailgunReceiver;
use App\Models\MailgunSuppression;
use App\Models\SendgridReceiver;
use App\Models\Site;
use App\Models\UniOne\UniOneReceiver;
use App\Models\Unsubscribe;
use App\Models\WarmupEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

class AdminUnsubscribeTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    public function test_index_lists_opt_outs_with_site(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        Unsubscribe::record($site->id, 'a@example.com', Unsubscribe::TYPE_SUBSCRIPTION);
        Unsubscribe::record($site->id, 'b@example.com', Unsubscribe::TYPE_PROMOTION);

        $this->getJson('/api/v1/admin/unsubscribes')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.site.id', $site->id)
            ->assertJsonStructure(['data' => [['id', 'email', 'type', 'unsubscribed_at']], 'meta' => ['current_page', 'per_page']])
            // Simple-paginated: the screen's total comes from /count.
            ->assertJsonMissingPath('meta.total');

        $this->getJson('/api/v1/admin/unsubscribes/count')->assertOk()->assertExactJson(['total' => 2]);
    }

    public function test_index_filters_by_type_and_site_and_search(): void
    {
        $this->actingAsAdmin();
        [$siteA] = $this->siteWithKey();
        [$siteB] = $this->siteWithKey();
        Unsubscribe::record($siteA->id, 'keep@example.com', Unsubscribe::TYPE_PROMOTION);
        Unsubscribe::record($siteA->id, 'other@example.com', Unsubscribe::TYPE_SUBSCRIPTION);
        Unsubscribe::record($siteB->id, 'elsewhere@example.com', Unsubscribe::TYPE_PROMOTION);

        // Filter by site + type.
        $this->getJson("/api/v1/admin/unsubscribes?site_id={$siteA->id}&type=promotion")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'keep@example.com');

        // Search by email fragment.
        $this->getJson('/api/v1/admin/unsubscribes?search=elsewhere')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'elsewhere@example.com');
    }

    public function test_index_ignores_unknown_type_filter(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        Unsubscribe::record($site->id, 'a@example.com', Unsubscribe::TYPE_SUBSCRIPTION);

        $this->getJson('/api/v1/admin/unsubscribes?type=bogus')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_destroy_clears_the_opt_out(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $row = Unsubscribe::record($site->id, 'a@example.com', Unsubscribe::TYPE_SUBSCRIPTION);

        $this->deleteJson("/api/v1/admin/unsubscribes/{$row->id}")->assertNoContent();

        $this->assertDatabasemissing('unsubscribes', ['id' => $row->id]);
    }

    public function test_export_streams_csv(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        Unsubscribe::record($site->id, 'csv@example.com', Unsubscribe::TYPE_PROMOTION);

        $res = $this->get('/api/v1/admin/unsubscribes/export');
        $res->assertOk();
        $this->assertStringContainsString('text/csv', (string) $res->headers->get('content-type'));
        $this->assertStringContainsString('csv@example.com', $res->streamedContent());
    }

    /**
     * The export names every row's site without querying `sites` per row.
     *
     * The feed is a UNION across five tables, so there is no relation to eager
     * load and `cursor()` has nothing to drop. Sites are read ONCE into a map
     * before streaming begins — which is why the streaming phase issues no
     * `sites` query at all, not merely one per chunk.
     */
    public function test_export_names_sites_without_a_query_per_row(): void
    {
        $this->actingAsAdmin();
        [$siteA] = $this->siteWithKey();
        [$siteB] = $this->siteWithKey();
        foreach (range(1, 6) as $i) {
            Unsubscribe::record(($i % 2 ? $siteA : $siteB)->id, "row{$i}@example.com", Unsubscribe::TYPE_PROMOTION);
        }

        $response = $this->get('/api/v1/admin/unsubscribes/export');
        DB::enableQueryLog();
        $csv = $response->streamedContent();
        $siteQueries = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], 'sites'));

        $this->assertCount(0, $siteQueries);
        $siteByEmail = collect(explode("\n", trim($csv)))->skip(1)
            ->mapWithKeys(fn (string $line) => [str_getcsv($line)[0] => str_getcsv($line)[2]]);
        $this->assertSame($siteA->name, $siteByEmail['row1@example.com']);
        $this->assertSame($siteB->name, $siteByEmail['row2@example.com']);
    }

    /**
     * THE regression this feed was built for.
     *
     * An address that opted out of the warmup list showed "Unsubscribed" on the
     * warmup screen and appeared NOWHERE in the section whose entire job is
     * answering "who opted out?" — because that screen read one of the five
     * stores. An operator reading it concluded nobody had.
     */
    public function test_index_includes_opt_outs_from_every_list_not_just_subscribers(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();

        Unsubscribe::record($site->id, 'subscriber@example.com', Unsubscribe::TYPE_PROMOTION);
        $this->warmupOptOut('seed@example.com');
        MailgunReceiver::create(['email' => 'mg@example.com'])->forceFill(['unsubscribed_at' => now()])->save();
        SendgridReceiver::create(['email' => 'sg@example.com'])->forceFill(['unsubscribed_at' => now()])->save();
        UniOneReceiver::create(['email' => 'uo@example.com'])
            ->forceFill(['status' => UniOneReceiver::STATUS_UNSUBSCRIBED, 'unsubscribed_at' => now()])->save();

        $res = $this->getJson('/api/v1/admin/unsubscribes')->assertOk();

        $this->assertEqualsCanonicalizing(
            ['subscriber@example.com', 'seed@example.com', 'mg@example.com', 'sg@example.com', 'uo@example.com'],
            collect($res->json('data'))->pluck('email')->all(),
        );
        $this->assertEqualsCanonicalizing(
            ['promotion', 'warmup', 'mailgun_receiver', 'sendgrid_receiver', 'unione_receiver'],
            collect($res->json('data'))->pluck('type')->all(),
        );

        $this->getJson('/api/v1/admin/unsubscribes/count')->assertOk()->assertExactJson(['total' => 5]);
    }

    /**
     * A warmup address belongs to no site, but every warmup send records the
     * site whose template it rendered. That — not `config('warmup.site_slug')`
     * — is what the feed attributes the opt-out to, so the answer stays right
     * if the pinned site ever changes.
     */
    public function test_warmup_opt_out_is_attributed_to_the_site_it_was_last_sent_as(): void
    {
        $this->actingAsAdmin();
        [$siteA] = $this->siteWithKey();
        [$siteB] = $this->siteWithKey();

        $warmup = $this->warmupOptOut('seed@example.com');
        $this->warmupSendRecipient($warmup, $siteA);
        $this->warmupSendRecipient($warmup, $siteB);   // the later send wins

        $this->getJson('/api/v1/admin/unsubscribes')
            ->assertOk()
            ->assertJsonPath('data.0.site.id', $siteB->id);

        // And the site filter finds it there, which is the operator's actual
        // route to it: they filter by the site the email was branded as.
        $this->getJson("/api/v1/admin/unsubscribes?site_id={$siteB->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/v1/admin/unsubscribes?site_id={$siteA->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /**
     * A receiver list belongs to a sending credential, not a site. Claiming it
     * is "not this site's" would be as wrong as claiming it is, so a site
     * filter removes those rows rather than guessing.
     */
    public function test_site_filter_excludes_the_receiver_lists(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        Unsubscribe::record($site->id, 'subscriber@example.com', Unsubscribe::TYPE_VERIFY);
        MailgunReceiver::create(['email' => 'mg@example.com'])->forceFill(['unsubscribed_at' => now()])->save();

        $this->getJson("/api/v1/admin/unsubscribes?site_id={$site->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'subscriber@example.com');

        $this->getJson("/api/v1/admin/unsubscribes/count?site_id={$site->id}")
            ->assertOk()
            ->assertExactJson(['total' => 1]);
    }

    public function test_type_filter_selects_one_list_and_the_receivers_group(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        Unsubscribe::record($site->id, 'subscriber@example.com', Unsubscribe::TYPE_PROMOTION);
        $this->warmupOptOut('seed@example.com');
        MailgunReceiver::create(['email' => 'mg@example.com'])->forceFill(['unsubscribed_at' => now()])->save();
        SendgridReceiver::create(['email' => 'sg@example.com'])->forceFill(['unsubscribed_at' => now()])->save();

        $this->getJson('/api/v1/admin/unsubscribes?type=warmup')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'seed@example.com');

        // The alias covers all three credential lists and nothing else.
        $receivers = $this->getJson('/api/v1/admin/unsubscribes?type=receivers')->assertOk();
        $this->assertEqualsCanonicalizing(
            ['mg@example.com', 'sg@example.com'],
            collect($receivers->json('data'))->pluck('email')->all(),
        );

        $this->getJson('/api/v1/admin/unsubscribes?type=promotion')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'subscriber@example.com');
    }

    /** `source:id`, because the id alone belongs to one store and repeats across the others. */
    public function test_destroy_clears_an_opt_out_from_any_store(): void
    {
        $this->actingAsAdmin();
        $warmup = $this->warmupOptOut('seed@example.com');

        $this->deleteJson("/api/v1/admin/unsubscribes/warmup:{$warmup->id}")->assertNoContent();

        $this->assertNull($warmup->fresh()->unsubscribed_at);
    }

    /**
     * A receiver opt-out wrote THREE things; clearing it must undo all three.
     *
     * Clearing only the timestamp would show the address as reinstated in the
     * admin while the shared suppression list quietly kept it out of every
     * send — the operator would be told the opposite of what happens.
     */
    public function test_clearing_a_receiver_opt_out_reactivates_it_and_releases_the_suppression(): void
    {
        $this->actingAsAdmin();
        $receiver = MailgunReceiver::create(['email' => 'mg@example.com']);
        $this->postJson('/api/v1/mailgun-unsubscribe/' . $receiver->unsubscribe_token)->assertOk();

        $this->assertNotNull($receiver->fresh()->unsubscribed_at);
        $this->assertDatabaseHas('mailgun_suppressions', ['email' => 'mg@example.com']);

        $this->deleteJson("/api/v1/admin/unsubscribes/mailgun_receiver:{$receiver->id}")->assertNoContent();

        $fresh = $receiver->fresh();
        $this->assertNull($fresh->unsubscribed_at);
        $this->assertTrue((bool) $fresh->is_active);
        $this->assertDatabaseMissing('mailgun_suppressions', ['email' => 'mg@example.com']);
    }

    /**
     * A bounce or a complaint is a different fact, recorded by the provider.
     * Clearing an unsubscribe must not quietly undo one.
     */
    public function test_clearing_a_receiver_opt_out_leaves_a_bounce_suppression_alone(): void
    {
        $this->actingAsAdmin();
        $receiver = MailgunReceiver::create(['email' => 'mg@example.com']);
        $receiver->forceFill(['unsubscribed_at' => now(), 'is_active' => false])->save();
        MailgunSuppression::suppress('mg@example.com', MailgunSuppression::REASON_BOUNCE, 'hard bounce');

        $this->deleteJson("/api/v1/admin/unsubscribes/mailgun_receiver:{$receiver->id}")->assertNoContent();

        $this->assertDatabaseHas('mailgun_suppressions', [
            'email'  => 'mg@example.com',
            'reason' => MailgunSuppression::REASON_BOUNCE,
        ]);
    }

    /** UniOne gates on `status`, so the status is what has to move back. */
    public function test_clearing_a_unione_opt_out_sets_the_receiver_active(): void
    {
        $this->actingAsAdmin();
        $receiver = UniOneReceiver::create(['email' => 'uo@example.com']);
        $receiver->forceFill([
            'status'          => UniOneReceiver::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now(),
        ])->save();

        $this->deleteJson("/api/v1/admin/unsubscribes/unione_receiver:{$receiver->id}")->assertNoContent();

        $fresh = $receiver->fresh();
        $this->assertNull($fresh->unsubscribed_at);
        $this->assertSame(UniOneReceiver::STATUS_ACTIVE, $fresh->status);
    }

    public function test_bulk_delete_clears_ticked_rows_across_stores(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $row = Unsubscribe::record($site->id, 'subscriber@example.com', Unsubscribe::TYPE_PROMOTION);
        $warmup = $this->warmupOptOut('seed@example.com');
        $keep = $this->warmupOptOut('keep@example.com');

        $this->postJson('/api/v1/admin/unsubscribes/bulk-delete', [
            'keys' => ["subscriber:{$row->id}", "warmup:{$warmup->id}"],
        ])->assertOk()->assertExactJson(['cleared' => 2]);

        $this->assertDatabaseMissing('unsubscribes', ['id' => $row->id]);
        $this->assertNull($warmup->fresh()->unsubscribed_at);
        $this->assertNotNull($keep->fresh()->unsubscribed_at);
    }

    /**
     * "Clear all matching" re-runs the FILTERS rather than trusting a list of
     * keys from the client, so what is cleared is what matches at that moment —
     * and nothing outside the set the operator was shown a count of.
     */
    public function test_bulk_delete_all_clears_only_what_the_filters_match(): void
    {
        $this->actingAsAdmin();
        [$siteA] = $this->siteWithKey();
        [$siteB] = $this->siteWithKey();
        Unsubscribe::record($siteA->id, 'a1@example.com', Unsubscribe::TYPE_PROMOTION);
        Unsubscribe::record($siteA->id, 'a2@example.com', Unsubscribe::TYPE_PROMOTION);
        Unsubscribe::record($siteA->id, 'verify@example.com', Unsubscribe::TYPE_VERIFY);
        Unsubscribe::record($siteB->id, 'b1@example.com', Unsubscribe::TYPE_PROMOTION);
        $warmup = $this->warmupOptOut('seed@example.com');

        $this->postJson('/api/v1/admin/unsubscribes/bulk-delete', [
            'all'     => true,
            'site_id' => $siteA->id,
            'type'    => Unsubscribe::TYPE_PROMOTION,
        ])->assertOk()->assertExactJson(['cleared' => 2]);

        $this->assertDatabaseMissing('unsubscribes', ['email' => 'a1@example.com']);
        $this->assertDatabaseMissing('unsubscribes', ['email' => 'a2@example.com']);
        $this->assertDatabaseHas('unsubscribes', ['email' => 'verify@example.com']);
        $this->assertDatabaseHas('unsubscribes', ['email' => 'b1@example.com']);
        $this->assertNotNull($warmup->fresh()->unsubscribed_at);
    }

    /**
     * Both modes at once is ambiguous in the dangerous direction — `all` would
     * clear far more than was ticked — so it is rejected, never resolved by
     * precedence.
     */
    public function test_bulk_delete_rejects_an_ambiguous_or_empty_request(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $row = Unsubscribe::record($site->id, 'a@example.com', Unsubscribe::TYPE_PROMOTION);

        $this->postJson('/api/v1/admin/unsubscribes/bulk-delete', [
            'all'  => true,
            'keys' => ["subscriber:{$row->id}"],
        ])->assertStatus(422)->assertJsonValidationErrors('all');

        $this->postJson('/api/v1/admin/unsubscribes/bulk-delete', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('keys');

        $this->assertDatabaseHas('unsubscribes', ['id' => $row->id]);
    }

    /** A key naming a store this platform does not have clears nothing. */
    public function test_bulk_delete_ignores_an_unknown_source(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $row = Unsubscribe::record($site->id, 'a@example.com', Unsubscribe::TYPE_PROMOTION);

        $this->postJson('/api/v1/admin/unsubscribes/bulk-delete', [
            'keys' => ['perfume:1', "subscriber:{$row->id}"],
        ])->assertOk()->assertExactJson(['cleared' => 1]);

        $this->assertDatabaseMissing('unsubscribes', ['id' => $row->id]);
    }

    public function test_bulk_delete_requires_auth(): void
    {
        $this->postJson('/api/v1/admin/unsubscribes/bulk-delete', ['keys' => ['subscriber:1']])
            ->assertUnauthorized();
    }

    private function warmupOptOut(string $email): WarmupEmail
    {
        $row = WarmupEmail::create(['email' => $email]);
        $row->forceFill(['unsubscribed_at' => now()])->save();

        return $row;
    }

    /** One recorded warmup delivery, which is what attributes the address to a site. */
    private function warmupSendRecipient(WarmupEmail $warmup, Site $site): void
    {
        $sendId = DB::table('warmup_sends')->insertGetId([
            'site_id'    => $site->id,
            'template'   => 'promotion',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('warmup_send_recipients')->insert([
            'warmup_send_id'  => $sendId,
            'warmup_email_id' => $warmup->id,
            'site_id'         => $site->id,
            'email'           => $warmup->email,
            'template'        => 'promotion',
            'status'          => 'sent',
            'sent_at'         => now(),
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    public function test_endpoints_require_auth(): void
    {
        $this->getJson('/api/v1/admin/unsubscribes')->assertUnauthorized();
    }
}
