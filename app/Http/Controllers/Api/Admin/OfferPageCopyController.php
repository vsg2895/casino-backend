<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateOfferPageCopyRequest;
use App\Models\Casino;
use App\Models\OfferPageText;
use App\Models\Site;
use App\Support\OfferPageCopy;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Every editable string on a site's special-offer pages, for one scope.
 *
 * The scope is the site, optionally narrowed to one casino with `?casino=<id>`:
 *
 *   no casino  → this site's own wording, used by every casino without its own
 *   a casino   → that operator's wording on this site alone
 *
 * The response is built so the form can be HONEST about inheritance, which is
 * the whole difficulty of a two-level override:
 *
 *   `texts`     what THIS scope stored. The form binds here and nowhere else —
 *               bind it to the resolved wording and an operator opening a
 *               casino would see the site's text as if they had typed it, and
 *               the next Save would copy all of it down into the casino.
 *   `inherited` what each empty field would fall back to: the site-wide value
 *               for a casino scope, and nothing for the site scope. Shown as
 *               placeholder text.
 *   `catalogue` label, group, tokens and the CANONICAL default per key.
 *
 * THE CANONICAL DEFAULT IS A HINT, NOT A PROMISE. Each site ships its own
 * wording in its own page, and an untouched key is never published — so the
 * sentence a visitor reads today may differ from `catalogue[key].default`. The
 * admin screen says so; see OfferPageCopy.
 */
class OfferPageCopyController extends Controller
{
    public function show(Site $site): JsonResponse
    {
        return response()->json(['data' => $this->payload($site, $this->scopedCasino($site))]);
    }

    /**
     * Save one scope, partially.
     *
     * A key with a value is written; a key sent blank has its row DELETED, so
     * "not overridden" stays a single state. Keys that were not sent are left
     * alone, which is what lets the screen save one group at a time.
     *
     * In a transaction because the admin saves a whole group at once, and half
     * a group applied is wording nobody chose.
     */
    public function update(UpdateOfferPageCopyRequest $request, Site $site): JsonResponse
    {
        $casino = $this->scopedCasino($site);
        $casinoId = $casino?->getKey();

        DB::transaction(function () use ($site, $casinoId, $request): void {
            foreach ($request->texts() as $key => $value) {
                $scope = OfferPageText::query()
                    ->where('site_id', $site->getKey())
                    ->where('key', $key)
                    ->when(
                        $casinoId === null,
                        static fn ($q) => $q->whereNull('casino_id'),
                        static fn ($q) => $q->where('casino_id', $casinoId),
                    );

                if ($value === null) {
                    // Each row is fetched and deleted rather than mass-deleted,
                    // so the observer fires and the site's caches are cleared.
                    $scope->get()->each->delete();

                    continue;
                }

                $row = $scope->first() ?? new OfferPageText(['site_id' => $site->getKey(), 'casino_id' => $casinoId, 'key' => $key]);
                $row->value = $value;
                $row->save();
            }
        });

        return response()->json(['data' => $this->payload($site, $casino)]);
    }

    /** Drop every override in this scope and fall back to what it inherits. */
    public function destroy(Site $site): JsonResponse
    {
        $casino = $this->scopedCasino($site);
        $casinoId = $casino?->getKey();

        OfferPageText::query()
            ->where('site_id', $site->getKey())
            ->when(
                $casinoId === null,
                static fn ($q) => $q->whereNull('casino_id'),
                static fn ($q) => $q->where('casino_id', $casinoId),
            )
            ->get()
            ->each
            ->delete();

        return response()->json(['data' => $this->payload($site, $casino)]);
    }

    /**
     * The casino named by `?casino=`, or null for the site-wide scope.
     *
     * 404 for a casino that is not attached to this site: writing wording for
     * an operator this domain does not carry would store rows no page can ever
     * read, and silently treating it as the site scope would be worse — the
     * operator would think they were editing one casino and be editing all.
     */
    private function scopedCasino(Site $site): ?Casino
    {
        $id = request()->integer('casino');

        if ($id <= 0) {
            return null;
        }

        /** @var Casino|null $casino */
        $casino = $site->casinos()->where('casinos.id', $id)->first();

        abort_if($casino === null, 404, 'That casino is not attached to this site.');

        return $casino;
    }

    /** @return array<string, mixed> */
    private function payload(Site $site, ?Casino $casino): array
    {
        $stored = OfferPageCopy::stored($site, $casino);
        $inherited = $casino === null ? [] : OfferPageCopy::stored($site, null);

        $texts = [];

        foreach (array_keys(OfferPageCopy::CATALOGUE) as $key) {
            $texts[$key] = $stored[$key] ?? null;
        }

        return [
            'scope' => [
                'site_id'     => (int) $site->getKey(),
                'casino_id'   => $casino?->getKey() === null ? null : (int) $casino->getKey(),
                'casino_name' => $casino?->name,
            ],
            'texts'     => $texts,
            'inherited' => $inherited,
            'catalogue' => OfferPageCopy::CATALOGUE,
            // The only keys still refused at a casino scope, so the screen can
            // hide them instead of offering fields that cannot be saved. The
            // CHROME is no longer among them: a casino's header, newsletter bar
            // and footer apply on that operator's offer pages.
            //
            // `site_only_keys` is deliberately GONE rather than narrowed. An
            // admin build made before this change reads
            // `site_only_keys ?? listing_keys`, so dropping the field makes
            // that build fall back to the listing keys — which is exactly the
            // new behaviour — where narrowing it would have kept the old,
            // wider set in play on one of the two builds.
            'listing_keys'   => OfferPageCopy::LISTING_KEYS,
            // The picker's options: this site's attached casinos, plus a count
            // of how many strings each one has overridden, so an operator can
            // see at a glance which casinos have been tuned.
            'casinos'   => $this->casinoOptions($site),
        ];
    }

    /** @return list<array{id: int, name: string, overrides: int}> */
    private function casinoOptions(Site $site): array
    {
        $counts = OfferPageText::query()
            ->where('site_id', $site->getKey())
            ->whereNotNull('casino_id')
            ->selectRaw('casino_id, COUNT(*) as total')
            ->groupBy('casino_id')
            ->pluck('total', 'casino_id');

        return $site->casinos()
            ->orderBy('casinos.name')
            ->get(['casinos.id', 'casinos.name'])
            ->map(static fn (Casino $c): array => [
                'id'        => (int) $c->id,
                'name'      => (string) $c->name,
                'overrides' => (int) ($counts[$c->id] ?? 0),
            ])
            ->values()
            ->all();
    }
}
