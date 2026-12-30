<?php

declare(strict_types=1);

namespace App\BigBrightDay\Services;

use App\BigBrightDay\Mail\BbdMessage;
use App\BigBrightDay\Models\BbdSubscriber;
use Illuminate\Mail\Mailer as LaravelMailer;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * The ONE place a Big Bright Day email is sent from.
 *
 * ── A TRANSPORT OF ITS OWN, NOT ONE OF THE CASINO MAILERS ──────────────────
 *
 * The brief requires it and deliverability makes it more than a preference.
 * The platform's five transports carry affiliate marketing to lists that
 * consented to affiliate marketing. This list consented to event emails from
 * one named company. Sharing a sending identity puts both reputations in one
 * bucket: a spam complaint about a casino campaign would then cost this
 * company's invitations their inbox placement, and the two have nothing to do
 * with each other.
 *
 * It is built ON DEMAND from `config/bigbrightday.php` rather than added to
 * `config/mail.php`, so no existing file changes and no casino code path can
 * reach it by naming a mailer.
 *
 * ── IT REFUSES TO SEND RATHER THAN SEND SOMETHING WRONG ────────────────────
 *
 * Three things are asserted before anything leaves, and each of them is a
 * message that would be WORSE than no message:
 *
 *  - no SMTP host: there is no separate transport yet, and the alternative is
 *    falling back to a casino mailer, which is the one outcome this class
 *    exists to prevent;
 *  - no company name or address: every one of these emails must carry them.
 *    The design leaves both as "to be added" and the brief forbids inventing
 *    them, so an unnamed company's marketing email — which is what this would
 *    be — is refused instead;
 *  - a From address that is not at bigbrightday.com: the brief requires it,
 *    and an address outside the authenticated sending domain is the
 *    "sends, no error, never arrives" failure this platform has already been
 *    bitten by once.
 */
/*
 * NOT `final`, deliberately. Every assertion about "did this actually send"
 * has to observe this class, and the two that matter most — a queued message
 * being dropped because the reader unsubscribed, and a job run twice sending
 * once — are statements about `send()` NOT being called. A test double is the
 * only way to say that; inferring it from the absence of a log row would pass
 * just as happily if the send had thrown.
 *
 * It is still the one place a Big Bright Day email leaves from, and nothing
 * extends it in application code.
 */
class Mailer
{
    /** Build the transport, or explain exactly what is missing. */
    public function mailer(): LaravelMailer
    {
        $smtp = (array) config('bigbrightday.smtp');

        if (trim((string) ($smtp['host'] ?? '')) === '') {
            throw new RuntimeException(
                'Big Bright Day has no mail transport configured. Set BBD_MAIL_HOST, '
                . 'BBD_MAIL_USERNAME and BBD_MAIL_PASSWORD. It deliberately does not fall '
                . 'back to a casino mailer.',
            );
        }

        /** @var LaravelMailer $mailer */
        $mailer = Mail::build([
            'transport'  => 'smtp',
            'host'       => (string) $smtp['host'],
            'port'       => (int) $smtp['port'],
            'username'   => (string) $smtp['username'],
            'password'   => (string) $smtp['password'],
            'encryption' => (string) $smtp['encryption'],
            'timeout'    => (int) $smtp['timeout'],
        ]);

        return $mailer;
    }

    /**
     * The company identity every message must carry, or a refusal naming the
     * field that is empty.
     *
     * @return array{name: string, address: string, email: string}
     */
    public function identity(): array
    {
        $company = (array) config('bigbrightday.company');
        $name = trim((string) ($company['name'] ?? ''));
        $address = trim((string) ($company['address'] ?? ''));

        if ($name === '' || $address === '') {
            throw new RuntimeException(
                'Big Bright Day has no registered company name or address configured '
                . '(BBD_COMPANY_NAME / BBD_COMPANY_ADDRESS). Marketing email must carry '
                . 'both, so nothing is sent until they are filled in.',
            );
        }

        return [
            'name'    => $name,
            'address' => $address,
            'email'   => trim((string) ($company['email'] ?? '')),
        ];
    }

    /**
     * The From pair, asserted to be at the company's own domain.
     *
     * @return array{address: string, name: string}
     */
    public function from(): array
    {
        $from = (array) config('bigbrightday.from');
        $address = trim((string) ($from['address'] ?? ''));

        if (! str_ends_with(mb_strtolower($address), '@bigbrightday.com')) {
            throw new RuntimeException(
                'Big Bright Day must send from an address at bigbrightday.com; '
                . "BBD_MAIL_FROM is \"{$address}\".",
            );
        }

        return ['address' => $address, 'name' => trim((string) ($from['name'] ?? 'Big Bright Day'))];
    }

    /**
     * Send one message to one subscriber.
     *
     * The recipient is passed rather than read off the mailable so that the
     * `List-Unsubscribe` headers can be built from THEIR token — those headers
     * are per person, not per message, and a shared one would unsubscribe
     * whoever the first reader happened to be.
     */
    public function send(BbdSubscriber $to, BbdMessage $message): void
    {
        $this->identity();
        $from = $this->from();

        $this->mailer()
            ->to($to->email)
            ->send($message->forRecipient($to)->from($from['address'], $from['name']));
    }

    /** Whether everything needed to send is in place — for the admin to show. */
    public function readiness(): array
    {
        $problems = [];

        foreach ([
            fn () => $this->mailer(),
            fn () => $this->identity(),
            fn () => $this->from(),
        ] as $check) {
            try {
                $check();
            } catch (RuntimeException $e) {
                $problems[] = $e->getMessage();
            }
        }

        return ['ready' => $problems === [], 'problems' => $problems];
    }
}
