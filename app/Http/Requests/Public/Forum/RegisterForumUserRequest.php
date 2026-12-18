<?php

declare(strict_types=1);

namespace App\Http\Requests\Public\Forum;

use App\Models\Site;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RegisterForumUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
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
