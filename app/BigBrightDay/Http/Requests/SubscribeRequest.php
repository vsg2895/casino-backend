<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The event-list subscribe form.
 *
 * ── THE HONEYPOT IS A FIELD PEOPLE CANNOT SEE ──────────────────────────────
 *
 * `website` is rendered hidden and must arrive EMPTY. A bot fills every input
 * it finds; a person never sees this one. `prohibited` rather than a silent
 * drop, because a 422 on a submission no human made costs nothing and a
 * silent accept would put a bot's address on a consent-based list.
 *
 * It is the same field name every form in this network uses, so the rule reads
 * the same way wherever it is met — see the sites' NewsletterForm.
 *
 * ── CONSENT IS REQUIRED AND IS RECORDED VERBATIM ───────────────────────────
 *
 * `consent` must be true and `consent_text` is the exact sentence the person
 * ticked, sent by the form so the record is of what THEY saw rather than of
 * what the server believes the form says today. It is bounded so it cannot be
 * used as free storage.
 */
class SubscribeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /*
             * DNS ONLY IN PRODUCTION — the convention
             * RegisterForumUserRequest already follows, and for the reason it
             * documents: `dns` resolves an MX record on every submission, so
             * in dev and in the test suite it makes validation depend on the
             * network and refuses every `@example.com` address, which is what
             * fixtures and manual tests are written with. In production it is
             * worth the lookup: a typo'd domain on a double opt-in list is a
             * confirmation nobody can press.
             */
            'email' => ['required', app()->isProduction() ? 'email:rfc,dns' : 'email:rfc', 'max:255'],

            /*
             * At least one interest: a subscriber who wants nothing would be
             * on the list and never mailed, which is a worse outcome than
             * being told to pick something. The four buckets come from config,
             * so the form, the admin filter and this rule cannot drift apart.
             */
            'interests'   => ['required', 'array', 'min:1', 'max:8'],
            'interests.*' => ['string', Rule::in((array) config('bigbrightday.interests'))],

            'consent'      => ['required', 'accepted'],
            'consent_text' => ['required', 'string', 'min:10', 'max:500'],

            // The honeypot.
            'website' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'interests.required' => 'Choose at least one kind of event to hear about.',
            'consent.accepted'   => 'Please tick the box to confirm you want these emails.',
            'website.prohibited' => 'This submission could not be accepted.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email'     => mb_strtolower(trim((string) $this->input('email'))),
            // Duplicated ticks are the same answer; the order is not meaningful.
            'interests' => array_values(array_unique((array) $this->input('interests', []))),
        ]);
    }

    protected function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            // Belt to the `Rule::in` brace: an empty config would otherwise
            // make every interest invalid with a message about a list the
            // reader cannot see.
            if ((array) config('bigbrightday.interests') === []) {
                $v->errors()->add('interests', 'Subscriptions are not available right now.');
            }
        });
    }
}
