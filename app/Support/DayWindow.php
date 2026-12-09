<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Turns a MOMENT chosen by a human — a calendar date, or a date and a time —
 * into the UTC instants that bound it.
 *
 * ── The bug this exists to kill ─────────────────────────────────────────────
 *
 * An admin date picker hands back a calendar day in the operator's own
 * timezone — "2026-10-20" means *their* 20th. The database stores instants in
 * UTC. Passing that string straight into a `where` makes MySQL read it as
 * `2026-10-20 00:00:00 UTC`, which for an operator in UTC+3 is 03:00 on their
 * 20th: the first three hours of their day are silently outside their own
 * filter.
 *
 * That is exactly what made the UniOne receivers screen unreadable. Mail handed
 * over at 21:30 UTC on the 19th is 00:30 on the 20th in UTC+3, so the row
 * rendered "20 Oct" — `toLocaleDateString` converts to local — while the filter
 * for the 20th found nothing and the filter for the 19th found everything. The
 * screen contradicted itself, and neither half was wrong on its own terms.
 *
 * ── The rule ────────────────────────────────────────────────────────────────
 *
 * A day is `[00:00:00, 23:59:59]` IN THE OPERATOR'S ZONE, converted to UTC.
 * `endOfDay()` rather than a literal `' 23:59:59'` string: the columns are
 * second-precision `timestamp`s today, but a future migration to
 * `timestamp(3)` would make a hand-built string quietly exclude the last
 * second of every window, and nobody would look here for it.
 *
 * ── A time may be given, and then the unit shrinks ──────────────────────────
 *
 * `2026-12-09T19:15` bounds that MINUTE — `[19:15:00, 19:15:59]` in the
 * operator's zone — and `2026-12-09T19:15:30` bounds that second. The unit is
 * always whatever the operator actually typed, taken WHOLE:
 *
 *   - picking 19:15 as the start must not skip a send at 19:15:40, and
 *   - picking 19:15 as the end must not exclude one either.
 *
 * Anything else makes a one-minute window `from = to = 19:15` match nothing,
 * which is the first thing anybody tries. A date with no time keeps meaning the
 * whole day, so every caller that sends only a date is unaffected.
 *
 * The `T` of an HTML `datetime-local` input and a plain space are both
 * accepted, because the two are the same value and only differ by which widget
 * produced them.
 *
 * DST is handled by Carbon rather than by arithmetic — on a spring-forward day
 * the local midnight may not exist, and an offset computed once and reused is
 * wrong for half the year. That is also why this takes an IANA NAME
 * ("Europe/Tallinn") and not a numeric offset.
 *
 * ── Failing safe ────────────────────────────────────────────────────────────
 *
 * An absent, empty or unrecognised zone falls back to UTC — the behaviour every
 * caller had before this class existed. A browser sending a zone name PHP does
 * not know (or no zone at all) must narrow nobody's results to zero; it just
 * stops getting the local-day correction.
 *
 * A value that is not a date (or a date and time) at all yields NO bound rather
 * than an invented one, for the same reason: these filters are reached from
 * bookmarks and back buttons, and a stale query string should show an
 * unfiltered listing, never an empty one.
 */
final class DayWindow
{
    /**
     * The first instant of `$value` in `$timezone`, as UTC.
     *
     * `$value` is `YYYY-MM-DD`, optionally with a time: `YYYY-MM-DD HH:MM` or
     * the HTML `datetime-local` spelling `YYYY-MM-DDTHH:MM`, with optional
     * seconds. Returns null for a null/blank value so callers can feed it
     * straight into a conditional `when()` without a second null check.
     */
    public static function startUtc(?string $value, ?string $timezone): ?Carbon
    {
        return self::bound($value, $timezone, start: true);
    }

    /** The last instant of `$value` in `$timezone`, as UTC. */
    public static function endUtc(?string $value, ?string $timezone): ?Carbon
    {
        return self::bound($value, $timezone, start: false);
    }

    /**
     * The first instant strictly AFTER `$value` — the next day, minute or
     * second, depending on what was given.
     *
     * For "added after X", which excludes X itself. It exists instead of
     * `endUtc($v)->addSecond()` because `endOfDay()` carries .999999
     * microseconds: adding a second to it lands on `00:00:00.999999`, and since
     * MySQL DATETIME stores no microseconds every row written in that first
     * second fails a `>=` against it and vanishes from the audience. That bug
     * was found once already, in PhoneAudienceFilter; this is the shape that
     * cannot reproduce it.
     */
    public static function afterUtc(?string $value, ?string $timezone): ?Carbon
    {
        return self::bound($value, $timezone, start: true, next: true);
    }

    /**
     * Is this a timezone PHP can resolve?
     *
     * Used by the request validation so a bad value is rejected at the edge
     * rather than silently ignored here — the two behave the same, but a
     * validation error is visible and a silent fallback is not.
     */
    public static function isValidTimezone(string $timezone): bool
    {
        if (trim($timezone) === '') {
            return false;
        }

        try {
            new \DateTimeZone($timezone);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * `YYYY-MM-DD`, then optionally `T`/space + `HH:MM`, then optionally `:SS`.
     *
     * The hour and minute ranges are in the pattern rather than left to the
     * parser: `createFromFormat` happily rolls `25:00` over into the next day,
     * and a filter boundary that lands on a different day than the one typed is
     * the exact class of bug this file exists to prevent.
     */
    private const string PATTERN = '/^(\\d{4}-\\d{2}-\\d{2})(?:[T ]([01]\\d|2[0-3]):([0-5]\\d)(?::([0-5]\\d))?)?$/';

    private static function bound(?string $value, ?string $timezone, bool $start, bool $next = false): ?Carbon
    {
        $value = trim((string) $value);

        if ($value === '' || preg_match(self::PATTERN, $value, $parts) !== 1) {
            return null;
        }

        $zone = ($timezone !== null && self::isValidTimezone($timezone)) ? $timezone : 'UTC';

        try {
            // `!Y-m-d` zeroes the time fields, so the date is always placed at
            // local midnight and only the branches below move it.
            $moment = Carbon::createFromFormat('!Y-m-d', $parts[1], $zone);
        } catch (Throwable) {
            // Unparseable: behave as if no bound was given rather than
            // inventing one. (Note what this does NOT catch: `2026-02-31`
            // rolls over to 3 March rather than throwing. That has always been
            // true here, and a picker cannot produce it.)
            return null;
        }

        // Date only: the whole day, as it always was.
        if (! isset($parts[2])) {
            return $next
                ? $moment->startOfDay()->addDay()->utc()
                : ($start ? $moment->startOfDay() : $moment->endOfDay())->utc();
        }

        $moment->setTime((int) $parts[2], (int) $parts[3], (int) ($parts[4] ?? 0));

        // Whole minute unless the operator was explicit about the second — see
        // the class note: `from = to = 19:15` has to match a send at 19:15:40.
        $unit = isset($parts[4]) ? 'Second' : 'Minute';

        if ($next) {
            // Start of the unit, then one unit on. Never endOf()+1: see
            // afterUtc() for the microsecond that costs.
            return $moment->{'startOf' . $unit}()->{'add' . $unit}()->utc();
        }

        return $moment->{($start ? 'startOf' : 'endOf') . $unit}()->utc();
    }
}
