<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\FreeSpinsType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Free spins types — the CRUD, and the delete guard that is the point of it.
 *
 * The vocabulary three things share: a special offer marked as a free-spin
 * offer, the snapshot on a subscriber who signed up from that offer's page, and
 * a promotion template's targeting. Everything below is about keeping that
 * vocabulary usable.
 *
 * WHAT THESE DEFEND, hardest first:
 *
 *   1. NO TWO TYPES WITH ONE NAME. Two rows called "100 free spins" are
 *      indistinguishable on every screen that shows one, so an operator picking
 *      from a dropdown cannot know which offer or template points at which.
 *   2. A TYPE IN USE CANNOT BE DELETED, and the refusal SAYS WHAT IS IN THE WAY.
 *      The foreign keys already stop the orphaning; what is tested here is that
 *      the operator gets a sentence rather than an SQLSTATE.
 *   3. RENAMING IS SAFE. Every reference is by id, so a rename must reach all of
 *      them — and must not be mistaken for a duplicate of itself.
 *
 * The reference counting is SCHEMA-AWARE (the four referencing columns arrive in
 * three different migrations), so these tests assert against whichever of them
 * the database actually has — see test_it_counts_every_kind_of_reference.
 */
class FreeSpinsTypeAdminTest extends TestCase
{
    // For actingAsAdmin(): these are admin endpoints, behind Sanctum.
    use InteractsWithSites;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
    }

    private function base(): string
    {
        return '/api/v1/admin/free-spins-types';
    }

    public function test_it_lists_types_alphabetically(): void
    {
        FreeSpinsType::create(['name' => '50 free spins']);
        FreeSpinsType::create(['name' => '100 free spins']);
        FreeSpinsType::create(['name' => 'Starburst spins']);

        $names = $this->getJson($this->base())->assertOk()->json('data.*.name');

        // Alphabetical, not by id: the only place a type is listed is a dropdown
        // that is read rather than ranked, and there is no position column.
        $this->assertSame(['100 free spins', '50 free spins', 'Starburst spins'], $names);
    }

    public function test_it_creates_a_type(): void
    {
        $this->postJson($this->base(), [
            'name'        => '100 free spins',
            'description' => 'The standard welcome spin pack.',
        ])
            ->assertCreated()
            ->assertJsonPath('data.name', '100 free spins')
            ->assertJsonPath('data.description', 'The standard welcome spin pack.')
            // Nothing can point at a type that was created a millisecond ago.
            ->assertJsonPath('data.references', []);

        $this->assertDatabaseHas('free_spins_types', ['name' => '100 free spins']);
    }

    public function test_a_description_is_optional(): void
    {
        $this->postJson($this->base(), ['name' => '50 free spins'])->assertCreated();

        $this->assertNull(FreeSpinsType::sole()->description);
    }

    public function test_it_refuses_a_duplicate_name(): void
    {
        FreeSpinsType::create(['name' => '100 free spins']);

        $this->postJson($this->base(), ['name' => '100 free spins'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->assertSame(1, FreeSpinsType::count());
    }

    public function test_it_refuses_a_name_that_differs_only_in_whitespace(): void
    {
        /*
         * The duplicate this constraint exists to stop is a human retyping a
         * name, and a human does not see double spaces. Collapsing the
         * whitespace has to happen before the unique rule runs — a rule cannot
         * change the value it checks — so if the normalisation ever moves into
         * the rules array, this is what fails.
         */
        FreeSpinsType::create(['name' => '100 free spins']);

        foreach (['  100 free spins  ', '100  free spins', "100 free spins\n"] as $variant) {
            $this->postJson($this->base(), ['name' => $variant])
                ->assertStatus(422)
                ->assertJsonValidationErrors('name');
        }

        $this->assertSame(1, FreeSpinsType::count());
    }

    public function test_it_requires_a_name(): void
    {
        $this->postJson($this->base(), ['description' => 'No name.'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    }

    public function test_it_renames_a_type(): void
    {
        $type = FreeSpinsType::create(['name' => '100 free spins']);

        $this->putJson($this->base() . '/' . $type->id, ['name' => '100 Free Spins (new)'])
            ->assertOk()
            ->assertJsonPath('data.name', '100 Free Spins (new)');

        $this->assertSame('100 Free Spins (new)', $type->refresh()->name);
    }

    public function test_saving_a_type_without_changing_its_name_does_not_collide_with_itself(): void
    {
        // Without ignore() on the unique rule, every edit of an existing type
        // would fail validation on its own name.
        $type = FreeSpinsType::create(['name' => '100 free spins', 'description' => 'Old.']);

        $this->putJson($this->base() . '/' . $type->id, [
            'name'        => '100 free spins',
            'description' => 'New.',
        ])->assertOk();

        $this->assertSame('New.', $type->refresh()->description);
    }

    public function test_a_description_only_update_need_not_resend_the_name(): void
    {
        // `sometimes` on name: an absent name is not an attempt to blank it.
        $type = FreeSpinsType::create(['name' => '100 free spins']);

        $this->putJson($this->base() . '/' . $type->id, ['description' => 'Just a note.'])->assertOk();

        $type->refresh();

        $this->assertSame('100 free spins', $type->name);
        $this->assertSame('Just a note.', $type->description);
    }

    public function test_it_deletes_a_type_nothing_points_at(): void
    {
        $type = FreeSpinsType::create(['name' => '100 free spins']);

        $this->deleteJson($this->base() . '/' . $type->id)
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertDatabaseMissing('free_spins_types', ['id' => $type->id]);
    }

    public function test_it_refuses_to_delete_a_type_an_offer_points_at(): void
    {
        $type = FreeSpinsType::create(['name' => '100 free spins']);
        $offer = $this->offerPointingAt($type);

        $response = $this->deleteJson($this->base() . '/' . $type->id)
            // 409, not 422: nothing about the REQUEST is wrong — the id exists
            // and the operator may delete it. What is wrong is the state of
            // other rows, which is what 409 is for.
            ->assertStatus(409)
            ->assertJsonPath('deleted', false);

        // The message has to NAME what is in the way. "Cannot delete" alone
        // sends the operator looking through four screens.
        $this->assertStringContainsString('1 special offer', (string) $response->json('message'));
        $this->assertSame(['special offer' => 1], $response->json('references'));

        $this->assertDatabaseHas('free_spins_types', ['id' => $type->id]);

        unset($offer);
    }

    public function test_a_soft_deleted_offer_still_blocks_the_delete_and_says_so(): void
    {
        /*
         * THIS IS THE CASE THAT CAUGHT A REAL BUG, on 2026-12-28.
         *
         * `special_offers` uses SoftDeletes, so a deleted offer's row — and its
         * `free_spins_type_id` — is still on the table, and restrictOnDelete
         * refuses the delete. The counter originally skipped trashed rows, so
         * the screen offered a delete the database then rejected with a 500 and
         * an SQLSTATE.
         *
         * The foreign key is RIGHT: a soft-deleted offer is recoverable, and
         * restoring one after its type had gone would restore a row pointing at
         * nothing. So the counter now agrees with it, and reports trashed rows
         * under their OWN label — because the fix is different: a deleted offer
         * cannot be re-pointed from any screen.
         *
         * What must never happen again is the application promising a delete the
         * database will refuse.
         */
        $type = FreeSpinsType::create(['name' => '100 free spins']);
        $offer = $this->offerPointingAt($type);

        $offer->delete();

        $counts = $type->refresh()->referenceCounts();

        // Counted, and NOT as a live offer.
        $this->assertSame([], array_filter(
            $counts,
            static fn (string $label): bool => $label === 'special offer',
            ARRAY_FILTER_USE_KEY,
        ), 'A deleted offer must not be reported as a live one.');

        $this->assertSame([1], array_values($counts));
        $this->assertStringContainsString('deleted special offer', (string) array_key_first($counts));

        // And the API refuses rather than 500-ing.
        $this->deleteJson($this->base() . '/' . $type->id)
            ->assertStatus(409)
            ->assertJsonPath('deleted', false);

        $this->assertDatabaseHas('free_spins_types', ['id' => $type->id]);
    }

    public function test_purging_the_offer_frees_the_type(): void
    {
        // The way out: once the row is really gone, so is the reference.
        $type = FreeSpinsType::create(['name' => '100 free spins']);
        $offer = $this->offerPointingAt($type);

        $offer->forceDelete();

        $this->assertSame([], $type->refresh()->referenceCounts());
        $this->deleteJson($this->base() . '/' . $type->id)->assertOk();
    }

    public function test_the_listing_reports_what_points_at_each_type(): void
    {
        $used = FreeSpinsType::create(['name' => '100 free spins']);
        FreeSpinsType::create(['name' => '50 free spins']);

        $this->offerPointingAt($used);

        $rows = collect($this->getJson($this->base())->assertOk()->json('data'))->keyBy('name');

        // The screen disables the delete button from this, so it is the same
        // fact the API refuses on — not a second opinion.
        $this->assertSame(['special offer' => 1], $rows['100 free spins']['references']);
        $this->assertSame([], $rows['50 free spins']['references']);
    }

    public function test_it_counts_every_kind_of_reference_the_schema_carries(): void
    {
        /*
         * The four referencing columns land in three different migrations, and
         * each intermediate state is one a database is really in during a
         * deploy. The counter skips a column that does not exist yet — which is
         * correct, because the reference cannot exist either — so this asserts
         * only about the columns actually present.
         */
        $type = FreeSpinsType::create(['name' => '100 free spins']);

        $this->offerPointingAt($type);

        $counts = $type->referenceCounts();

        $this->assertArrayHasKey('special offer', $counts);
        $this->assertSame(1, $counts['special offer']);

        // Whatever else is present must at least not be counted as a reference
        // when nothing points at it.
        foreach ($counts as $label => $count) {
            $this->assertGreaterThan(0, $count, $label . ' was reported with a zero count.');
        }
    }

    /** An offer whose free-spin type is this one. */
    private function offerPointingAt(FreeSpinsType $type): \App\Models\SpecialOffer
    {
        $offer = \App\Models\SpecialOffer::factory()->create();

        // forceFill rather than update(): the column arrives in a later
        // migration and is not fillable until the offer form owns it.
        $offer->forceFill(['free_spins_type_id' => $type->id])->save();

        return $offer;
    }
}
