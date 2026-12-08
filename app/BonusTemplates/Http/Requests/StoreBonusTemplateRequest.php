<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests;

/** Creating a template: the fields that make a message are required. */
class StoreBonusTemplateRequest extends BonusTemplateFormRequest
{
    protected function presence(): string
    {
        return 'required';
    }
}
