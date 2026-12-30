<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\BonusTemplates\Models\BonusTemplate;
use App\Models\Continent;
use App\Models\Country;
use App\Models\FreeSpinsType;
use App\Models\VerificationPromotionEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * Targeting, and the post-verification section becoming a LIST.
 *
 * Two things are being defended here and they are different in kind.
 *
 * ── 1. THE STATES A TEMPLATE MAY BE SAVED IN ───────────────────────────────
 *
 * Two exclusive pairs — Default country XOR a country list, and one free-spin
 * type XOR all of them — enforced identically in BOTH sections, because one
 * selector reads both and a shape only one of them can produce is a shape the
 * selector has no rule for.
 *
 * NEITHER half of a pair is the dangerous one: a template with no country
 * targeting at all looks active on the list screen and quietly reaches nobody.
 * The symptom is an absence, which is the hardest kind of campaign failure to
 * notice.
 *
 * ── 2. NOTHING THAT WORKED BEFORE STOPPED ─────────────────────────────────
 *
 * `verification_promotion_emails` held exactly one row and was addressed with
 * no id. It is a list now, and the singleton GET/PUT still answer — roughly
 * twenty callers want "a template" rather than "the right template for this
 * person". The migrated row keeps its behaviour exactly: Default country, no
 * free-spin targeting, and `include_existing` ON so the running campaign does
 * not acquire a backfill line it never had.
 */
class PromotionTargetingAdminTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    private Country $germany;

    private Country $norway;

    private Country $europe;

    private Country $worldwide;

    private FreeSpinsType $hundred;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();

        $europeContinent = Continent::firstOrCreate(['slug' => 'europe'], ['name' => 'Europe', 'position' => 10]);

        $this->germany = Country::firstOrCreate(
            ['slug' => 'germany'],
            ['name' => 'Germany', 'code' => 'DE', 'continent_id' => $europeContinent->id, 'active' => true],
        );
        $this->norway = Country::firstOrCreate(
            ['slug' => 'norway'],
            ['name' => 'Norway', 'code' => 'NO', 'continent_id' => $europeContinent->id, 'active' => true],
        );
        // The two PSEUDO-ROWS. Not places — each is a tier of its own.
        $this->europe = Country::firstOrCreate(
            ['slug' => Country::EUROPE_SLUG],
            ['name' => 'Europe', 'code' => 'EU', 'continent_id' => $europeContinent->id, 'active' => true],
        );
        $this->worldwide = Country::firstOrCreate(
            ['slug' => Country::WORLDWIDE_SLUG],
            ['name' => 'Worldwide', 'code' => 'WW', 'continent_id' => $europeContinent->id, 'active' => true],
        );

        $this->hundred = FreeSpinsType::create(['name' => '100 free spins']);
    }

    // ── The post-verification section is a list ────────────────────────────

    private function base(): string
    {
        return '/api/v1/admin/verification-promotion';
    }

    public function test_the_implicit_default_campaign_matches_everybody(): void
    {
        /*
         * `current()` materialises a campaign when the table is empty — the
         * shape every campaign had before targeting existed, and the shape the
         * one row in production was migrated to: Default country, no free-spin
         * targeting. It must match everybody, or switching this feature on would
         * stop the running campaign reaching anyone.
         *
         * NOTE what this test can and cannot see. A fresh test database has no
         * pre-existing row, so the migration's backfill touches nothing here —
         * that half is asserted below, and was verified against the real
         * database on 2026-12-28 (`include_existing = 1` on the migrated row).
         */
        $default = VerificationPromotionEmail::current();

        $this->assertSame('Default', $default->name);
        $this->assertTrue($default->isDefaultCountry());
        $this->assertFalse($default->isForFreeSpinOffer());
        $this->assertSame([], $default->targetedCountryIds());
    }

    public function test_a_new_campaign_gets_a_backfill_line_and_a_migrated_one_does_not(): void
    {
        /*
         * THE TWO HALVES OF THE SAFETY ARGUMENT, and they point opposite ways.
         *
         * ANYTHING NEW must have a floor, or switching it on would mail every
         * subscriber who ever verified — which the brief forbids in as many
         * words. So `include_existing` defaults to FALSE.
         *
         * THE CAMPAIGN ALREADY RUNNING never had a floor, and acquiring one
         * would silently stop the people it was about to mail from being
         * eligible. So the migration set `include_existing` TRUE on the rows
         * that existed when it ran.
         */
        $new = VerificationPromotionEmail::current();

        $this->assertFalse($new->include_existing, 'A new campaign must be able to have a backfill line.');

        // Before activation there is no line yet, which the sweep reads as
        // "nobody is eligible" — not as "everybody".
        $this->assertNull($new->activated_at);
        $this->assertNull($new->eligibilityFloor());

        $new->forceFill(['activated_at' => now()])->save();
        $this->assertNotNull($new->eligibilityFloor(), 'Once activated, the stamp IS the floor.');

        // And the migrated shape: no floor, ever, however it is activated.
        $migrated = VerificationPromotionEmail::create([
            ...VerificationPromotionEmail::defaults(),
            'name'             => 'Legacy',
            'include_existing' => true,
            'activated_at'     => now(),
        ]);

        $this->assertNull($migrated->eligibilityFloor());
    }

    public function test_the_singleton_endpoints_still_answer(): void
    {
        // Twenty-odd callers want "a template", not "the right template".
        $this->getJson($this->base())
            ->assertOk()
            ->assertJsonPath('name', 'Default')
            ->assertJsonPath('default_country', true);
    }

    public function test_it_lists_campaigns_oldest_first(): void
    {
        // A fresh database has no campaign at all; `current()` materialises the
        // implicit default one, which is what production started from.
        VerificationPromotionEmail::current();

        $this->createCampaign(['name' => 'Second'])->assertCreated();
        $this->createCampaign(['name' => 'Third'])->assertCreated();

        // Oldest first: the first row is the fallback that existed before there
        // were many, and it matches the selector's own lowest-id tie-break.
        $this->getJson($this->base() . '/templates')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Default')
            ->assertJsonPath('data.1.name', 'Second')
            ->assertJsonPath('data.2.name', 'Third');
    }

    public function test_a_new_campaign_starts_paused(): void
    {
        // `active` in the payload is ignored on create: a campaign born switched
        // on is a campaign nobody had the chance to preview.
        $this->createCampaign(['name' => 'Eager', 'active' => true])
            ->assertCreated()
            ->assertJsonPath('active', false)
            ->assertJsonPath('activated_at', null);
    }

    public function test_activating_stamps_the_backfill_line(): void
    {
        $id = $this->createCampaign(['name' => 'Fresh'])->json('id');

        $this->postJson($this->base() . "/templates/{$id}/activate")
            ->assertOk()
            ->assertJsonPath('active', true);

        $template = VerificationPromotionEmail::find($id);

        $this->assertNotNull($template->activated_at);
        // With include_existing off, the floor IS that stamp — which is what
        // stops switching a campaign on from mailing the historical list.
        $this->assertFalse($template->include_existing);
        $this->assertNotNull($template->eligibilityFloor());
    }

    public function test_pausing_leaves_the_backfill_line_alone(): void
    {
        $id = $this->createCampaign(['name' => 'Fresh'])->json('id');
        $this->postJson($this->base() . "/templates/{$id}/activate")->assertOk();

        $stamped = VerificationPromotionEmail::find($id)->activated_at;

        $this->postJson($this->base() . "/templates/{$id}/pause")
            ->assertOk()
            ->assertJsonPath('active', false);

        // A record of when it last started. Clearing it would make a paused
        // campaign look like one that has never run.
        $this->assertEquals($stamped, VerificationPromotionEmail::find($id)->activated_at);
    }

    /*
     * ── THE EDITOR'S OWN "Enabled" SWITCH ──────────────────────────────────
     *
     * The list has a play button that calls `activate()`. The editor does not:
     * it PUTs the whole template with `active` among the fields. Both are
     * activations as far as an operator is concerned, and both must leave the
     * backfill line, or the screen that offers the backlog switch would be the
     * one way to defeat it — a campaign saved with `active = 1` and no stamp
     * has a NULL floor, which the candidate filter reads as "no limit", not as
     * "nobody".
     */
    public function test_switching_a_campaign_on_from_the_editor_stamps_the_backfill_line(): void
    {
        $id = $this->createCampaign(['name' => 'Edited on'])->assertCreated()->json('id');

        $this->assertNull(VerificationPromotionEmail::find($id)->activated_at);

        $this->putJson($this->base() . "/templates/{$id}", $this->payload([
            'name'             => 'Edited on',
            'active'           => true,
            'include_existing' => false,
        ]))->assertOk()->assertJsonPath('active', true);

        $template = VerificationPromotionEmail::find($id);

        $this->assertNotNull($template->activated_at, 'the editor is an activation too');
        $this->assertNotNull(
            $template->eligibilityFloor(),
            'without the stamp the floor is null, which means EVERYBODY — the opposite of the switch',
        );
    }

    public function test_an_ordinary_save_of_a_live_campaign_does_not_move_the_line(): void
    {
        $id = $this->createCampaign(['name' => 'Live'])->assertCreated()->json('id');
        $this->postJson($this->base() . "/templates/{$id}/activate")->assertOk();

        $stamped = VerificationPromotionEmail::find($id)->activated_at;

        $this->travel(2)->hours();

        // A changed subject line is not an activation. If every save re-stamped,
        // each one would silently skip whoever came due since the last.
        $this->putJson($this->base() . "/templates/{$id}", $this->payload([
            'name'    => 'Live',
            'active'  => true,
            'subject' => 'A different subject',
        ]))->assertOk();

        $this->assertEquals($stamped, VerificationPromotionEmail::find($id)->activated_at);
    }

    public function test_the_editor_can_switch_the_backlog_flag_both_ways(): void
    {
        $id = $this->createCampaign(['name' => 'Backlog'])->assertCreated()->json('id');

        // Off is the default for anything new.
        $this->assertFalse(VerificationPromotionEmail::find($id)->include_existing);

        $this->putJson($this->base() . "/templates/{$id}", $this->payload([
            'name'             => 'Backlog',
            'include_existing' => true,
        ]))->assertOk()->assertJsonPath('include_existing', true);

        $this->assertNull(
            VerificationPromotionEmail::find($id)->eligibilityFloor(),
            'on means no floor at all',
        );

        // And back — the campaign the migration switched ON is the one an
        // operator most needs to be able to switch off, and until the editor
        // carried the field there was no way to do it.
        $this->putJson($this->base() . "/templates/{$id}", $this->payload([
            'name'             => 'Backlog',
            'include_existing' => false,
        ]))->assertOk()->assertJsonPath('include_existing', false);

        $this->assertFalse(VerificationPromotionEmail::find($id)->include_existing);
    }

    // ── The campaign NAME ──────────────────────────────────────────────────

    public function test_a_campaign_can_be_renamed(): void
    {
        $id = $this->createCampaign(['name' => 'Belgium'])->assertCreated()->json('id');

        $this->putJson($this->base() . "/templates/{$id}", $this->payload(['name' => 'Belgium — free spins']))
            ->assertOk()
            ->assertJsonPath('name', 'Belgium — free spins');

        $this->assertSame('Belgium — free spins', VerificationPromotionEmail::find($id)->name);
    }

    /*
     * A BLANK NAME IS REFUSED RATHER THAN STORED. The Campaign column is the
     * only thing telling two campaigns apart on the list, so clearing the box
     * must say so instead of silently emptying it. `sometimes` + `required`:
     * the singleton PUT, which has no such field, is skipped entirely.
     */
    public function test_a_blank_name_is_refused(): void
    {
        $id = $this->createCampaign(['name' => 'Belgium'])->assertCreated()->json('id');

        $this->putJson($this->base() . "/templates/{$id}", $this->payload(['name' => '']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        // Whitespace is blank too — trimmed before `required` sees it, or a
        // campaign called "   " would pass and read as a bug on the list.
        $this->putJson($this->base() . "/templates/{$id}", $this->payload(['name' => '   ']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->assertSame('Belgium', VerificationPromotionEmail::find($id)->name);
    }

    public function test_a_name_is_stored_trimmed(): void
    {
        $id = $this->createCampaign(['name' => '  Belgium  '])->assertCreated()->json('id');

        $this->assertSame('Belgium', VerificationPromotionEmail::find($id)->name);
    }

    /*
     * The singleton PUT carries no `name` at all and must keep working — it is
     * what the pre-list screen posts, and `required` without `sometimes` would
     * 422 every save from it.
     */
    public function test_the_singleton_put_without_a_name_still_saves(): void
    {
        $existing = VerificationPromotionEmail::current();

        $payload = $this->payload();
        unset($payload['name']);

        $this->putJson($this->base(), $payload)->assertOk();

        $this->assertSame($existing->name, $existing->fresh()->name, 'the name it already had');
    }

    public function test_the_last_campaign_cannot_be_deleted(): void
    {
        // A fresh database has no campaign at all; `current()` materialises the
        // implicit default one, which is what production started from.
        VerificationPromotionEmail::current();

        /*
         * `current()` creates one from defaults when the table is empty, so
         * deleting the last row would not leave the feature empty — it would
         * silently mint a blank replacement on the next preview and discard the
         * operator's wording.
         */
        $only = VerificationPromotionEmail::sole();

        $this->deleteJson($this->base() . "/templates/{$only->id}")
            ->assertStatus(409)
            ->assertJsonPath('deleted', false);

        $this->assertSame(1, VerificationPromotionEmail::query()->count());
    }

    public function test_a_campaign_can_be_deleted_once_there_are_two(): void
    {
        // A fresh database has no campaign at all; `current()` materialises the
        // implicit default one, which is what production started from.
        VerificationPromotionEmail::current();

        $id = $this->createCampaign(['name' => 'Spare'])->json('id');

        $this->deleteJson($this->base() . "/templates/{$id}")
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $this->assertSame(1, VerificationPromotionEmail::query()->count());
    }

    public function test_duplicating_copies_the_targeting_and_pauses_the_copy(): void
    {
        $id = $this->createCampaign([
            'name'                => 'Nordics',
            'default_country'     => false,
            'country_ids'         => [$this->norway->id],
            'for_free_spin_offer' => true,
            'free_spins_type_id'  => $this->hundred->id,
        ])->json('id');

        $this->postJson($this->base() . "/templates/{$id}/activate")->assertOk();

        $copy = $this->postJson($this->base() . "/templates/{$id}/duplicate")
            ->assertCreated()
            ->assertJsonPath('name', 'Nordics (copy)')
            // A duplicate is a DRAFT. Inheriting the original's backfill line
            // would be a line stamped at a moment this copy did not exist.
            ->assertJsonPath('active', false)
            ->assertJsonPath('activated_at', null)
            ->assertJsonPath('default_country', false)
            ->assertJsonPath('for_free_spin_offer', true)
            ->assertJsonPath('free_spins_type_id', $this->hundred->id)
            ->json();

        /*
         * The country PIVOT, which `replicate()` does not copy. Without this the
         * copy would be `default_country = 0` with NO countries — the one state
         * the validator exists to refuse, and a campaign that reaches nobody
         * while looking perfectly configured.
         */
        $this->assertSame([$this->norway->id], $copy['country_ids']);
    }

    public function test_duplicating_twice_numbers_the_copies(): void
    {
        $id = $this->createCampaign(['name' => 'Base'])->json('id');

        $this->postJson($this->base() . "/templates/{$id}/duplicate")->assertCreated();

        $this->postJson($this->base() . "/templates/{$id}/duplicate")
            ->assertCreated()
            ->assertJsonPath('name', 'Base (copy 2)');
    }

    // ── The two exclusive pairs, in BOTH sections ─────────────────────────

    public function test_a_campaign_cannot_be_both_default_and_country_targeted(): void
    {
        $this->createCampaign([
            'name'            => 'Confused',
            'default_country' => true,
            'country_ids'     => [$this->germany->id],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('default_country');
    }

    public function test_a_campaign_cannot_be_neither(): void
    {
        // The dangerous one: it would look active and reach nobody.
        $this->createCampaign([
            'name'            => 'Unreachable',
            'default_country' => false,
            'country_ids'     => [],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('country_ids');
    }

    public function test_a_free_spin_campaign_needs_one_type_or_all_of_them(): void
    {
        $this->createCampaign([
            'name'                => 'Spins',
            'for_free_spin_offer' => true,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('free_spins_type_id');

        $this->createCampaign([
            'name'                 => 'Spins',
            'for_free_spin_offer'  => true,
            'all_free_spins_types' => true,
            'free_spins_type_id'   => $this->hundred->id,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('free_spins_type_id');
    }

    public function test_switching_free_spins_off_clears_a_leftover_type(): void
    {
        // The fields are hidden then, so a type arriving with the flag off is a
        // leftover the editor could not have set.
        $id = $this->createCampaign([
            'name'                 => 'Plain',
            'for_free_spin_offer'  => false,
            'all_free_spins_types' => true,
            'free_spins_type_id'   => $this->hundred->id,
        ])->assertCreated()->json('id');

        $template = VerificationPromotionEmail::find($id);

        $this->assertFalse($template->for_free_spin_offer);
        $this->assertFalse($template->all_free_spins_types);
        $this->assertNull($template->free_spins_type_id);
    }

    public function test_a_campaign_states_no_targeting_and_becomes_the_default_one(): void
    {
        /*
         * Every campaign that existed before targeting did was a Default-country
         * one, and so is every API client and seeder that does not know about
         * these fields. Requiring them would 422 all of it for nothing.
         */
        $id = $this->createCampaign(['name' => 'Quiet'])->assertCreated()->json('id');

        $template = VerificationPromotionEmail::find($id);

        $this->assertTrue($template->default_country);
        $this->assertFalse($template->for_free_spin_offer);
    }

    public function test_switching_default_country_on_clears_the_country_list(): void
    {
        /*
         * Reachable only as a SEQUENCE of individually valid saves, which is
         * exactly why the controller clears rather than trusting the validator:
         * leaving the list behind would park the row in the state the validator
         * refuses.
         */
        $id = $this->createCampaign([
            'name'            => 'Nordics',
            'default_country' => false,
            'country_ids'     => [$this->norway->id],
        ])->json('id');

        // The edit endpoint takes the WHOLE template, as the form posts it —
        // unlike create, which fills its blanks from defaults().
        $this->putJson($this->base() . "/templates/{$id}", [
            ...VerificationPromotionEmail::defaults(),
            ...$this->payload(['name' => 'Nordics', 'default_country' => true]),
        ])->assertOk();

        $this->assertSame([], VerificationPromotionEmail::find($id)->targetedCountryIds());
    }

    public function test_the_two_pseudo_countries_are_selectable(): void
    {
        // `europe` and `worldwide` are not places; each is a TIER. They are
        // ordinary rows in the pivot and nothing special-cases them here.
        $id = $this->createCampaign([
            'name'            => 'Everywhere',
            'default_country' => false,
            'country_ids'     => [$this->worldwide->id],
        ])->assertCreated()->json('id');

        $template = VerificationPromotionEmail::find($id);

        $this->assertTrue($template->targetsWorldwide());
        $this->assertFalse($template->targetsEurope());

        $id = $this->createCampaign([
            'name'            => 'Continental',
            'default_country' => false,
            'country_ids'     => [$this->europe->id, $this->germany->id],
        ])->assertCreated()->json('id');

        $template = VerificationPromotionEmail::find($id);

        $this->assertTrue($template->targetsEurope());
        // Both kept — NOT collapsed. `[Germany, Europe]` means Germans match at
        // the exact tier and other Europeans at the Europe tier, which is
        // strictly more expressive than either alone.
        $this->assertTrue($template->targetsCountryCode('DE'));
        $this->assertCount(2, $template->targetedCountryIds());
    }

    // ── The same rules on the bonus-template side ─────────────────────────

    public function test_a_bonus_template_carries_the_same_targeting(): void
    {
        [$site] = $this->siteWithKey();

        $response = $this->postJson('/api/v1/admin/bonus-templates', [
            'name'            => 'Nordic spins',
            'site_id'         => $site->id,
            'subject'         => 'Your spins',
            'from_name'       => 'Winpalack',
            'from_email'      => 'offers@example.test',
            'audience'        => BonusTemplate::AUDIENCE_NEWSLETTER,
            'recipient_scope' => BonusTemplate::SCOPE_ALL,
            'delay_days'      => 3,
            'default_country' => false,
            'country_ids'     => [$this->norway->id, $this->europe->id],
            'for_free_spin_offer'  => true,
            'all_free_spins_types' => true,
        ])->assertCreated();

        $template = BonusTemplate::find($response->json('data.id'));

        $this->assertFalse($template->isDefaultCountry());
        $this->assertTrue($template->targetsEurope());
        $this->assertTrue($template->targetsCountryCode('NO'));
        $this->assertTrue($template->targetsAllFreeSpinsTypes());
        $this->assertSame(1, $template->freeSpinRank());
    }

    public function test_a_bonus_template_cannot_be_neither_default_nor_targeted(): void
    {
        [$site] = $this->siteWithKey();

        $this->postJson('/api/v1/admin/bonus-templates', [
            'name'            => 'Unreachable',
            'site_id'         => $site->id,
            'subject'         => 'x',
            'from_name'       => 'x',
            'from_email'      => 'x@example.test',
            'audience'        => BonusTemplate::AUDIENCE_NEWSLETTER,
            'recipient_scope' => BonusTemplate::SCOPE_ALL,
            'delay_days'      => 1,
            'default_country' => false,
            'country_ids'     => [],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('country_ids');
    }

    public function test_an_existing_bonus_template_is_a_default_country_one(): void
    {
        // The migration's column default. Every campaign that existed matched
        // everybody, and still does. Built directly rather than through the API
        // so this asserts about the COLUMN defaults, not about the request.
        [$site] = $this->siteWithKey();

        $template = BonusTemplate::create([
            'name'            => 'Legacy',
            'site_id'         => $site->id,
            'subject'         => 'x',
            'from_name'       => 'x',
            'from_email'      => 'x@example.test',
            'audience'        => BonusTemplate::AUDIENCE_NEWSLETTER,
            'recipient_scope' => BonusTemplate::SCOPE_ALL,
            'delay_days'      => 1,
        ])->refresh();

        $this->assertTrue($template->isDefaultCountry());
        $this->assertFalse($template->isForFreeSpinOffer());
        $this->assertSame(2, $template->freeSpinRank());
    }

    // ── The overlap warning ───────────────────────────────────────────────

    public function test_two_identical_active_campaigns_warn_about_each_other(): void
    {
        /*
         * NOT an error — both are valid and the selector is deterministic. The
         * danger is that one of the two SILENTLY NEVER SENDS: the tie is broken
         * by lowest id, and nothing else on the screen would reveal it.
         */
        $first = $this->activeCampaign('Nordics A', [$this->norway->id]);
        $second = $this->activeCampaign('Nordics B', [$this->norway->id]);

        $this->assertSame('Nordics B', $first->refresh()->overlappingCampaignName());
        $this->assertSame('Nordics A', $second->refresh()->overlappingCampaignName());
    }

    public function test_a_different_country_is_not_an_overlap(): void
    {
        $first = $this->activeCampaign('Norway', [$this->norway->id]);
        $this->activeCampaign('Germany', [$this->germany->id]);

        $this->assertNull($first->refresh()->overlappingCampaignName());
    }

    public function test_country_order_does_not_create_a_false_overlap_or_hide_a_real_one(): void
    {
        // The key sorts its ids, so [Norway, Germany] and [Germany, Norway] are
        // one targeting rather than two.
        $first = $this->activeCampaign('A', [$this->norway->id, $this->germany->id]);
        $this->activeCampaign('B', [$this->germany->id, $this->norway->id]);

        $this->assertSame('B', $first->refresh()->overlappingCampaignName());
    }

    public function test_a_different_delay_is_not_an_overlap(): void
    {
        // Different delays are different sends by definition — the brief says
        // so, and the selector only ever compares campaigns sharing one.
        $first = $this->activeCampaign('Fast', [$this->norway->id], ['delay_minutes' => 60]);
        $this->activeCampaign('Slow', [$this->norway->id], ['delay_minutes' => 120]);

        $this->assertNull($first->refresh()->overlappingCampaignName());
    }

    public function test_a_paused_campaign_neither_warns_nor_is_warned_about(): void
    {
        /*
         * Two paused drafts with identical targeting are an ordinary step on the
         * way to editing one of them. Warning there would train people to ignore
         * the warning.
         */
        $live = $this->activeCampaign('Live', [$this->norway->id]);

        $pausedId = $this->createCampaign([
            'name'            => 'Draft',
            'default_country' => false,
            'country_ids'     => [$this->norway->id],
        ])->json('id');

        $this->assertNull($live->refresh()->overlappingCampaignName());
        $this->assertNull(VerificationPromotionEmail::find($pausedId)->overlappingCampaignName());
    }

    public function test_free_spin_targeting_tells_two_country_campaigns_apart(): void
    {
        // Same country, different free-spin tier — they reach different people.
        $plain = $this->activeCampaign('Plain', [$this->norway->id]);

        $this->activeCampaign('Spins', [$this->norway->id], [
            'for_free_spin_offer' => true,
            'free_spins_type_id'  => $this->hundred->id,
        ]);

        $this->assertNull($plain->refresh()->overlappingCampaignName());
    }

    public function test_the_resource_carries_the_warning(): void
    {
        $this->activeCampaign('Nordics A', [$this->norway->id]);
        $second = $this->activeCampaign('Nordics B', [$this->norway->id]);

        $this->getJson($this->base() . "/templates/{$second->id}")
            ->assertOk()
            ->assertJsonPath('overlaps_with', 'Nordics A');
    }

    /**
     * A live campaign aimed at the given countries.
     *
     * @param  list<int>  $countryIds
     * @param  array<string, mixed>  $overrides
     */
    private function activeCampaign(string $name, array $countryIds, array $overrides = []): VerificationPromotionEmail
    {
        $id = $this->createCampaign([
            'name'            => $name,
            'default_country' => false,
            'country_ids'     => $countryIds,
            ...$overrides,
        ])->assertCreated()->json('id');

        $this->postJson($this->base() . "/templates/{$id}/activate")->assertOk();

        return VerificationPromotionEmail::find($id);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /**
     * A create payload: the required template fields plus whatever is under test.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'from_name'     => 'Winpalack',
            'from_email'    => 'offers@example.test',
            'subject'       => 'Your welcome offer',
            'active'        => false,
            'delay_minutes' => 60,
            'provider'      => VerificationPromotionEmail::PROVIDERS[0],

            /*
             * THE FIELDS A PUT CANNOT OMIT.
             *
             * The CREATE request lays VerificationPromotionEmail::defaults()
             * under the payload before validating, so a create may state only
             * what it cares about. The UPDATE request does not, by design: the
             * editor posts the whole template, so a field missing there is a
             * bug rather than a shorthand — and omitting one would otherwise
             * blank it.
             *
             * These three are the ones the rule set marks `required` and the
             * defaults would have supplied. Stated here so one helper serves
             * both paths; without them every PUT in this file 422s, which is
             * how the five tests added on 2026-12-30 failed the first time
             * they could actually be run.
             */
            'unsubscribe_label' => 'Unsubscribe',
            'button_color'      => '#1f8a4c',
            'accent_color'      => '#1f8a4c',

            ...$overrides,
        ];
    }

    /** @param  array<string, mixed>  $overrides */
    private function createCampaign(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson($this->base() . '/templates', $this->payload($overrides));
    }
}
