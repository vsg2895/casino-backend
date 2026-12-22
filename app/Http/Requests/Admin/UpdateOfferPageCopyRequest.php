<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\OfferPageCopy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * One scope's worth of site copy: `{ texts: { key: value|null, … } }`.
 *
 * PARTIAL BY DESIGN. Only the keys present are touched, so a screen that shows
 * one group can save it without resending the rest, and two operators editing
 * different sections cannot wipe each other's work.
 *
 * A key present with a blank value means CLEAR IT — the controller deletes the
 * row, because a row means "overridden" and an empty string would be a second
 * way to say "not overridden".
 */
class UpdateOfferPageCopyRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'texts'   => ['required', 'array'],
            // The key set is closed: an unknown key would be stored forever and
            // read by nothing.
            'texts.*' => ['nullable', 'string', 'max:600'],
        ];
    }

    public function withValidator(\Illuminate\Validation\Validator $validator): void
    {
        $validator->after(function (\Illuminate\Validation\Validator $v): void {
            /** @var array<string, mixed> $texts */
            $texts = (array) $this->input('texts', []);

            // A casino scope is `?casino=<id>` on the same request.
            $casinoScoped = $this->integer('casino') > 0;

            foreach (array_keys($texts) as $key) {
                $key = (string) $key;

                if (! OfferPageCopy::isKey($key)) {
                    $v->errors()->add('texts.'.$key, "Unknown page-copy key [{$key}].");

                    continue;
                }

                /*
                 * Some surfaces have no casino. The listing page shows many
                 * casinos' offers at once, and the header, newsletter bar and
                 * footer wrap every page on the site — so "BitStarz's footer"
                 * is wording nothing could ever read. Refused rather than
                 * stored quietly, because a row that no page consults looks
                 * exactly like a row that is not working.
                 */
                /*
                 * The CHROME is no longer refused here. A casino's header,
                 * newsletter bar and footer apply on that operator's offer
                 * pages, where the casino is known, and the rest of the site
                 * keeps the site-scope wording.
                 *
                 * The LISTING keys stay site-only: /special-offers shows every
                 * casino at once, so a row scoped to one of them is wording
                 * that page could never choose between.
                 */
                if ($casinoScoped && OfferPageCopy::isListingKey($key)) {
                    $v->errors()->add(
                        'texts.'.$key,
                        "[{$key}] belongs to the offers listing page, which shows every casino at once — it cannot be set for one casino.",
                    );
                }
            }
        });
    }

    /**
     * The submitted keys, trimmed, with blank normalised to null.
     *
     * @return array<string, string|null>
     */
    public function texts(): array
    {
        $out = [];

        foreach ((array) $this->validated()['texts'] as $key => $value) {
            $trimmed = trim((string) ($value ?? ''));
            $out[(string) $key] = $trimmed === '' ? null : $trimmed;
        }

        return $out;
    }
}
