<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests;

/**
 * Editing a template: every field is optional, but a field that IS sent is
 * validated exactly as it was on create — the editor saves the whole form, and
 * a partial save must not be a way past a rule.
 */
class UpdateBonusTemplateRequest extends BonusTemplateFormRequest
{
    protected function presence(): string
    {
        return 'sometimes';
    }
}
