<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\DayWindow;
use PHPUnit\Framework\TestCase;

/**
 * The boundaries every admin date filter is built on.
 *
 * Asia/Yerevan (UTC+4, no DST) throughout, because that is the zone the gap
 * these rules exist to close actually showed up in: a schedule configured at
 * 19:15 server time is rendered as 23:15 for an operator there, and 23:15 is
 * what they type into the filter.
 */
class DayWindowTest extends TestCase
{
    private const string ZONE = 'Asia/Yerevan';

    public function test_a_bare_date_still_bounds_the_whole_local_day(): void
    {
        // Unchanged behaviour, pinned: every other screen sends a date alone.
        $this->assertSame(
            '2026-12-08 20:00:00',
            DayWindow::startUtc('2026-12-09', self::ZONE)?->toDateTimeString(),
        );
        $this->assertSame(
            '2026-12-09 19:59:59',
            DayWindow::endUtc('2026-12-09', self::ZONE)?->toDateTimeString(),
        );
    }

    public function test_a_time_narrows_the_window_to_that_minute_in_the_operators_zone(): void
    {
        // 23:15 in Yerevan is the 19:15 UTC run the schedule is configured for.
        $this->assertSame(
            '2026-12-09 19:15:00',
            DayWindow::startUtc('2026-12-09T23:15', self::ZONE)?->toDateTimeString(),
        );
        $this->assertSame(
            '2026-12-09 19:15:59',
            DayWindow::endUtc('2026-12-09T23:15', self::ZONE)?->toDateTimeString(),
        );
    }

    public function test_the_minute_is_taken_whole_at_both_ends(): void
    {
        /*
         * THE POINT of the minute rule. `from = to = 23:15` is the obvious way
         * to ask for one run, and it has to match a send stamped at 19:15:40
         * UTC — which only works if the start rounds down and the end rounds
         * up. Anything else makes the first thing anyone tries return nothing.
         */
        $from = DayWindow::startUtc('2026-12-09T23:15', self::ZONE);
        $to = DayWindow::endUtc('2026-12-09T23:15', self::ZONE);
        $send = '2026-12-09 19:15:40';

        $this->assertTrue($from?->toDateTimeString() <= $send);
        $this->assertTrue($to?->toDateTimeString() >= $send);
    }

    public function test_a_space_separator_is_accepted_as_well_as_the_html_T(): void
    {
        $this->assertEquals(
            DayWindow::startUtc('2026-12-09T23:15', self::ZONE),
            DayWindow::startUtc('2026-12-09 23:15', self::ZONE),
        );
    }

    public function test_seconds_may_be_given_and_then_bound_that_second(): void
    {
        $this->assertSame(
            '2026-12-09 19:15:30',
            DayWindow::startUtc('2026-12-09T23:15:30', self::ZONE)?->toDateTimeString(),
        );
        $this->assertSame(
            '2026-12-09 19:15:30',
            DayWindow::endUtc('2026-12-09T23:15:30', self::ZONE)?->toDateTimeString(),
        );
    }

    public function test_an_unusable_value_yields_no_bound_rather_than_an_invented_one(): void
    {
        /*
         * These filters are reached from bookmarks and back buttons. A value
         * nobody can read must widen the listing to everything, never narrow it
         * to nothing — an empty table reads as "there were no sends".
         */
        foreach (['', '   ', 'yesterday', '2026-12-09T25:00', '2026-12-09T23:75', '09.12.2026'] as $value) {
            $this->assertNull(DayWindow::startUtc($value, self::ZONE), $value);
            $this->assertNull(DayWindow::endUtc($value, self::ZONE), $value);
        }
    }

    public function test_an_unknown_zone_falls_back_to_utc_without_losing_the_time(): void
    {
        $this->assertSame(
            '2026-12-09 23:15:00',
            DayWindow::startUtc('2026-12-09T23:15', 'Not/AZone')?->toDateTimeString(),
        );
    }
}
