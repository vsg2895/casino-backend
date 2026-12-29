<?php

declare(strict_types=1);

namespace App\Services\Promotions;

/**
 * One ROW that is due — where the person is on file, not who they are.
 *
 * Who they are is {@see PromotionRecipient}: an address, a country and a
 * free-spin signup, which is everything a campaign is chosen by. This is the
 * other half, and it exists because the choice and the delivery need different
 * facts:
 *
 *   - the SELECTOR must not know which table somebody came from, or the twelve
 *     cases in the brief would need testing twice;
 *   - the JOB must, because it loads that row, checks it still exists, and
 *     records the send against it.
 *
 * `anchorAt` is a string rather than a Carbon on purpose: it comes out of a
 * UNION and goes into a queued job's payload, and parsing it in between would
 * only create an opportunity to change the timezone it means.
 */
final readonly class DueRow
{
    public function __construct(
        /** `newsletter` or `user` — the values the send tables store. */
        public string $type,
        public int $id,
        /** The site the person signed up to, NOT the one the message is branded as. */
        public int $siteId,
        /** When they verified: `verified_at`, or `email_verified_at` for a member. */
        public ?string $anchorAt,
    ) {}
}
