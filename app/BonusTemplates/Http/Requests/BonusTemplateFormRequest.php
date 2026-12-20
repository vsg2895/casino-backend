<?php

declare(strict_types=1);

namespace App\BonusTemplates\Http\Requests;

use App\BonusTemplates\Http\Requests\Concerns\ValidatesMessageBlocks;
use App\BonusTemplates\Models\BonusTemplate;
use App\BonusTemplates\Services\BonusRows;
use App\BonusTemplates\Services\BonusSnapshot;
use App\Models\Casino;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The field rules a bonus template is saved by, shared by create and update.
 *
 * Split so the two can differ on PRESENCE alone: creating requires the fields
 * that make a sendable message, updating accepts a partial form. The rules
 * themselves must not diverge, or a value rejected on create would be
 * acceptable on the edit screen.
 *
 * `is_active` is deliberately NOT a field here. Activation goes through its own
 * endpoint, which checks the template is actually complete first — exposing it
 * as a boolean on this form would be a way around that check.
 */
abstract class BonusTemplateFormRequest extends FormRequest
{
    use ValidatesMessageBlocks;

    public function authorize(): bool
    {
        return true;
    }

    /** `required` on create, `sometimes` on update. */
    abstract protected function presence(): string;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $p = $this->presence();

        return [
            'name' => [$p, 'string', 'max:255'],

            // The BRANDING site — whose name, address and footer the message
            // carries. NOT who receives it; that is `recipient_scope`.
            'site_id' => [$p, 'integer', 'exists:sites,id'],

            /*
             * The casino. Nullable so a draft can be started before the brand
             * is settled, and restricted to the ACTIVE ones — a campaign
             * advertising a casino the network has switched off would mail a
             * link to a brand that is no longer listed anywhere.
             */
            'casino_id' => ['nullable', 'integer', 'exists:casinos,id', $this->selectableCasino()],

            'subject'   => [$p, 'string', 'max:255'],
            'from_name' => [$p, 'string', 'max:255'],
            'from_email' => [$p, 'string', 'email', 'max:255'],

            /*
             * The message blocks. Every one of them is nullable: a half-written
             * draft is allowed to be saved, because a template sends nothing
             * until it is activated — and activation is where completeness is
             * enforced ({@see BonusTemplate::activationBlockers()}).
             */
            ...$this->messageBlockRules(),

            'audience'        => [$p, Rule::in(BonusTemplate::AUDIENCES)],
            'recipient_scope' => [$p, Rule::in(BonusTemplate::SCOPES)],

            /*
             * Only meaningful under `selected_sites`, and then it must not be
             * empty: a scope of "selected" with nothing selected would be an
             * active campaign that can never reach anybody, which reads on the
             * list screen as a template that is simply not working.
             */
            'recipient_site_ids'   => ['array'],
            'recipient_site_ids.*' => ['integer', 'exists:sites,id'],

            // At least 1. A delay of 0 would race the verify email itself.
            'delay_days' => [$p, 'integer', 'min:' . BonusTemplate::MIN_DELAY_DAYS, 'max:365'],

            'include_existing' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'recipient_site_ids.required' => 'Choose at least one site, or switch the scope back to all sites.',
            'delay_days.min'              => 'The delay must be at least one day — a same-day send would race the verify email.',
        ];
    }

    /**
     * The cross-field rule: `selected_sites` needs a non-empty list.
     *
     * In `withValidator` rather than `required_if` because the scope may be
     * absent from a PATCH-shaped update while the stored value is still
     * `selected_sites` — so what the rule has to consult is the EFFECTIVE
     * scope, not only what this request happens to carry.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $this->refuseEmptyingALiveList($v);

            if ($this->effectiveScope() !== BonusTemplate::SCOPE_SELECTED) {
                return;
            }

            // Absent on an update means "leave the stored list alone", which is
            // fine as long as a stored list exists.
            if (! $this->has('recipient_site_ids') && $this->storedSiteCount() > 0) {
                return;
            }

            if ($this->collect('recipient_site_ids')->filter()->isEmpty()) {
                $v->errors()->add(
                    'recipient_site_ids',
                    'Choose at least one site, or switch the scope back to all sites.',
                );
            }
        });
    }

    /**
     * A RUNNING multi-bonus campaign may not be saved with an empty offer list.
     *
     * Activation already refuses an empty list, but activation happens once and
     * this is the other way in: a campaign that is already sending, saved with
     * its last row deleted, would keep mailing the list a heading and a footer
     * with nothing between them. Nobody would see that until it arrived.
     *
     * Only for a LIVE campaign. A paused one is a draft, and emptying the list
     * while rewriting it is a perfectly ordinary thing to do.
     */
    private function refuseEmptyingALiveList(Validator $v): void
    {
        $template = $this->template();

        if ($template === null || ! $template->is_active) {
            return;
        }

        $layout = $this->input('layout');
        $effective = is_string($layout) && $layout !== '' ? $layout : $template->layout;

        if ($effective !== BonusTemplate::LAYOUT_MULTI) {
            return;
        }

        // Absent means "leave the stored list alone", so only a submitted list
        // can empty one.
        if (! $this->has('bonus_rows')) {
            return;
        }

        $rows = BonusRows::resolve((array) $this->input('bonus_rows', []), (int) $template->site_id);

        if ($rows === []) {
            $v->errors()->add(
                'bonus_rows',
                'This campaign is running, so it needs at least one offer. Pause it first if you want to empty the list.',
            );
        }
    }

    /** The scope this save will end up with: the submitted one, else the stored one. */
    protected function effectiveScope(): ?string
    {
        $submitted = $this->input('recipient_scope');

        if (is_string($submitted) && $submitted !== '') {
            return $submitted;
        }

        return $this->template()?->recipient_scope;
    }

    protected function storedSiteCount(): int
    {
        $template = $this->template();

        return $template === null ? 0 : $template->recipientSites()->count();
    }

    /** The template being edited, or null on create. */
    protected function template(): ?BonusTemplate
    {
        $route = $this->route('bonusTemplate');

        return $route instanceof BonusTemplate ? $route : null;
    }

    /** Rejects a special offer (including an uncategorised one) as the bonus. */
    private function selectableCasino(): callable
    {
        return static function (string $attribute, mixed $value, callable $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            $exists = BonusSnapshot::selectable(Casino::query())->whereKey($value)->exists();

            if (! $exists) {
                $fail('That casino is switched off, so a campaign cannot advertise it.');
            }
        };
    }
}
