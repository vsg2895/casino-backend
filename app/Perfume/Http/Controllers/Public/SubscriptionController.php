<?php

declare(strict_types=1);

namespace App\Perfume\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Perfume\Http\Requests\SubscribeRequest;
use App\Perfume\Jobs\SendPerfumeWelcomeEmail;
use App\Perfume\Models\Subscriber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The storefront's mailing list: joining it and leaving it.
 *
 * Subscribing twice is not an error — the same answer comes back either way.
 * Telling a stranger "that address is already on the list" would turn the
 * form into a way to test whether someone shops here.
 */
class SubscriptionController extends Controller
{
    public function subscribe(SubscribeRequest $request): JsonResponse
    {
        $email = mb_strtolower(trim($request->string('email')->toString()));
        $name = $request->filled('name') ? trim($request->string('name')->toString()) : null;

        $subscriber = Subscriber::query()->where('email', $email)->first();

        if ($subscriber === null) {
            $subscriber = Subscriber::create([
                'email'  => $email,
                'name'   => $name,
                'active' => true,
                'token'  => Subscriber::generateToken(),
            ]);
            SendPerfumeWelcomeEmail::dispatch($subscriber->id);
        } elseif (! $subscriber->active) {
            // Coming back after opting out: greet them again.
            $subscriber->update(['active' => true, 'unsubscribed_at' => null, 'name' => $name ?? $subscriber->name]);
            SendPerfumeWelcomeEmail::dispatch($subscriber->id);
        } elseif ($name !== null && $subscriber->name === null) {
            $subscriber->update(['name' => $name]);
        }

        return response()->json(['data' => ['subscribed' => true]], 201);
    }

    /**
     * Opting out from the confirmation page. POST only, and by token: a GET
     * link is fetched by mail clients scanning the message, which would
     * unsubscribe real people before they ever saw it.
     */
    public function unsubscribe(Request $request): JsonResponse
    {
        $this->optOut((string) $request->input('token', ''));

        // The same answer for a good and an unknown token: this endpoint must
        // not confirm whether a token exists.
        return response()->json(['data' => ['unsubscribed' => true]]);
    }

    /**
     * RFC 8058 one-click: the target of the List-Unsubscribe-Post header, so
     * Gmail and Apple's native "Unsubscribe" button actually opts someone out.
     *
     * KEYLESS, and that is the point — a mailbox provider has no X-Perfume-Key
     * and never will. The opaque token is the credential, exactly as on the
     * casino side's `POST /api/v1/unsubscribe/{token}`, and the route is
     * throttled because it is the one perfume endpoint anyone can reach.
     *
     * The token travels in the PATH: a one-click POST carries the fixed body
     * `List-Unsubscribe=One-Click` and nothing of ours, so there is no field
     * to read it from.
     */
    public function oneClick(string $token): JsonResponse
    {
        $this->optOut($token);

        return response()->json(['data' => ['unsubscribed' => true]]);
    }

    /**
     * The opt-out itself, shared by both doors so they can never drift.
     *
     * Already-inactive is a no-op rather than a re-stamp: `unsubscribed_at`
     * records when someone LEFT, and a provider retrying its one-click POST
     * must not move that date.
     */
    private function optOut(string $token): void
    {
        $subscriber = $token === '' ? null : Subscriber::query()->where('token', $token)->first();

        if ($subscriber !== null && $subscriber->active) {
            $subscriber->update(['active' => false, 'unsubscribed_at' => now()]);
        }
    }
}
