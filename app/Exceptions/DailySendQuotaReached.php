<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * The sending account has spent its allowance for the day.
 *
 * NOT A FAILURE, and the one thing every catch block around a send has to tell
 * apart from one. No message was attempted, no address was consumed and nothing
 * is wrong: the batch stops where it stands and the addresses it has not reached
 * are re-queued for {@see resumeAt()}, just past midnight.
 *
 * Thrown rather than returned because it has to interrupt the send loop from
 * inside {@see \App\Support\Mail\PacedDelivery::send()}, where a return value
 * would be indistinguishable from a delivery. Every loop that catches Throwable
 * to record a failed recipient must catch THIS first — recording it as a failure
 * would put a permanent error on an address nobody tried to mail.
 */
final class DailySendQuotaReached extends RuntimeException
{
    private function __construct(
        public readonly int $usedToday,
        public readonly int $dailyLimit,
        public readonly Carbon $resumeAt,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function at(int $usedToday, int $dailyLimit, Carbon $resumeAt): self
    {
        return new self(
            $usedToday,
            $dailyLimit,
            $resumeAt,
            "Daily send quota reached ({$usedToday}/{$dailyLimit}); resuming at {$resumeAt->toDateTimeString()}.",
        );
    }

    /** When the deferred work should be tried again. */
    public function resumeAt(): Carbon
    {
        return $this->resumeAt;
    }
}
