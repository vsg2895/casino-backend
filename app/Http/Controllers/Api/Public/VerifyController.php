<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\Newsletter;
use App\Models\VerificationPromotionEmail;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * Double opt-in email verification landing target.
 *
 * The subscriber's opaque token (the same one their one-click unsubscribe uses)
 * IS the credential, so no site key and no personal data travel in the URL.
 * Keyless like {@see UnsubscribeController}: any site's public front-end can
 * call it, and the global 64-char token resolves whoever it belongs to.
 *
 * It resolves `newsletters` and nothing else, deliberately. Double opt-in is a
 * SUBSCRIBER concept: somebody typed their address into a form, and this
 * endpoint is how they prove the address is theirs before the site mails them
 * again. The addresses on a global list — Mailgun receivers, SendGrid
 * receivers, warmup — were entered by an operator who already knows them, so
 * there is no claim to confirm; they carry an unsubscribe token so they can
 * always opt OUT, which is a different right and a different route. That is
 * also why the verify template stays newsletters-only
 * ({@see \App\Models\EmailSchedule::SUBSCRIBER_ONLY_TEMPLATES}) — sending it to
 * a list would mail a confirmation button with nothing to confirm.
 *
 * Idempotent and always 200 — a bad token is not an error here, and re-clicking
 * a verified link is harmless.
 *
 * ── What it tells the caller, and what it does not ──────────────────────────
 *
 * It answers `status` and, for a token that resolves, the subscriber's site
 * name and slug: the landing page is now ONE page on the operator's domain
 * serving every site in the network, so it cannot know which brand the person
 * subscribed to unless this says. That is a deliberate, narrow loosening of
 * "never reveal whether a token exists" — it is revealed only to somebody who
 * already holds a 64-character random token, it is their own subscription, and
 * what comes back is the brand they typed their address into, never the address
 * itself. Address enumeration stays impossible: there is no endpoint that takes
 * an email and no response that returns one.
 */
class VerifyController extends Controller
{
    /** A token that resolves to nobody. The page shows one "invalid" state. */
    public const string STATUS_INVALID = 'invalid';

    /** This click is the one that verified them. */
    public const string STATUS_VERIFIED = 'verified';

    /** A real token, clicked again — or confirmed some other way already. */
    public const string STATUS_ALREADY_VERIFIED = 'already_verified';

    public function verify(string $token): JsonResponse
    {
        $justVerified = false;
        $newsletter = null;

        // A token is always 64 chars; anything else cannot match a column and
        // is rejected before it reaches an index.
        if (strlen($token) === 64) {
            $newsletter = Newsletter::with('site:id,name,slug')
                ->where('unsubscribe_token', $token)
                ->first();

            // Guarded by `! verified` so the timestamp records the FIRST
            // click. Re-clicking the link must not move it forward, or the
            // post-verification promotion delay would restart every time.
            if ($newsletter !== null && ! $newsletter->verified) {
                $newsletter->forceFill([
                    'verified'    => true,
                    'verified_at' => Carbon::now(),
                ])->save();

                $justVerified = true;
            }
        }

        $site = $newsletter?->site;

        return response()->json([
            'ok' => true,

            /*
             * Which of the three states to render.
             *
             * There is no 'expired': these tokens do not expire. The column
             * carries no lifetime and nothing prunes them, deliberately — a
             * confirmation link that stops working strands a subscriber who
             * read the email a week late, and the token is single-purpose. The
             * landing page therefore words the invalid case as
             * "invalid or expired" and says the same thing for both, rather
             * than this endpoint claiming a distinction the data cannot make.
             */
            'status' => match (true) {
                $newsletter === null => self::STATUS_INVALID,
                $justVerified        => self::STATUS_VERIFIED,
                default              => self::STATUS_ALREADY_VERIFIED,
            },

            // The brand to name on the landing page. Null for an unknown token:
            // the page then shows the operator's own wording, which is the only
            // honest thing it can say.
            'site_name' => $site?->name,
            'site_slug' => $site?->slug,

            // Whether the landing page may tell this subscriber a bonus email is
            // on its way. Only the click that actually verified them triggers a
            // send, and only while the feature is active — re-opening the link,
            // an unknown token, or a switched-off template must not promise an
            // email that no job will ever send.
            //
            // Short-circuited so the template row is only touched on a genuine
            // first verification.
            'bonus_email_expected' => $justVerified
                && VerificationPromotionEmail::current()->active,
        ]);
    }
}
