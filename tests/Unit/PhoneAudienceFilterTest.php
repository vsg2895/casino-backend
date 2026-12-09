<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Phone\PhoneAudienceFilter;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/**
 * Who a bulk SMS reaches.
 *
 * This object is not a listing filter. The same instance drives the listing,
 * the preview count the admin reads before pressing send, the fan-out and every
 * send batch — so a change in what it resolves to is a change in who receives a
 * message. Hence a unit test with exact instants rather than row counts.
 *
 * Two rules are pinned here above all:
 *
 *  1. WITHOUT a timezone, every window resolves exactly as it did before zones
 *     and times existed. Old queued payloads carry no `tz`, and they must keep
 *     meaning what they meant when they were queued.
 *  2. No boundary carries microseconds. `endOfDay()` is `.999999`, MySQL
 *     DATETIME stores none, and the one place that trap was hit before cost a
 *     whole second of rows out of an audience.
 */
class PhoneAudienceFilterTest extends TestCase
{
    /** UTC+4, no DST — the operator's zone in every example here. */
    private const string ZONE = 'Asia/Yerevan';

    /** @return array{0: ?string, 1: ?string} */
    private function window(PhoneAudienceFilter $filter): array
    {
        $range = $filter->resolvedRange(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

        if ($range === null) {
            return [null, null];
        }

        /*
         * The LOWER bound only, and the asymmetry is the whole point.
         *
         * It is compared with `>=`, so a stray .999999 on it excludes every row
         * written in that second — the bug this class carries a comment about.
         * The upper bound is compared with `<=` and `endOfDay()` has always
         * been .999999 there, which can only ever include more, never less.
         */
        if ($range[0] !== null) {
            $this->assertSame(0, $range[0]->micro, 'a >= boundary must not carry microseconds');
        }

        return [$range[0]?->toDateTimeString(), $range[1]?->toDateTimeString()];
    }

    public function test_without_a_timezone_every_typed_window_resolves_exactly_as_before(): void
    {
        // The regression guard. These are the instants this class produced
        // before it learned about zones and times at all.
        $this->assertSame(
            ['2026-12-09 00:00:00', '2026-12-09 23:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-12-09')),
        );
        $this->assertSame(
            [null, '2026-12-08 23:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'before', dateFrom: '2026-12-09')),
        );
        $this->assertSame(
            ['2026-12-10 00:00:00', null],
            $this->window(new PhoneAudienceFilter(mode: 'after', dateFrom: '2026-12-09')),
        );
        $this->assertSame(
            ['2026-12-09 00:00:00', '2026-12-10 23:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'range', dateFrom: '2026-12-09', dateTo: '2026-12-10')),
        );

        // And the relative modes, which are cut from the server's calendar when
        // there is no operator zone to cut them from.
        $this->assertSame(
            ['2026-12-09 00:00:00', '2026-12-09 23:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'today')),
        );
        $this->assertSame(
            ['2026-11-01 00:00:00', '2026-11-30 23:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'last_month')),
        );
    }

    public function test_a_typed_date_is_read_in_the_operators_zone(): void
    {
        // Their 9th starts four hours before the server's.
        $this->assertSame(
            ['2026-12-08 20:00:00', '2026-12-09 19:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-12-09', timezone: self::ZONE)),
        );
    }

    public function test_a_time_narrows_the_window_to_that_minute(): void
    {
        $this->assertSame(
            ['2026-12-09 19:15:00', '2026-12-09 19:15:59'],
            $this->window(new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-12-09T23:15', timezone: self::ZONE)),
        );

        $this->assertSame(
            ['2026-12-09 19:15:00', '2026-12-09 19:20:59'],
            $this->window(new PhoneAudienceFilter(
                mode: 'range',
                dateFrom: '2026-12-09T23:15',
                dateTo: '2026-12-09T23:20',
                timezone: self::ZONE,
            )),
        );
    }

    public function test_before_and_after_exclude_the_minute_they_name(): void
    {
        /*
         * "after 23:15" must not include the 23:15 batch itself — that is what
         * an admin means, and it is also what keeps "before X" and "after X"
         * from both matching the same rows.
         */
        $this->assertSame(
            [null, '2026-12-09 19:14:59'],
            $this->window(new PhoneAudienceFilter(mode: 'before', dateFrom: '2026-12-09T23:15', timezone: self::ZONE)),
        );
        $this->assertSame(
            ['2026-12-09 19:16:00', null],
            $this->window(new PhoneAudienceFilter(mode: 'after', dateFrom: '2026-12-09T23:15', timezone: self::ZONE)),
        );
    }

    public function test_the_relative_modes_are_cut_from_the_operators_calendar(): void
    {
        /*
         * `$now` here is noon UTC, which is 16:00 for the operator — the same
         * date on both clocks, so only the EDGES move: their day runs from
         * 20:00 the previous day to 19:59 UTC.
         */
        $this->assertSame(
            ['2026-12-08 20:00:00', '2026-12-09 19:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'today', timezone: self::ZONE)),
        );

        $this->assertSame(
            ['2026-12-07 20:00:00', '2026-12-08 19:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'yesterday', timezone: self::ZONE)),
        );

        // Months and quarters are cut from the same calendar, so their first
        // and last instants move with it too.
        $this->assertSame(
            ['2026-10-31 20:00:00', '2026-11-30 19:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'last_month', timezone: self::ZONE)),
        );
        $this->assertSame(
            ['2026-06-30 20:00:00', '2026-09-30 19:59:59'],
            $this->window(new PhoneAudienceFilter(mode: 'last_quarter', timezone: self::ZONE)),
        );
    }

    public function test_today_means_the_day_the_operator_is_actually_having(): void
    {
        /*
         * THE case this exists for. 21:00 UTC on the 9th is 01:00 on the 10th
         * in Yerevan: the admin is having the 10th while the server is still on
         * the 9th. "Added today" has to mean theirs, or an audience selected at
         * one in the morning is the previous day's numbers.
         */
        $lateEvening = Carbon::parse('2026-12-09 21:00:00', 'UTC');

        $range = (new PhoneAudienceFilter(mode: 'today', timezone: self::ZONE))->resolvedRange($lateEvening);

        $this->assertSame('2026-12-09 20:00:00', $range[0]->toDateTimeString());
        $this->assertSame('2026-12-10 19:59:59', $range[1]->toDateTimeString());

        // Without a zone the server's calendar still applies, unchanged.
        $server = (new PhoneAudienceFilter(mode: 'today'))->resolvedRange($lateEvening);

        $this->assertSame('2026-12-09 00:00:00', $server[0]->toDateTimeString());
    }

    public function test_a_relative_bound_is_handed_over_in_utc(): void
    {
        /*
         * The query grammar formats a bound in whatever zone it carries, so a
         * Carbon still set to Asia/Yerevan would bind its local wall-clock as
         * though it were UTC — four hours out, in the one direction nothing
         * downstream could detect.
         */
        $range = (new PhoneAudienceFilter(mode: 'today', timezone: self::ZONE))
            ->resolvedRange(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

        $this->assertSame('UTC', $range[0]->tzName);
        $this->assertSame('UTC', $range[1]->tzName);
    }

    public function test_a_time_survives_normalisation(): void
    {
        // It used to be truncated at ten characters, because every window was a
        // whole day. Truncating now would send to the entire day while the
        // admin believed they had picked one minute.
        $this->assertSame(
            '2026-12-09T23:15',
            (new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-12-09T23:15'))->dateFrom,
        );
        $this->assertSame(
            '2026-12-09T23:15',
            (new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-12-09 23:15'))->dateFrom,
            'a space separator is the same value as a T',
        );
    }

    public function test_an_unusable_date_is_no_audience_rather_than_a_wrong_one(): void
    {
        foreach (['next tuesday', '0000-00-00', '2026-02-31', '09.12.2026', '2026-12-09T25:00'] as $value) {
            $filter = new PhoneAudienceFilter(mode: 'on', dateFrom: $value);

            $this->assertNull($filter->dateFrom, $value);
            // An absolute mode with no usable date is not a filter at all — and
            // the send path refuses it at the HTTP layer before it gets here.
            $this->assertNull($filter->resolvedRange(), $value);
        }
    }

    public function test_an_unknown_zone_falls_back_to_the_server_clock(): void
    {
        $filter = new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-12-09', timezone: 'Mars/Olympus');

        $this->assertNull($filter->timezone);
        $this->assertSame(['2026-12-09 00:00:00', '2026-12-09 23:59:59'], $this->window($filter));
    }

    public function test_the_zone_survives_the_trip_through_a_queued_payload(): void
    {
        $original = new PhoneAudienceFilter(
            mode: 'range',
            dateFrom: '2026-12-09T23:15',
            dateTo: '2026-12-09T23:20',
            limit: 50,
            search: '+374',
            timezone: self::ZONE,
        );

        $this->assertSame($this->window($original), $this->window(PhoneAudienceFilter::fromArray($original->toArray())));

        // And a payload queued before this key existed still means UTC.
        $old = PhoneAudienceFilter::fromArray(['mode' => 'on', 'date_from' => '2026-12-09']);

        $this->assertNull($old->timezone);
        $this->assertSame(['2026-12-09 00:00:00', '2026-12-09 23:59:59'], $this->window($old));
    }

    public function test_the_description_names_the_zone_it_was_resolved_in(): void
    {
        /*
         * This string is the send confirmation an admin reads before pressing
         * the button, and the log line left behind. "added on 2026-12-09" is
         * ambiguous by exactly the hours that make two people disagree about
         * who was messaged.
         */
        $this->assertSame(
            'added on 2026-12-09 23:15 (Asia/Yerevan)',
            (new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-12-09T23:15', timezone: self::ZONE))->describe(),
        );

        $this->assertSame(
            'added on 2026-12-09',
            (new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-12-09'))->describe(),
        );

        // Named on the relative modes too, now that it decides which day
        // "today" is.
        $this->assertSame(
            'added today (Asia/Yerevan)',
            (new PhoneAudienceFilter(mode: 'today', timezone: self::ZONE))->describe(),
        );
    }
}
