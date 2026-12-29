<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ForumUser;
use App\Models\Site;
use App\Support\Countries;
use App\Support\EffectiveCountry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * The country a MEMBER states on the registration form.
 *
 * The mirror of what `newsletters.declared_country_code` already does for
 * subscribers, and it exists for one reason: both promotion streams now choose a
 * template by the person's country, and they read `forum_users` and
 * `newsletters` through the same interface. Without this field a member could
 * only ever be targeted by their IP — and the whole point of asking on a form is
 * that an address is frequently not where the person is.
 *
 * WHAT THESE DEFEND, hardest first:
 *
 *   1. IT IS OPTIONAL AND NEVER BLOCKS. A registration must not fail because
 *      somebody left a dropdown alone. That is the product decision, and it is
 *      the one a stricter rule would quietly undo.
 *   2. THE TWO COLUMNS STAY APART. The claim must never be written into the
 *      observed `registration_country_code`, nor the other way round. Collapsing
 *      them destroys both facts and the interesting case is when they disagree.
 *   3. A REQUEST CANNOT STATE WHAT IT DID NOT OBSERVE. `declared_country_code`
 *      is the ONE country column on this table that is mass-assignable; the geo
 *      ones must stay unreachable from a POST body.
 *
 * Registration exists on winpalack only, which is why there is one site here.
 * Nothing in the code is site-specific — the column is on the table and the rule
 * is in the Form Request, so a second site opening registration needs no change.
 */
class MemberDeclaredCountryTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Site $site;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->site, $this->key] = $this->siteWithKey(['forum_enabled' => true]);

        // The registration path queues a confirmation email; nothing here is
        // about that, and a real queue would try to send it.
        Queue::fake();
    }

    /** @param  array<string, mixed>  $overrides */
    private function register(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->siteHeaders($this->key))
            ->postJson($this->publicBase($this->site) . '/forum/members/register', [
                'display_name' => 'New Member',
                'email'        => 'new@example.test',
                'password'     => 'Correct-Horse-9!battery',
                'website'      => '',
                ...$overrides,
            ]);
    }

    public function test_it_stores_the_country_the_member_chose(): void
    {
        $this->register(['country_code' => 'ES'])->assertCreated();

        $this->assertSame('ES', ForumUser::sole()->declared_country_code);
    }

    public function test_it_upper_cases_a_lower_case_code_rather_than_refusing_it(): void
    {
        /*
         * A browser that posts `de` must be STORED as `DE`, not 422'd. The
         * normalisation happens in prepareForValidation() precisely because a
         * rule cannot change the value it checks — and if it ever moves into
         * the rules array, this test is what fails.
         */
        $this->register(['country_code' => 'de'])->assertCreated();

        $this->assertSame('DE', ForumUser::sole()->declared_country_code);
    }

    public function test_registration_succeeds_with_no_country_at_all(): void
    {
        // The common case: most people will not touch the dropdown.
        $this->register()->assertCreated();

        $this->assertNull(ForumUser::sole()->declared_country_code);
    }

    public function test_an_untouched_select_posts_an_empty_string_and_still_registers(): void
    {
        // What the markup actually sends when nobody picks anything, if the
        // proxy's "only when non-empty" guard were ever removed.
        $this->register(['country_code' => ''])->assertCreated();

        $this->assertNull(ForumUser::sole()->declared_country_code);
    }

    public function test_a_code_that_is_not_a_country_is_recorded_as_not_stated(): void
    {
        /*
         * NOT a 422, and that is deliberate — it is the behaviour the subscribe
         * form has shipped with since the field existed, and "the same optional
         * field" has to mean the same field.
         *
         * prepareForValidation() puts the value through
         * Countries::normalise(), which answers NULL for anything outside the
         * closed list, and `nullable` then admits that null as "not stated". So
         * a garbage or tampered code is DROPPED rather than refused: the person
         * registers, and nothing unusable reaches the column — which is the
         * right trade for a field that is optional in the first place. Refusing
         * it would mean an out-of-date cached page, or a probe, could stop
         * somebody opening an account.
         *
         * The `Rule::in` in the rules array is therefore not what rejects these;
         * it is a second line, covering any future path that reaches the rules
         * without the normaliser having run. Both are kept: the guard costs
         * nothing and the day someone moves the normalisation, the rule is what
         * stops bad codes being stored.
         *
         * What matters is the COLUMN: whatever arrives, only a code this
         * application recognises is ever written, so the targeting pivot can
         * trust every value it joins against.
         */
        $this->register(['country_code' => 'QQ'])->assertCreated();

        $this->assertNull(ForumUser::sole()->declared_country_code, 'QQ must not reach the column.');

        /*
         * The rest of the bogus set is asserted against the normaliser rather
         * than through six more registrations: `forum-register` is rate-limited
         * per address and the seventh POST from one IP comes back 429, which
         * would make this test fail for a reason that has nothing to do with
         * country codes. One trip through HTTP proves the wiring; the normaliser
         * is the thing that decides, and it is the same object the Form Request
         * calls.
         */
        foreach (['ZZ', 'XX', 'GERMANY', '1', 'EU', 'europe', '  '] as $bogus) {
            $this->assertNull(Countries::normalise($bogus), var_export($bogus, true) . ' is not a country.');
        }
    }

    public function test_a_request_cannot_state_the_observed_country(): void
    {
        /*
         * `registration_country_code` and its siblings are OBSERVED — written by
         * the geo job from the address — and must be unreachable from a POST
         * body. `declared_country_code` is the one country column on this table
         * a request gets to set, because it is the one that was submitted.
         */
        $this->register([
            'country_code'              => 'ES',
            'registration_country_code' => 'JP',
            'registration_country'      => 'Japan',
            'registration_city'         => 'Tokyo',
        ])->assertCreated();

        $member = ForumUser::sole();

        $this->assertSame('ES', $member->declared_country_code);
        $this->assertNull($member->registration_country, 'A POST body must not be able to state geography.');
        $this->assertNull($member->registration_city);
    }

    public function test_the_two_countries_are_kept_apart_on_the_row(): void
    {
        $this->register(['country_code' => 'AT'])->assertCreated();

        $member = ForumUser::sole();
        // The observed half is written by ResolveSignupGeo, not by registration,
        // and nothing about the claim may touch it.
        $member->forceFill(['registration_country_code' => 'DE', 'registration_country' => 'Germany'])->save();

        $member->refresh();

        $this->assertSame('AT', $member->declared_country_code);
        $this->assertSame('DE', $member->registration_country_code);
    }

    public function test_the_model_answers_the_states_country_contract(): void
    {
        $member = ForumUser::create([
            'site_id'               => $this->site->id,
            'display_name'          => 'Member',
            'email'                 => 'member@example.test',
            'password'              => 'Correct-Horse-9!battery',
            // Deliberately lower-case: rows written by the admin or by hand do
            // not pass through the Form Request's normaliser.
            'declared_country_code' => 'at',
        ]);
        $member->forceFill(['registration_country_code' => 'de'])->save();

        $this->assertSame('AT', $member->selectedCountryCode());
        $this->assertSame('DE', $member->detectedCountryCode());

        $country = EffectiveCountry::for($member);

        $this->assertSame('AT', $country->code);
        $this->assertSame(EffectiveCountry::SOURCE_SELECTED, $country->source);
    }

    public function test_a_member_with_only_an_address_falls_back_to_it(): void
    {
        $member = ForumUser::create([
            'site_id'      => $this->site->id,
            'display_name' => 'Member',
            'email'        => 'ip-only@example.test',
            'password'     => 'Correct-Horse-9!battery',
        ]);
        $member->forceFill(['registration_country_code' => 'PL'])->save();

        $country = EffectiveCountry::for($member);

        $this->assertSame('PL', $country->code);
        $this->assertSame(EffectiveCountry::SOURCE_IP, $country->source);
        $this->assertTrue($country->isEuropean());
    }

    public function test_the_admin_list_shows_both_countries_separately(): void
    {
        $this->register(['country_code' => 'ES'])->assertCreated();

        ForumUser::sole()->forceFill([
            'registration_country_code' => 'DE',
            'registration_country'      => 'Germany',
        ])->save();

        $this->actingAsAdmin();

        $this->getJson('/api/v1/admin/forum-members')
            ->assertOk()
            ->assertJsonPath('data.0.declared_country_code', 'ES')
            // DERIVED from the code, not stored — so a country that is renamed
            // is renamed on every row at once.
            ->assertJsonPath('data.0.declared_country', 'Spain')
            ->assertJsonPath('data.0.registration_country_code', 'DE')
            ->assertJsonPath('data.0.registration_country', 'Germany');
    }

    public function test_the_admin_list_reports_nothing_stated_as_null(): void
    {
        $this->register()->assertCreated();

        $this->actingAsAdmin();

        $this->getJson('/api/v1/admin/forum-members')
            ->assertOk()
            ->assertJsonPath('data.0.declared_country_code', null)
            ->assertJsonPath('data.0.declared_country', null);
    }
}
