<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Site;
use App\Services\News\NewsFeedParser;
use App\Services\News\NewsRemovalService;
use App\Services\News\NewsScrapeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * News ingestion: the collector and its boundaries. The rewriter has its own
 * suite, NewsRewriteTest.
 *
 * Every test runs against a saved fixture rather than a live feed. The suite
 * calls Http::preventStrayRequests(), so a test that reached the internet would
 * fail — which is the point: the parser's behaviour must be reproducible in
 * January when a publisher has reordered their feed.
 */
class NewsScrapeTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        // The cover generator writes to the `public` disk. Without this the
        // suite drops SVGs into storage/app/public/news on the developer's
        // machine, named after whatever is in the fixture.
        Storage::fake('public');

        $this->site = Site::factory()->create([
            'slug'         => 'winpalack',
            'name'         => 'Winpalack',
            'domain'       => 'winpalack.test',
            'news_enabled' => true,
        ]);

        config([
            'news.site_slug' => 'winpalack',
            'news.delay_seconds' => 0,
            // The fixture's items are fixed September dates, so the age limit
            // and the retention window are off here and tested on their own
            // below.
            'news.max_age_hours' => 0,
            'news.prune_older_than_days' => 0,
            'news.sources' => [[
                'key'     => 'fixture',
                'name'    => 'Fixture Feed',
                'url'     => 'https://example.test/feed/',
                'enabled' => true,
            ]],
        ]);
    }

    private function feed(): string
    {
        return file_get_contents(base_path('tests/Fixtures/news/feed.xml'));
    }

    /** robots.txt allows everything; the feed returns the fixture. */
    private function fakeFeed(?string $robots = null): void
    {
        Http::fake([
            'example.test/robots.txt' => Http::response($robots ?? "User-agent: *\nDisallow:\n"),
            'example.test/feed/'      => Http::response($this->feed(), 200, ['Content-Type' => 'application/rss+xml']),
        ]);
    }

    // ── the parser ───────────────────────────────────────────────────────────

    public function test_the_parser_takes_the_facts_and_skips_what_it_cannot_use(): void
    {
        $parsed = app(NewsFeedParser::class)->parse($this->feed(), 'fixture', 'Fixture Feed');

        // Three real items; three deliberately broken ones are refused.
        $this->assertCount(3, $parsed['items']);
        $this->assertCount(3, $parsed['skipped']);

        $first = $parsed['items'][0];
        foreach (['source_id', 'url', 'headline', 'teaser', 'published_at', 'slug'] as $field) {
            $this->assertArrayHasKey($field, $first);
            $this->assertNotEmpty($first[$field], "{$field} must be populated");
        }

        // The id is the stable WordPress post id, not a hash of the wording.
        $this->assertMatchesRegularExpression('/^\d+$/', $first['source_id']);
    }

    /**
     * THE COPYRIGHT BOUNDARY. The fixture contains the publisher's full article
     * body in <content:encoded>; nothing the parser returns may carry it.
     */
    public function test_the_parser_never_returns_the_publishers_article_body(): void
    {
        $this->assertStringContainsString('<content:encoded', $this->feed(), 'the fixture must contain a body to be a real test');

        $parsed = app(NewsFeedParser::class)->parse($this->feed(), 'fixture', 'Fixture Feed');
        $serialised = json_encode($parsed['items']);

        foreach (NewsFeedParser::EXCLUDED as $field) {
            $this->assertStringNotContainsString($field, (string) $serialised);
        }

        // A teaser is a summary; a body is not. Nothing parsed is body-length.
        foreach ($parsed['items'] as $item) {
            $this->assertLessThan(1000, mb_strlen($item['teaser']), 'a teaser this long is the article body');
        }
    }

    public function test_a_document_that_is_not_a_feed_is_reported_rather_than_read_as_empty(): void
    {
        $parsed = app(NewsFeedParser::class)->parse('<html><body>not a feed</body></html>', 'fixture', 'Fixture Feed');

        $this->assertSame([], $parsed['items']);
        // "No items" and "this stopped being a feed" must not look the same.
        $this->assertNotEmpty($parsed['skipped']);
    }

    // ── the collector ────────────────────────────────────────────────────────

    public function test_scraped_items_enter_the_existing_draft_flow(): void
    {
        $this->fakeFeed();

        app(NewsScrapeService::class)->run();

        $articles = Article::where('site_id', $this->site->id)->ofType(Article::TYPE_NEWS)->get();
        $this->assertCount(3, $articles);

        foreach ($articles as $article) {
            // Nothing is publicly visible: scopeVisible() needs active AND a date.
            $this->assertFalse($article->active, 'a scraped row must never be live');
            $this->assertFalse($article->featured);
            // The source's real date, so the feed's chronology is truthful.
            $this->assertNotNull($article->published_at);
            // No body yet — that is the "not rewritten" flag.
            $this->assertNull($article->body);

            // Provenance: which publication reported the facts, and where.
            $this->assertNotNull($article->source_ref);
            $this->assertSame('Fixture Feed', $article->source_name);
            $this->assertStringStartsWith('http', (string) $article->source_url);
            // Namespaced by source key, so two publishers reusing a post id
            // cannot collide.
            $this->assertStringStartsWith('fixture:', $article->source_ref);
            // Still carrying the source's headline and teaser as the
            // rewriter's input, so it must not be indexable even if an editor
            // publishes it early by mistake.
            $this->assertTrue($article->noindex);
            // A cover is DRAWN for every item. The source's photographs are
            // never copied — see NewsCoverGenerator.
            $this->assertNotNull($article->hero_image_path);
            $this->assertStringStartsWith('news/', $article->hero_image_path);
            Storage::disk('public')->assertExists($article->hero_image_path);
        }

        $this->assertSame(
            0,
            Article::where('site_id', $this->site->id)->ofType(Article::TYPE_NEWS)->visible()->count(),
            'nothing scraped may reach the public API before a person approves it',
        );
    }

    public function test_running_twice_creates_no_duplicates(): void
    {
        $this->fakeFeed();

        app(NewsScrapeService::class)->run();
        $first = Article::orderBy('id')->pluck('id')->all();

        app(NewsScrapeService::class)->run();

        $this->assertSame($first, Article::orderBy('id')->pluck('id')->all());
        $this->assertCount(3, $first);
    }

    /** The dedup key is the slug, so a hand-written clash must SKIP, not overwrite. */
    /**
     * The point of keying on the publisher's id rather than on wording: a
     * source that edits its own headline after publishing is the same item, and
     * the slug-based dedup this replaced would have taken it twice.
     */
    public function test_an_item_is_recognised_even_after_its_headline_changes(): void
    {
        $this->fakeFeed();
        app(NewsScrapeService::class)->run();

        $article = Article::orderBy('id')->firstOrFail();
        $article->update(['title' => 'A completely different headline', 'slug' => 'a-completely-different-headline']);

        app(NewsScrapeService::class)->run();

        $this->assertSame(3, Article::count(), 'the same source id must not be taken twice');
    }

    public function test_an_existing_article_with_the_same_slug_is_never_overwritten(): void
    {
        $this->fakeFeed();

        $parsed = app(NewsFeedParser::class)->parse($this->feed(), 'fixture', 'Fixture Feed');
        $slug = $parsed['items'][0]['slug'];

        $mine = Article::create([
            'site_id' => $this->site->id,
            'type'    => Article::TYPE_NEWS,
            'title'   => 'Written by a person',
            'slug'    => $slug,
            'body'    => '<p>Mine.</p>',
            'active'  => true,
            'published_at' => now()->subDay(),
        ]);

        app(NewsScrapeService::class)->run();

        $mine->refresh();
        $this->assertSame('Written by a person', $mine->title);
        $this->assertSame('<p>Mine.</p>', $mine->body);
        $this->assertTrue($mine->active);
        $this->assertSame(3, Article::count(), 'the clash must be skipped, not duplicated');
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->fakeFeed();

        $totals = app(NewsScrapeService::class)->run(dryRun: true);

        $this->assertSame(3, $totals['created'], 'a dry run still reports what it would do');
        $this->assertSame(0, Article::count());
    }

    public function test_a_source_that_disallows_us_in_robots_is_not_fetched(): void
    {
        $this->fakeFeed("User-agent: *\nDisallow: /feed/\n");

        $totals = app(NewsScrapeService::class)->run();

        $this->assertSame(0, $totals['created']);
        $this->assertSame(1, $totals['failed']);
        $this->assertSame(0, Article::count());
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/feed/'));
    }

    public function test_a_directive_aimed_at_another_crawler_does_not_stop_us(): void
    {
        // We are not Googlebot, so its rules say nothing about us.
        $this->fakeFeed("User-agent: Googlebot\nDisallow: /feed/\n\nUser-agent: *\nDisallow: /private\n");

        $this->assertSame(3, app(NewsScrapeService::class)->run()['created']);
    }

    public function test_a_failing_feed_does_not_throw(): void
    {
        Http::fake([
            'example.test/robots.txt' => Http::response("User-agent: *\nDisallow:\n"),
            'example.test/feed/'      => Http::response('', 503),
        ]);

        $totals = app(NewsScrapeService::class)->run();

        $this->assertSame(0, $totals['created']);
        $this->assertSame(1, $totals['failed']);
    }

    // ── covers ───────────────────────────────────────────────────────────────

    /**
     * The feeds carry photographs and they are deliberately not used: a news
     * photograph is a separately owned work, unlike the facts this pipeline is
     * built on. Nothing a cover contains may come from the source.
     */
    public function test_a_cover_is_drawn_rather_than_taken_from_the_source(): void
    {
        $this->fakeFeed();

        app(NewsScrapeService::class)->run();

        foreach (Article::all() as $article) {
            $svg = Storage::disk('public')->get($article->hero_image_path);

            $this->assertStringContainsString('<svg', $svg);

            // No remote reference of any kind — not the source's CDN, not
            // anyone's. A drawn cover has no network dependency at all.
            //
            // The one permitted http occurrence is the SVG namespace
            // declaration, which is an identifier rather than something a
            // renderer fetches, so it is removed before the check.
            $withoutNamespace = str_replace('http://www.w3.org/2000/svg', '', $svg);
            $this->assertStringNotContainsString('http', $withoutNamespace);
            $this->assertStringNotContainsString('<image', $svg);
            $this->assertStringNotContainsString('href', $svg);
            $this->assertStringNotContainsString('src=', $svg);
        }
    }

    public function test_the_mark_follows_the_story_and_the_colour_follows_the_slug(): void
    {
        $covers = app(\App\Services\News\NewsCoverGenerator::class);

        $licensing = $this->svgFor($covers, 'a', 'Regulator renews eight operator licences');
        $payments  = $this->svgFor($covers, 'b', 'Operator adds new withdrawal and deposit methods');
        $care      = $this->svgFor($covers, 'c', 'Self-exclusion scheme expands across brands');
        $general   = $this->svgFor($covers, 'd', 'New slot launches this week');

        // Four topics, four distinct marks — the feed is legible at a glance.
        $this->assertCount(4, array_unique([$licensing, $payments, $care, $general]));

        // Same slug, same cover: a re-run overwrites one file rather than
        // accumulating orphans.
        $this->assertSame($licensing, $this->svgFor($covers, 'a', 'Regulator renews eight operator licences'));

        // Different slugs on the same topic still differ, so a page of
        // licensing stories is not twenty identical cards.
        $this->assertNotSame(
            $this->svgFor($covers, 'e', 'Regulator fines an operator'),
            $this->svgFor($covers, 'f', 'Regulator fines another operator'),
        );
    }

    // ── the rolling window ───────────────────────────────────────────────────

    public function test_only_the_last_days_items_are_taken(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.max_age_hours' => 24]);
        $this->fakeFeed();

        app(NewsScrapeService::class)->run();

        $dates = Article::pluck('published_at');
        $this->assertNotEmpty($dates);
        $this->assertLessThan(3, $dates->count(), 'the fixture carries older items too');
        foreach ($dates as $date) {
            $this->assertTrue($date->greaterThanOrEqualTo(now()->subDay()));
        }
    }

    private function oldNews(string $slug, string $publishedAt, string $createdAt = '2026-09-01 00:00:00'): Article
    {
        Storage::disk('public')->put("news/{$slug}.svg", '<svg/>');
        $article = Article::create([
            'site_id' => $this->site->id, 'type' => Article::TYPE_NEWS, 'title' => $slug, 'slug' => $slug,
            'body' => 'Body', 'active' => true, 'published_at' => $publishedAt,
            'hero_image_path' => "news/{$slug}.svg", 'source_ref' => "old:{$slug}",
        ]);
        $article->forceFill(['created_at' => $createdAt])->save();

        return $article;
    }

    /**
     * THE WINDOW IS AN AGE, NOT A DAY'S WALK. Until 2026-12-07 a run deleted
     * the site's oldest calendar day and stopped, so a site with two months of
     * news needed two months of runs to reach a three-day window. Every day
     * past the cutoff now goes in the same run — which is what this asserts
     * with two separate doomed days, and what the old rule could not do.
     */
    public function test_a_run_that_brings_in_news_deletes_everything_past_the_window(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.prune_older_than_days' => 3]);
        // Past the cutoff, which is midnight on 2026-09-20.
        $this->oldNews('sep11-a', '2026-09-11 08:00:00');
        $this->oldNews('sep11-b', '2026-09-11 22:00:00');
        $this->oldNews('sep12', '2026-09-12 09:00:00');
        $this->oldNews('sep19', '2026-09-19 23:59:00');
        // Three days back: inside the window, and the boundary case.
        $this->oldNews('sep20', '2026-09-20 00:30:00');
        $this->fakeFeed();

        $totals = app(NewsScrapeService::class)->run();

        $this->assertSame(4, $totals['pruned']);

        foreach (['sep11-a', 'sep11-b', 'sep12', 'sep19'] as $slug) {
            $this->assertNull(Article::where('slug', $slug)->first(), $slug . ' is past the window');
            Storage::disk('public')->assertMissing("news/{$slug}.svg");
        }

        // The window's own day survives with its cover, and so does everything
        // this run brought in.
        $this->assertNotNull(Article::where('slug', 'sep20')->first());
        Storage::disk('public')->assertExists('news/sep20.svg');
        $this->assertSame(1 + 3, Article::count());
    }

    /**
     * KEEP FOREVER is the editor's veto on the window.
     *
     * The window cannot tell a post that took a rewrite, a reviewer and a
     * hand-picked cover from a filler item nobody touched, and the deletion is
     * permanent — the row, the cover and a 410 on its URL. So a pinned post
     * stays whatever its date is, while its unpinned neighbour from the very
     * same day goes: the flag, not the day, is what decides.
     */
    public function test_a_post_marked_keep_forever_survives_the_window(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.prune_older_than_days' => 3]);
        $pinned = $this->oldNews('sep11-pinned', '2026-09-11 08:00:00');
        $pinned->forceFill(['keep_forever' => true])->save();
        // Same day, not pinned — the control.
        $this->oldNews('sep11-doomed', '2026-09-11 09:00:00');
        $this->fakeFeed();

        $totals = app(NewsScrapeService::class)->run();

        $this->assertSame(1, $totals['pruned'], 'only the unpinned post goes');
        $this->assertNull(Article::where('slug', 'sep11-doomed')->first());

        // Row, cover and URL all still there: no tombstone was written for it,
        // so nothing answers 410 for a post that is still on the site.
        $this->assertNotNull(Article::where('slug', 'sep11-pinned')->first());
        Storage::disk('public')->assertExists('news/sep11-pinned.svg');
        $this->assertDatabaseMissing('deleted_news_slugs', ['slug' => 'sep11-pinned']);
    }

    /** Pinned means pinned for every path, including a delete asked for by name. */
    public function test_a_post_marked_keep_forever_cannot_be_deleted_at_all(): void
    {
        $pinned = $this->oldNews('pinned', '2026-09-11 08:00:00');
        $pinned->forceFill(['keep_forever' => true])->save();

        $removed = app(NewsRemovalService::class)->remove($this->site, [$pinned->fresh()]);

        $this->assertSame([], $removed);
        $this->assertNotNull(Article::where('slug', 'pinned')->first());

        // The model itself refuses, so a path that skips the service cannot
        // empty it off the site either — soft delete and force delete alike.
        $this->assertFalse($pinned->fresh()->delete());
        $this->assertFalse($pinned->fresh()->forceDelete());
        $this->assertNotNull(Article::where('slug', 'pinned')->first());
    }

    /**
     * The "once per day" guard the oldest-day rule needed is gone, and must
     * stay gone: an age is idempotent, so a second run in the same hour finds
     * nothing left past the cutoff and the window never walks further back.
     */
    public function test_an_earlier_run_the_same_day_does_not_stop_the_pruning(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.prune_older_than_days' => 3]);
        $this->oldNews('sep11', '2026-09-11 08:00:00');
        // Taken by an earlier run this morning — what used to mute the prune.
        $this->oldNews('this-morning', '2026-09-23 06:00:00', '2026-09-23 07:07:00');
        $this->fakeFeed();

        $totals = app(NewsScrapeService::class)->run();

        $this->assertSame(1, $totals['pruned']);
        $this->assertNull(Article::where('slug', 'sep11')->first());
        $this->assertNotNull(Article::where('slug', 'this-morning')->first());
    }

    /**
     * A fixed window makes this guard matter more, not less: without it a feed
     * that has gone permanently 403 would empty the news section within the
     * window while nobody was looking.
     */
    public function test_a_run_with_nothing_new_deletes_nothing(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.prune_older_than_days' => 3]);
        $this->fakeFeed();
        app(NewsScrapeService::class)->run(prune: false);
        $this->oldNews('sep11', '2026-09-11 08:00:00');

        $totals = app(NewsScrapeService::class)->run();

        $this->assertSame(0, $totals['created']);
        $this->assertSame(0, $totals['pruned']);
        $this->assertNotNull(Article::where('slug', 'sep11')->first());
    }

    /** Opt-in, and the default: a deploy must never start deleting news. */
    public function test_a_window_of_zero_prunes_nothing(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.prune_older_than_days' => 0]);
        $this->oldNews('sep11', '2026-09-11 08:00:00');
        $this->fakeFeed();

        $this->assertSame(0, app(NewsScrapeService::class)->run()['pruned']);
        $this->assertNotNull(Article::where('slug', 'sep11')->first());
    }

    /** One day is the floor: today's news can never prune itself. */
    public function test_a_window_of_one_day_keeps_today_and_yesterday(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.prune_older_than_days' => 1]);
        $this->oldNews('posted-today', '2026-09-23 06:00:00', '2026-09-23 06:00:00');
        $this->oldNews('posted-yesterday', '2026-09-22 20:00:00');
        $this->oldNews('posted-day-before', '2026-09-21 20:00:00');
        $this->fakeFeed();

        $totals = app(NewsScrapeService::class)->run();

        $this->assertSame(1, $totals['pruned']);
        $this->assertNull(Article::where('slug', 'posted-day-before')->first());
        $this->assertNotNull(Article::where('slug', 'posted-today')->first());
        $this->assertNotNull(Article::where('slug', 'posted-yesterday')->first());
    }

    /** A hand-written draft has nothing to age by, however old the row is. */
    public function test_a_post_with_no_publish_date_is_never_pruned(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.prune_older_than_days' => 3]);
        Article::create([
            'site_id' => $this->site->id, 'type' => Article::TYPE_NEWS,
            'title'   => 'Undated', 'slug' => 'undated', 'body' => 'Body', 'active' => false,
        ])->forceFill(['created_at' => '2026-01-01 00:00:00'])->save();
        $this->fakeFeed();

        $totals = app(NewsScrapeService::class)->run();

        $this->assertSame(0, $totals['pruned']);
        $this->assertNotNull(Article::where('slug', 'undated')->first());
    }

    public function test_a_dry_run_reports_what_the_window_drops_but_deletes_nothing(): void
    {
        $this->travelTo(Carbon::parse('2026-09-23 12:00:00'));
        config(['news.prune_older_than_days' => 3]);
        $this->oldNews('sep11', '2026-09-11 08:00:00');
        $this->fakeFeed();

        $totals = app(NewsScrapeService::class)->run(dryRun: true);

        $this->assertSame(1, $totals['pruned']);
        $this->assertNotNull(Article::where('slug', 'sep11')->first());
        Storage::disk('public')->assertExists('news/sep11.svg');
    }

    private function svgFor(\App\Services\News\NewsCoverGenerator $covers, string $slug, string $headline): string
    {
        return Storage::disk('public')->get($covers->generate($slug, $headline));
    }

    // ── the command hands new drafts to the rewriter ─────────────────────────

    public function test_the_command_rewrites_what_it_filed(): void
    {
        config(['news.rewrite.api_key' => 'test-key']);
        // The rewriter's retry backoff and per-item delay cost no wall-clock time.
        Sleep::fake();
        Http::fake([
            'example.test/robots.txt' => Http::response("User-agent: *\nDisallow:\n"),
            'example.test/feed/'      => Http::response($this->feed(), 200, ['Content-Type' => 'application/rss+xml']),
            // No usable reply: the point is that the rewriter was asked.
            'generativelanguage.googleapis.com/*' => Http::response([], 500),
        ]);

        $this->artisan('news:scrape')
            ->expectsOutputToContain('Rewriting the new drafts')
            ->assertSuccessful();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_no_rewrite_only_collects(): void
    {
        config(['news.rewrite.api_key' => 'test-key']);
        $this->fakeFeed();

        $this->artisan('news:scrape', ['--no-rewrite' => true])
            ->expectsOutputToContain('Rewrite them with: php artisan news:rewrite')
            ->assertSuccessful();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_without_a_key_the_drafts_are_left_for_later(): void
    {
        config(['news.rewrite.api_key' => '']);
        $this->fakeFeed();

        $this->artisan('news:scrape')
            ->expectsOutputToContain('GEMINI_API_KEY is not set — the drafts were not rewritten')
            ->assertSuccessful();
    }
}
