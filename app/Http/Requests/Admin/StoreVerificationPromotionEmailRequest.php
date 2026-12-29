<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\VerificationPromotionEmail;

/**
 * Creating a post-verification campaign.
 *
 * ── WHY IT EXTENDS THE UPDATE REQUEST RATHER THAN RESTATING ITS RULES ──────
 *
 * There are roughly ninety fields — every message block, every colour, the
 * transport, the delay and the targeting — and a second copy of those rules
 * would be a second definition to keep in step. The first time somebody added a
 * colour to one and not the other, a campaign would validate on edit and 422 on
 * create for no reason a reader could see.
 *
 * ── WHAT IT CHANGES: THE DEFAULTS ARE FILLED IN BEFORE VALIDATION ──────────
 *
 * That rule set requires the fields a complete template must have — the
 * unsubscribe label, the button and accent colours, the subject. On an EDIT
 * that is right: the form posts the whole template, so a missing one is a bug.
 * On a CREATE it is wrong: a campaign is created from
 * {@see VerificationPromotionEmail::defaults()} and then edited, and demanding
 * ninety fields up front would make "new campaign" a form nobody could submit.
 *
 * So the defaults are merged into the PAYLOAD first, for keys the request did
 * not state. Validation then sees a complete template and the same rules apply
 * to both paths — rather than the alternative, which is relaxing `required` to
 * `sometimes` on ninety fields and quietly allowing an edit to blank them.
 *
 * The caller's own values always win: `...$defaults` comes first in the merge.
 */
class StoreVerificationPromotionEmailRequest extends UpdateVerificationPromotionEmailRequest
{
    protected function prepareForValidation(): void
    {
        /*
         * Only keys the request did NOT state. `merge()` overwrites, so the
         * defaults are built as a base and the input is laid over them — the
         * other way round would silently replace an operator's subject line
         * with the stock one.
         */
        $defaults = VerificationPromotionEmail::defaults();
        $missing = array_diff_key($defaults, $this->all());

        if ($missing !== []) {
            $this->merge($missing);
        }

        // The free-spin cleanup, exactly as on an edit.
        parent::prepareForValidation();
    }
}
