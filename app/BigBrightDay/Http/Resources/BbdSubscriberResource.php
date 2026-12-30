<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Resources;

use App\BigBrightDay\Models\BbdSubscriber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One subscriber, for the admin list.
 *
 * NEITHER TOKEN IS HERE, and that is the rule rather than an oversight: they
 * are the whole authorisation for confirming and for opting out, so anybody
 * who can read one can act for that person. The model hides them too — this is
 * the second lock on the same door, which is how the platform treats
 * `Newsletter`'s four unsubscribe tokens.
 *
 * `consent_text` IS here. It is the sentence this person ticked, it is the
 * evidence the whole list rests on, and an operator answering a complaint
 * needs to be able to read it without opening the database.
 *
 * @mixin BbdSubscriber
 */
class BbdSubscriberResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'        => $this->id,
            'email'     => $this->email,
            'interests' => $this->interests ?? [],

            /*
             * One word for the three states the screen actually sorts by.
             * Computed here rather than in the client: "pending" is
             * `verified_at IS NULL`, which is a statement about the DATA, and
             * two clients working it out separately is two chances to get the
             * double opt-in rule wrong.
             */
            'status' => match (true) {
                $this->unsubscribed_at !== null => 'unsubscribed',
                $this->verified_at !== null     => 'confirmed',
                default                         => 'pending',
            },

            'verified_at'     => $this->verified_at?->toIso8601String(),
            'unsubscribed_at' => $this->unsubscribed_at?->toIso8601String(),
            'consent_text'    => $this->consent_text,
            'consent_at'      => $this->consent_at->toIso8601String(),
            'consent_ip'      => $this->consent_ip,
            'created_at'      => $this->created_at?->toIso8601String(),
        ];
    }
}
