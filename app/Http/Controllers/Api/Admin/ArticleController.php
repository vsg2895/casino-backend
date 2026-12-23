<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BulkArticleIdsRequest;
use App\Http\Requests\Admin\StoreArticleRequest;
use App\Http\Requests\Admin\UpdateArticleRequest;
use App\Http\Resources\ArticleResource;
use App\Jobs\RevalidateNextJsSites;
use App\Models\Article;
use App\Models\Site;
use App\Services\News\NewsRemovalService;
use App\Support\SiteCache;
use App\Support\SchemaGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Guides for one site.
 *
 * Nested under the site because an article belongs to exactly one domain — the
 * only content type in this application for which that is true.
 *
 * The admin listing shows DRAFTS as well as published articles; the public one
 * cannot. That asymmetry is the point of having a draft state at all.
 */
class ArticleController extends Controller
{
    /** Rows per page in the admin listing. */
    private const int PER_PAGE = 15;

    /** @var list<string> The columns a listing row needs — never the body. */
    private const array LIST_COLUMNS = [
        'id', 'site_id', 'title', 'slug', 'excerpt', 'read_minutes', 'hero_image_path',
        'published_at', 'active', 'featured', 'to_be_most_popular', 'noindex', 'type',
        'source_name', 'source_url', 'updated_at',
    ];

    /**
     * PAGINATED, because this list grows on its own.
     *
     * News is ingested from feeds on a schedule, so the table gains rows
     * whether or not anybody is editing. Unpaginated it was already 120 rows
     * and 111 KB for one site, and at the collector's rate that becomes
     * megabytes within a year — a page nobody can open to fix the problem.
     *
     * `published_count` is in the meta rather than counted in the browser
     * because the browser now only ever sees one page. The banner above the
     * table reports how many entries are LIVE, and the guides section's
     * three-article threshold is read from the same number; counting the
     * current page would make both wrong the moment a second page existed.
     */
    public function index(Request $request, Site $site): JsonResponse
    {
        $filters = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            ...$this->rewriteFilterRules(),
        ]);

        $type = $this->type($request);

        // The section's counters stay over the WHOLE section; only the rows
        // (and their paginator, via count()) are narrowed by the filter.
        $base = fn () => $this->listed($site, $type);
        $rows = fn () => $this->listed($site, $type, $filters['rewrite'] ?? null);

        // The order the public section renders in, so the list an editor reads
        // is the page a visitor reads. Both sections are chronological now —
        // see Article::scopeInListingOrder().
        //
        // simplePaginate: no COUNT of the whole section here — the screen's
        // total comes from count() below.
        $articles = $rows()
            ->inListingOrder()
            ->simplePaginate($filters['per_page'] ?? self::PER_PAGE, [
                ...self::LIST_COLUMNS,
                // Scraped and not yet rewritten: title and excerpt are still the
                // SOURCE's words. Computed in SQL so the listing still never
                // ships the body just to answer a yes/no question.
                DB::raw('(source_ref IS NOT NULL AND body IS NULL) AS awaiting_rewrite'),
                ...$this->rewriteColumns(),
            ]);

        return response()->json([
            'data' => ArticleResource::collection($articles->items())->resolve(),
            'meta' => [
                'current_page' => $articles->currentPage(),
                'per_page'     => (int) $articles->perPage(),
                'has_more'     => $articles->hasMorePages(),
                // Both conditions, matching Article::scopeVisible() — the same
                // rule the public API applies, so the banner cannot claim an
                // entry is live that a visitor cannot reach.
                'published_count' => $base()->visible()->count(),
                /*
                 * The two curated rails, counted the way a visitor would count
                 * them: VISIBLE and flagged, not merely flagged.
                 *
                 * A draft with "most popular" ticked is on no rail, and a
                 * number that included it would send an editor looking for a
                 * post the site is not showing — the same trap `published_count`
                 * exists to close. Composed from the model's own scopes rather
                 * than from re-stated WHERE clauses, so the admin and the public
                 * query cannot drift apart.
                 *
                 * Four indexed COUNTs on a screen an editor opens by hand; the
                 * listing itself is the expensive query here, not these.
                 */
                'most_popular_count' => $base()->visible()->toBeMostPopular()->count(),
                // `featured` IS the home-page strip — see Article::scopeFeatured().
                'featured_count'     => $base()->visible()->featured()->count(),
            ],
        ]);
    }

    /**
     * Every entry of this site's section, as a dedicated COUNT. Sizes the
     * paginator, so it takes the same `rewrite` filter as the listing.
     */
    public function count(Request $request, Site $site): JsonResponse
    {
        $filters = $request->validate($this->rewriteFilterRules());

        return response()->json([
            'total' => $this->listed($site, $this->type($request), $filters['rewrite'] ?? null)->count(),
        ]);
    }

    /** @return array<string, list<mixed>> */
    private function rewriteFilterRules(): array
    {
        return ['rewrite' => ['nullable', 'string', Rule::in(Article::REWRITE_FILTERS)]];
    }

    /**
     * Where each row stands with `news:rewrite`, for the line under its title.
     *
     * `rewrite_state` is computed in SQL from the same predicates as
     * Article::scopeRewriteState(), so a row's label and the filter it appears
     * under cannot disagree. Before the 2026_12_04 migration there is no
     * attempt history: a waiting draft reads as never tried.
     *
     * @return list<\Illuminate\Contracts\Database\Query\Expression|string>
     */
    private function rewriteColumns(): array
    {
        if (! SchemaGuard::hasColumn('articles', 'rewrite_attempts')) {
            return [DB::raw(sprintf(
                "(CASE WHEN source_ref IS NULL THEN '%s' WHEN body IS NOT NULL THEN '%s' ELSE '%s' END) AS rewrite_state",
                Article::REWRITE_NOT_APPLICABLE,
                Article::REWRITE_REWRITTEN,
                Article::REWRITE_NOT_ATTEMPTED,
            ))];
        }

        return [
            'rewrite_attempts', 'rewrite_attempted_at', 'rewrite_result', 'rewrite_error',
            DB::raw(sprintf(
                "(CASE WHEN source_ref IS NULL THEN '%s' WHEN body IS NOT NULL THEN '%s' WHEN rewrite_attempts > 0 THEN '%s' ELSE '%s' END) AS rewrite_state",
                Article::REWRITE_NOT_APPLICABLE,
                Article::REWRITE_REWRITTEN,
                Article::REWRITE_ATTEMPT_FAILED,
                Article::REWRITE_NOT_ATTEMPTED,
            )),
        ];
    }

    /**
     * The section's rows, and nothing else. Shared by the listing, its
     * counters and count(), so the paginator and the rows can never disagree.
     *
     * @return Builder<Article>
     */
    private function listed(Site $site, string $type, ?string $rewrite = null): Builder
    {
        return Article::query()
            ->where('site_id', $site->id)
            ->ofType($type)
            ->when($rewrite !== null, fn (Builder $q) => $q->rewriteState($rewrite));
    }

    public function show(Request $request, Site $site, Article $article): JsonResponse
    {
        $this->assertBelongsTo($site, $article, $this->type($request));

        return response()->json(['data' => (new ArticleResource($article))->resolve()]);
    }

    public function store(StoreArticleRequest $request, Site $site): JsonResponse
    {
        // `type` is taken from the request's ?type=, NOT from the payload: which
        // section a post belongs to is decided by the screen it was created on,
        // and accepting it from the body would let a malformed request file a
        // guide into the news feed.
        $article = Article::create([
            ...SchemaGuard::onlyExistingColumns('articles', $request->validated()),
            'site_id' => $site->id,
            'type'    => $this->type($request),
        ]);

        $this->refresh($site, $article);

        return (new ArticleResource($article))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateArticleRequest $request, Site $site, Article $article): JsonResponse
    {
        $this->assertBelongsTo($site, $article, $this->type($request));

        $validated = $request->validated();

        // The slug is in the public URL. Changing it on a PUBLISHED article
        // breaks whatever ranked there, so it is ignored once live — renaming is
        // a new slug plus a redirect, which the Redirects screen exists for.
        if ($article->published_at !== null) {
            unset($validated['slug']);
        }

        $article->update(SchemaGuard::onlyExistingColumns('articles', $validated));

        $this->refresh($site, $article);

        return response()->json(['data' => (new ArticleResource($article))->resolve()]);
    }

    public function destroy(Request $request, Site $site, Article $article, NewsRemovalService $removal): JsonResponse
    {
        $this->assertBelongsTo($site, $article, $this->type($request));

        // KEEP FOREVER refuses the delete OUT LOUD. The removal service would
        // skip the post and report nothing deleted, and answering that with 204
        // would tell the screen the post is gone while it is still on the site;
        // the editor would find out from the listing. 422 puts the reason where
        // the dialog can show it, and names the toggle that undoes it.
        if ($article->isKeptForever()) {
            throw ValidationException::withMessages([
                'keep_forever' => 'This post is marked "Keep forever". Turn that off first if you really want to delete it — news deletion is permanent and its URL will answer 410 Gone.',
            ]);
        }

        // A news post goes through the removal service: it also unwraps the
        // links other articles hold to it and refreshes the site, so the
        // deleted URL leaves every page and sitemap at once (and answers 410).
        if ($article->isNews()) {
            $removal->remove($site, [$article]);

            return response()->json(null, Response::HTTP_NO_CONTENT);
        }

        $article->delete();
        $this->refresh($site, $article);

        return response()->json(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Delete many posts in one request.
     *
     * ── Why this is not a loop over destroy() on the client ────────────────
     *
     * NewsRemovalService::remove() already takes a LIST, and what it does
     * around the deletes is the reason it must: it unwraps the links other
     * articles hold to the removed slugs and revalidates the site ONCE, after
     * the whole batch. Fifty single deletes would do that fifty times — fifty
     * cache flushes and fifty revalidation jobs for one editorial action — and
     * would leave the site briefly inconsistent between them.
     *
     * ── KEEP FOREVER is SKIPPED here, not refused ──────────────────────────
     *
     * This is a deliberate difference from destroy(), which answers 422. There
     * the editor picked ONE post and the only useful answer is why that post
     * will not go. Here they selected fifty, and failing the whole batch over
     * one pinned post would make them hunt for it and try again — so the batch
     * proceeds and the response says exactly how many were kept and why. The
     * service refuses them independently, so this cannot delete one by
     * accident; the count is reported, never assumed.
     *
     * Ids that are not this site's, or not this type, are silently absent
     * rather than a 404: the caller learns the count it affected and nothing
     * about what exists elsewhere.
     */
    public function bulkDestroy(BulkArticleIdsRequest $request, Site $site, NewsRemovalService $removal): JsonResponse
    {
        $type = $this->type($request);
        $ids = $request->ids();

        $articles = Article::query()
            ->where('site_id', $site->id)
            ->where('type', $type)
            ->whereIn('id', $ids)
            ->get();

        $requested = count($ids);
        $kept = $articles->filter(static fn (Article $a): bool => $a->isKeptForever());

        if ($type === Article::TYPE_NEWS) {
            // The service filters keep_forever again and returns only what it
            // actually removed, so `deleted` is measured, not predicted.
            $deleted = count($removal->remove($site, $articles->all()));
        } else {
            // isKeptForever() is false for a guide, so this rejects nothing
            // here. It stays because the flag is read off the row rather than
            // assumed from the type: if guides ever gain it, this path already
            // honours it instead of quietly deleting pinned ones.
            $deletable = $articles->reject(static fn (Article $a): bool => $a->isKeptForever());

            foreach ($deletable as $article) {
                $article->delete();
            }

            /*
             * ONE flush and ONE revalidation for the whole batch, as the news
             * path does — not refresh() per article, which would flush the
             * site cache and queue a job per guide.
             *
             * The listing tag is shared, but each removed guide still needs
             * its OWN item tag or its page keeps serving from the edge after
             * the row is gone, so the tags are collected and dispatched
             * together.
             */
            if ($deletable->isNotEmpty()) {
                SiteCache::flushSite($site->id);

                $tags = ['articles', ...$deletable->map(
                    static fn (Article $a): string => 'article:' . $a->slug,
                )->all()];

                RevalidateNextJsSites::dispatch($tags, [$site->id]);
            }

            $deleted = $deletable->count();
        }

        // Flat, like the other bulk-delete endpoints, so `deleted` is where
        // every existing caller already looks for it.
        return response()->json([
            'requested'    => $requested,
            'deleted'      => $deleted,
            'kept_forever' => $kept->count(),
            // Asked for but not this site's, or not this type. A number only:
            // the caller learns what it affected, nothing about what exists
            // elsewhere.
            'not_found'    => max(0, $requested - $articles->count()),
        ]);
    }

    /**
     * Which kind of article this request is about.
     *
     * Defaults to guides, so every caller that predates news — including the
     * existing guides screen — keeps working untouched. An unrecognised value is
     * a 404 rather than a silent fallback: answering a request for ?type=blog
     * with the guides list would be a lie about what it returned.
     */
    private function type(Request $request): string
    {
        $type = (string) $request->query('type', Article::TYPE_GUIDE);

        abort_unless(in_array($type, Article::TYPES, true), Response::HTTP_NOT_FOUND);

        return $type;
    }

    /**
     * The article must belong to this site AND to the section being edited.
     *
     * Without the type check, the ids are shared across both feeds, so a news id
     * pasted into the guides screen's URL would edit — or delete — a news post
     * from a screen that never showed it.
     */
    private function assertBelongsTo(Site $site, Article $article, string $type): void
    {
        abort_if($article->site_id !== $site->id, Response::HTTP_NOT_FOUND);
        abort_if($article->type !== $type, Response::HTTP_NOT_FOUND);
    }

    /**
     * One site only — guides are never shared, so there is no fan-out.
     *
     * Both tags are sent: the listing changes whenever any article does, and the
     * detail page changes for this one.
     */
    private function refresh(Site $site, Article $article): void
    {
        SiteCache::flushSite($site->id);

        // Section-specific tags: editing a news post must not expire the guides
        // listing, and vice versa.
        $listTag = $article->isNews() ? 'news' : 'articles';
        $itemTag = ($article->isNews() ? 'news:' : 'article:') . $article->slug;

        RevalidateNextJsSites::dispatch([$listTag, $itemTag], [$site->id]);
    }
}
