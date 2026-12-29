<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Support\Countries;
use App\Support\DeviceProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkNewsletterIdsRequest;
use App\Http\Requests\Admin\ImportNewslettersRequest;
use App\Http\Requests\Admin\StoreNewsletterRequest;
use App\Http\Resources\NewsletterResource;
use App\Jobs\ImportNewslettersJob;
use App\Models\Newsletter;
use App\Models\NewsletterImport;
use App\Support\CsvExport;
use App\Support\EagerCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class NewsletterController extends Controller
{
    /** Page size bounds for the admin listing. */
    private const int DEFAULT_PER_PAGE = 50;
    private const int MAX_PER_PAGE = 200;

    public function index(Request $request): AnonymousResourceCollection
    {
        $trashed = $request->boolean('trashed');

        // Driven by the table's rows-per-page control, clamped so a crafted
        // request cannot ask for a 50k-row page.
        $perPage = min(
            max($request->integer('per_page') ?: self::DEFAULT_PER_PAGE, 1),
            self::MAX_PER_PAGE,
        );

        $query = $this->filtered($request)
            /*
             * `specialOffer` and `signupFreeSpinsType` carry only a title and a
             * name each, so the list can print which offer a subscriber came
             * from and which spins they were promised without a request per row.
             *
             * Two columns each, not the whole row: at 50k subscribers per site
             * these are the eager loads most likely to become expensive, and
             * nothing on the screen reads anything else off either relation.
             */
            ->with([
                'site',
                'specialOffer:id,title',
                'signupFreeSpinsType:id,name',
            ])
            ->when($trashed, fn ($q) => $q->orderByDesc('deleted_at'), fn ($q) => $q->latest())
            // Tiebreaker, and not optional: a bulk import writes hundreds of rows
            // with an identical created_at, and MySQL does not guarantee a stable
            // order among ties. Without this, paging through an imported list
            // repeats some rows and skips others.
            ->orderByDesc('id');

        return NewsletterResource::collection($query->simplePaginate($perPage));
    }

    /**
     * Total matching the current filters, as a dedicated COUNT.
     *
     * Built from {@see filtered()} — the same site / trash conditions the
     * listing uses — with no eager load, no ordering and no column selection.
     * At 50k+ subscribers per site the `with('site')` alone would cost a second
     * query for nothing, since the total does not depend on it.
     */
    public function count(Request $request): JsonResponse
    {
        return response()->json(['total' => $this->filtered($request)->count()]);
    }

    /**
     * The filter conditions, and nothing else. THE single definition of "which
     * subscribers is the admin looking at", shared by the listing and the count
     * so the two can never disagree.
     *
     * @return Builder<Newsletter>
     */
    private function filtered(Request $request): Builder
    {
        $siteId = $request->integer('site_id') ?: null;
        $verified = $this->verifiedFilter($request);
        $search = $this->searchTerm($request);

        return Newsletter::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->when($request->boolean('trashed'), fn ($q) => $q->onlyTrashed())
            ->when($verified !== null, fn ($q) => $q->where('verified', $verified))
            // ESCAPE is spelled out rather than left to the driver's default:
            // MySQL treats `\` as the escape character on its own, SQLite (the
            // test database) does not, so without this an escaped `_` matches
            // nothing there and the protection would go untested.
            ->when($search !== null, fn ($q) => $q->whereRaw('email LIKE ? ESCAPE ?', [$search, '\\']))
            ->when($request->boolean('country_mismatch'), $this->countryMismatch(...))
            ->when($this->deviceFilter($request) !== null, fn (Builder $q) => $this->applyDevice($q, (string) $this->deviceFilter($request)))
            ->when($request->boolean('unique_emails'), fn (Builder $q) => $this->oneRowPerAddress($q, $request->boolean('trashed')));
    }

    /**
     * WHERE THE TWO COUNTRIES DISAGREE.
     *
     * `country_code` is GEOLOCATED from the signup address; the subscriber
     * never saw it. `declared_country_code` is what they CHOSE on the form.
     * They are two different kinds of fact, which is why the screen shows them
     * as two columns — and the row worth looking at is the one where they do
     * not match: somebody on a VPN, somebody travelling, or somebody telling
     * the form what they think it wants to hear. That is the row a campaign
     * targeted by country will get wrong.
     *
     * BOTH MUST BE PRESENT. A missing declaration is not a disagreement — the
     * field is optional and most rows leave it empty — so a null on either
     * side is excluded rather than counted as a mismatch, which would return
     * almost the whole list and say nothing.
     *
     * Compared UPPERCASED: the two are written by different paths (one by the
     * IP provider, one by the site's picker) and a case difference is not a
     * difference of country.
     */
    private function countryMismatch(Builder $query): Builder
    {
        return $query
            ->whereNotNull('country_code')
            ->whereNotNull('declared_country_code')
            ->whereRaw('UPPER(country_code) <> UPPER(declared_country_code)');
    }

    /**
     * `?device=` — `mobile`, `desktop`, `tablet` or `unknown`.
     *
     * Read from `signup_device->type`, the block the signup form posts and
     * `App\Support\DeviceProfile` normalises to exactly those three words.
     * Anything else is ignored rather than matched, so a stray query string
     * leaves the list showing everything instead of nothing.
     */
    private function deviceFilter(Request $request): ?string
    {
        $value = strtolower(trim((string) $request->query('device', '')));

        return in_array($value, ['mobile', 'desktop', 'tablet', 'unknown'], true) ? $value : null;
    }

    /**
     * `unknown` is BOTH shapes of "we do not know": no device block at all
     * (a subscriber from before this was collected, or one with JavaScript
     * off) and a block whose type the browser never told us. Treating those
     * as two different buckets would split one answer in half.
     */
    private function applyDevice(Builder $query, string $device): Builder
    {
        if ($device !== 'unknown') {
            return $query->where('signup_device->type', $device);
        }

        return $query->where(static function (Builder $q): void {
            $q->whereNull('signup_device')->orWhereNull('signup_device->type');
        });
    }

    /**
     * ONE ROW PER ADDRESS, across every website.
     *
     * The list is per SITE — the unique key is (site_id, email) — so one
     * person who subscribed on three of the network's domains is three rows,
     * and the "Total" above the table counts them three times. With
     * `?unique_emails=1` the table answers the other question: how many
     * different PEOPLE are on the list.
     *
     * ── WHICH OF THE DUPLICATES SURVIVES ───────────────────────────────────
     *
     * The VERIFIED one, and the earliest among equals. That ordering is not
     * arbitrary: a verified row is the one that can actually be mailed, and
     * showing the pending copy of an address that is confirmed elsewhere would
     * make the Verified column lie about that person. Among rows of the same
     * standing the first subscription wins, so the answer is stable between
     * two runs over unchanged data.
     *
     * Expressed as "no better row exists" rather than as a window function:
     * the suite runs on SQLite and production on MySQL, and NOT EXISTS means
     * the same thing on both. `LOWER()` on each side because an address is not
     * case-sensitive, even though nothing currently stores a capital one.
     *
     * The subquery matches the outer query's soft-delete state, or the Trash
     * view would deduplicate against rows it is not showing.
     */
    private function oneRowPerAddress(Builder $query, bool $trashed): Builder
    {
        $deleted = $trashed ? 'IS NOT NULL' : 'IS NULL';

        return $query->whereRaw(
            'NOT EXISTS ('
            . ' SELECT 1 FROM newsletters AS better'
            . ' WHERE better.deleted_at ' . $deleted
            . '   AND LOWER(better.email) = LOWER(newsletters.email)'
            . '   AND ('
            . '        (better.verified = 1 AND newsletters.verified = 0)'
            . '     OR (better.verified = newsletters.verified AND better.id < newsletters.id)'
            . '   )'
            . ')',
        );
    }

    /**
     * The `?search=` term as a ready-made LIKE pattern, or null for "no search".
     *
     * PREFIX by default, CONTAINS when the term starts with `@`. The split is
     * about what an index can actually do, and it lines up with how the two
     * searches are used:
     *
     *   kate            → `kate%`      — an address someone is looking up, or
     *                                    pasted whole. Served as a range scan
     *                                    on (site_id, email), or on the email
     *                                    index when no site is chosen.
     *   @gmail.com      → `%@gmail.com%` — everyone at a domain. No index can
     *                                    serve a leading wildcard, so this one
     *                                    scans; it is opt-in by typing the `@`
     *                                    rather than the cost of every keystroke.
     *
     * The term is escaped before it becomes a pattern: an address can legally
     * contain `_`, and a subscriber typing `a_b@x.com` must not get every
     * `aXb@x.com` back. `%` and `\` are escaped for the same reason.
     *
     * Length-capped because this reaches a query from a text input.
     */
    private function searchTerm(Request $request): ?string
    {
        $term = trim((string) $request->query('search', ''));

        if ($term === '') {
            return null;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_substr($term, 0, 190));

        return str_starts_with($term, '@') ? '%' . $escaped . '%' : $escaped . '%';
    }

    /**
     * The ?verified filter as a tri-state: true, false, or null for "all".
     *
     * `$request->boolean()` is unusable here — it returns false both for
     * "verified=0" and for an absent parameter, which would silently turn "show
     * everyone" into "show only unverified". Presence has to be checked before
     * the value is interpreted.
     */
    private function verifiedFilter(Request $request): ?bool
    {
        $value = $request->query('verified');

        if ($value === null || $value === '') {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function store(StoreNewsletterRequest $request): NewsletterResource
    {
        // Trashed rows MUST be included. The (site_id, email) unique index does
        // not carry `deleted_at`, so a soft-deleted subscriber still occupies the
        // slot: without withTrashed() the lookup misses it, the INSERT hits the
        // unique key and the admin gets a 500 instead of the row back. Same rule
        // the public subscribe path and the spreadsheet import already follow —
        // re-adding a removed address restores it rather than duplicating it.
        $newsletter = Newsletter::withTrashed()->firstOrCreate([
            'site_id' => $request->integer('site_id'),
            'email'   => $request->validated('email'),
        ]);

        if ($newsletter->trashed()) {
            $newsletter->restore();
        }

        return new NewsletterResource($newsletter->load('site'));
    }

    /**
     * Queue a bulk import of subscribers from an uploaded .xlsx / .csv with an
     * "Email" column. Existing (or previously-unsubscribed) addresses are
     * kept/restored, not duplicated. Imported contacts are added silently — no
     * welcome email is sent (this is a list import, not a public subscription).
     *
     * The request only STAGES the file and returns; parsing and writing happen
     * in {@see ImportNewslettersJob} on the high-priority queue. A large list
     * must never be processed inside an HTTP request, where it would burn a
     * php-fpm worker and eventually hit max_execution_time.
     *
     * Responds 202 with the import record; poll {@see importStatus()} for
     * progress and the final counts.
     */
    public function import(ImportNewslettersRequest $request): JsonResponse
    {
        $file = $request->file('file');

        $import = NewsletterImport::create([
            'site_id'  => $request->integer('site_id'),
            'user_id'  => $request->user()?->id,
            'filename' => $file->getClientOriginalName(),
            // Staged on the local disk; the job reads it and deletes it. The
            // worker must therefore share this filesystem with the web process.
            'path'     => $file->store('newsletter-imports', 'local'),
            // Admin's choice: import as already-verified, or (default) unverified.
            'verified' => $request->boolean('verified'),
            'status'   => NewsletterImport::STATUS_QUEUED,
        ]);

        ImportNewslettersJob::dispatch($import->id);

        // Under a synchronous queue the job has already run by now, so report
        // whatever state it reached rather than a stale "queued".
        return $this->importPayload($import->refresh(), Response::HTTP_ACCEPTED);
    }

    /** Progress + outcome of a queued import, polled by the admin panel. */
    public function importStatus(NewsletterImport $import): JsonResponse
    {
        return $this->importPayload($import);
    }

    /** The flat import payload both endpoints answer with. */
    private function importPayload(NewsletterImport $import, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json([
            'import_id' => $import->id,
            'status'    => $import->status,
            'finished'  => $import->isFinished(),
            'imported'  => $import->imported,
            'skipped'   => $import->skipped,
            'total'     => $import->total,
            'error'     => $import->error,
            'message'   => $import->summary(),
        ], $status);
    }

    /** Shared by every date column in the export, so they cannot drift apart. */
    private const string EXPORT_DATE_FORMAT = 'd/m/Y, g:i A';

    public function export(Request $request): StreamedResponse
    {
        $siteId = $request->integer('site_id') ?: null;

        /*
         * One file spanning every site needs a column saying WHICH — the same
         * reason the admin list grows a Website column when its scope widens.
         * (site_id, email) is the unique key, so the same address can sit on
         * several sites, and without this those rows read as duplicates.
         *
         * Conditional rather than always present: scoped to one site the
         * column would repeat a single value on every line, and the per-site
         * export is the one people already have spreadsheets built around.
         *
         * EagerCursor, not cursor(): plain cursor() silently drops with(),
         * which would mean one `sites` query per exported row.
         */
        $withSite = $siteId === null;

        $query = Newsletter::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->when($withSite, fn ($q) => $q->with('site'))
            // Always eager-loaded, unlike the site above: the three signup-source
            // columns are on every export, and EagerCursor is what makes with()
            // survive a cursor at all — plain cursor() drops it and would run two
            // queries per exported row.
            ->with(['specialOffer:id,title', 'signupFreeSpinsType:id,name'])
            ->latest();

        $rows = EagerCursor::of($query)
            ->map(fn (Newsletter $n) => [
                ...($withSite ? [$n->site?->name ?? ''] : []),
                $n->email,
                $n->created_at?->format(self::EXPORT_DATE_FORMAT) ?? '',
                // Empty means the subscriber never confirmed. Left blank rather
                // than filled with "no" or a dash: the column is a timestamp, and
                // a spreadsheet can sort and filter an empty cell but not a word
                // pretending to be a date.
                $n->verified_at?->format(self::EXPORT_DATE_FORMAT) ?? '',
                // Where from. `IP source` rides along for the same reason it
                // does on screen: without it a reader cannot tell a
                // subscriber's own country from one of our own hops, and a
                // spreadsheet gets forwarded to people who never saw the
                // screen's explanation of the difference.
                $n->ip_address ?? '',
                $n->ip_source ?? '',
                $n->country ?? $n->country_code ?? '',
                // What the subscriber SAID, in its own column beside what their
                // address resolved to — the same separation the screen makes,
                // and for the same reason: the pair is only useful when a
                // reader can see the two disagree. Empty is the normal case.
                Countries::name($n->declared_country_code) ?? '',
                $n->city ?? '',
                /*
                 * WHERE ON THE SITE they subscribed, and what that page
                 * promised — the three columns the whole targeting chain is
                 * built on, so a spreadsheet can answer "who came from the
                 * 100-spins offer" without a database client.
                 *
                 * The offer is named by its TITLE, not its id: a id in a
                 * spreadsheet is a riddle. It is blank when the offer has since
                 * been deleted, while the type beside it survives — that
                 * asymmetry is deliberate and is explained on the migration.
                 *
                 * The free-spin columns are a SNAPSHOT: editing the offer
                 * afterwards does not change them, so an old export and a new
                 * one agree about the same subscriber.
                 */
                $n->source_path ?? '',
                $n->specialOffer?->title ?? '',
                $n->signupFreeSpinsType?->name ?? '',
                // The device SUMMARY, not the whole profile: a spreadsheet cell
                // holding twenty keys of JSON is not something anybody reads.
                DeviceProfile::summary($n->signup_device),
            ]);

        return CsvExport::download(
            'newsletter.csv',
            [
                ...($withSite ? ['Website'] : []),
                'Email address', 'Created at', 'Verified at', 'IP address', 'IP source',
                'Country', 'Declared country', 'City',
                'Signed up from', 'Special offer', 'Free spins type', 'Device',
            ],
            $rows,
        );
    }

    /** Soft-delete a single subscriber. */
    public function destroy(Newsletter $newsletter): JsonResponse
    {
        $newsletter->delete();

        return response()->json(null, 204);
    }

    /** Soft-delete the checkbox-selected subscribers. */
    public function bulkDestroy(BulkNewsletterIdsRequest $request): JsonResponse
    {
        $deleted = Newsletter::whereIn('id', $request->ids())->delete();

        return response()->json(['deleted' => $deleted]);
    }

    /** Soft-delete every subscriber, optionally scoped to one site. */
    public function destroyAll(Request $request): JsonResponse
    {
        $siteId = $request->integer('site_id') ?: null;

        $deleted = Newsletter::query()
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->delete();

        return response()->json(['deleted' => $deleted]);
    }

    /** Restore a single soft-deleted subscriber. */
    public function restore(Newsletter $newsletter): NewsletterResource
    {
        $newsletter->restore();

        return new NewsletterResource($newsletter->load('site'));
    }

    /** Restore the checkbox-selected soft-deleted subscribers. */
    public function bulkRestore(BulkNewsletterIdsRequest $request): JsonResponse
    {
        $restored = Newsletter::onlyTrashed()->whereIn('id', $request->ids())->restore();

        return response()->json(['restored' => $restored]);
    }

    /** Permanently delete a single trashed subscriber. */
    public function forceDestroy(Newsletter $newsletter): JsonResponse
    {
        $newsletter->forceDelete();

        return response()->json(null, 204);
    }

    /** Permanently delete the checkbox-selected trashed subscribers. */
    public function bulkForceDestroy(BulkNewsletterIdsRequest $request): JsonResponse
    {
        $deleted = Newsletter::onlyTrashed()->whereIn('id', $request->ids())->forceDelete();

        return response()->json(['deleted' => $deleted]);
    }
}
