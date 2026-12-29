<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Countries;
use App\Support\EffectiveCountry;
use PHPUnit\Framework\TestCase;

/**
 * The ONE definition of which country a person is in.
 *
 * A unit test, with no database: the class reads two codes and returns a value.
 * That is the point of it — the rule "selected, else IP, else unknown" has to be
 * stateable without a row, or it would end up restated in every caller.
 *
 * What these tests defend, in order of how much it would cost to get wrong:
 *
 *   1. THE PRIORITY. A visitor who says Austria while connecting through
 *      Frankfurt gets Austria. Inverting this sends the email the geo provider
 *      chose rather than the one the person asked for, and nothing on the row
 *      would look wrong.
 *   2. THE SOURCE TRAVELS WITH THE CODE. The brief requires the send log to
 *      record the country AND where it came from; a caller that could get one
 *      without the other would eventually log a datacentre's verdict as a
 *      subscriber's choice.
 *   3. UNKNOWN IS A STATE. Most rows have no selected country and some have
 *      neither, and nothing may throw or invent a country for them.
 */
class EffectiveCountryTest extends TestCase
{
    public function test_the_selected_country_wins_over_the_detected_one(): void
    {
        $country = EffectiveCountry::resolve('AT', 'DE');

        $this->assertSame('AT', $country->code);
        $this->assertSame(EffectiveCountry::SOURCE_SELECTED, $country->source);
        $this->assertSame('Austria', $country->name());
    }

    public function test_the_detected_country_is_used_when_nothing_was_selected(): void
    {
        $country = EffectiveCountry::resolve(null, 'DE');

        $this->assertSame('DE', $country->code);
        $this->assertSame(EffectiveCountry::SOURCE_IP, $country->source);
    }

    public function test_nothing_known_is_unknown_rather_than_an_error(): void
    {
        $country = EffectiveCountry::resolve(null, null);

        $this->assertNull($country->code);
        $this->assertSame(EffectiveCountry::SOURCE_UNKNOWN, $country->source);
        $this->assertFalse($country->isKnown());
        $this->assertNull($country->name());
        // Unknown goes straight to the Default tier and must never reach the
        // Europe one.
        $this->assertFalse($country->isEuropean());
    }

    public function test_an_unrecognised_code_is_treated_as_not_stated(): void
    {
        /*
         * This matters most for the DETECTED half: a geo provider can return a
         * code this application does not carry, and silently targeting email at
         * it would be worse than falling through to the next source.
         */
        $country = EffectiveCountry::resolve('QQ', 'DE');

        $this->assertSame('DE', $country->code, 'An unknown selection must fall through to the address.');
        $this->assertSame(EffectiveCountry::SOURCE_IP, $country->source);

        $neither = EffectiveCountry::resolve('ZZ', 'XX');

        $this->assertNull($neither->code);
        $this->assertSame(EffectiveCountry::SOURCE_UNKNOWN, $neither->source);
    }

    public function test_the_empty_string_an_untouched_select_posts_is_not_a_country(): void
    {
        $country = EffectiveCountry::resolve('', 'NO');

        $this->assertSame('NO', $country->code);
        $this->assertSame(EffectiveCountry::SOURCE_IP, $country->source);
    }

    public function test_a_code_is_normalised_however_it_was_written(): void
    {
        // One normaliser, shared with the Form Requests and the name lookup, so
        // "de" and "DE" cannot become two countries anywhere in the chain.
        foreach (['de', ' de ', 'De'] as $written) {
            $country = EffectiveCountry::resolve($written, null);

            $this->assertSame('DE', $country->code, var_export($written, true));
            $this->assertSame(EffectiveCountry::SOURCE_SELECTED, $country->source);
        }
    }

    public function test_europe_is_decided_from_the_effective_country_not_the_address(): void
    {
        /*
         * The case this exists for: somebody who SAYS Japan while connecting
         * from Germany is not European, and somebody who says Spain while
         * connecting from Japan is. Computing "European" off the detected code
         * would get both backwards, and the Europe tier would quietly serve the
         * wrong list.
         */
        $this->assertFalse(EffectiveCountry::resolve('JP', 'DE')->isEuropean());
        $this->assertTrue(EffectiveCountry::resolve('ES', 'JP')->isEuropean());
        $this->assertTrue(EffectiveCountry::resolve(null, 'PL')->isEuropean());
    }

    public function test_best_prefers_a_selection_from_any_row_over_an_address(): void
    {
        /*
         * One address can exist in both `newsletters` and `forum_users`. The
         * brief requires one email in that case and requires the country to
         * "prefer any selected country over an IP country" — a decision ACROSS
         * rows, which resolve() cannot make.
         */
        $subscriber = EffectiveCountry::resolve(null, 'DE');   // no selection, German address
        $member = EffectiveCountry::resolve('NO', 'DE');       // chose Norway

        $best = EffectiveCountry::best($subscriber, $member);

        $this->assertSame('NO', $best->code);
        $this->assertSame(EffectiveCountry::SOURCE_SELECTED, $best->source);
    }

    public function test_best_breaks_a_tie_on_argument_order(): void
    {
        // Both rows carry a selection, so the caller's ordering decides — and
        // for the promotion streams the newsletter is passed first, because
        // subscribing is the explicit opt-in.
        $newsletter = EffectiveCountry::resolve('NO', null);
        $member = EffectiveCountry::resolve('PL', null);

        $this->assertSame('NO', EffectiveCountry::best($newsletter, $member)->code);
        $this->assertSame('PL', EffectiveCountry::best($member, $newsletter)->code);
    }

    public function test_best_of_nothing_is_unknown(): void
    {
        $this->assertSame(EffectiveCountry::SOURCE_UNKNOWN, EffectiveCountry::best()->source);
        $this->assertNull(EffectiveCountry::best(EffectiveCountry::unknown())->code);
    }

    public function test_it_reports_the_pair_for_the_send_log(): void
    {
        // The brief: log "the effective country and its source". One array, so a
        // caller cannot record half of it.
        $this->assertSame(
            ['country' => 'AT', 'country_source' => EffectiveCountry::SOURCE_SELECTED],
            EffectiveCountry::resolve('AT', 'DE')->toLog(),
        );

        $this->assertSame(
            ['country' => null, 'country_source' => EffectiveCountry::SOURCE_UNKNOWN],
            EffectiveCountry::unknown()->toLog(),
        );
    }

    public function test_every_code_it_can_return_is_one_the_admin_can_render(): void
    {
        // A resolved country is printed in the admin and in exports by name. A
        // code that resolves but has no name would render as a blank cell.
        foreach (['DE', 'ES', 'JP', 'XK'] as $code) {
            $country = EffectiveCountry::resolve($code, null);

            $this->assertNotNull($country->name());
            $this->assertSame(Countries::name($code), $country->name());
        }
    }
}
