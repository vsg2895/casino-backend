<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** One address, for a test of the SAVED template through the real transport. */
class SendTestBonusTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'to'   => ['required', 'string', 'email', 'max:180'],
            // Optional display name on the envelope, so the test looks like the
            // real thing in an inbox list.
            'name' => ['nullable', 'string', 'max:255'],
        ];
    }
}
