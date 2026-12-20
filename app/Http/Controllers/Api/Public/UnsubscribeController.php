<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Public;

use App\BonusTemplates\Models\BonusCasinoUnsubscribe;
use App\BonusTemplates\Models\BonusTemplateSend;
use App\Http\Controllers\Controller;
use App\Models\Casino;
use App\Models\ForumUser;
use App\Models\Newsletter;
use App\Models\Unsubscribe;
use Illuminate\Http\JsonResponse;

/**
 * Email-provider-friendly one-click unsubscribe (RFC 8058).
 *
 * This is the target of the List-Unsubscribe / List-Unsubscribe-Post headers, so
 * Gmail / Yahoo / Apple Mail's native "Unsubscribe" button can opt a recipient
 * out with a single POST — no site key and no page interaction required. The
 * opaque per-stream token IS the credential and also names the stream, so no
 * personal data ever travels in the URL.
 *
 * POST-only on purpose: GET links get pre-fetched by scanners/proxies, which
 * would cause accidental unsubscribes. Idempotent, and always returns ok so it
 * never reveals whether an address is on a list.
 */
class UnsubscribeController extends Controller
{
    /**
     * What pressing unsubscribe with this token would actually do.
     *
     * READ-ONLY. The confirmation page is served by the SITE, which has no way
     * of knowing what the token is for — and since the bonus stream's opt-out
     * became per-casino, "stop receiving these emails" is no longer true for
     * every token. A page that overstates what the button does is how a reader
     * presses it, keeps hearing from us, and reports the next message as spam
     * instead of pressing it again.
     *
     * GET is safe here precisely because it records nothing; the acting route
     * is still POST-only. An unknown or malformed token gets the SAME generic
     * answer as a global one, so this never reveals whether a token exists —
     * the contract {@see oneClick()} already keeps.
     *
     * Nothing identifying is returned: the casino name was printed in the
     * message the holder of this token was sent.
     */
    public function context(string $token): JsonResponse
    {
        $generic = ['scope' => 'all', 'casino' => null];

        if (strlen($token) !== 64) {
            return response()->json($generic);
        }

        $send = BonusTemplateSend::findByUnsubscribeToken($token);

        if ($send === null) {
            return response()->json($generic);
        }

        $casinoId = $send->casinoId();

        if ($casinoId === null) {
            return response()->json($generic);
        }

        // withTrashed, for the same reason the opt-out itself resolves that
        // way: a campaign deleted after the message went out still had a brand.
        $name = trim((string) Casino::withTrashed()->whereKey($casinoId)->value('name'));

        return response()->json($name === ''
            ? $generic
            : ['scope' => 'casino', 'casino' => $name]);
    }

    public function oneClick(string $token): JsonResponse
    {
        // Tokens are 64-char and globally unique, so a single lookup resolves the
        // subscriber AND the template across all sites. The template that carried
        // the token is recorded as the opt-out type — the send-gate itself is
        // global (Unsubscribe::hasAny), so this is purely for attribution.
        if (strlen($token) === 64) {
            /*
             * THIRD HOLDER OF TOKENS, and the only NARROW one: a bonus send.
             *
             * Tried first because it is the most specific. A bonus campaign
             * advertises one casino, and its opt-out means "no more offers
             * from that brand" — not "no more mail", which is what every other
             * token here means. The send row is what knows which casino,
             * because it is the claim for one (campaign, address) pair.
             *
             * So this records into `bonus_casino_unsubscribes` and writes
             * NOTHING to `unsubscribes`: the newsletter, promotion, verify and
             * after-verification streams keep running for this address, which
             * is the documented intent of the per-casino opt-out. The three
             * branches are mutually exclusive — tokens are globally unique and
             * each is minted in exactly one place.
             */
            $send = BonusTemplateSend::findByUnsubscribeToken($token);

            if ($send !== null) {
                $casinoId = $send->casinoId();

                if ($casinoId !== null) {
                    BonusCasinoUnsubscribe::record(
                        (int) $casinoId,
                        (string) $send->email,
                        (int) $send->bonus_template_id,
                        $send->source_site_id === null ? null : (int) $send->source_site_id,
                    );
                } else {
                    /*
                     * A campaign with no ONE casino — the multi-bonus layout,
                     * which advertises a list of them, or a hand-written
                     * campaign with no casino attached at all.
                     *
                     * The narrow opt-out cannot express this: there is no
                     * single brand to stop, and recording nothing would be an
                     * unsubscribe link that silently did nothing while the
                     * endpoint answered "ok" — the one outcome this whole path
                     * exists to prevent, and the one that turns the next
                     * message into a spam report.
                     *
                     * So it falls back to the GLOBAL gate, which is what the
                     * link promises in a message about six brands: no more
                     * marketing mail to this address, on any site.
                     * `Unsubscribe::hasAny()` is global, so the site recorded
                     * here is attribution — the site they signed up to when we
                     * know it, else the brand that mailed them.
                     */
                    Unsubscribe::record(
                        (int) ($send->source_site_id ?? $send->branding_site_id),
                        (string) $send->email,
                        Unsubscribe::TYPE_PROMOTION,
                    );
                }

                return response()->json(['ok' => true]);
            }

            $newsletter = Newsletter::findByUnsubscribeToken($token);

            if ($newsletter !== null) {
                $type = $newsletter->unsubscribeTypeForToken($token) ?? Unsubscribe::TYPE_SUBSCRIPTION;

                Unsubscribe::record($newsletter->site_id, $newsletter->email, $type);

                return response()->json(['ok' => true]);
            }

            /*
             * SECOND HOLDER OF TOKENS: a registered member.
             *
             * A member who verified their account receives the
             * post-verification promotion without ever having a newsletter row,
             * so their opt-out token lives on `forum_users`. Without this branch
             * the unsubscribe link in that email resolved to nothing and the
             * endpoint still answered `ok: true` — an opt-out that silently did
             * nothing, which is worse than one that errors.
             *
             * The type is fixed rather than looked up: a member carries exactly
             * one token because they can receive exactly one kind of marketing
             * email, so there is nothing to disambiguate.
             */
            $member = ForumUser::findByUnsubscribeToken($token);

            if ($member !== null) {
                Unsubscribe::record(
                    (int) $member->site_id,
                    (string) $member->email,
                    Unsubscribe::TYPE_PROMOTION_AFTER_VERIFICATION,
                );
            }
        }

        return response()->json(['ok' => true]);
    }
}
