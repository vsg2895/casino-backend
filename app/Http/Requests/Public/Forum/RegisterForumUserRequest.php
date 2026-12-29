<?php

declare(strict_types=1);

namespace App\Http\Requests\Public\Forum;

use App\Models\Site;
use App\Support\Countries;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterForumUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    /**
     * Upper-case the submitted country before anything checks it.
     *
     * A rule cannot change the value it validates, so a browser that posts `de`
     * has to be normalised HERE or `Rule::in` would refuse a perfectly good
     * answer. App\Support\Countries::normalise() is the one place that decides
     * what "the same country" means, and it answers null for anything
     * unrecognised — including the empty string an untouched `<select>` posts,
     * which `nullable` below then lets through as "not stated".
     *
     * Guarded on `has()` so a registration that never mentions the field is
     * left exactly as it arrived rather than gaining an explicit null. Mirrors
     * SubscribeNewsletterRequest, which does this for the same reason.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('country_code')) {
            $this->merge(['country_code' => Countries::normalise($this->input('country_code'))]);
        }
    }

    public function rules(): array
    {
        /** @var Site $site */
        $site = app('current_site');

        return [
            'display_name' => ['required', 'string', 'min:2', 'max:60'],
            /*
             * Marketing consent — OPTIONAL, and deliberately so.
             *
             * `sometimes` plus `boolean`: a registration must never fail because
             * somebody left the box alone, and an absent key means exactly what
             * an unticked box means. `accepted` would be wrong — that rule
             * demands a true value and would refuse the common case.
             *
             * The controller turns true into a timestamp; anything else leaves
             * the column NULL, which is the no-consent state the promotion sweep
             * requires.
             */
            'marketing_consent' => ['sometimes', 'boolean'],

            /*
             * The country the member CHOSE on the form. Optional by the same
             * product decision the subscribe form was given: the registration
             * goes through with nothing selected, and `nullable` is what makes
             * an empty `<select>` — which posts an empty string — pass rather
             * than 422. A registration must never fail over an optional field.
             *
             * `Rule::in` against the closed list, not `size:2` plus hope. A
             * free-text country column is worth nothing to target email on, and
             * a two-letter rule alone would accept `QQ`, `ZZ` and the pseudo
             * codes ICU carries beside real places. App\Support\Countries is the
             * one definition of what we accept, shared with the name lookup and
             * with the subscribe form, so a code the admin can render is exactly
             * a code this will admit.
             *
             * Upper-cased in prepareForValidation(), not here — see above.
             */
            'country_code' => ['nullable', 'string', Rule::in(Countries::codes())],

            /*
             * WHAT the visitor's browser is, collected by the page and posted
             * with the form. Optional in every part: a client with JavaScript
             * off sends nothing and registers normally.
             *
             * Validated loosely — `array` and a size cap, no per-key rules.
             * App\Support\DeviceProfile is the ONE place that decides the
             * shape; a second set of rules here would be a second definition to
             * keep in step, and the stricter of the two would start refusing
             * real registrations over a screen size. This rule exists for the
             * thing DeviceProfile cannot defend against on its own: a megabyte
             * of JSON arriving before any of it is parsed.
             */
            'device'   => ['sometimes', 'array', 'max:24'],
            'device.*' => ['nullable'],
            'email'        => [
                'required',
                /*
                 * The DNS check runs in production only.
                 *
                 * `dns` resolves an MX record, which is a genuinely useful spam
                 * filter against typo and throwaway domains — and which refuses
                 * every reserved test domain, so it would make the seeders and
                 * the test suite unable to create an account. Gated on the
                 * environment exactly as `Password::defaults()` gates
                 * `uncompromised()` in AppServiceProvider.
                 */
                app()->isProduction() ? 'email:rfc,dns' : 'email:rfc',
                'max:255',
                // Scoped to the site, because accounts are per-site. A global
                // unique rule would refuse a legitimate registration on a second
                // domain and leak that the address exists on the first.
                Rule::unique('forum_users', 'email')->where('site_id', $site->id),
            ],
            /*
             * Deliberately NOT `Password::defaults()`.
             *
             * That policy (12 characters, mixed case, numbers, symbols) guards
             * ADMIN accounts, which can edit every site. A forum member can
             * post a reply. Asking a visitor for a 12-character symbol-laden
             * password and a confirmation field is the single biggest reason
             * they close the tab — and a visitor who never registers is worse
             * for the forum than one with a weak password. Six characters,
             * no confirmation: the email verification step is the real gate.
             */
            'password'     => ['required', 'string', 'min:6', 'max:200'],
            // The honeypot. A real browser never fills this; a bot fills every
            // input it finds. Must be PRESENT and EMPTY — a missing field means
            // the form was not the one we served.
            'website'      => ['present', 'max:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'email.unique'   => 'There is already an account with that email address on this site.',
            'website.max'    => 'That submission looked automated.',
            'website.present' => 'That submission looked automated.',
        ];
    }
}
