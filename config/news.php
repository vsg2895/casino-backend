<?php

declare(strict_types=1);

/**
 * News ingestion — sources, and the switches that keep it deliberate.
 *
 * WHY RSS AND NOT A SCRAPE. Every source below publishes a feed, which is the
 * channel a publisher offers to machines on purpose. It also means one parser
 * for every source instead of per-site CSS selectors that break on a redesign,
 * and no HTML-parsing dependency at all — simplexml is in core.
 *
 * casino.guru is deliberately ABSENT. It sits behind a Cloudflare managed
 * challenge that returns 403 to every HTTP client (verified on /news and
 * /sitemap_index.xml), and reaching it would mean impersonating a browser to
 * defeat an access control its operator installed. Their robots.txt does not
 * disallow /news, so the two disagree — that is a reason to ask them for an
 * allowlist, not a licence to proceed.
 */
return [

    /** The site scraped news is filed under. One site; news is per-domain. */
    'site_slug' => env('NEWS_SITE_SLUG', 'winpalack'),

    /**
     * Identifies us to every source, with a contact route.
     *
     * A real, attributable agent string is the difference between a polite
     * client and an anonymous one, and it is what lets a publisher block or
     * allow us deliberately instead of guessing.
     */
    'user_agent' => env('NEWS_USER_AGENT', 'winpalack-newsbot/1.0 (+https://winpalack.com; editorial research)'),

    /** Seconds before a feed request is abandoned. */
    'timeout' => 20,

    /** Seconds between requests. Courtesy, not a rate limit anyone imposed. */
    'delay_seconds' => 2,

    /**
     * Shortest teaser worth rewriting.
     *
     * The rewriter is given the headline and the teaser and nothing else, so an
     * item with almost no teaser produces either a thin article or an invented
     * one. Skipping is the honest outcome; the surveyed feeds run 120-560
     * characters, so this excludes almost nothing.
     */
    'min_teaser_chars' => 40,

    /**
     * Only items the source published within this many hours are taken, so a
     * run collects the last day's news rather than the feed's whole backlog.
     * 0 takes everything the feed still lists.
     */
    'max_age_hours' => (int) env('NEWS_MAX_AGE_HOURS', 24),

    /**
     * A rolling window: every `news:scrape` run that brings in new items
     * deletes every news post older than this many days, by `published_at`.
     * Covers are deleted with them. 0 turns the pruning off.
     *
     * AN AGE, NOT A DAY'S WALK. Until 2026-12-07 this was a boolean and each
     * run removed the site's OLDEST calendar day, so the window it kept
     * depended on how much history the site happened to hold: a site carrying
     * two months of news needed two months of runs to arrive at a three-day
     * window. An age states what is kept, and states the same thing on the
     * first run as on the thousandth.
     *
     * It is also IDEMPOTENT, which is why the "once per day" guard the old rule
     * needed is gone: a second run in the same hour finds nothing left older
     * than the cutoff, so the hourly schedule cannot over-delete.
     *
     * The cutoff is the START of the day this many days back, not the moment
     * N x 24 hours ago, so posts leave in whole days at midnight. With 3, the
     * site keeps today and the three days before it.
     *
     * OFF by default, and it must stay off by default. Deleting news days after
     * publishing turns URLs Google has indexed into 410s, so the indexed set
     * can never grow — exactly why the old pruning was switched off on
     * 2026-11-06. This is a window an operator chooses, never a deploy default.
     *
     * A run that brings in nothing new deletes nothing, posts with no date are
     * never deleted, and 1 is the smallest window: the last day always stays.
     * A post an editor marked KEEP FOREVER (`articles.keep_forever`) is exempt
     * whatever this is set to — that flag is the only way to hold one post on
     * the site while a window applies to the rest.
     */
    'prune_older_than_days' => (int) env('NEWS_PRUNE_OLDER_THAN_DAYS', 0),

    /**
     * How long a deleted news URL answers 410 Gone instead of 404, in days.
     *
     * The site's proxy reads the slugs from `news/gone` (NewsController::gone)
     * and answers them 410, which search engines drop from the index faster
     * than a 404. After this window the URL is long out of the index and a
     * plain 404 is just as good, so the list the proxy fetches stays small.
     */
    'gone_days' => (int) env('NEWS_GONE_DAYS', 365),

    /**
     * OFF by default. The schedule entry in routes/console.php reads this, so
     * hourly ingestion starts when an operator turns it on, never because a
     * deploy shipped the code.
     */
    'scheduled' => (bool) env('NEWS_SCRAPE_SCHEDULED', false),

    /**
     * Feeds, in order of editorial usefulness.
     *
     * Every one was probed: HTTP 200 to a plain identifying User-Agent,
     * WordPress RSS with an identical field set, and a `guid` of the form
     * `?p=<id>` giving a stable numeric id - 210 of 210 parsed uniquely across
     * the survey.
     *
     * ROBOTS IS CHECKED AT RUN TIME, not here, and that is not belt-and-braces:
     * an early version of this list had sbcnews enabled on the strength of a
     * hand-written survey that misread its robots.txt. The runtime check caught
     * it and refused the fetch. A source's permission can change the day after
     * anyone reads it, so the list records intent and the check decides.
     *
     * `relevance` records the share of items whose headline or categories
     * matched this site's own taxonomy (licensing, payments, responsible play)
     * at the time of the survey. It is a note for whoever tunes this list, not
     * a value the code reads.
     */
    'sources' => [
        [
            'key'       => 'igamingbusiness',
            'name'      => 'iGaming Business',
            'url'       => 'https://igamingbusiness.com/feed/',
            'enabled'   => true,
            'relevance' => '50% - deepest archive (100 items), regulation-heavy',
        ],
        [
            'key'       => 'casinonewsdaily',
            'name'      => 'Casino News Daily',
            'url'       => 'https://www.casinonewsdaily.com/feed/',
            'enabled'   => true,
            'relevance' => '50% - licensing and enforcement, almost no sports noise',
        ],
        [
            'key'       => 'sbcnews',
            'name'      => 'SBC News',
            'url'       => 'https://sbcnews.co.uk/feed/',
            // OFF, and it must stay off: their robots.txt carries
            // `Disallow: /feed/` in the wildcard group and allows the feed only
            // for `User-agent: NewsNow`. The runtime check refuses the fetch
            // anyway, so enabling this would only produce a failed source in
            // every run. Ask them for an allowlist if the content is wanted.
            'enabled'   => false,
            'relevance' => '40% - UK regulation, but robots.txt disallows /feed/ for us',
        ],

        [
            'key'       => 'gamblingnews',
            'name'      => 'Gambling News',
            'url'       => 'https://www.gamblingnews.com/feed/',
            // Enabled in sbcnews's place: robots permits it, and it keeps the
            // intake at three sources.
            'enabled'   => true,
            'relevance' => '30% - mixed consumer and industry',
        ],

        /*
         * Live and usable, left OFF so the default run stays on-topic. Flip
         * `enabled` to widen the intake.
         */
        [
            'key'       => 'europeangaming',
            'name'      => 'European Gaming',
            'url'       => 'https://europeangaming.eu/portal/feed/',
            'enabled'   => false,
            'relevance' => '40% - EU regulation mixed with supplier announcements',
        ],
        [
            'key'       => 'casino.org',
            'name'      => 'Casino.org',
            'url'       => 'https://www.casino.org/news/feed/',
            'enabled'   => false,
            'relevance' => '22% - US corporate news, heavy NFL content',
        ],

        /*
         * Surveyed and REJECTED, recorded so nobody re-adds them:
         *   calvinayre.com     feed serves 200 but its newest item is from
         *                      2021-02-24 and the lead headline is "Farewell
         *                      sweet CalvinAyre.com". The site shut down.
         *   casinobeats.com    newest item 19 days old; the feed has stopped.
         *   gamblinginsider    403, same Cloudflare posture as casino.guru.
         *   cardplayer, pokernews, yogonet, gamingintelligence - serve HTML,
         *                      not XML, at their advertised feed URLs.
         */
    ],

    /**
     * Regulators a story can name, for {@see \App\Services\News\NewsSiteFacts}.
     *
     * A story that names one is matched to this site's casinos whose stored
     * `licences` name the same regulator, and the rewrite states that from our
     * own data. Aliases are lowercase ASCII (accents are folded before
     * matching) and match whole words only, so keep them unambiguous: "gambling
     * commission" alone, or a three-letter code that means something else
     * (ADM, KSA), would match stories about other bodies.
     */
    'regulators' => [
        ['name' => 'Malta Gaming Authority', 'aliases' => ['malta gaming authority', 'mga']],
        ['name' => 'UK Gambling Commission', 'aliases' => ['uk gambling commission', 'ukgc', 'gambling commission of great britain', 'great britain gambling commission', 'british gambling commission']],
        ['name' => 'Curaçao gaming licence', 'aliases' => ['curacao']],
        ['name' => 'Kahnawake Gaming Commission', 'aliases' => ['kahnawake']],
        ['name' => 'Gibraltar Gambling Commissioner', 'aliases' => ['gibraltar']],
        ['name' => 'Isle of Man Gambling Supervision Commission', 'aliases' => ['isle of man', 'gambling supervision commission']],
        ['name' => 'Alderney Gambling Control Commission', 'aliases' => ['alderney']],
        ['name' => 'Anjouan Gaming', 'aliases' => ['anjouan']],
        ['name' => 'AGCO / iGaming Ontario', 'aliases' => ['agco', 'alcohol and gaming commission of ontario', 'igaming ontario']],
        ['name' => 'Spelinspektionen (Sweden)', 'aliases' => ['spelinspektionen', 'swedish gambling authority']],
        ['name' => 'Spillemyndigheden (Denmark)', 'aliases' => ['spillemyndigheden', 'danish gambling authority']],
        ['name' => 'Estonian Tax and Customs Board', 'aliases' => ['estonian tax and customs board', 'emta']],
        ['name' => 'DGOJ (Spain)', 'aliases' => ['dgoj', 'direccion general de ordenacion del juego']],
        ['name' => 'Kansspelautoriteit (Netherlands)', 'aliases' => ['kansspelautoriteit', 'dutch gambling authority']],
        ['name' => 'GGL (Germany)', 'aliases' => ['ggl', 'gemeinsame glucksspielbehorde', 'german gambling authority']],
    ],

    /**
     * `news:rewrite` — turns the stored facts into original copy with Google
     * Gemini. Used in exactly one place; nothing else calls the model.
     */
    'rewrite' => [
        /**
         * No fallback. A missing key stops the command with an explanation. The
         * key is sent as a request header, never in the URL, and is never
         * logged or echoed.
         */
        'api_key' => env('GEMINI_API_KEY'),

        /** Cheap by default: constrained rewriting of supplied facts, per article. */
        'model' => env('NEWS_REWRITE_MODEL', 'gemini-3.1-flash-lite'),

        /** Seconds between requests — the free tier's per-minute quota. */
        'delay_seconds' => 5,

        /**
         * The most of the source's six-word runs (headline + teaser) that may
         * appear verbatim in the output before the rewrite is rejected.
         */
        'max_overlap' => 0.15,

        /** Seconds before one model request is abandoned. */
        'timeout' => 60,

        /**
         * At most this many posts rewritten per site per day (0 = no cap).
         * Volume is part of what Google calls scaled content abuse; the
         * schedule alone would allow ~240 a day. `--id` ignores it.
         */
        'daily_per_site' => (int) env('NEWS_REWRITE_DAILY_PER_SITE', 10),

        // When a rewrite saves but misses the index bar (NewsIndexGate: 300+
        // words and a link into the site), the model is asked again this many
        // times with the exact shortfall, and the best draft is kept. 0 turns
        // the repair off. Each attempt is one more model request.
        'repair_attempts' => (int) env('NEWS_REWRITE_REPAIR_ATTEMPTS', 2),
    ],
];
