<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests;

/**
 * "Send test" for a campaign that has not been saved yet — the create screen.
 *
 * Extends the PREVIEW request rather than the saved-template test request,
 * because the body of this call is the half-written draft: the same fields the
 * preview pane posts on every keystroke, and nullable for the same reason.
 * Two additions only:
 *
 *  - `to`, the one address. Required, obviously.
 *  - `from_email`, which the preview leaves loose as a plain string and this
 *    tightens to a real address. The preview renders the From line as typed;
 *    a transport cannot send without a valid one, and refusing it here with a
 *    sentence is better than letting Symfony throw a stack trace the operator
 *    has to interpret.
 *
 * Everything ELSE stays nullable on purpose. A test of a draft with no subject
 * and no copy in any block is a legitimate thing to want — it is how an operator checks the
 * palette, the footer and the bonus block in a real inbox before writing the
 * copy. Requiring finished copy here would only duplicate, less well, the
 * check that {@see \App\BonusTemplates\Models\BonusTemplate::activationBlockers()}
 * already makes at the one moment it matters: activation.
 */
class SendTestDraftBonusTemplateRequest extends PreviewBonusTemplateRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'to'         => ['required', 'string', 'email', 'max:180'],
            'name'       => ['nullable', 'string', 'max:255'],
            'from_email' => ['required', 'string', 'email', 'max:255'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'from_email.required' => 'Add a From address before sending a test — a message cannot be sent without one.',
            'from_email.email'    => 'That From address is not a valid email address, so the test cannot be sent.',
        ];
    }
}
