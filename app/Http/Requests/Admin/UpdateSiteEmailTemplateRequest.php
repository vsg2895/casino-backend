<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSiteEmailTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Route is already behind auth:sanctum.
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'from_name'         => ['required', 'string', 'max:120'],
            // Any valid address. Deliverability (domain alignment with your mail
            // provider) is an operational concern, not a hard validation rule —
            // tying it to a config domain made previews/saves break whenever the
            // env drifted, which is why it was removed.
            'from_email'        => ['required', 'string', 'email', 'max:180'],
            'subject'           => ['required', 'string', 'max:200'],
            'header_title'      => ['nullable', 'string', 'max:150'],
            'header_subtitle'   => ['nullable', 'string', 'max:250'],
            'heading'           => ['nullable', 'string', 'max:150'],
            'intro_text'        => ['nullable', 'string', 'max:1000'],
            'offer_text'        => ['nullable', 'string', 'max:1000'],
            'spam_notice'       => ['nullable', 'string', 'max:1000'],

            /*
             * THE CALL-TO-ACTION BUTTON, all optional.
             *
             * `url` rather than a loose string: this value becomes an href in
             * an email, and the one thing that must never reach it is a
             * `javascript:` or `data:` scheme. The model drops anything that
             * is not http(s) a second time at render — two gates, because a
             * live button is the most clicked element in the message.
             *
             * 60 characters for the label: past that a button wraps on a
             * phone and stops looking like a button. 12–32px for the size,
             * which brackets "readable" and "still a button rather than a
             * heading".
             */
            'button_text'       => ['nullable', 'string', 'max:60'],
            'button_url'        => ['nullable', 'string', 'url', 'max:2048'],
            'button_color'      => ['nullable', 'string', 'regex:/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/'],
            'button_font_size'  => ['nullable', 'integer', 'min:12', 'max:32'],
            'footer_note'       => ['nullable', 'string', 'max:1000'],
            'unsubscribe_label' => ['required', 'string', 'max:80'],
            'copyright_text'    => ['nullable', 'string', 'max:200'],
            'accent_color'      => ['required', 'string', 'regex:/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/'],
            'active'            => ['required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'accent_color.regex' => 'The accent color must be a valid hex color (e.g. #4f1d96).',
            'button_color.regex' => 'The button color must be a valid hex color (e.g. #0e8f4f).',
            'button_url.url'     => 'The button link must be a full URL, starting with https://',
            'button_font_size.min' => 'The button font size must be at least 12px.',
            'button_font_size.max' => 'The button font size must be at most 32px.',
        ];
    }
}
