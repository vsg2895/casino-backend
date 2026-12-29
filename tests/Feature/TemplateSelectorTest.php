<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\BonusTemplates\Models\BonusTemplate;
use App\Models\Continent;
use App\Models\Country;
use App\Models\FreeSpinsType;
use App\Models\Site;
use App\Models\VerificationPromotionEmail;
use App\Services\Promotions\PromotionRecipient;
use App\Services\Promotions\SelectionResult;
use App\Services\Promotions\TemplateSelector;
use App\Support\EffectiveCountry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * THE TWELVE CASES, run against BOTH sections.
 *
 * The brief states them as a matrix over one fixture:
 *
 *   Casino1  Europe, Argentina, Australia
 *   Casino2  Norway, Brazil, Turkey
 *   Casino3  New Zealand, Canada, Poland
 *
 * each with a "100 free spins", a "50 free spins" and an unticked campaign,
 * plus a Default + All types and a Default + unticked.
 *
 * Every case below is built once and asserted twice — once over
 * `BonusTemplate` and once over `VerificationPromotionEmail` — because the
 * whole argument for ONE selector is that the two sections cannot answer
 * differently. A test that only exercised one of them would let them drift
 * exactly where it matters.
 *
 * ── THE TWO RULES THAT DECIDE EVERY CASE ──────────────────────────────────
 *
 * COUNTRY OUTRANKS FREE SPINS. A tier with no eligible campaign falls through
 * rather than failing: a Germany campaign that is only for 100-spin signups
 * does not keep a German without spins from reaching the Default one.
 *
 * THE FREE-SPIN MATCH IS ASYMMETRIC. An unticked campaign is the FALLBACK for
 * somebody with a signup, not a campaign they are excluded from — case 6 is
 * the one that pins this. A ticked campaign never reaches somebody without one.
 */
class TemplateSelectorTest extends TestCase
{
    use RefreshDatabase;

    private TemplateSelector $selector;

    /** @var array<string, Country> */
    private array $countries = [];

    private FreeSpinsType $hundred;

    private FreeSpinsType $fifty;

    private FreeSpinsType $twoHundred;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->selector = new TemplateSelector();
        $this->site = Site::factory()->create();

        $this->hundred = FreeSpinsType::create(['name' => '100 free spins']);
        $this->fifty = FreeSpinsType::create(['name' => '50 free spins']);
        $this->twoHundred = FreeSpinsType::create(['name' => '200 free spins']);

        $this->seedCountries();
    }

    /**
     * The country rows the fixture names, plus the two pseudo-rows.
     *
     * Created rather than assumed: the shipped country grid is seeded by
     * migrations and incremental seeders, and a test asserting about a RULE
     * should not also be asserting that a particular country was seeded.
     */
    private function seedCountries(): void
    {
        $europe = Continent::firstOrCreate(['slug' => 'europe'], ['name' => 'Europe', 'position' => 10]);
        $other = Continent::firstOrCreate(['slug' => 'america'], ['name' => 'America', 'position' => 20]);

        $rows = [
            // slug => [name, code, continent]
            Country::EUROPE_SLUG    => ['Europe', 'EU', $europe],
            Country::WORLDWIDE_SLUG => ['Worldwide', 'WW', $europe],
            'argentina'             => ['Argentina', 'AR', $other],
            'australia'             => ['Australia', 'AU', $other],
            'norway'                => ['Norway', 'NO', $europe],
            'brazil'                => ['Brazil', 'BR', $other],
            'turkey'                => ['Türkiye', 'TR', $europe],
            'new-zealand'           => ['New Zealand', 'NZ', $other],
            'canada'                => ['Canada', 'CA', $other],
            'poland'                => ['Poland', 'PL', $europe],
        ];

        foreach ($rows as $slug => [$name, $code, $continent]) {
            $this->countries[$slug] = Country::firstOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'code' => $code, 'continent_id' => $continent->id, 'active' => true],
            );
        }
    }

    /** @return list<int> */
    private function ids(string ...$slugs): array
    {
        return array_map(fn (string $s): int => (int) $this->countries[$s]->id, $slugs);
    }

    // ── Building the fixture, once per section ────────────────────────────

    /**
     * The brief's eleven campaigns, as whichever section is under test.
     *
     * Names are the brief's own ("Casino1 100") so a failure reads as the case
     * it came from. Created in a FIXED ORDER, because id order is the
     * tie-break: Casino1 before Casino2 before Casino3, and the Default pair
     * last, so a bug that reached the Default tier too eagerly cannot be hidden
     * by it happening to be first.
     *
     * @return \Illuminate\Support\Collection<int, Model>
     */
    private function fixture(string $section): \Illuminate\Support\Collection
    {
        $casinos = [
            'Casino1' => $this->ids(Country::EUROPE_SLUG, 'argentina', 'australia'),
            'Casino2' => $this->ids('norway', 'brazil', 'turkey'),
            'Casino3' => $this->ids('new-zealand', 'canada', 'poland'),
        ];

        $templates = [];

        foreach ($casinos as $label => $countryIds) {
            $templates[] = $this->campaign($section, "{$label} 100", $countryIds, $this->hundred->id);
            $templates[] = $this->campaign($section, "{$label} 50", $countryIds, $this->fifty->id);
            $templates[] = $this->campaign($section, "{$label} unchecked", $countryIds, null);
        }

        // Default + All FreeSpinsTypes, then Default + unchecked.
        $templates[] = $this->campaign($section, 'Default all', [], null, allTypes: true);
        $templates[] = $this->campaign($section, 'Default unchecked', [], null);

        return collect($templates);
    }

    /**
     * One campaign in whichever section, with its countries attached.
     *
     * The two models differ in table, in the name of their active flag and in
     * their required fields — and in nothing the selector reads. That is the
     * point of the parameter.
     *
     * @param  list<int>  $countryIds  empty means a Default-country campaign
     */
    private function campaign(
        string $section,
        string $name,
        array $countryIds,
        ?int $freeSpinsTypeId,
        bool $allTypes = false,
    ): Model {
        $forFreeSpins = $freeSpinsTypeId !== null || $allTypes;

        $targeting = [
            'default_country'      => $countryIds === [],
            'for_free_spin_offer'  => $forFreeSpins,
            'all_free_spins_types' => $allTypes,
            'free_spins_type_id'   => $allTypes ? null : $freeSpinsTypeId,
        ];

        $template = $section === BonusTemplate::class
            ? BonusTemplate::create([
                'name'            => $name,
                'site_id'         => $this->site->id,
                'subject'         => $name,
                'from_name'       => 'Brand',
                'from_email'      => 'offers@example.test',
                'audience'        => BonusTemplate::AUDIENCE_NEWSLETTER,
                'recipient_scope' => BonusTemplate::SCOPE_ALL,
                'delay_days'      => 3,
                ...$targeting,
            ])
            : VerificationPromotionEmail::create([
                ...VerificationPromotionEmail::defaults(),
                'name' => $name,
                ...$targeting,
            ]);

        $template->countries()->sync($countryIds);

        return $template->load('countries');
    }

    /** Both sections, so no case can be asserted about only one. */
    public static function sections(): array
    {
        return [
            'bonus templates'      => [BonusTemplate::class],
            'after verification'   => [VerificationPromotionEmail::class],
        ];
    }

    /** A person: a chosen country, an address country, and a spins signup. */
    private function person(?string $selected, ?string $detected, ?int $freeSpinsTypeId = null): PromotionRecipient
    {
        return PromotionRecipient::of(
            'reader@example.test',
            EffectiveCountry::resolve($selected, $detected),
            $freeSpinsTypeId,
        );
    }

    /** @return SelectionResult */
    private function choose(string $section, PromotionRecipient $person): SelectionResult
    {
        return $this->selector->select($this->fixture($section), $person);
    }

    private function assertChoice(string $section, PromotionRecipient $person, string $expected, string $tier): void
    {
        $result = $this->choose($section, $person);

        $this->assertTrue($result->matchedAny(), "Expected “{$expected}”, got nothing: {$result->reason}");
        $this->assertSame($expected, $result->template->name, 'reason: ' . $result->reason);
        $this->assertSame($tier, $result->tier, 'reason: ' . $result->reason);
    }

    // ── The twelve cases ──────────────────────────────────────────────────

    #[DataProvider('sections')]
    public function test_case_1_germany_with_100_free_spins_gets_casino1_100(string $section): void
    {
        // No campaign names Germany, but Germany is European and Casino1 names
        // Europe — so the Europe tier claims them before the Default one, and
        // within it their exact spins type wins.
        $this->assertChoice($section, $this->person('DE', null, $this->hundred->id), 'Casino1 100', SelectionResult::TIER_EUROPE);
    }

    #[DataProvider('sections')]
    public function test_case_2_no_selection_ip_argentina_no_spins_gets_casino1_unchecked(string $section): void
    {
        // The address is all there is, and it is enough: Casino1 names Argentina
        // exactly. With no signup, only the unticked campaign may reach them.
        $this->assertChoice($section, $this->person(null, 'AR'), 'Casino1 unchecked', SelectionResult::TIER_COUNTRY);
    }

    #[DataProvider('sections')]
    public function test_case_3_selected_norway_beats_ip_germany(string $section): void
    {
        /*
         * THE CASE THE WHOLE "effective country" RULE EXISTS FOR. Germany would
         * have reached Casino1 through the Europe tier; Norway is named exactly
         * by Casino2, and what the person SAID wins.
         */
        $this->assertChoice($section, $this->person('NO', 'DE', $this->hundred->id), 'Casino2 100', SelectionResult::TIER_COUNTRY);
    }

    #[DataProvider('sections')]
    public function test_case_4_ip_poland_no_spins_gets_casino3_unchecked(string $section): void
    {
        $this->assertChoice($section, $this->person(null, 'PL'), 'Casino3 unchecked', SelectionResult::TIER_COUNTRY);
    }

    #[DataProvider('sections')]
    public function test_case_5_canada_with_50_free_spins_gets_casino3_50(string $section): void
    {
        $this->assertChoice($section, $this->person('CA', null, $this->fifty->id), 'Casino3 50', SelectionResult::TIER_COUNTRY);
    }

    #[DataProvider('sections')]
    public function test_case_6_brazil_with_200_free_spins_falls_back_to_casino2_unchecked(string $section): void
    {
        /*
         * THE CASE THAT PINS THE ASYMMETRY.
         *
         * They HAVE a signup, and no Brazil campaign covers 200 spins — there is
         * no "all types" one either. An unticked campaign is their FALLBACK, not
         * a campaign they are excluded from, so Casino2 unchecked takes them
         * rather than the Default tier.
         *
         * Written as "unticked means no signup", this returns Default unchecked
         * and every country-specific campaign silently stops covering anybody
         * whose spins type nobody wrote a campaign for.
         */
        $this->assertChoice($section, $this->person('BR', null, $this->twoHundred->id), 'Casino2 unchecked', SelectionResult::TIER_COUNTRY);
    }

    #[DataProvider('sections')]
    public function test_case_7_japan_with_100_free_spins_gets_default_all(string $section): void
    {
        // Japan is named by nobody and is not European, so the Default tier
        // takes them — and there, "any free spins" is more specific than
        // unticked.
        $this->assertChoice($section, $this->person('JP', null, $this->hundred->id), 'Default all', SelectionResult::TIER_DEFAULT);
    }

    #[DataProvider('sections')]
    public function test_case_8_japan_without_spins_gets_default_unchecked(string $section): void
    {
        // "Default all" is ticked, so it cannot reach somebody with no signup.
        $this->assertChoice($section, $this->person('JP', null), 'Default unchecked', SelectionResult::TIER_DEFAULT);
    }

    #[DataProvider('sections')]
    public function test_case_9_unknown_country_with_50_free_spins_gets_default_all(string $section): void
    {
        $this->assertChoice($section, $this->person(null, null, $this->fifty->id), 'Default all', SelectionResult::TIER_DEFAULT);
    }

    #[DataProvider('sections')]
    public function test_case_10_unknown_country_without_spins_gets_default_unchecked(string $section): void
    {
        $this->assertChoice($section, $this->person(null, null), 'Default unchecked', SelectionResult::TIER_DEFAULT);
    }

    #[DataProvider('sections')]
    public function test_case_11_a_country_covered_only_by_spins_campaigns_falls_through(string $section): void
    {
        /*
         * A tier with no ELIGIBLE campaign falls through rather than failing.
         *
         * CANADA, not Turkey. Turkey is European — so the Europe tier takes a
         * Turkish reader before the Default one ever gets a look, which is
         * correct and makes it the wrong country for this case. Canada is named
         * only by Casino3 and is not European, so removing Casino3's unticked
         * campaign leaves the tier with nothing a spins-less reader may have.
         */
        $pool = $this->fixture($section)->filter(
            static fn (Model $t): bool => $t->name !== 'Casino3 unchecked',
        );

        $result = $this->selector->select($pool, $this->person('CA', null));

        $this->assertSame('Default unchecked', $result->template?->name, 'reason: ' . $result->reason);
        $this->assertSame(SelectionResult::TIER_DEFAULT, $result->tier);
    }

    #[DataProvider('sections')]
    public function test_a_european_country_falls_to_europe_before_default(string $section): void
    {
        /*
         * The near-miss this test exists for. Turkey is named only by Casino2,
         * and with Casino2's unticked campaign gone a spins-less Turkish reader
         * has nothing at the exact tier — but Turkey is EUROPEAN, so the Europe
         * tier takes them next, not the Default one.
         *
         * Country outranks free spins, and the tiers are walked in order: the
         * fall-through from a tier is to the NEXT tier, never straight to the
         * fallback. Writing case 11 with Turkey instead of Canada asserted the
         * opposite and was wrong about the rule rather than about the code.
         */
        $pool = $this->fixture($section)->filter(
            static fn (Model $t): bool => $t->name !== 'Casino2 unchecked',
        );

        $result = $this->selector->select($pool, $this->person('TR', null));

        $this->assertSame('Casino1 unchecked', $result->template?->name, 'reason: ' . $result->reason);
        $this->assertSame(SelectionResult::TIER_EUROPE, $result->tier);
    }

    #[DataProvider('sections')]
    public function test_case_12_nothing_matches_and_the_reason_is_recorded(string $section): void
    {
        // Every Default campaign removed: a person nobody claims is simply not
        // owed an email, and that is a result rather than a failure.
        $pool = $this->fixture($section)->filter(
            static fn (Model $t): bool => ! str_starts_with((string) $t->name, 'Default'),
        );

        $result = $this->selector->select($pool, $this->person('JP', null));

        $this->assertFalse($result->matchedAny());
        $this->assertSame(SelectionResult::TIER_NONE, $result->tier);
        $this->assertStringContainsString('Japan', $result->reason);
        $this->assertNull($result->toLog()['template_id']);
    }

    // ── Worldwide, and the tier it sits in ────────────────────────────────

    #[DataProvider('sections')]
    public function test_worldwide_beats_the_default_campaigns(string $section): void
    {
        /*
         * The owner's instruction of 2026-12-28. Ticking Worldwide is an
         * EXPLICIT country choice — "this campaign is for any country" — so it
         * must beat the fallback campaigns.
         */
        $pool = $this->fixture($section)->push(
            $this->campaign($section, 'Everywhere', $this->ids(Country::WORLDWIDE_SLUG), null),
        );

        $result = $this->selector->select($pool, $this->person('JP', null));

        $this->assertSame('Everywhere', $result->template?->name, 'reason: ' . $result->reason);
        $this->assertSame(SelectionResult::TIER_WORLDWIDE, $result->tier);
    }

    #[DataProvider('sections')]
    public function test_an_exact_country_still_beats_worldwide(string $section): void
    {
        // A wildcard is broader, not stronger.
        $pool = $this->fixture($section)->push(
            $this->campaign($section, 'Everywhere', $this->ids(Country::WORLDWIDE_SLUG), null),
        );

        $result = $this->selector->select($pool, $this->person('CA', null));

        $this->assertSame('Casino3 unchecked', $result->template?->name, 'reason: ' . $result->reason);
        $this->assertSame(SelectionResult::TIER_COUNTRY, $result->tier);
    }

    #[DataProvider('sections')]
    public function test_europe_still_beats_worldwide(string $section): void
    {
        $pool = $this->fixture($section)->push(
            $this->campaign($section, 'Everywhere', $this->ids(Country::WORLDWIDE_SLUG), null),
        );

        $result = $this->selector->select($pool, $this->person('DE', null));

        $this->assertSame(SelectionResult::TIER_EUROPE, $result->tier, 'reason: ' . $result->reason);
    }

    #[DataProvider('sections')]
    public function test_an_unknown_country_goes_straight_to_default_skipping_worldwide(string $section): void
    {
        /*
         * "Any country" is still a statement about countries, and somebody we
         * could not place is not in one. The brief says unknown goes directly
         * to the Default tier.
         */
        $pool = $this->fixture($section)->push(
            $this->campaign($section, 'Everywhere', $this->ids(Country::WORLDWIDE_SLUG), null),
        );

        $result = $this->selector->select($pool, $this->person(null, null));

        $this->assertSame('Default unchecked', $result->template?->name, 'reason: ' . $result->reason);
        $this->assertSame(SelectionResult::TIER_DEFAULT, $result->tier);
    }

    // ── Determinism ───────────────────────────────────────────────────────

    #[DataProvider('sections')]
    public function test_a_tie_is_broken_by_the_lowest_id(string $section): void
    {
        /*
         * Two campaigns aimed at exactly the same people. WHICH one wins matters
         * less than that it is always the same one: a selector that could answer
         * differently on two runs would send the same person two different
         * emails on a retry.
         */
        $first = $this->campaign($section, 'Twin A', $this->ids('canada'), null);
        $second = $this->campaign($section, 'Twin B', $this->ids('canada'), null);

        $pool = collect([$second, $first]); // deliberately out of id order

        $this->assertSame('Twin A', $this->selector->select($pool, $this->person('CA', null))->template?->name);
        // And again with the other ordering.
        $this->assertSame('Twin A', $this->selector->select(collect([$first, $second]), $this->person('CA', null))->template?->name);

        unset($second);
    }

    #[DataProvider('sections')]
    public function test_an_empty_pool_is_a_reason_not_a_crash(string $section): void
    {
        $result = $this->selector->select([], $this->person('CA', null));

        $this->assertFalse($result->matchedAny());
        $this->assertStringContainsString('delay', $result->reason);
    }

    // ── The merge, for one address on both lists ──────────────────────────

    public function test_a_member_selection_beats_a_subscribers_ip_country(): void
    {
        /*
         * The brief: one email, the newsletter's free spin data, and "for
         * country, prefer any selected country over an IP country" — ACROSS the
         * two rows. A member who chose Norway beats a subscriber whose address
         * merely resolved to Germany.
         */
        $subscriber = PromotionRecipient::of('x@example.test', EffectiveCountry::resolve(null, 'DE'), $this->hundred->id);
        $member = PromotionRecipient::of('x@example.test', EffectiveCountry::resolve('NO', null));

        $merged = PromotionRecipient::merged($subscriber, $member);

        $this->assertSame('NO', $merged->country->code);
        // The free-spin data stays the newsletter's — a member row never has any.
        $this->assertSame($this->hundred->id, $merged->freeSpinsTypeId);

        $this->assertChoice(BonusTemplate::class, $merged, 'Casino2 100', SelectionResult::TIER_COUNTRY);
    }

    public function test_the_newsletter_wins_a_tie_between_two_selections(): void
    {
        // Both chose a country, so the argument order decides — and the
        // newsletter goes first, because subscribing is the explicit opt-in.
        $subscriber = PromotionRecipient::of('x@example.test', EffectiveCountry::resolve('CA', null));
        $member = PromotionRecipient::of('x@example.test', EffectiveCountry::resolve('NO', null));

        $this->assertSame('CA', PromotionRecipient::merged($subscriber, $member)->country->code);
    }
}
