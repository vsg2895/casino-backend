<?php

declare(strict_types=1);

namespace App\Services\Mail;

/**
 * The outcome of ONE attempt to take a slot in a sliding send window.
 *
 * `allowed` already means the slot was RECORDED — there is no separate "commit"
 * step, because a decision that had to be confirmed later could be taken twice
 * by two workers between the check and the confirmation.
 *
 * `used` is the occupancy of the window AFTER this attempt, which is what the
 * operational log reports ("Rate window: 7/10"). `waitSeconds` is only
 * meaningful when the attempt was refused: it is how long until the OLDEST
 * recorded send leaves the window, i.e. the earliest moment a slot exists.
 *
 * THREE OUTCOMES, NOT TWO. A refusal for the minute is worth waiting out —
 * `waitSeconds` is a few seconds. A refusal for the DAY is not: the wait is
 * hours, and a worker that slept through it would hold its slot in the pool
 * and be killed by its job timeout long before midnight. `dayExhausted`
 * separates the two so a caller can stop and come back tomorrow instead.
 */
final readonly class RateLimitDecision
{
    private function __construct(
        public bool $allowed,
        public int $used,
        public int $limit,
        public float $waitSeconds,
        public bool $dayExhausted = false,
        public int $usedToday = 0,
        public int $dailyLimit = 0,
    ) {}

    public static function allowed(int $used, int $limit, int $usedToday = 0, int $dailyLimit = 0): self
    {
        return new self(true, $used, $limit, 0.0, false, $usedToday, $dailyLimit);
    }

    public static function refused(int $used, int $limit, float $waitSeconds): self
    {
        return new self(false, $used, $limit, max($waitSeconds, 0.0));
    }

    /**
     * The day's total is spent. `waitSeconds` is the time to midnight, which a
     * caller re-queues against rather than sleeps through.
     */
    public static function dayExhausted(int $usedToday, int $dailyLimit, float $secondsToMidnight): self
    {
        return new self(false, 0, 0, max($secondsToMidnight, 0.0), true, $usedToday, $dailyLimit);
    }

    /** "7/10", for the log line. */
    public function occupancy(): string
    {
        return "{$this->used}/{$this->limit}";
    }

    /** "4980/5000", for the log line when the day is what refused. */
    public function dailyOccupancy(): string
    {
        return "{$this->usedToday}/{$this->dailyLimit}";
    }
}
