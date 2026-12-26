<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BonusCategory;
use App\Models\Casino;
use App\Models\Category;
use App\Models\ForumArticle;
use App\Models\ForumCategory;
use App\Models\ForumPost;
use App\Models\ForumSection;
use App\Models\Site;
use App\Models\SpecialOffer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithSites;
use Tests\TestCase;

/**
 * What a PUBLIC page costs, pinned by counting the queries it runs against one
 * named table.
 *
 * Both cases here are the same mistake, found in two places: an API Resource
 * renders a relation UNCONDITIONALLY — not behind `whenLoaded`, deliberately,
 * because the front end needs the value on every row — and the controller that
 * feeds it does not eager-load that relation. Eloquent then answers it one row
 * at a time, and because lazy loading is only LOGGED in this project
 * (`AppServiceProvider` installs a logging handler, it never throws), nothing
 * fails: the page just issues one more query per item, for ever, quietly.
 *
 * So these tests count. A count is the only assertion that distinguishes "the
 * relation was eager-loaded" from "the relation was fetched per row", and it is
 * the property that actually breaks — the JSON is identical either way, which
 * is exactly why the regression is invisible.
 *
 * Both tests fail on the code that preceded them: the catalog ran one
 * `bonus_categories` query per casino, and the thread page ran one `sites`
 * query per staff reply.
 */
class PublicEagerLoadingTest extends TestCase
{
    use InteractsWithSites;
    use RefreshDatabase;

    /**
     * Queries one GET runs against `$table`.
     *
     * The listener is removed afterwards: one left attached would still be
     * counting on the next call, and every live listener increments its own
     * counter — which is how a naive profiler reports multiples of the real
     * number. `AdminListingPerformanceTest` learned the same lesson.
     */
    private function queriesAgainst(string $table, string $uri, array $headers): int
    {
        $count = 0;

        DB::listen(function ($query) use (&$count, $table): void {
            // Both quoting styles, so the helper reads the same under SQLite
            // (the suite) and MySQL (everywhere else).
            if (str_contains($query->sql, "from \"{$table}\"") || str_contains($query->sql, "from `{$table}`")) {
                $count++;
            }
        });

        $this->getJson($uri, $headers)->assertOk();

        DB::flushQueryLog();
        app('events')->forget('Illuminate\Database\Events\QueryExecuted');

        return $count;
    }

    // ── The catalog pages and the bonus type of a featured offer ────────────

    /**
     * `SpecialOfferResource` renders `bonus_category_slug` and
     * `bonus_category_name` for every offer it is given, because the front end
     * decides from them which call to action a card carries. The category and
     * country catalogs embed one featured offer per casino, so without the
     * eager load each casino cost its own `bonus_categories` read.
     */
    public function test_the_category_catalog_reads_the_bonus_types_once_not_once_per_casino(): void
    {
        [$site, $key] = $this->siteWithKey();

        $category = Category::factory()->create();
        $bonusType = BonusCategory::create(['name' => 'Cashback', 'position' => 1, 'active' => true]);

        // Three casinos, three DIFFERENT featured offers, one shared bonus type:
        // per-casino loading would read the same row three times.
        foreach (range(1, 3) as $i) {
            $casino = Casino::factory()->create();
            $casino->sites()->attach($site->id, ['affiliate_url' => 'https://x.test/go', 'active' => true]);
            $casino->categories()->attach($category->id);

            $offer = SpecialOffer::factory()->create([
                'casino_id'         => $casino->id,
                'bonus_category_id' => $bonusType->id,
                'active'            => true,
                'expires_at'        => null,
            ]);

            $casino->forceFill(['featured_special_offer_id' => $offer->id])->save();
        }

        $uri = $this->publicBase($site) . '/categories/' . $category->slug;

        $reads = $this->queriesAgainst('bonus_categories', $uri, $this->siteHeaders($key));

        $this->assertLessThanOrEqual(
            1,
            $reads,
            'the bonus types of every featured offer come from one query, not one per casino',
        );

        // And the value is still there — an eager load that fetched nothing
        // would also pass the count.
        $this->getJson($uri, $this->siteHeaders($key))
            ->assertOk()
            ->assertJsonPath('data.casinos.0.featured_special_offer.bonus_category_slug', $bonusType->slug);
    }

    // ── A forum thread and the name the editorial team signs with ───────────

    /**
     * `ForumPostResource` signs a staff reply with `ForumTeamName::for($post->site)`.
     * PHP evaluates that argument before the call, so reading it is a query —
     * the helper's own fallback to `app('current_site')` never gets a chance.
     * One admin writing six replies on a thread meant six `sites` reads for one
     * name.
     *
     * Asserted as "does not grow with the number of replies" rather than as a
     * fixed number, because `VerifySiteAccess` reads the site row on every
     * public request and that read is not this test's business.
     */
    public function test_a_thread_reads_the_sites_table_the_same_number_of_times_whatever_the_reply_count(): void
    {
        [$site, $key] = $this->siteWithKey(['forum_enabled' => true]);
        $staff = User::factory()->create();

        $one = $this->thread($site, $staff, 1);
        $six = $this->thread($site, $staff, 6);

        $headers = $this->siteHeaders($key);

        $withOne = $this->queriesAgainst('sites', $this->threadUri($site, $one), $headers);
        $withSix = $this->queriesAgainst('sites', $this->threadUri($site, $six), $headers);

        $this->assertSame(
            $withOne,
            $withSix,
            "a thread with six staff replies read `sites` {$withSix} times against {$withOne} for a thread with one",
        );

        // The byline is unchanged — the point was to stop paying for it per
        // row, not to stop rendering it.
        $this->getJson($this->threadUri($site, $six), $headers)
            ->assertOk()
            ->assertJsonPath('data.posts.0.author.display_name', $site->name . ' Team')
            ->assertJsonPath('data.posts.0.author.is_team', true);
    }

    /** A published thread with $replies posts, every one of them staff-authored. */
    private function thread(Site $site, User $staff, int $replies): ForumArticle
    {
        $section = ForumSection::create(['site_id' => $site->id, 'name' => 'Gambling ' . $replies]);
        $category = ForumCategory::create([
            'site_id' => $site->id, 'forum_section_id' => $section->id, 'name' => 'Withdrawals ' . $replies,
        ]);
        $article = ForumArticle::create([
            'site_id' => $site->id, 'forum_category_id' => $category->id,
            'title' => 'Payout times ' . $replies, 'body' => '<p>x</p>',
            'status' => ForumArticle::STATUS_PUBLISHED,
        ]);

        foreach (range(1, $replies) as $i) {
            ForumPost::create([
                'site_id'          => $site->id,
                'forum_article_id' => $article->id,
                // Staff-authored: `user_id` set, `forum_user_id` null. That is
                // the branch that reaches for the site's name.
                'user_id'          => $staff->id,
                'body'             => "Reply {$i}",
                'status'           => ForumPost::STATUS_APPROVED,
            ]);
        }

        return $article->fresh();
    }

    private function threadUri(Site $site, ForumArticle $article): string
    {
        return $this->publicBase($site) . '/forum/' . $article->category->slug . '/' . $article->slug;
    }
}
