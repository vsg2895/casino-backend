<?php

declare(strict_types=1);

namespace App\BigBrightDay\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * "Plan an event with us".
 *
 * NO CONSENT FIELD, DELIBERATELY. The form tells the reader that sending an
 * enquiry does not subscribe them, and the way that promise is kept is that
 * this request cannot express a subscription: it writes to `bbd_enquiries`,
 * which no sending path reads. A "subscribe me too" tick would have to be a
 * second, separate act with its own consent record.
 *
 * Same hidden `website` honeypot as the subscribe form, for the same reason.
 */
class EnquiryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name'  => ['required', 'string', 'min:2', 'max:120'],
            /*
             * DNS ONLY IN PRODUCTION — the convention
             * RegisterForumUserRequest already follows, and for the reason it
             * documents: `dns` resolves an MX record on every submission, so
             * in dev and in the test suite it makes validation depend on the
             * network and refuses every `@example.com` address, which is what
             * fixtures and manual tests are written with. In production it is
             * worth the lookup: a typo'd domain on a double opt-in list is a
             * confirmation nobody can press.
             */
            'email' => ['required', app()->isProduction() ? 'email:rfc,dns' : 'email:rfc', 'max:255'],

            // The design's four options, but not enforced as an enum: this is
            // a hint about what somebody wants, and a 422 over an edited
            // dropdown would lose a real enquiry.
            'event_type' => ['nullable', 'string', 'max:60'],

            /*
             * `after_or_equal:today` and nothing more. A date in the past is a
             * typo rather than a plan; a date five years out is somebody
             * booking a wedding, which is precisely this company's business.
             */
            'preferred_date' => ['nullable', 'date', 'after_or_equal:today'],

            'message' => ['required', 'string', 'min:10', 'max:4000'],

            'website' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'preferred_date.after_or_equal' => 'That date has already passed.',
            'message.min'                   => 'Tell us a little more — a sentence or two is enough.',
            'website.prohibited'            => 'This submission could not be accepted.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => mb_strtolower(trim((string) $this->input('email'))),
            'name'  => trim((string) $this->input('name')),
        ]);
    }
}
