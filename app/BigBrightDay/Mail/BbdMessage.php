<?php

declare(strict_types=1);

namespace App\BigBrightDay\Mail;

use App\BigBrightDay\Models\BbdSubscriber;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * What every Big Bright Day email has in common.
 *
 * ── ONE-CLICK UNSUBSCRIBE IS NOT OPTIONAL ──────────────────────────────────
 *
 * `List-Unsubscribe` plus `List-Unsubscribe-Post: List-Unsubscribe=One-Click`
 * is what the large mailbox providers have required of bulk senders since
 * 2024. Without the pair, the only way out of a list is the link in the body,
 * and a reader who cannot find it presses "report spam" instead — which costs
 * the sending domain far more than the unsubscribe would have.
 *
 * The pair is built from THIS RECIPIENT's token, which is why the subclasses
 * are given the subscriber rather than reading one off themselves: a shared
 * URL would unsubscribe whoever happened to be the first reader.
 *
 * ── THE POST TARGET IS ON bigbrightday.com, AND PHASE 4 MUST PROVIDE IT ───
 *
 * A one-click unsubscribe is a machine-to-machine POST with no browser and no
 * session, so it must answer without rendering anything. It is addressed at
 * the COMPANY's own domain rather than at this API's hostname for two
 * reasons: a mailbox provider showing the reader where the request goes
 * should show them the company they subscribed to, and this company's mail
 * should not name the casino platform's API host in its headers.
 *
 * That means `sites/bigbrightday` has to serve a route handler at
 *
 *     POST /api/bbd/unsubscribe/[token]
 *
 * proxying to this API's `POST /api/v1/bbd/unsubscribe/{token}` (which is
 * OUTSIDE the site-key group precisely so the proxy needs no key to forward).
 * It does not exist yet — Phase 4 builds it. Nothing is broken meanwhile:
 * `Mailer` refuses to send at all until the transport and the company
 * identity are configured, which is after that work.
 *
 * The visible link in the body goes to the site's own page, where a person
 * gets a confirmation they can read.
 *
 * `mailto:` is listed beside the URL because a handful of clients still
 * prefer it and one of the two must always work.
 */
abstract class BbdMessage extends Mailable
{
    use Queueable;
    use SerializesModels;

    public ?BbdSubscriber $recipient = null;

    /** The company block every message's footer carries. */
    public array $company = [];

    /**
     * Bind the person this copy is for.
     *
     * Returns `$this` so the Mailer can chain it; the subscriber is held as a
     * property so the view can build the visible unsubscribe link from the
     * same token the headers use.
     */
    public function forRecipient(BbdSubscriber $subscriber): static
    {
        $this->recipient = $subscriber;
        $this->company = (array) config('bigbrightday.company');

        return $this;
    }

    public function headers(): Headers
    {
        if ($this->recipient === null) {
            return new Headers;
        }

        $url = rtrim((string) config('bigbrightday.site_url'), '/')
            . '/api/bbd/unsubscribe/' . $this->recipient->unsubscribe_token;

        $contact = trim((string) (config('bigbrightday.company.email') ?? ''));

        $value = $contact === ''
            ? "<{$url}>"
            : "<{$url}>, <mailto:{$contact}?subject=unsubscribe>";

        return new Headers(text: [
            'List-Unsubscribe'      => $value,
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }
}
