<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use Illuminate\Support\Facades\Log;

/**
 * ONE LINE PER DECISION, in one shape, for both sections.
 *
 * The brief asks the send path to record the template, the effective country
 * and where it came from, the matched tier, the free-spin match, the status and
 * the reason. That is seven fields, assembled from three objects, at four call
 * sites across two sections — written by hand it would be seven fields in four
 * slightly different spellings, and the first question anybody asks of a log
 * like this is comparative: "why did this person get that and this other one
 * get nothing".
 *
 * So the shape is defined once, here, and the two sweeps and the two send jobs
 * all emit it.
 *
 * ── LEVEL ──────────────────────────────────────────────────────────────────
 *
 * `info` for a decision, `debug` for a skip. A decision is rare — one per
 * person per delay, for ever — and is the line somebody will be grepping for
 * months later with an address in hand. A skip is the normal outcome of every
 * retry and every overlapping sweep, and at info level it would bury the
 * decisions it sits between.
 *
 * NOTHING SECRET TRAVELS HERE. The address does, which is the point (that is
 * what makes the line answerable), but no token, no key material and no
 * provider credential — see the platform rule about unsubscribe tokens.
 */
final class SelectionLog
{
    public const string SECTION_BONUS = 'bonus_templates';

    public const string SECTION_AFTER_VERIFICATION = 'promotion_after_verification';

    /** The campaign was chosen and the message is on its way. */
    public const string STATUS_QUEUED = 'queued';

    public const string STATUS_SENT = 'sent';

    public const string STATUS_FAILED = 'failed';

    /** Nothing was sent, and {@see SelectionResult::$reason} says why. */
    public const string STATUS_SKIPPED = 'skipped';

    /**
     * @param  array<string, mixed>  $extra  anything the caller knows and this
     *                                       class cannot, such as the recipient
     *                                       row id or the provider's message id
     */
    public static function decision(
        string $section,
        int $delay,
        PromotionRecipient $recipient,
        SelectionResult $result,
        string $status,
        array $extra = [],
    ): void {
        $context = self::context($section, $delay, $recipient, $result, $status, $extra);

        if ($status === self::STATUS_SKIPPED) {
            Log::debug('Promotion selection', $context);

            return;
        }

        Log::info('Promotion selection', $context);
    }

    /**
     * A skip that never reached the selector at all — suppression, a deleted
     * row, a paused campaign.
     *
     * Same shape, so one grep finds both: a reader asking "what happened to
     * this address" must not have to know which of the two paths refused it.
     *
     * @param  array<string, mixed>  $extra
     */
    public static function skipped(
        string $section,
        int $delay,
        PromotionRecipient $recipient,
        string $reason,
        array $extra = [],
    ): void {
        self::decision($section, $delay, $recipient, SelectionResult::none($reason), self::STATUS_SKIPPED, $extra);
    }

    /** @return array<string, mixed> */
    private static function context(
        string $section,
        int $delay,
        PromotionRecipient $recipient,
        SelectionResult $result,
        string $status,
        array $extra,
    ): array {
        return [
            'section' => $section,
            'delay'   => $delay,
            'email'   => $recipient->email,
            // The free-spin signup as the RECIPIENT carries it. `free_spin_rank`
            // below is the campaign's side of the same question, and the pair is
            // what makes a mismatch readable: a person with a type and a chosen
            // campaign of rank 2 was reached by the fallback, not by a campaign
            // written for them.
            'free_spins_type_id' => $recipient->freeSpinsTypeId,
            'status'             => $status,
            ...$recipient->country->toLog(),
            ...$result->toLog(),
            ...$extra,
        ];
    }
}
