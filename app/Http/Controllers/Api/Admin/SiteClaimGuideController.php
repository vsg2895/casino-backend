<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateSiteClaimGuideRequest;
use App\Models\Site;
use App\Models\SiteClaimGuide;
use Illuminate\Http\JsonResponse;

/**
 * One site's "Claim it in 3 steps" block.
 *
 * Read and written as ONE set, for the same reason the SEO patterns are: nine
 * short strings an editor tunes in a single sitting, where a per-field endpoint
 * would turn one thought into nine requests and nine chances to leave the block
 * half-rewritten.
 *
 * THE RESPONSE CARRIES THE DEFAULTS BESIDE THE OVERRIDES, and the admin form
 * shows them as placeholder text. That is what makes "leave it empty to keep
 * the default" an instruction an operator can act on rather than a rule they
 * have to be told: the field they are about to clear shows them exactly what
 * will take its place.
 *
 * A `preview` is returned too, resolved against a sample casino and code, so
 * the editor can see what {casino} and {code} become without opening a site.
 */
class SiteClaimGuideController extends Controller
{
    /** Stand-ins for the placeholders in the admin preview only. */
    private const string SAMPLE_CASINO = 'Parabet';

    private const string SAMPLE_CODE = 'WELCOME100';

    public function show(Site $site): JsonResponse
    {
        return response()->json(['data' => $this->payload($site)]);
    }

    /**
     * Save the whole set.
     *
     * A field cleared to empty is stored as NULL rather than "", so "not
     * overridden" has exactly one representation — see the Form Request. The
     * row itself is kept even when every field is null: it costs one row and
     * it preserves the site's place in the admin listing, and
     * SiteClaimGuide::valueFor() treats an all-null row and no row alike.
     */
    public function update(UpdateSiteClaimGuideRequest $request, Site $site): JsonResponse
    {
        $guide = $site->claimGuide()->firstOrNew([]);
        $guide->fill($request->validated());
        $guide->site_id = $site->id;
        // Always save, even when nothing changed: the observer's cache flush is
        // what an operator is asking for when they press Save after an edit
        // they made somewhere else, and a silent no-op would look like a fault.
        $guide->save();

        return response()->json(['data' => $this->payload($site->refresh())]);
    }

    /**
     * Clear every override and go back to the shipped wording.
     *
     * Deletes the row rather than nulling its columns. Both render the same
     * page, but an absent row is the state a site that has never been edited is
     * in, and leaving an all-null row behind would make "never touched" and
     * "reset" look different in the database for no reason.
     */
    public function destroy(Site $site): JsonResponse
    {
        $site->claimGuide()->delete();

        return response()->json(['data' => $this->payload($site->refresh())]);
    }

    /**
     * @return array{
     *     fields: array<string, string|null>,
     *     defaults: array<string, string>,
     *     preview: array{with_code: array<string, mixed>, without_code: array<string, mixed>},
     * }
     */
    private function payload(Site $site): array
    {
        $guide = $site->claimGuideOrDefault();

        $fields = [];

        foreach (array_keys(SiteClaimGuide::DEFAULTS) as $column) {
            // The OVERRIDE, not the resolved value: the form must bind to what
            // this site actually stored, or an operator opening it would see
            // the defaults filled in as if they had typed them, and saving
            // would silently turn every default into an override.
            $value = $guide->getAttribute($column);
            $fields[$column] = $value === null ? null : (string) $value;
        }

        return [
            'fields'   => $fields,
            'defaults' => SiteClaimGuide::DEFAULTS,
            'preview'  => [
                'without_code' => $guide->resolve(self::SAMPLE_CASINO, null),
                'with_code'    => $guide->resolve(self::SAMPLE_CASINO, self::SAMPLE_CODE),
            ],
        ];
    }
}
