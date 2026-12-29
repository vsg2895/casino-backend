<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BonusCategory;
use App\Models\Casino;
use App\Models\Category;
use App\Models\Newsletter;
use App\Models\Site;
use App\Models\SpecialOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

class AdminCatalogTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    // ── Categories ────────────────────────────────────────────────────────

    public function test_admin_can_create_list_and_delete_categories(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/categories', ['name' => 'Free Spins'])
            ->assertCreated()->assertJsonPath('data.name', 'Free Spins')->assertJsonPath('data.slug', 'free-spins');

        $this->getJson('/api/v1/admin/categories')->assertOk()->assertJsonCount(1, 'data');

        $category = Category::firstWhere('slug', 'free-spins');
        $this->deleteJson("/api/v1/admin/categories/{$category->id}")->assertNoContent();
        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
    }

    public function test_category_requires_a_name(): void
    {
        $this->actingAsAdmin();
        $this->postJson('/api/v1/admin/categories', [])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    // ── Special offers ────────────────────────────────────────────────────

    /**
     * The admin's "copy public link" must point at THIS environment.
     *
     * It was hardcoded to https://{domain}, so an operator working locally
     * copied a production URL and opened the live site instead of the change
     * they had just made. Derived from `revalidation_url` now — the origin the
     * backend already knows this site's Next.js app is served from.
     */
    public function test_the_admin_link_origin_follows_the_environment(): void
    {
        $site = \App\Models\Site::factory()->create([
            'slug'             => 'winpalack',
            'domain'           => 'winpalack.com',
            'revalidation_url' => 'http://localhost:3002/api/revalidate',
        ]);

        // Scheme, host and port only — the revalidation path is stripped.
        $this->assertSame('http://localhost:3002', $site->adminLinkBaseUrl());

        // Email links are a SEPARATE concern and must stay on the live domain:
        // a verify link pointing at localhost reaches nobody.
        $this->assertSame('https://winpalack.com', $site->frontendBaseUrl());
    }

    public function test_the_admin_link_origin_falls_back_to_the_live_domain(): void
    {
        $site = \App\Models\Site::factory()->create([
            'domain'           => 'example-site.com',
            'revalidation_url' => null,
        ]);

        // A link that opens the real site is wrong but harmless; a link to a
        // port nobody serves is simply broken. Fall back to the safer one.
        $this->assertSame('https://example-site.com', $site->adminLinkBaseUrl());
    }

    /**
     * The admin DOES get the internal name, and it never touches the address.
     *
     * The pair to
     * PublicCatalogTest::test_the_internal_name_is_absent_from_every_public_payload:
     * one side proves a site cannot see it, this one proves the admin can set
     * it, read it back, and that naming a row is not renaming it.
     */
    public function test_an_offer_carries_an_internal_name_for_the_admin_only(): void
    {
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => '100 Free Spins In Bitstarz Casino',
            'name'      => 'BitStarz — Q1 registration spins',
            'rating'    => 5,
        ])->assertCreated()
            ->assertJsonPath('data.name', 'BitStarz — Q1 registration spins')
            ->json('data.id');

        $slug = SpecialOffer::find($id)->slug;
        // Built from the TITLE, never from the internal name.
        $this->assertSame("{$casino->slug}-100-free-spins-in-bitstarz-casino", $slug);

        $this->getJson("/api/v1/admin/special-offers/{$id}")
            ->assertOk()
            ->assertJsonPath('data.name', 'BitStarz — Q1 registration spins')
            ->assertJsonPath('data.title', '100 Free Spins In Bitstarz Casino');

        // Renaming the label moves neither the title nor the address.
        $this->putJson("/api/v1/admin/special-offers/{$id}", ['name' => 'Something else'])->assertOk();

        $offer = SpecialOffer::find($id);
        $this->assertSame('Something else', $offer->name);
        $this->assertSame('100 Free Spins In Bitstarz Casino', $offer->title);
        $this->assertSame($slug, $offer->slug);
    }

    public function test_a_blank_internal_name_is_stored_as_null(): void
    {
        // So "no name" is one value and the admin's fallback to the title is a
        // single check, rather than "" on some rows and null on others.
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => 'Welcome Offer',
            'name'      => '   ',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        $this->assertNull(SpecialOffer::find($id)->name);

        $this->putJson("/api/v1/admin/special-offers/{$id}", ['name' => 'Named'])->assertOk();
        $this->assertSame('Named', SpecialOffer::find($id)->name);

        $this->putJson("/api/v1/admin/special-offers/{$id}", ['name' => ''])->assertOk();
        $this->assertNull(SpecialOffer::find($id)->name, 'emptying the field clears it');
    }

    /**
     * Renaming an offer LEAVES ITS URL WHERE IT IS.
     *
     * This asserted the opposite for a while: the slug was rebuilt from every
     * new title, with a 301 written behind it. Nothing 404ed, but correcting a
     * typo in a title silently relocated a live, indexed page — so the owner
     * chose the casino's behaviour instead (Dec 2026). The address is still
     * movable on purpose; see the two tests below.
     */
    public function test_renaming_an_offer_leaves_its_url_where_it_is(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $casino = Casino::factory()->create();
        $casino->sites()->attach($site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => '2nd Deposit Bonus (Copy)',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        $original = SpecialOffer::find($id)->slug;
        // The casino leads, " (Copy)" never reaches the URL, and there is no
        // random tail — see SpecialOffer::slugBase().
        $this->assertSame("{$casino->slug}-2nd-deposit-bonus", $original);

        $this->putJson("/api/v1/admin/special-offers/{$id}", ['title' => '3rd Deposit Bonus'])
            ->assertOk()
            ->assertJsonPath('data.title', '3rd Deposit Bonus')
            ->assertJsonPath('data.slug', $original);

        $this->assertSame($original, SpecialOffer::find($id)->slug, 'a rename must not move the link');
        // Nothing moved, so there is nothing to redirect.
        /*
         * COUNTED EXCLUDING THE SEEDED `/forum` ROW.
         *
         * Every site gets a `/forum` → `/reviews` 301 the moment it is
         * created (SiteForumFlagObserver::created) — the rename of the old
         * forum path, applied to new domains as well as to the backfilled
         * ones. It has nothing to do with this test, and counting the whole
         * table made four tests here fail the day that observer landed while
         * the behaviour they describe was still correct.
         *
         * Scoped rather than deleted: the point is "this rename wrote no
         * redirect", and a scoped count says exactly that and keeps saying it
         * if another unrelated row is ever seeded.
         */
        $this->assertSame(0, \App\Models\Redirect::query()->where('source_path', '!=', '/forum')->count());
    }

    public function test_a_second_move_repoints_the_first_redirect(): void
    {
        /*
         * A → B, then B → C, each one an address the admin typed. Without
         * re-pointing, the oldest links still redirect to B, which no longer
         * exists: one hop to a 404, and the failure only appears the second
         * time an offer is moved.
         */
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $casino = Casino::factory()->create();
        $casino->sites()->attach($site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => 'First Name',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        $first = SpecialOffer::find($id)->slug;

        $this->putJson("/api/v1/admin/special-offers/{$id}", ['slug' => 'second-address'])->assertOk();
        $second = SpecialOffer::find($id)->slug;

        $this->putJson("/api/v1/admin/special-offers/{$id}", ['slug' => 'third-address'])->assertOk();
        $third = SpecialOffer::find($id)->slug;

        $this->assertSame('third-address', $third);

        $this->assertDatabaseHas('redirects', [
            'site_id'          => $site->id,
            'source_path'      => "/special-offers/{$first}",
            'destination_path' => "/special-offers/{$third}",
        ]);
        $this->assertDatabaseHas('redirects', [
            'site_id'          => $site->id,
            'source_path'      => "/special-offers/{$second}",
            'destination_path' => "/special-offers/{$third}",
        ]);
        // Nothing redirects away from the address the offer now occupies.
        $this->assertDatabaseMissing('redirects', [
            'site_id'     => $site->id,
            'source_path' => "/special-offers/{$third}",
        ]);
    }

    public function test_an_edit_that_does_not_touch_the_title_leaves_the_url_alone(): void
    {
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => 'Welcome Offer',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        $original = SpecialOffer::find($id)->slug;

        $this->putJson("/api/v1/admin/special-offers/{$id}", ['rating' => 4])->assertOk();

        $this->assertSame($original, SpecialOffer::find($id)->slug);
        $this->assertSame(0, \App\Models\Redirect::query()->where('source_path', '!=', '/forum')->count(), 'no rename, no redirect');
    }

    public function test_a_hand_written_slug_survives_a_rename_in_the_same_save(): void
    {
        // The admin's Link field wins over the title: an address chosen by hand
        // is a decision, not something derived.
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => 'Welcome Offer',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        // Typed with underscores, STORED WITH UNDERSCORES: a hand-written
        // address is a decision, and rewriting its separators silently undid
        // it. The editor's choice survives in full — the casino prefix is not
        // added to a hand-written address either.
        $this->putJson("/api/v1/admin/special-offers/{$id}", [
            'title' => 'Renamed Entirely',
            'slug'  => 'my_chosen_address',
        ])->assertOk()->assertJsonPath('data.slug', 'my_chosen_address');

        $this->assertSame('my_chosen_address', SpecialOffer::find($id)->slug);
    }

    /**
     * The deliberate escape hatch: clearing the slug regenerates it from the
     * current title. That is how an editor moves a URL on purpose — paired
     * with a redirect from the old path — as opposed to by accident.
     */
    public function test_clearing_the_slug_regenerates_it_from_the_current_title(): void
    {
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $offer = SpecialOffer::create([
            'casino_id' => $casino->id,
            'title'     => 'Welcome Offer',
            'rating'    => 5,
        ]);

        $offer->update(['title' => 'Summer Bonus']);
        $offer->slug = '';
        $offer->save();

        $this->assertSame("{$casino->slug}-summer-bonus", $offer->fresh()->slug);
    }

    /**
     * The scenario the escape hatch exists for, start to finish.
     *
     * Duplicate "2nd Deposit Bonus" → " (Copy)" is stripped from the address,
     * so the copy collides with its original and takes `-2`. Rename the copy
     * and the link does NOT follow — it still reads `…-2`, which is correct
     * until someone decides otherwise. Clearing the Link field is that
     * decision: the address is rebuilt from the new title, with a 301 left
     * behind on every site it appears on.
     */
    public function test_clearing_the_link_gives_a_renamed_duplicate_a_matching_address(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $casino = Casino::factory()->create();
        $casino->sites()->attach($site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => '2nd Deposit Bonus',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        $copyId = $this->postJson("/api/v1/admin/special-offers/{$id}/duplicate")
            ->assertCreated()->json('data.id');

        $copySlug = SpecialOffer::find($copyId)->slug;
        $this->assertSame("{$casino->slug}-2nd-deposit-bonus-2", $copySlug);

        // The rename alone leaves the address alone.
        $this->putJson("/api/v1/admin/special-offers/{$copyId}", ['title' => '3rd Deposit Bonus'])->assertOk();
        $this->assertSame($copySlug, SpecialOffer::find($copyId)->slug);

        // Emptying the Link field is what moves it — the admin's "From title".
        $this->putJson("/api/v1/admin/special-offers/{$copyId}", ['slug' => ''])->assertOk();

        $this->assertSame(
            "{$casino->slug}-3rd-deposit-bonus",
            SpecialOffer::find($copyId)->slug,
            'clearing the link must rebuild it from the current title',
        );

        $this->assertDatabaseHas('redirects', [
            'site_id'     => $site->id,
            'source_path' => "/special-offers/{$copySlug}",
        ]);
    }

    /**
     * A CASINO's address is set by hand too — and the old one keeps working.
     *
     * Every address built from the slug moves at once: the detail page, the
     * bonuses page and the `/go` click-out an email's button carries. One rule
     * per path per attached site, because the front end matches a redirect on
     * the whole path and knows nothing about prefixes (see src/proxy.ts).
     */
    public function test_changing_a_casino_slug_leaves_a_redirect_for_every_address_it_had(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $casino = Casino::factory()->create(['slug' => 'old-brand']);
        $casino->sites()->attach($site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $this->putJson("/api/v1/admin/casinos/{$casino->id}", ['slug' => 'new-brand'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'new-brand');

        foreach (['/casinos/old-brand', '/casinos/old-brand/bonuses', '/go/old-brand'] as $from) {
            $this->assertDatabaseHas('redirects', [
                'site_id'          => $site->id,
                'source_path'      => $from,
                'destination_path' => str_replace('old-brand', 'new-brand', $from),
                'status_code'      => 301,
                'active'           => true,
            ]);
        }
    }

    public function test_renaming_a_casino_moves_nothing_and_writes_no_redirect(): void
    {
        // The slug is admin-owned: a new name is a new name, not a new URL.
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $casino = Casino::factory()->create(['name' => 'Old Brand', 'slug' => 'old-brand']);
        $casino->sites()->attach($site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $this->putJson("/api/v1/admin/casinos/{$casino->id}", ['name' => 'Brand New Name'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'old-brand');

        $this->assertSame(0, \App\Models\Redirect::query()->where('source_path', '!=', '/forum')->count(), 'no move, no redirect');
    }

    public function test_a_second_casino_move_repoints_the_first_redirect(): void
    {
        // A → B → C: the oldest links must land on C, not on a B that is gone.
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $casino = Casino::factory()->create(['slug' => 'first-brand']);
        $casino->sites()->attach($site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $this->putJson("/api/v1/admin/casinos/{$casino->id}", ['slug' => 'second-brand'])->assertOk();
        $this->putJson("/api/v1/admin/casinos/{$casino->id}", ['slug' => 'third-brand'])->assertOk();

        $this->assertDatabaseHas('redirects', [
            'site_id'          => $site->id,
            'source_path'      => '/casinos/first-brand',
            'destination_path' => '/casinos/third-brand',
        ]);
        $this->assertDatabaseHas('redirects', [
            'site_id'          => $site->id,
            'source_path'      => '/go/second-brand',
            'destination_path' => '/go/third-brand',
        ]);
        // Nothing redirects away from the address the casino now occupies.
        $this->assertDatabaseMissing('redirects', [
            'site_id'     => $site->id,
            'source_path' => '/casinos/third-brand',
        ]);
    }

    /**
     * The reported bug: an address typed with underscores came back hyphenated.
     *
     * `bitstarz_casino_best_knggev` was normalised through the title
     * generator's slugBase(), which turns every non-alphanumeric run into a
     * hyphen — so the field reverted on every save with nothing on screen to
     * say why. A typed address now keeps its separators.
     */
    public function test_a_typed_link_keeps_its_underscores(): void
    {
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey();
        $casino = Casino::factory()->create();
        $casino->sites()->attach($site->id, ['active' => true, 'affiliate_url' => 'https://example.com/go']);

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => 'Bitstarz Casino Best',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        $generated = SpecialOffer::find($id)->slug;

        $this->putJson("/api/v1/admin/special-offers/{$id}", ['slug' => 'bitstarz_casino_best_knggev'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'bitstarz_casino_best_knggev');

        $this->assertSame('bitstarz_casino_best_knggev', SpecialOffer::find($id)->slug);

        // It survives a save that does not mention the address at all.
        $this->putJson("/api/v1/admin/special-offers/{$id}", ['rating' => 4])->assertOk();
        $this->assertSame('bitstarz_casino_best_knggev', SpecialOffer::find($id)->slug);

        // And the old address still answers.
        $this->assertDatabaseHas('redirects', [
            'site_id'          => $site->id,
            'source_path'      => "/special-offers/{$generated}",
            'destination_path' => '/special-offers/bitstarz_casino_best_knggev',
        ]);
    }

    /**
     * What normalisation still does to a typed address.
     *
     * Separators are the editor's; everything else has to end up a usable URL.
     */
    public function test_a_typed_link_is_still_made_url_safe(): void
    {
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => 'Welcome Offer',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        $cases = [
            '  Mixed Case Spaces  ' => 'mixed-case-spaces',
            'keeps_both-kinds'      => 'keeps_both-kinds',
            '__trimmed__'           => 'trimmed',
            'dropped!!chars'        => 'dropped-chars',
        ];

        foreach ($cases as $typed => $stored) {
            $this->putJson("/api/v1/admin/special-offers/{$id}", ['slug' => $typed])
                ->assertOk()
                ->assertJsonPath('data.slug', $stored);
        }
    }

    public function test_an_editor_can_set_the_slug_and_free_text_is_normalised(): void
    {
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $id = $this->postJson('/api/v1/admin/special-offers', [
            'casino_id' => $casino->id,
            'title'     => 'Welcome Offer',
            'rating'    => 5,
        ])->assertCreated()->json('data.id');

        // Typed as words: the request normalises it exactly as the generator
        // would, so a hand-written address and a generated one look alike.
        $this->putJson("/api/v1/admin/special-offers/{$id}", ['slug' => '3rd Deposit Bonus!'])
            ->assertOk()
            ->assertJsonPath('data.slug', '3rd-deposit-bonus');

        $this->assertSame('3rd-deposit-bonus', SpecialOffer::find($id)->slug);
    }

    public function test_an_address_another_offer_already_owns_is_refused(): void
    {
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $taken = SpecialOffer::create(['casino_id' => $casino->id, 'title' => 'Taken', 'rating' => 5]);
        $mine  = SpecialOffer::create(['casino_id' => $casino->id, 'title' => 'Mine', 'rating' => 5]);

        $this->putJson("/api/v1/admin/special-offers/{$mine->id}", ['slug' => $taken->slug])
            ->assertStatus(422)
            ->assertJsonValidationErrors('slug');

        // And its own address is not a collision with itself.
        $this->putJson("/api/v1/admin/special-offers/{$mine->id}", ['slug' => $mine->slug])->assertOk();
    }

    /**
     * Two offers with the SAME title on the same casino.
     *
     * The first takes the clean address; only the second is suffixed, and with
     * a readable `-2` rather than six random letters. The old scheme appended
     * a random tail to EVERY slug, collision or not, which is what put
     * `welcome_bonus_uubsjs` in front of visitors.
     */
    public function test_special_offer_slug_is_suffixed_only_when_it_collides(): void
    {
        $this->actingAsAdmin();
        $casino = Casino::factory()->create();

        $make = fn () => SpecialOffer::find(
            $this->postJson('/api/v1/admin/special-offers', [
                'casino_id' => $casino->id,
                'title'     => 'Welcome Bonus',
                'rating'    => 5,
            ])->assertCreated()->json('data.id')
        )->slug;

        $slugA = $make();
        $slugB = $make();

        // The first is clean — no suffix at all.
        $this->assertSame("{$casino->slug}-welcome-bonus", $slugA);
        // The second, and only the second, is numbered.
        $this->assertSame("{$casino->slug}-welcome-bonus-2", $slugB);
        $this->assertNotSame($slugA, $slugB);
    }

    public function test_admin_can_duplicate_a_special_offer(): void
    {
        $this->actingAsAdmin();
        $offer = SpecialOffer::factory()->create(['casino_id' => Casino::factory()->create()->id, 'title' => 'Original']);

        $response = $this->postJson("/api/v1/admin/special-offers/{$offer->id}/duplicate")->assertCreated();

        $copyId = $response->json('data.id');
        $this->assertNotSame($offer->id, $copyId);
        $this->assertStringContainsString('Copy', (string) $response->json('data.title'));
        $this->assertNotSame($offer->slug, SpecialOffer::find($copyId)->slug);
        $this->assertSame($offer->casino_id, SpecialOffer::find($copyId)->casino_id);
    }

    public function test_special_offer_requires_an_existing_casino(): void
    {
        $this->actingAsAdmin();
        $this->postJson('/api/v1/admin/special-offers', ['casino_id' => 99999, 'title' => 'X'])
            ->assertStatus(422)->assertJsonValidationErrors('casino_id');
    }

    // ── Newsletter (admin) ────────────────────────────────────────────────

    public function test_admin_can_create_and_list_newsletter_subscribers(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();

        $this->postJson('/api/v1/admin/newsletters', ['site_id' => $site->id, 'email' => 'a@example.test'])
            ->assertCreated();

        $this->getJson('/api/v1/admin/newsletters')->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('newsletters', ['site_id' => $site->id, 'email' => 'a@example.test']);
    }

    public function test_admin_can_export_newsletters_as_csv(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        Newsletter::create(['site_id' => $site->id, 'email' => 'export@example.test']);

        $response = $this->get('/api/v1/admin/newsletters/export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('export@example.test', $response->streamedContent());
    }

    public function test_admin_can_soft_delete_a_single_subscriber(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        $n = Newsletter::create(['site_id' => $site->id, 'email' => 'del@example.test']);

        $this->deleteJson("/api/v1/admin/newsletters/{$n->id}")->assertNoContent();

        $this->assertSoftDeleted('newsletters', ['id' => $n->id]);
        // Soft-deleted rows disappear from the admin list.
        $this->getJson('/api/v1/admin/newsletters')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_admin_can_bulk_soft_delete_selected_subscribers(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        $a = Newsletter::create(['site_id' => $site->id, 'email' => 'a@example.test']);
        $b = Newsletter::create(['site_id' => $site->id, 'email' => 'b@example.test']);
        $c = Newsletter::create(['site_id' => $site->id, 'email' => 'c@example.test']);

        $this->postJson('/api/v1/admin/newsletters/bulk-delete', ['ids' => [$a->id, $b->id]])
            ->assertOk()->assertJsonPath('deleted', 2);

        $this->assertSoftDeleted('newsletters', ['id' => $a->id]);
        $this->assertSoftDeleted('newsletters', ['id' => $b->id]);
        $this->assertNotSoftDeleted('newsletters', ['id' => $c->id]);
    }

    public function test_bulk_delete_requires_ids(): void
    {
        $this->actingAsAdmin();
        $this->postJson('/api/v1/admin/newsletters/bulk-delete', ['ids' => []])
            ->assertStatus(422)->assertJsonValidationErrors('ids');
    }

    public function test_admin_can_delete_all_subscribers_for_one_site_only(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        $other = Site::factory()->create();
        Newsletter::create(['site_id' => $site->id, 'email' => 'x@example.test']);
        Newsletter::create(['site_id' => $site->id, 'email' => 'y@example.test']);
        $kept = Newsletter::create(['site_id' => $other->id, 'email' => 'z@example.test']);

        $this->postJson('/api/v1/admin/newsletters/delete-all', ['site_id' => $site->id])
            ->assertOk()->assertJsonPath('deleted', 2);

        $this->assertSame(0, Newsletter::where('site_id', $site->id)->count());
        $this->assertNotSoftDeleted('newsletters', ['id' => $kept->id]);
    }

    public function test_trashed_index_lists_only_soft_deleted_subscribers(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        Newsletter::create(['site_id' => $site->id, 'email' => 'active@example.test']);
        $trashed = Newsletter::create(['site_id' => $site->id, 'email' => 'trashed@example.test']);
        $trashed->delete();

        $res = $this->getJson('/api/v1/admin/newsletters?trashed=1')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame('trashed@example.test', $res->json('data.0.email'));
        $this->assertNotNull($res->json('data.0.deleted_at'));
    }

    public function test_admin_can_restore_a_single_subscriber(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        $n = Newsletter::create(['site_id' => $site->id, 'email' => 'r@example.test']);
        $n->delete();

        $this->postJson("/api/v1/admin/newsletters/{$n->id}/restore")
            ->assertOk()->assertJsonPath('data.email', 'r@example.test');

        $this->assertNotSoftDeleted('newsletters', ['id' => $n->id]);
    }

    public function test_admin_can_bulk_restore_subscribers(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        $a = Newsletter::create(['site_id' => $site->id, 'email' => 'a@example.test']);
        $b = Newsletter::create(['site_id' => $site->id, 'email' => 'b@example.test']);
        $a->delete();
        $b->delete();

        $this->postJson('/api/v1/admin/newsletters/restore', ['ids' => [$a->id, $b->id]])
            ->assertOk()->assertJsonPath('restored', 2);

        $this->assertNotSoftDeleted('newsletters', ['id' => $a->id]);
        $this->assertNotSoftDeleted('newsletters', ['id' => $b->id]);
    }

    public function test_admin_can_permanently_delete_a_trashed_subscriber(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        $n = Newsletter::create(['site_id' => $site->id, 'email' => 'gone@example.test']);
        $n->delete();

        $this->deleteJson("/api/v1/admin/newsletters/{$n->id}/force")->assertNoContent();
        $this->assertDatabaseMissing('newsletters', ['id' => $n->id]);
    }

    public function test_admin_can_bulk_permanently_delete_trashed_subscribers(): void
    {
        $this->actingAsAdmin();
        $site = Site::factory()->create();
        $a = Newsletter::create(['site_id' => $site->id, 'email' => 'a@example.test']);
        $b = Newsletter::create(['site_id' => $site->id, 'email' => 'b@example.test']);
        $a->delete();
        $b->delete();

        $this->postJson('/api/v1/admin/newsletters/force-delete', ['ids' => [$a->id, $b->id]])
            ->assertOk()->assertJsonPath('deleted', 2);

        $this->assertDatabaseMissing('newsletters', ['id' => $a->id]);
        $this->assertDatabaseMissing('newsletters', ['id' => $b->id]);
    }

    // ── Bonus categories: the link is the admin's ─────────────────────────

    public function test_a_new_bonus_category_mints_its_link_from_its_name(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/bonus-categories', ['name' => 'No Deposit Offers'])
            ->assertCreated()
            ->assertJsonPath('data.slug', 'no-deposit-offers');
    }

    public function test_a_hand_typed_bonus_category_link_keeps_its_underscores(): void
    {
        // An address an editor types is a decision. Rewriting its separators
        // silently undoes it — the bug this whole contract exists to prevent.
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/bonus-categories', [
            'name' => 'No Deposit Offers',
            'slug' => 'no_deposit_offers',
        ])->assertCreated()->assertJsonPath('data.slug', 'no_deposit_offers');
    }

    public function test_a_typed_bonus_category_link_is_still_made_url_safe(): void
    {
        $this->actingAsAdmin();
        $category = BonusCategory::create(['name' => 'Cashback']);

        $this->putJson("/api/v1/admin/bonus-categories/{$category->id}", ['slug' => '  25% Cashback & More  '])
            ->assertOk()
            ->assertJsonPath('data.slug', '25-percent-cashback-and-more');
    }

    public function test_renaming_a_bonus_category_leaves_its_link_where_it_is(): void
    {
        // A rename is a rename, not a new address: /bonuses/<slug> is indexed,
        // in every site's Bonus menu and in sent email.
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey(['bonus_enabled' => true]);
        $category = BonusCategory::create(['name' => 'No Deposit Offers']);

        $this->putJson("/api/v1/admin/bonus-categories/{$category->id}", ['name' => 'Completely Different'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'no-deposit-offers');

        $this->assertSame(0, \App\Models\Redirect::query()->where('source_path', '!=', '/forum')->count(), 'no move, no redirect');
        $this->assertNotNull($site);
    }

    public function test_changing_a_bonus_category_link_leaves_a_301_on_every_bonus_site(): void
    {
        $this->actingAsAdmin();
        [$onSite] = $this->siteWithKey(['bonus_enabled' => true]);
        [$offSite] = $this->siteWithKey(['bonus_enabled' => false]);
        $category = BonusCategory::create(['name' => 'Cashback']);

        $this->putJson("/api/v1/admin/bonus-categories/{$category->id}", ['slug' => 'money_back'])
            ->assertOk()
            ->assertJsonPath('data.slug', 'money_back');

        $this->assertDatabaseHas('redirects', [
            'site_id'          => $onSite->id,
            'source_path'      => '/bonuses/cashback',
            'destination_path' => '/bonuses/money_back',
            'status_code'      => 301,
            'active'           => true,
        ]);

        // A site that does not publish the Bonus area never served the old
        // address, so it gets no rule.
        // Scoped past the seeded `/forum` row — see the note above. What is
        // being asserted is that no BONUS redirect was written for a site that
        // never served the old bonus path.
        $this->assertDatabaseMissing('redirects', ['site_id' => $offSite->id, 'source_path' => '/bonuses/cashback']);
    }

    public function test_a_second_bonus_category_move_repoints_the_first_redirect(): void
    {
        // A → B → C: the oldest links must land on C, not on a B that is gone.
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey(['bonus_enabled' => true]);
        $category = BonusCategory::create(['name' => 'Cashback']);

        $this->putJson("/api/v1/admin/bonus-categories/{$category->id}", ['slug' => 'money-back'])->assertOk();
        $this->putJson("/api/v1/admin/bonus-categories/{$category->id}", ['slug' => 'cash-back'])->assertOk();

        $this->assertDatabaseHas('redirects', [
            'site_id'          => $site->id,
            'source_path'      => '/bonuses/cashback',
            'destination_path' => '/bonuses/cash-back',
        ]);
        $this->assertDatabaseHas('redirects', [
            'site_id'          => $site->id,
            'source_path'      => '/bonuses/money-back',
            'destination_path' => '/bonuses/cash-back',
        ]);
    }

    public function test_clearing_a_bonus_category_link_rebuilds_it_from_the_name(): void
    {
        // What the admin's "Build the link from the name" checkbox posts.
        $this->actingAsAdmin();
        [$site] = $this->siteWithKey(['bonus_enabled' => true]);
        $category = BonusCategory::create(['name' => 'Cashback', 'slug' => 'something_typed']);

        $this->putJson("/api/v1/admin/bonus-categories/{$category->id}", [
            'name' => 'Weekly Cashback',
            'slug' => '',
        ])->assertOk()->assertJsonPath('data.slug', 'weekly-cashback');

        $this->assertDatabaseHas('redirects', [
            'site_id'          => $site->id,
            'source_path'      => '/bonuses/something_typed',
            'destination_path' => '/bonuses/weekly-cashback',
            'status_code'      => 301,
        ]);
    }

    public function test_two_bonus_categories_cannot_share_a_link(): void
    {
        $this->actingAsAdmin();
        BonusCategory::create(['name' => 'Cashback']);
        $other = BonusCategory::create(['name' => 'Free Spins']);

        $this->putJson("/api/v1/admin/bonus-categories/{$other->id}", ['slug' => 'cashback'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('slug');
    }
}
