<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Contracts\StatesCountry;

/**
 * WHICH COUNTRY A PERSON IS IN, decided in exactly one place.
 *
 * ── THE RULE ───────────────────────────────────────────────────────────────
 *
 *     selected country, else IP country, else unknown
 *
 * and that order is not arbitrary. The selected one is what the person SAID;
 * the detected one is where their connection was. A visitor who tells us they
 * are in Austria while connecting through Frankfurt is telling us something a
 * geo provider cannot, and an email aimed at the country they chose is the one
 * they asked for.
 *
 * ── WHY IT IS A VALUE OBJECT AND NOT A STRING ──────────────────────────────
 *
 * Because every caller that needs the country also needs to know WHICH HALF it
 * came from, and a bare string cannot say. The send log has to record it (the
 * brief requires "the effective country and its source"), the admin has to
 * render a claim differently from a measurement, and a selector choosing the
 * Europe tier over the Default tier on the strength of a datacentre's address
 * is a decision somebody will have to explain later. Returning the pair
 * together means no caller can accidentally use one without the other.
 *
 * It also carries {@see self::isEuropean()} rather than making callers reach
 * for Countries themselves — the Europe tier is the one question the selector
 * asks of a country, and asking it through the resolved value is what keeps
 * "European" from being computed off the detected code when a selected one
 * exists.
 *
 * ── UNKNOWN IS A REAL STATE, NOT AN ERROR ──────────────────────────────────
 *
 * Most rows have no selected country (the form field is optional) and some have
 * no detected one (a failed or unbilled lookup, or a row older than the geo
 * columns). `unknown` is the honest answer for those and it routes straight to
 * the Default tier. Nothing here throws, nothing defaults to a country nobody
 * chose, and a missing country never stops a send from being decided.
 *
 * Side-effect free. It reads two already-normalised codes and returns a value;
 * it never queries, never writes and never looks at the clock.
 */
final readonly class EffectiveCountry
{
    /** The person chose this country on a form. */
    public const string SOURCE_SELECTED = 'selected';

    /** A geo provider placed their signup address in this country. */
    public const string SOURCE_IP = 'ip';

    /** Neither was available. {@see self::code()} is null. */
    public const string SOURCE_UNKNOWN = 'unknown';

    private function __construct(
        public ?string $code,
        public string $source,
    ) {}

    /**
     * Resolve from two raw codes — the claim first, the measurement second.
     *
     * Both are put through {@see Countries::normalise()}, so "de", "DE" and a
     * stray " de " are one country and anything the application does not
     * recognise ("QQ", "ZZ", the empty string an untouched `<select>` posts) is
     * treated as not stated rather than as a country. That matters most for the
     * DETECTED half: a provider can return a code this list does not carry, and
     * silently targeting email at it would be worse than falling through.
     */
    public static function resolve(?string $selected, ?string $detected): self
    {
        $selected = Countries::normalise($selected);

        if ($selected !== null) {
            return new self($selected, self::SOURCE_SELECTED);
        }

        $detected = Countries::normalise($detected);

        if ($detected !== null) {
            return new self($detected, self::SOURCE_IP);
        }

        return new self(null, self::SOURCE_UNKNOWN);
    }

    /** Resolve from any row that carries both answers. */
    public static function for(StatesCountry $person): self
    {
        return self::resolve($person->selectedCountryCode(), $person->detectedCountryCode());
    }

    /** Nothing known at all — the Default tier, by itself. */
    public static function unknown(): self
    {
        return new self(null, self::SOURCE_UNKNOWN);
    }

    /**
     * The strongest of several readings of the SAME person.
     *
     * One address can exist in both `newsletters` and `forum_users` — the brief
     * requires one email in that case, and requires the country to "prefer any
     * selected country over an IP country". That is a decision ACROSS rows, not
     * within one, so it cannot live in resolve(): a subscriber row with no
     * selection and a member row that has one must answer with the member's.
     *
     * Ranked selected > ip > unknown, first of its rank wins, and the ordering
     * of the arguments therefore decides ties. Callers pass the row they want
     * to win first — which, for the two promotion streams, is the newsletter,
     * because subscribing is the explicit opt-in.
     */
    public static function best(self ...$candidates): self
    {
        $rank = [self::SOURCE_SELECTED => 0, self::SOURCE_IP => 1, self::SOURCE_UNKNOWN => 2];
        $best = null;

        foreach ($candidates as $candidate) {
            if ($best === null || $rank[$candidate->source] < $rank[$best->source]) {
                $best = $candidate;
            }
        }

        return $best ?? self::unknown();
    }

    /** Was anything known at all? */
    public function isKnown(): bool
    {
        return $this->code !== null;
    }

    /** Is this person in Europe? Unknown is never European — see the class docblock. */
    public function isEuropean(): bool
    {
        return Countries::isEuropean($this->code);
    }

    /** The English name, for a log line or an admin cell. Null when unknown. */
    public function name(): ?string
    {
        return Countries::name($this->code);
    }

    /**
     * The pair, for the send log and the selection trace.
     *
     * @return array{country: string|null, country_source: string}
     */
    public function toLog(): array
    {
        return ['country' => $this->code, 'country_source' => $this->source];
    }
}
