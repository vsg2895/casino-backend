<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BonusCategory;
use App\Models\Casino;
use App\Models\FreeSpinsType;
use App\Models\SpecialOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * "Is Free Spin Offer" and the type it demands.
 *
 * THE RULES, and what each one is defending:
 *
 *   1. CHECKED REQUIRES A TYPE — a 422, because the editor can see and fix it.
 *      A flag stored without a type is the one state the application says cannot
 *      exist: such an offer would match EVERY free-spin template instead of its
 *      own, and nothing on the row would look wrong.
 *   2. UNCHECKED FORBIDS A TYPE — cleared, not refused. A type arriving with the
 *      box off is a leftover from what the offer used to be, posted by a stale
 *      tab or an API client that did not know the field was conditional.
 *   3. THE CATEGORY GATES BOTH — cleared when the offer is not in the Special
 *      Offers category. A flag left behind on a recategorised offer keeps
 *      targeting email at people who are no longer being offered spins.
 *   4. THE CATEGORY IS MATCHED BY SLUG — never by display name, which an
 *      operator may rename at any time.
 *
 * Rules 2 and 3 CLEAR rather than refuse on purpose: refusing would turn
 * recategorising an offer into a validation error about a field the editor
 * cannot even see any more. See the trait's docblock.
 *
 * The last two tests are the ones that would catch a partial-save regression —
 * an update that omits a field must read the row's existing value, not treat
 * the absence as "no".
 */
class SpecialOfferFreeSpinsTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private BonusCategory $specialOffers;

    private BonusCategory $freeSpinsCategory;

    private FreeSpinsType $hundred;

    private FreeSpinsType $fifty;

    private Casino $casino;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();

        /*
         * firstOrCreate, not create: a migration already populates the bonus
         * categories, so both of these exist on a fresh test database and
         * `create` collides on the unique slug. Matching on the SLUG is also
         * what the code under test does — the name is the operator's to change.
         */
        $this->specialOffers = BonusCategory::firstOrCreate(
            ['slug' => SpecialOffer::SPECIAL_OFFERS_SLUG],
            ['name' => 'Special Offers'],
        );

        // A DIFFERENT category whose name contains "Free Spins", to prove the
        // gate is the slug and not a word in the name.
        $this->freeSpinsCategory = BonusCategory::firstOrCreate(
            ['slug' => 'free-spins'],
            ['name' => 'Free Spins'],
        );

        $this->hundred = FreeSpinsType::create(['name' => '100 free spins']);
        $this->fifty = FreeSpinsType::create(['name' => '50 free spins']);

        $this->casino = Casino::factory()->create();
    }

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return [
            'casino_id' => $this->casino->id,
            'title'     => 'Welcome spins',
            'active'    => true,
            ...$overrides,
        ];
    }

    private function base(): string
    {
        return '/api/v1/admin/special-offers';
    }

    public function test_it_stores_the_pair_on_a_special_offer(): void
    {
        $this->postJson($this->base(), $this->payload([
            'bonus_category_id'  => $this->specialOffers->id,
            'is_free_spin_offer' => true,
            'free_spins_type_id' => $this->hundred->id,
        ]))->assertCreated();

        $offer = SpecialOffer::sole();

        $this->assertTrue($offer->is_free_spin_offer);
        $this->assertSame($this->hundred->id, $offer->free_spins_type_id);
        $this->assertTrue($offer->givesKnownFreeSpins());
    }

    public function test_checked_without_a_type_is_refused(): void
    {
        $this->postJson($this->base(), $this->payload([
            'bonus_category_id'  => $this->specialOffers->id,
            'is_free_spin_offer' => true,
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('free_spins_type_id');

        $this->assertSame(0, SpecialOffer::count());
    }

    public function test_a_type_that_does_not_exist_is_refused(): void
    {
        $this->postJson($this->base(), $this->payload([
            'bonus_category_id'  => $this->specialOffers->id,
            'is_free_spin_offer' => true,
            'free_spins_type_id' => 9999,
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('free_spins_type_id');
    }

    public function test_unchecked_clears_a_type_instead_of_refusing_it(): void
    {
        // A stale tab, or an API client that did not know the field was
        // conditional. The offer saves; the leftover is dropped.
        $this->postJson($this->base(), $this->payload([
            'bonus_category_id'  => $this->specialOffers->id,
            'is_free_spin_offer' => false,
            'free_spins_type_id' => $this->hundred->id,
        ]))->assertCreated();

        $offer = SpecialOffer::sole();

        $this->assertFalse($offer->is_free_spin_offer);
        $this->assertNull($offer->free_spins_type_id);
    }

    public function test_another_category_clears_the_pair_even_when_both_are_sent(): void
    {
        /*
         * The category here is literally NAMED "Free Spins", which is the trap:
         * a gate written against the display name would let this through. The
         * slug is what decides.
         */
        $this->postJson($this->base(), $this->payload([
            'bonus_category_id'  => $this->freeSpinsCategory->id,
            'is_free_spin_offer' => true,
            'free_spins_type_id' => $this->hundred->id,
        ]))->assertCreated();

        $offer = SpecialOffer::sole();

        $this->assertFalse($offer->is_free_spin_offer);
        $this->assertNull($offer->free_spins_type_id);
    }

    public function test_an_uncategorised_offer_carries_no_free_spin_data(): void
    {
        /*
         * SpecialOffer::isSpecialOffer() counts an uncategorised offer as one,
         * because the public listing shows it. The checkbox does NOT: the brief
         * ties it to the category BEING Special Offers, which is a statement
         * about what the dropdown holds. Asserted so the asymmetry is a decision
         * on the record rather than an accident.
         */
        $this->postJson($this->base(), $this->payload([
            'bonus_category_id'  => null,
            'is_free_spin_offer' => true,
            'free_spins_type_id' => $this->hundred->id,
        ]))->assertCreated();

        $offer = SpecialOffer::sole();

        $this->assertFalse($offer->is_free_spin_offer);
        $this->assertNull($offer->free_spins_type_id);
    }

    public function test_moving_an_offer_out_of_the_category_clears_the_pair(): void
    {
        $offer = $this->freeSpinOffer();

        $this->putJson($this->base() . '/' . $offer->id, [
            'bonus_category_id' => $this->freeSpinsCategory->id,
        ])->assertOk();

        $offer->refresh();

        // And NOT a 422 about a missing type for a field that is being thrown
        // away — which is what would happen if the clearing ran after the rules.
        $this->assertFalse($offer->is_free_spin_offer);
        $this->assertNull($offer->free_spins_type_id);
    }

    public function test_unticking_the_box_clears_the_type(): void
    {
        $offer = $this->freeSpinOffer();

        $this->putJson($this->base() . '/' . $offer->id, [
            'is_free_spin_offer' => false,
        ])->assertOk();

        $offer->refresh();

        $this->assertFalse($offer->is_free_spin_offer);
        $this->assertNull($offer->free_spins_type_id);
    }

    public function test_the_type_can_be_changed(): void
    {
        $offer = $this->freeSpinOffer();

        $this->putJson($this->base() . '/' . $offer->id, [
            'is_free_spin_offer' => true,
            'free_spins_type_id' => $this->fifty->id,
        ])->assertOk();

        $this->assertSame($this->fifty->id, $offer->refresh()->free_spins_type_id);
    }

    public function test_a_partial_update_does_not_wipe_the_pair(): void
    {
        /*
         * THE REGRESSION THIS EXISTS FOR.
         *
         * An update may omit `bonus_category_id` and `is_free_spin_offer`
         * entirely — a partial save from another screen, or an API client
         * sending one field. Reading only the payload would treat that as
         * "uncategorised, box unticked" and silently clear a free-spin type
         * nobody touched.
         */
        $offer = $this->freeSpinOffer();

        $this->putJson($this->base() . '/' . $offer->id, ['title' => 'Renamed'])->assertOk();

        $offer->refresh();

        $this->assertSame('Renamed', $offer->title);
        $this->assertTrue($offer->is_free_spin_offer, 'A partial update must not untick the box.');
        $this->assertSame($this->hundred->id, $offer->free_spins_type_id);
    }

    public function test_a_partial_update_that_only_moves_the_category_still_clears_the_pair(): void
    {
        // The mirror of the test above: the payload says nothing about the flag,
        // but the category it DOES carry makes the pair meaningless.
        $offer = $this->freeSpinOffer();

        $this->putJson($this->base() . '/' . $offer->id, ['bonus_category_id' => null])->assertOk();

        $offer->refresh();

        $this->assertFalse($offer->is_free_spin_offer);
        $this->assertNull($offer->free_spins_type_id);
    }

    public function test_the_admin_payload_carries_the_pair_and_the_type_name(): void
    {
        $offer = $this->freeSpinOffer();

        $this->getJson($this->base() . '/' . $offer->id)
            ->assertOk()
            ->assertJsonPath('data.is_free_spin_offer', true)
            ->assertJsonPath('data.free_spins_type_id', $this->hundred->id)
            // The name too, so the list can print it without a second request.
            ->assertJsonPath('data.free_spins_type', '100 free spins');
    }

    public function test_duplicating_an_offer_carries_the_pair_over(): void
    {
        $offer = $this->freeSpinOffer();

        $this->postJson($this->base() . '/' . $offer->id . '/duplicate')
            // 201: duplicate CREATES a row.
            ->assertCreated()
            ->assertJsonPath('data.is_free_spin_offer', true)
            ->assertJsonPath('data.free_spins_type_id', $this->hundred->id);
    }

    public function test_the_public_payload_carries_neither_field(): void
    {
        /*
         * These are internal targeting data. Adding them to the public response
         * would change the payload all 32 sites cache, and put a field in the
         * shared type shipped to those sites that none of them has a use for.
         * The gate is the eager-loaded relation, which only the admin does.
         */
        [$site, $key] = $this->siteWithKey();
        $offer = $this->freeSpinOffer();
        $this->casino->sites()->attach($site->id, [
            'active' => true,
            'position' => 1,
            // NOT NULL on the pivot — the attachment always carries a link.
            'affiliate_url' => 'https://example.test/go',
        ]);

        $payload = $this->withHeaders($this->siteHeaders($key))
            ->getJson($this->publicBase($site) . '/special-offers/' . $offer->slug)
            ->assertOk()
            ->json('data');

        $this->assertArrayNotHasKey('is_free_spin_offer', $payload);
        $this->assertArrayNotHasKey('free_spins_type_id', $payload);
        $this->assertArrayNotHasKey('free_spins_type', $payload);
    }

    /** A saved offer in the Special Offers category, giving 100 free spins. */
    private function freeSpinOffer(): SpecialOffer
    {
        $this->postJson($this->base(), $this->payload([
            'bonus_category_id'  => $this->specialOffers->id,
            'is_free_spin_offer' => true,
            'free_spins_type_id' => $this->hundred->id,
        ]))->assertCreated();

        return SpecialOffer::latest('id')->sole();
    }
}
