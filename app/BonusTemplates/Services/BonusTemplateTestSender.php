<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use App\BonusTemplates\Jobs\SendBonusTemplateJob;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\Exceptions\PromotionMailerException;
use App\Models\EmailSchedule;
use App\Services\Mail\PromotionMailerFactory;
use App\Services\Mail\PromotionTestSendResult;
use App\Support\Mail\MailCredential;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * "Send test" for one bonus template, through the transport the real send uses.
 *
 * Takes a SAVED template or an unsaved draft from the create screen — the only
 * difference is which of them is passed in, because nothing here reads the id
 * or touches the database. {@see identity()} is the one place that cares, and
 * it only cares so the log stays readable.
 *
 * ── NOTHING IS RECORDED IN `bonus_template_sends` ──────────────────────────
 *
 * THE important decision on this class, and the one that looks like an
 * oversight until you know why. Every other stream's test writes a history row
 * (flagged `is_test`) so the operator has evidence. This one must not, because
 * the unique index on `(bonus_template_id, email)` is what makes real delivery
 * once-only: a test row would be a permanent CLAIM on that address, and the
 * address would then never receive the campaign.
 *
 * Operators test by sending to their own mailbox, and their own mailbox is
 * frequently on the newsletter — so this is not a hypothetical. The row would
 * be indistinguishable from a delivered send, and the only symptom would be one
 * person quietly missing from a campaign nobody can explain.
 *
 * {@see SendBonusTemplateJob} is where a real send records itself. The evidence
 * for a test is this method's return value and the log line below.
 *
 * ── Same transport as the real send ─────────────────────────────────────────
 *
 * `PROVIDER_SENDGRID_ENV`, resolved through the existing factory exactly as the
 * job resolves it, so a green result here means the real path works. It does
 * NOT use the shared {@see \App\Http\Controllers\Concerns\SendsAdminTestEmail}
 * helper, which sends over .env SMTP — right for the per-site templates, wrong
 * for proving this one.
 *
 * It also ignores `is_active`: the switch pauses the automatic send, and a
 * paused template is precisely the one an operator wants to test.
 */
final class BonusTemplateTestSender
{
    public function __construct(
        private readonly BonusTemplateEmailService $emails,
        private readonly PromotionMailerFactory $mailers,
    ) {}

    public function send(BonusTemplate $template, string $to, ?string $name = null): PromotionTestSendResult
    {
        $template->loadMissing('site');

        if ($template->site === null) {
            return PromotionTestSendResult::notAttempted(
                'This template has no branding site, so there is nothing to send it as.',
            );
        }

        // Resolved BEFORE the transport, so the key can still be named when the
        // transport itself is what fails — the case where knowing it matters most.
        $credential = MailCredential::describe(EmailSchedule::PROVIDER_SENDGRID_ENV, null);

        try {
            $resolved = $this->mailers->resolve(EmailSchedule::PROVIDER_SENDGRID_ENV, null);
        } catch (PromotionMailerException $e) {
            Log::warning('Bonus template test email: transport unavailable', [
                ...self::identity($template),
                'to'                => $to,
                'error'             => $e->getMessage(),
                ...$credential,
            ]);

            return PromotionTestSendResult::notAttempted(
                'Mail transport unavailable (' . $credential['source'] . '): ' . $e->getMessage(),
            );
        }

        $from = trim((string) $template->from_email);

        try {
            /*
             * A RANDOM unsubscribe token, from previewMail(). A test must never
             * be able to opt a real person out, and the address typed into this
             * dialog is usually the operator's own — which is frequently on the
             * list.
             */
            $mailable = $this->emails->previewMail($template, BonusTemplateSend::normalise($to));

            // No usingFromAddress(), matching the job: the From is what the
            // operator saved on the template, and the test must prove that.
            $sent = $resolved->mailer->to($to, $name)->send($mailable);
        } catch (Throwable $e) {
            Log::warning('Bonus template test email failed', [
                ...self::identity($template),
                'to'                => $to,
                'from'              => $from,
                'error'             => $e->getMessage(),
                ...$credential,
            ]);

            return PromotionTestSendResult::failed(
                'Could not send test email via ' . $credential['source'] . ': ' . $e->getMessage(),
            );
        }

        // SendGrid's own id — the handle for looking the message up in the
        // Activity Feed when it does not appear in an inbox.
        $messageId = $sent?->getSymfonySentMessage()?->getMessageId();

        // Logged on SUCCESS too: this button is the fastest way to answer "which
        // key is production sending with?", and that answer is worthless if it
        // is only recorded when things break. Fingerprint, never key material.
        Log::info('Bonus template test email sent', [
            ...self::identity($template),
            'to'                => $to,
            'from'              => $from,
            'message_id'        => $messageId,
            ...$credential,
        ]);

        return PromotionTestSendResult::sent(
            "Test sent to {$to} from {$from} via {$credential['source']}"
                . " (key {$credential['key_prefix']} fingerprint {$credential['key_fingerprint']})"
                . ($messageId ? " — SendGrid id {$messageId}" : '')
                . '. Not recorded in this campaign\'s history, so the address can still receive the real send.',
        );
    }

    /**
     * Who the log line is about.
     *
     * A draft has no id, and a bare `bonus_template_id: null` reads as a bug
     * rather than as "this was a test of something unsaved" — which matters,
     * because this log is the only record a test send leaves anywhere.
     *
     * @return array<string, mixed>
     */
    private static function identity(BonusTemplate $template): array
    {
        return $template->exists
            ? ['bonus_template_id' => $template->getKey()]
            : ['bonus_template_id' => null, 'unsaved_draft' => true];
    }
}
