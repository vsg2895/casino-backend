<?php

declare(strict_types=1);

namespace App\Support\Phone;

use App\Support\DayWindow;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The admin's selected filters, as one value object.
 *
 * This exists so "the selected filters must be preserved throughout the sending
 * process" is structurally true rather than a thing every caller remembers to do.
 * The listing, the count, the preview, the fan-out and every send batch all
 * receive the same object, built once from the request — there is no second place
 * where a filter is interpreted, so the numbers an admin sees before pressing
 * send are the numbers that get messaged.
 *
 * Filters compose as: date constraint (one of the modes below) + optional search
 * + optional cap on how many of the newest numbers to take. Opt-outs are NOT
 * part of this object; they are excluded unconditionally by
 * {@see \App\Models\NewsletterBasedOnPhone::scopeSubscribed()}, because that is
 * compliance rather than a preference.
 *
 * Travels into queued jobs as a plain array ({@see toArray()} / {@see fromArray()})
 * rather than as a serialised object. Deliberate: a job payload written by one
 * deploy can be read by the next, and an array cannot acquire a constructor
 * signature that an in-flight payload does not satisfy.
 */
final readonly class PhoneAudienceFilter
{
    // Windows relative to "now", matching the promotion schedule's vocabulary so
    // the two features read the same way to an admin.
    public const string MODE_TODAY = 'today';
    public const string MODE_YESTERDAY = 'yesterday';
    public const string MODE_LAST_WEEK = 'last_week';
    public const string MODE_LAST_MONTH = 'last_month';
    public const string MODE_LAST_QUARTER = 'last_quarter';
    public const string MODE_LAST_YEAR = 'last_year';

    // Absolute, admin-supplied dates.
    public const string MODE_ON = 'on';         // added on exactly this date
    public const string MODE_BEFORE = 'before'; // added before this date
    public const string MODE_AFTER = 'after';   // added after this date
    public const string MODE_RANGE = 'range';   // added between two dates

    /** @var list<string> */
    public const array MODES = [
        self::MODE_TODAY, self::MODE_YESTERDAY, self::MODE_LAST_WEEK,
        self::MODE_LAST_MONTH, self::MODE_LAST_QUARTER, self::MODE_LAST_YEAR,
        self::MODE_ON, self::MODE_BEFORE, self::MODE_AFTER, self::MODE_RANGE,
    ];

    /** Modes that need `date_from` supplied. */
    private const array NEEDS_DATE_FROM = [
        self::MODE_ON, self::MODE_BEFORE, self::MODE_AFTER, self::MODE_RANGE,
    ];

    public ?string $mode;
    public ?string $dateFrom;
    public ?string $dateTo;
    public ?int $limit;
    public ?string $search;

    /**
     * The operator's IANA zone. EVERY mode is resolved on it.
     *
     * `on` / `before` / `after` / `range` are wall-clock values somebody typed,
     * so they mean the zone they were typed in. The relative modes — today,
     * yesterday, last week, last month, last quarter, last year — are cut from
     * the calendar the operator is looking at, for the same reason: at 01:00 in
     * Yerevan it is still yesterday in UTC, and "added today" has to mean the
     * day the person pressing the button is actually having.
     *
     * Absent or unreadable falls back to UTC, which is what every one of these
     * did before this existed — an old queued payload or a script that sends no
     * `tz` keeps exactly its old answer.
     */
    public ?string $timezone;

    /**
     * Every value is normalised HERE, in the constructor, so the invariant holds
     * for every construction path rather than only for the named constructors
     * below.
     *
     * That placement is the whole point. With normalisation in fromRequest() only,
     * `new PhoneAudienceFilter(mode: 'on', dateFrom: '2026-13-45')` threw an
     * uncaught parse exception from resolvedRange(), and — far worse —
     * `dateFrom: 'next tuesday'` or `'0000-00-00'` was accepted by Carbon::parse()
     * and turned a typo into a real audience that would have been messaged.
     * Normalising on the way in means {@see from()} and {@see to()} can never
     * throw and can never resolve to a date nobody asked for.
     *
     * Nothing throws on bad input: an unusable mode or date becomes null, which
     * degrades to "no date constraint". For the send path that state is
     * unreachable — {@see \App\Http\Requests\Admin\SendBulkSmsRequest} rejects a
     * date mode with no date at the HTTP layer — so the degradation only ever
     * affects a listing, where showing everything beats a 500.
     */
    public function __construct(
        ?string $mode = null,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        ?int $limit = null,
        ?string $search = null,
        ?string $timezone = null,
    ) {
        $this->mode = $mode !== null && in_array($mode, self::MODES, true) ? $mode : null;
        $this->dateFrom = self::normaliseDate($dateFrom);
        $this->dateTo = self::normaliseDate($dateTo);
        $this->limit = $limit !== null && $limit > 0 ? $limit : null;
        $this->timezone = $timezone !== null && DayWindow::isValidTimezone($timezone) ? $timezone : null;

        $search = $search === null ? '' : trim($search);
        $this->search = $search === '' ? null : $search;
    }

    /** Build from an admin request. */
    public static function fromRequest(Request $request): self
    {
        $limit = $request->integer('limit');

        return new self(
            mode: self::stringOrNull($request->query('mode')),
            dateFrom: self::stringOrNull($request->query('date_from')),
            dateTo: self::stringOrNull($request->query('date_to')),
            limit: $limit > 0 ? $limit : null,
            search: self::stringOrNull($request->query('search')),
            timezone: self::stringOrNull($request->query('tz')),
        );
    }

    /**
     * Rebuild from a queued job's payload.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $limit = isset($data['limit']) && is_numeric($data['limit']) ? (int) $data['limit'] : null;

        return new self(
            mode: self::stringOrNull($data['mode'] ?? null),
            dateFrom: self::stringOrNull($data['date_from'] ?? null),
            dateTo: self::stringOrNull($data['date_to'] ?? null),
            limit: $limit,
            search: self::stringOrNull($data['search'] ?? null),
            // Absent in a payload written before this key existed — null, which
            // is UTC, which is what that payload was queued meaning.
            timezone: self::stringOrNull($data['tz'] ?? null),
        );
    }

    /**
     * A scalar as a string, or null for anything else.
     *
     * Query parameters are attacker-controlled and can arrive as arrays
     * (`?mode[]=x`), which would otherwise reach a string type hint and 500.
     */
    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'mode'      => $this->mode,
            'date_from' => $this->dateFrom,
            'date_to'   => $this->dateTo,
            'limit'     => $this->limit,
            'search'    => $this->search,
            'tz'        => $this->timezone,
        ];
    }

    /** Whether the audience is capped to the newest N numbers. */
    public function usesLimit(): bool
    {
        return $this->limit !== null && $this->limit > 0;
    }

    /**
     * The inclusive [start, end] window on created_at, or null when no date
     * constraint applies.
     *
     * A date spans the whole day — so a number added at 09:00 is never excluded
     * by a filter expressed as a date — and a date WITH a time spans that whole
     * minute. The unit is whatever the operator actually gave, which is the one
     * rule that makes `from = to = 23:15` select the 23:15 run rather than
     * nothing. {@see DayWindow} owns it, and places both in {@see $timezone}.
     *
     * Relative modes are cut from the operator's calendar; see `$timezone`.
     *
     * Open-ended modes ("before" / "after") return null on the side that is
     * unbounded, so callers must handle a null endpoint.
     *
     * @return array{0: CarbonInterface|null, 1: CarbonInterface|null}|null
     */
    public function resolvedRange(?CarbonInterface $now = null): ?array
    {
        if ($this->mode === null) {
            return null;
        }

        $now ??= Carbon::now();

        // An absolute mode with no date is not a filter — treat it as absent
        // rather than silently resolving to "today" and mailing the wrong people.
        if (in_array($this->mode, self::NEEDS_DATE_FROM, true) && $this->dateFrom === null) {
            return null;
        }

        /*
         * THE SAME INSTANT, READ ON THE OPERATOR'S CLOCK.
         *
         * Not a different moment — `setTimezone()` re-expresses `$now`, it does
         * not move it. What changes is which calendar day, week, month and
         * quarter that instant falls in, and those are exactly what the
         * boundaries below are cut from.
         *
         * It matters most in the hours where the two clocks disagree about the
         * date: at 01:00 in Yerevan it is still yesterday in UTC, so "added
         * today" used to mean the day the admin had already stopped calling
         * today. Same story at every month and quarter edge.
         *
         * Each bound is converted back with ->utc() before it leaves, because
         * the query grammar formats a bound in whatever zone it carries — a
         * Carbon still set to Asia/Yerevan would bind its local wall-clock as
         * though it were UTC, which is a four-hour error in the one direction
         * nothing downstream could detect.
         */
        $clock = $this->timezone === null ? $now : $now->copy()->setTimezone($this->timezone);

        /** @var callable(CarbonInterface, CarbonInterface): array{0: CarbonInterface, 1: CarbonInterface} $window */
        $window = static fn (CarbonInterface $start, CarbonInterface $end): array => [$start->utc(), $end->utc()];

        return match ($this->mode) {
            self::MODE_TODAY        => $window($clock->copy()->startOfDay(), $clock->copy()->endOfDay()),
            self::MODE_YESTERDAY    => $window($clock->copy()->subDay()->startOfDay(), $clock->copy()->subDay()->endOfDay()),
            self::MODE_LAST_WEEK    => $window($clock->copy()->subWeek()->startOfWeek(), $clock->copy()->subWeek()->endOfWeek()),
            self::MODE_LAST_MONTH   => $window($clock->copy()->subMonthNoOverflow()->startOfMonth(), $clock->copy()->subMonthNoOverflow()->endOfMonth()),
            self::MODE_LAST_QUARTER => $window($clock->copy()->subQuarterNoOverflow()->startOfQuarter(), $clock->copy()->subQuarterNoOverflow()->endOfQuarter()),
            self::MODE_LAST_YEAR    => $window($clock->copy()->subYear()->startOfYear(), $clock->copy()->subYear()->endOfYear()),

            self::MODE_ON     => [$this->startOf($this->dateFrom), $this->endOf($this->dateFrom)],
            /*
             * "Before" and "after" exclude the named unit itself, which is what
             * an admin means by it: "before 1 March" is not "including 1 March",
             * and "after 23:15" is not "including the 23:15 run".
             *
             * Neither endpoint is `endOf…()->addSecond()`. That is not cosmetic:
             * Carbon's endOfDay() carries .999999 microseconds, so the obvious
             * form lands on 00:00:00.999999 — and because MySQL DATETIME stores
             * no microseconds, every row created in that first second would fail
             * the `>=` and be silently dropped from the audience. The two
             * boundaries below are built from the START of a unit instead, which
             * cannot carry one.
             */
            self::MODE_BEFORE => [null, $this->startOf($this->dateFrom)?->copy()->subSecond()],
            self::MODE_AFTER  => [DayWindow::afterUtc($this->dateFrom, $this->timezone), null],
            self::MODE_RANGE  => [
                $this->startOf($this->dateFrom),
                // A range with no end is open-ended rather than a one-day range.
                $this->dateTo === null ? null : $this->endOf($this->dateTo),
            ],

            default => null,
        };
    }

    /** A short human description, for log lines and the admin confirmation. */
    public function describe(): string
    {
        $parts = [];

        $parts[] = match ($this->mode) {
            null                    => 'all numbers',
            // The zone is named on these too, now that it decides which day
            // "today" is. An admin sending at 01:00 deserves to see which
            // calendar the audience was cut from.
            self::MODE_TODAY        => 'added today' . $this->zoneSuffix(),
            self::MODE_YESTERDAY    => 'added yesterday' . $this->zoneSuffix(),
            self::MODE_LAST_WEEK    => 'added last week' . $this->zoneSuffix(),
            self::MODE_LAST_MONTH   => 'added last month' . $this->zoneSuffix(),
            self::MODE_LAST_QUARTER => 'added last quarter' . $this->zoneSuffix(),
            self::MODE_LAST_YEAR    => 'added last year' . $this->zoneSuffix(),
            self::MODE_ON           => 'added on ' . $this->readable($this->dateFrom) . $this->zoneSuffix(),
            self::MODE_BEFORE       => 'added before ' . $this->readable($this->dateFrom) . $this->zoneSuffix(),
            self::MODE_AFTER        => 'added after ' . $this->readable($this->dateFrom) . $this->zoneSuffix(),
            self::MODE_RANGE        => ($this->dateTo === null
                ? 'added from ' . $this->readable($this->dateFrom)
                : 'added ' . $this->readable($this->dateFrom) . ' → ' . $this->readable($this->dateTo))
                . $this->zoneSuffix(),
            default                 => 'all numbers',
        };

        if ($this->usesLimit()) {
            $parts[] = "newest {$this->limit}";
        }

        if ($this->search !== null) {
            $parts[] = "matching \"{$this->search}\"";
        }

        return implode(', ', $parts);
    }

    /** `2026-12-09T23:15` reads as `2026-12-09 23:15` to a human. */
    private function readable(?string $value): string
    {
        return str_replace('T', ' ', (string) $value);
    }

    /**
     * The zone, named, on every window it was resolved in.
     *
     * This string is the send confirmation an admin reads before pressing the
     * button, and the log line left behind afterwards. "added on 2026-12-09" is
     * ambiguous by exactly the number of hours that makes two people disagree
     * about who was messaged; naming the zone costs nothing and settles it.
     */
    private function zoneSuffix(): string
    {
        return $this->timezone === null ? '' : " ({$this->timezone})";
    }

    /**
     * The first instant of a stored value, in the operator's zone, as UTC.
     *
     * Replaces a bare `Carbon::parse()`, which read the value in the SERVER
     * zone — so an operator four hours east asking for "added on the 9th" was
     * handed the server's 9th, four hours off their own.
     */
    private function startOf(?string $value): ?CarbonInterface
    {
        return DayWindow::startUtc($value, $this->timezone);
    }

    /** The last instant of a stored value, same rules. */
    private function endOf(?string $value): ?CarbonInterface
    {
        return DayWindow::endUtc($value, $this->timezone);
    }

    /**
     * A `Y-m-d` date, or a `Y-m-d\TH:i` moment, or null when it is neither.
     *
     * Strict, and that strictness is the point: `Carbon::parse()` would happily
     * read "next tuesday" or "0000-00-00" and turn a typo into a real audience
     * that then gets messaged. Round-tripping through the exact format is what
     * rejects those.
     *
     * It used to TRUNCATE anything past the tenth character, because every
     * window spanned whole days. It no longer does — the screen's pickers carry
     * a clock now, and silently dropping it would have sent to the whole day
     * while the admin believed they had selected one minute. Seconds are kept
     * when given; `T` and a space are both accepted and stored as `T`.
     */
    private static function normaliseDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $raw = str_replace(' ', 'T', trim($value));

        foreach (['!Y-m-d', '!Y-m-d\TH:i', '!Y-m-d\TH:i:s'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $raw);
            } catch (\Throwable) {
                continue;
            }

            // The round trip: `2026-02-31` parses by rolling over into March,
            // and reformatting is what catches that it was never that date.
            if ($parsed !== false && $parsed->format(str_replace('!', '', $format)) === $raw) {
                return $raw;
            }
        }

        return null;
    }
}
