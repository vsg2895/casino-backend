<?php

declare(strict_types=1);

namespace App\Services\IpInfo;

use RuntimeException;

/**
 * The provider did not answer — as opposed to answering "I cannot place this".
 *
 * ── WHY THE TWO HAVE TO BE TOLD APART ──────────────────────────────────────
 *
 * {@see IpInfoService::lookup()} caches a miss for seven days, and the jobs
 * stamp `geo_resolved_at` on a miss so an address is never re-bought. Both are
 * correct for a REAL miss: an address the provider has answered about and
 * cannot place will not become placeable tomorrow, and the addresses that fail
 * are the ones that keep arriving, so retrying them is most of the bill.
 *
 * Applied to a quota wall, a 5xx or a timeout, the same two rules are a trap.
 * One refused lookup poisons that address for a week AND stamps every visit
 * that arrives in the meantime as "attempted, nothing found" — permanently,
 * because the stamp is what stops a retry. That is how an address that
 * resolved to Armenia on Monday silently has no country at all on Thursday,
 * with nothing in the admin to say why.
 *
 * So the driver raises this instead of returning null whenever the ANSWER
 * never arrived. Nothing is cached, nothing is stamped, and the queued job
 * fails and is retried on its own backoff.
 *
 * It carries the HTTP status when there was one, so a 429 (quota) reads
 * differently from a 503 (provider down) in the log and in a failed job.
 */
final class IpInfoUnavailable extends RuntimeException
{
    public function __construct(
        public readonly string $ip,
        public readonly ?int $status = null,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : self::describe($ip, $status));
    }

    private static function describe(string $ip, ?int $status): string
    {
        return $status === null
            ? "The IP lookup provider could not be reached for {$ip}."
            : "The IP lookup provider answered {$status} for {$ip}.";
    }
}
