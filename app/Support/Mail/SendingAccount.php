<?php

declare(strict_types=1);

namespace App\Support\Mail;

use App\Contracts\ReceiverCampaignCredential;
use App\Models\EmailSchedule;
use App\Models\SmtpCredential;

/**
 * Names the SENDING ACCOUNT a bulk message goes out through — the unit the
 * send-rate window is kept per ({@see \App\Services\Mail\WarmupRateLimiter::forAccount()}).
 *
 * An account is what a receiving host and the provider see as one sender: the
 * .env SMTP mailbox, one SendGrid key, one Mailgun credential, one stored SMTP
 * server. The same key used by a schedule and by a receiver campaign is ONE
 * account and shares one quota; that is why both paths name it here, the same
 * way, rather than each inventing a string.
 *
 * ONE SERVER IS ONE ACCOUNT, however it was configured. A stored SMTP
 * credential pointing at the same host as the .env mailbox is not a second
 * sender — the provider counts connections per server, and two windows on one
 * server would simply allow twice the rate it permits. {@see forReceiverCredential()}
 * folds that case onto the .env account rather than minting `smtp-credential:N`.
 */
final class SendingAccount
{
    /** A schedule's transport: its provider plus the stored credential, if any. */
    public static function forProvider(string $provider, ?int $credentialId): string
    {
        return match ($provider) {
            EmailSchedule::PROVIDER_SENDGRID     => 'sendgrid:' . (int) $credentialId,
            EmailSchedule::PROVIDER_MAILGUN      => 'mailgun:' . (int) $credentialId,
            EmailSchedule::PROVIDER_SENDGRID_ENV => 'sendgrid-env',
            // SMTP from .env sends through the admin mailer — a named mailer, so
            // it matches warmup's account whenever the two are the same mailbox.
            default                              => 'mailer:' . (string) config('mail.admin_mailer'),
        };
    }

    /** A named mailer from config/mail.php — what transactional mail counts against. */
    public static function forMailer(string $mailer): string
    {
        return 'mailer:' . $mailer;
    }

    /**
     * A receiver campaign's credential.
     *
     * A stored SMTP server whose host is the .env mailbox's host shares that
     * account's quota — see the class docblock. Compared case-insensitively on
     * the HOST alone: a different port or username on the same machine is still
     * the same server to the provider that limits it.
     */
    public static function forReceiverCredential(ReceiverCampaignCredential $credential): string
    {
        $id = (int) $credential->getKey();

        if (! $credential instanceof SmtpCredential) {
            return $credential->campaignChannel() . ':' . $id;
        }

        return self::isEnvSmtpHost((string) $credential->host)
            ? self::forProvider(EmailSchedule::PROVIDER_SMTP, null)
            : 'smtp-credential:' . $id;
    }

    /** Is this the host the .env SMTP mailer sends through? */
    public static function isEnvSmtpHost(string $host): bool
    {
        $envHost = trim((string) config('mail.mailers.smtp.host'));
        $host = trim($host);

        return $envHost !== '' && $host !== '' && strcasecmp($envHost, $host) === 0;
    }
}
