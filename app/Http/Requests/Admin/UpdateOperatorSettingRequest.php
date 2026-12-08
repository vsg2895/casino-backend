<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Editing the parent brand.
 *
 * `operator_domain` is the strict one. It is the host the confirmation link in
 * every verify email resolves on, so a typo here does not degrade an email —
 * it breaks double opt-in for the whole network at once, silently, because a
 * dead link looks exactly like a subscriber who never clicked. It is therefore
 * validated as a bare hostname: no scheme, no path, no spaces, at least one
 * dot.
 */
class UpdateOperatorSettingRequest extends FormRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'operator_name'   => ['sometimes', 'string', 'max:120'],
            'operator_domain' => ['sometimes', 'string', 'max:190'],
            // Free text: addresses do not have a format worth asserting, and a
            // rule that rejected a real one would be worse than none.
            'operator_address'      => ['sometimes', 'nullable', 'string', 'max:500'],
            'operator_line_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The domain has to be a host, not a URL.
     *
     * Done here rather than with a regex rule so the message can say what is
     * wrong with what they typed: "https://winpalack.com/" is the single most
     * likely thing to be pasted into a field labelled "domain", and
     * {@see \App\Models\OperatorSetting::domain()} would silently strip it —
     * which is right at render time and wrong at save time, where the operator
     * should see that the field is not a URL.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $domain = trim((string) $this->input('operator_domain', ''));

                if (! $this->has('operator_domain') || $domain === '') {
                    return;
                }

                if (preg_match('#^https?://#i', $domain) === 1 || str_contains($domain, '/')) {
                    $validator->errors()->add(
                        'operator_domain',
                        'Enter the domain only, with no scheme and no path — for example winpalack.com.',
                    );

                    return;
                }

                if (preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i', $domain) !== 1) {
                    $validator->errors()->add('operator_domain', 'That is not a valid domain name.');
                }
            },
        ];
    }
}
