<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\EmailSchedule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEmailScheduleRequest extends FormRequest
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
            'site_id'       => ['required', 'integer', 'exists:sites,id'],
            'name'          => ['nullable', 'string', 'max:120'],

            // WHICH email: one of the site's stored templates, or the
            // operator's own HTML typed below. Absent means the promotion
            // template, which is what every schedule sent before the choice
            // existed — see prepareForValidation().
            'template'      => ['required', Rule::in(EmailSchedule::TEMPLATES)],

            // WHICH list: the site's newsletters, a Custom Receivers list, or warmup.
            'audience'      => ['required', Rule::in(EmailSchedule::AUDIENCES)],
            // How many addresses one run takes, newest first.
            'limit'         => ['required', 'integer', 'min:1', 'max:' . EmailSchedule::MAX_LIMIT],
            // Skip anyone who received this site's promotion within N days.
            //
            // Still required with `ignore_cooldown` on: the number is kept, not
            // cleared, so unchecking the box restores the window the schedule
            // already had instead of silently falling back to one day.
            'cooldown_days' => [
                'required', 'integer',
                'min:' . EmailSchedule::MIN_COOLDOWN_DAYS,
                'max:' . EmailSchedule::MAX_COOLDOWN_DAYS,
            ],

            // Switch the rest period off: mail every eligible address on every
            // run, however recently it was last mailed. Absent means NO, which
            // is what every schedule does.
            'ignore_cooldown' => ['sometimes', 'boolean'],

            // Whether this schedule may mail addresses that opted out of its
            // site. Absent means NO, which is what every schedule does.
            'include_unsubscribed' => ['sometimes', 'boolean'],

            'frequency'     => ['required', Rule::in(EmailSchedule::FREQUENCIES)],
            'time'          => ['required', 'date_format:H:i'],
            'day_of_week'   => [
                'nullable',
                'required_if:frequency,' . EmailSchedule::FREQ_WEEKLY,
                'integer', 'between:0,6',
            ],
            'day_of_month'  => [
                'nullable',
                'required_if:frequency,' . EmailSchedule::FREQ_MONTHLY,
                'integer', 'between:1,31',
            ],

            /*
             * The one-off's moment. `date` rather than a fixed format: the
             * admin's picker sends ISO-8601 and a CSV-era client may send
             * 'Y-m-d H:i', and both mean the same instant.
             *
             * NOT required to be in the future here — see withValidator(),
             * which only demands that of a date the request is actually
             * CHANGING. Editing the name of a campaign that already went out
             * must not force its date to be moved.
             */
            'run_once_at'   => [
                'nullable',
                'required_if:frequency,' . EmailSchedule::FREQ_ONCE,
                'date',
            ],

            /*
             * WHICH TAGS of the list to mail. Absent or empty is the whole
             * list — what every schedule does today — so this field can never
             * change an existing schedule's audience by being left out.
             */
            'tag_ids'       => ['sometimes', 'nullable', 'array', 'max:50'],
            'tag_ids.*'     => ['integer', 'exists:receiver_tags,id'],

            /*
             * …and whether the UNTAGGED addresses are in the audience too.
             *
             * Its own field rather than a magic id in `tag_ids`, because that
             * array is synced into a pivot with a real foreign key. Absent is
             * false, so a client that has never heard of it saves the audience
             * it always saved.
             */
            'include_untagged' => ['sometimes', 'boolean'],

            // Delivery transport. SMTP (default) uses the .env credentials as
            // before; SendGrid requires an ACTIVE stored key — an inactive or
            // missing key fails validation so a broken schedule can't be saved.
            'provider'        => ['required', Rule::in(EmailSchedule::PROVIDERS)],
            'sendgrid_key_id' => [
                'nullable',
                'required_if:provider,' . EmailSchedule::PROVIDER_SENDGRID,
                'integer',
                Rule::exists('sendgrid_keys', 'id')->where('status', 'active'),
            ],
            // Mailgun mirrors SendGrid exactly: required only when its provider
            // is selected, and the credential must still be ACTIVE, so a broken
            // schedule cannot be saved in the first place.
            'mailgun_key_id'  => [
                'nullable',
                'required_if:provider,' . EmailSchedule::PROVIDER_MAILGUN,
                'integer',
                Rule::exists('mailgun_keys', 'id')->where('status', 'active'),
            ],

            // ── Custom HTML only ──────────────────────────────────────────
            // Required together, because half of them is an email that cannot
            // be sent; forced to null for every other template in
            // prepareForValidation(), so switching template cannot leave a
            // stale body behind to be sent by accident.
            'custom_from_name'    => [
                'nullable',
                'required_if:template,' . EmailSchedule::TEMPLATE_CUSTOM,
                'string', 'max:120',
            ],
            // A real address, and the ONE field here that can quietly destroy
            // deliverability: a domain the sending account is not authorised
            // for fails SPF/DKIM alignment and is filtered rather than bounced.
            // Nothing server-side can verify that, so the admin form says it.
            'custom_from_address' => [
                'nullable',
                'required_if:template,' . EmailSchedule::TEMPLATE_CUSTOM,
                'email:rfc', 'max:255',
            ],
            'custom_subject'      => [
                'nullable',
                'required_if:template,' . EmailSchedule::TEMPLATE_CUSTOM,
                'string', 'max:' . self::maxSubjectLength(),
            ],
            // Byte-bounded in withValidator(): `max` on a string counts
            // CHARACTERS, and an HTML body is measured in bytes on the wire.
            'custom_html'         => [
                'nullable',
                'required_if:template,' . EmailSchedule::TEMPLATE_CUSTOM,
                'string',
            ],

            'active'        => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Cross-field rules that read better as one sentence than as a rule
     * string: the byte ceiling on the HTML, and the one template that only
     * makes sense for the site's own subscribers.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $template = $this->input('template');

            if ($template === EmailSchedule::TEMPLATE_CUSTOM) {
                $html = $this->input('custom_html');
                $maxBytes = (int) config('promotions.custom.max_html_bytes', 500_000);

                if (is_string($html) && strlen($html) > $maxBytes) {
                    $validator->errors()->add('custom_html', sprintf(
                        'The HTML is %s KB; the limit is %s KB.',
                        number_format(strlen($html) / 1000, 1),
                        number_format($maxBytes / 1000),
                    ));
                }
            }

            // The verify email is the one template a global list cannot be
            // sent: it asks for confirmation of an address the recipient
            // submitted, and nobody on an operator-built list submitted one.
            // Refused at save time so the schedule cannot exist in a shape the
            // send path would have to throw on.
            //
            // The subscription email used to be refused here too, because its
            // opt-out link was resolved from a subscriber's own token. Every
            // global list now carries its own, so that pair is valid — see
            // EmailSchedule::SUBSCRIBER_ONLY_TEMPLATES.
            if (
                in_array($template, EmailSchedule::SUBSCRIBER_ONLY_TEMPLATES, true)
                && $this->input('audience') !== EmailSchedule::AUDIENCE_NEWSLETTERS
            ) {
                $validator->errors()->add('audience', sprintf(
                    'The %s can only be sent to Newsletters — the addresses on a global list have nothing to confirm.',
                    EmailSchedule::TEMPLATE_LABELS[$template] ?? $template,
                ));
            }

            /*
             * Tags belong to the three GLOBAL lists. A site's own subscribers
             * are not taggable, so the pair is refused on the way in rather
             * than silently filtering by something that can never match — a
             * campaign that quietly reaches nobody is the worst outcome here.
             */
            if (
                $this->input('audience') === EmailSchedule::AUDIENCE_NEWSLETTERS
                && ($this->filledTagIds() !== [] || $this->boolean('include_untagged'))
            ) {
                $validator->errors()->add(
                    'tag_ids',
                    'Tags narrow a Custom Receivers or Warmup list. Newsletter subscribers belong to a site and carry no tags.',
                );
            }

            /*
             * A one-off may only be SET to a moment that is still coming.
             * Checked against the stored value so that editing anything else
             * on a campaign whose date has passed is still possible; moving
             * the date is what asks for it to be in the future.
             */
            if ($this->input('frequency') === EmailSchedule::FREQ_ONCE && $this->runOnceAtChanged()) {
                $when = $this->input('run_once_at');

                if (is_string($when) && $when !== '' && strtotime($when) !== false && strtotime($when) <= time()) {
                    $validator->errors()->add(
                        'run_once_at',
                        'Pick a date and time in the future. A one-off campaign cannot be scheduled for a moment that has passed.',
                    );
                }
            }
        });
    }

    /**
     * The tag ids this request actually selects, as integers.
     *
     * @return list<int>
     */
    public function filledTagIds(): array
    {
        $ids = $this->input('tag_ids');

        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * Whether this request moves a one-off's date.
     *
     * TRUE on create, where there is nothing to compare against and every
     * date is new. On update it compares against the stored minute, so a save
     * that leaves the date alone is not asked to justify it.
     */
    private function runOnceAtChanged(): bool
    {
        $schedule = $this->route('schedule');

        if (! $schedule instanceof EmailSchedule) {
            return true;
        }

        $incoming = $this->input('run_once_at');
        $incoming = is_string($incoming) && $incoming !== '' ? strtotime($incoming) : null;
        $stored = $schedule->run_once_at?->getTimestamp();

        if ($incoming === null || $incoming === false) {
            return false;
        }

        // To the minute: the picker has no seconds and the dispatcher works
        // in minutes, so a second's difference is not a change.
        return $stored === null || intdiv($incoming, 60) !== intdiv($stored, 60);
    }

    /** Subject ceiling, shared with the admin form's counter. */
    private static function maxSubjectLength(): int
    {
        return (int) config('promotions.custom.max_subject_length', 255);
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sendgrid_key_id.required_if' => 'Select a SendGrid key to send through.',
            'sendgrid_key_id.exists'      => 'The selected SendGrid key is not available (inactive or removed).',
            'mailgun_key_id.required_if'  => 'Select a Mailgun key to send through.',
            'mailgun_key_id.exists'       => 'The selected Mailgun key is not available (inactive or removed).',
            'template.required'           => 'Choose which email this schedule sends.',
            'template.in'                 => 'That template cannot be sent by a schedule.',
            'custom_from_name.required_if'    => 'Enter the name the custom email is sent from.',
            'custom_from_address.required_if' => 'Enter the address the custom email is sent from.',
            'custom_from_address.email'       => 'Enter a valid From address for the custom email.',
            'custom_subject.required_if'      => 'Enter a subject for the custom email.',
            'custom_html.required_if'         => 'Paste the HTML for the custom email.',
            'limit.required'              => 'Set how many emails one run sends.',
            'cooldown_days.required'      => 'Set how many days an address rests after receiving this email.',
        ];
    }

    /**
     * The HH:MM to store: the one-off's own, or whatever the form sent.
     *
     * Returns the raw input unchanged for every other cadence, so this cannot
     * affect a daily, weekly or monthly schedule.
     */
    private function derivedTime(): mixed
    {
        if ($this->frequency !== EmailSchedule::FREQ_ONCE) {
            return $this->time;
        }

        $when = $this->input('run_once_at');
        $timestamp = is_string($when) && $when !== '' ? strtotime($when) : false;

        return $timestamp === false ? $this->time : date('H:i', $timestamp);
    }

    protected function prepareForValidation(): void
    {
        // Null out fields irrelevant to the chosen cadence so stale values from
        // the UI don't linger. The audience defaults to newsletters for a client
        // that predates it — the list every schedule used to mail.
        // Default the provider to SMTP for back-compat with any client that
        // doesn't send it, and drop a stale sendgrid_key_id when on SMTP.
        $provider = in_array($this->provider, EmailSchedule::PROVIDERS, true)
            ? $this->provider
            : EmailSchedule::PROVIDER_SMTP;

        // The template defaults to the promotion email: what every schedule
        // sent before the choice existed, and what a client that predates the
        // field still means.
        $template = in_array($this->template, EmailSchedule::TEMPLATES, true)
            ? $this->template
            : EmailSchedule::TEMPLATE_PROMOTION;

        $isCustom = $template === EmailSchedule::TEMPLATE_CUSTOM;

        $this->merge([
            'template'        => $template,
            // Only the custom template keeps its own content. Switching away
            // clears it, so a stored template send can never carry a body the
            // admin stopped meaning to send.
            'custom_from_name'    => $isCustom ? $this->custom_from_name : null,
            'custom_from_address' => $isCustom ? $this->custom_from_address : null,
            'custom_subject'      => $isCustom ? $this->custom_subject : null,
            'custom_html'         => $isCustom ? $this->custom_html : null,
            'audience'        => $this->audience ?? EmailSchedule::AUDIENCE_NEWSLETTERS,
            'day_of_week'     => $this->frequency === EmailSchedule::FREQ_WEEKLY ? $this->day_of_week : null,
            'day_of_month'    => $this->frequency === EmailSchedule::FREQ_MONTHLY ? $this->day_of_month : null,
            // Only a one-off keeps a date; switching cadence clears it, the
            // same way switching clears the weekday and the day of month.
            'run_once_at'     => $this->frequency === EmailSchedule::FREQ_ONCE ? $this->run_once_at : null,
            /*
             * `time` is DERIVED for a one-off, not asked for.
             *
             * The form shows one date-and-time control, so there is no
             * separate time to send — but `time` is required for every
             * schedule and, more importantly, the dispatcher pre-filters on
             * it. Writing the one-off's own HH:MM there is what lets that
             * query stay exactly as it is for the whole network.
             */
            'time'            => $this->derivedTime(),
            'provider'        => $provider,
            // Each provider keeps only its own credential; switching provider
            // clears the other, so a stale id can never be resolved at send time.
            'sendgrid_key_id' => $provider === EmailSchedule::PROVIDER_SENDGRID ? $this->sendgrid_key_id : null,
            'mailgun_key_id'  => $provider === EmailSchedule::PROVIDER_MAILGUN ? $this->mailgun_key_id : null,
        ]);
    }
}
