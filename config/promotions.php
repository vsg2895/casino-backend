<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Promotion campaign throughput
|--------------------------------------------------------------------------
|
| Tunables for the scheduled promotion pipeline (fan-out job → batch jobs).
| They exist as config rather than constants because the right values depend
| on the transport: an SMTP relay that takes ~1s per message and a SendGrid
| API key that takes ~50ms want very different batch sizes.
|
| HARD RULE — the queue connection's `retry_after` MUST be greater than
| `fan_out_timeout`. If a job is still running when `retry_after` elapses the
| queue hands the SAME job to a second worker, which is how duplicate sends
| happen. See config/queue.php and the .env sample in the deploy notes.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Custom HTML campaigns
    |--------------------------------------------------------------------------
    |
    | A schedule may carry its own subject and HTML instead of sending one of
    | the site's stored templates. `max_html_bytes` bounds what the API
    | accepts: Gmail clips a body past ~102 KB behind a "View entire message"
    | link, and anything far beyond that is a paste mistake rather than an
    | email. The same ceilings warmup's custom sends use.
    |
    */
    'custom' => [

        'max_subject_length' => 255,

        'max_html_bytes' => 500_000,

    ],

    // Addresses per SendPromotionBatchJob. Each batch is one queue job and one
    // history INSERT, and is retried as a unit, so this is the granularity of
    // failure.
    //
    // NOT sized against `batch_timeout` — it was until sending became paced.
    // At WARMUP_EMAILS_PER_MINUTE a minute per sending account (7.5 s apart at
    // 8) a hundred addresses need ~12.5 minutes of wall clock, far past any
    // safe job timeout, so a batch no longer tries to finish inside one
    // invocation: it spends its time budget, re-queues the addresses it did not
    // reach as another batch of the same campaign, and returns cleanly. Lowering
    // this buys no runtime, only smaller jobs.
    'batch_size' => (int) env('PROMOTION_BATCH_SIZE', 100),

    // Rows the fan-out pulls from the database per round-trip. Decoupled from
    // batch_size so a 50k audience costs ~100 queries instead of ~500; each
    // read is sliced into batch_size payloads before dispatch.
    'read_chunk' => (int) env('PROMOTION_READ_CHUNK', 500),

    // Attempts buffered in memory before being flushed to the history table.
    // This is the crash window: if a worker is killed mid-batch, at most this
    // many delivered addresses lack a history row and could be re-sent by the
    // retry. Lower = safer, at one extra INSERT per this many recipients.
    'history_flush_size' => (int) env('PROMOTION_HISTORY_FLUSH', 25),

    // Seconds the fan-out job may run. It streams the whole audience and
    // dispatches every batch, so at 50k recipients it needs far more than the
    // 60s worker default.
    'fan_out_timeout' => (int) env('PROMOTION_FAN_OUT_TIMEOUT', 900),

    // Seconds a single batch job may run. MUST stay under the connection's
    // `retry_after` (config/queue.php), or a slow batch is handed to a second
    // worker and the same addresses are mailed twice.
    //
    // Read it as a TIME BUDGET rather than a deadline for the whole batch:
    // PacedDelivery stops at `batch_timeout − (window + 20 s)` — 160 s at these
    // defaults, about 21 messages — and hands the remaining addresses to a new
    // job. Raising it makes one invocation get through more; it does not make a
    // campaign finish sooner, because the send rate decides that.
    'batch_timeout' => (int) env('PROMOTION_BATCH_TIMEOUT', 240),

    // Log one progress line per this many successful sends, counted across all
    // the batch jobs of a site's campaign. Set to 0 to turn the milestones off.
    'progress_log_every' => (int) env('PROMOTION_PROGRESS_LOG_EVERY', 500),

    // Tolerance subtracted from the 24h "already delivered" window, in minutes.
    // MUST exceed how long a campaign takes to send end to end: a run that
    // outlasts this value leaves the next day's run looking at deliveries still
    // inside the window, and it skips its entire audience. 180 covers a ~3h
    // campaign. Clamped to < 1440 (24h), beyond which nothing could ever be
    // deduped.
    //
    // Deliberately a literal, not an env() lookup: this is a correctness
    // constraint tied to how long a send takes, not a per-environment setting.
    // Change it here and deploy if a campaign ever runs longer than 3 hours.
    'dedup_jitter_minutes' => 180,

    // Most subscribers the post-verification sweep queues per run (it runs every
    // minute). A ceiling rather than a target: it caps the burst when a large
    // backlog becomes eligible at once — e.g. the first run after the feature is
    // switched on, when every already-verified subscriber qualifies. The
    // remainder is picked up by the following runs.
    'verification_dispatch_limit' => (int) env('PROMOTION_VERIFICATION_DISPATCH_LIMIT', 1000),

    /*
    |--------------------------------------------------------------------------
    | Post-verification promotion — FIXED branding
    |--------------------------------------------------------------------------
    |
    | The one global "welcome offer" email is always Winpalack-branded, whichever
    | of the six sites the subscriber actually confirmed on. Before this, its
    | {{site_name}} / {{site_url}} / {{site_domain}} placeholders resolved against
    | the subscriber's OWN site, so someone who verified on roulettingo.com got a
    | header reading ROULETTINGO above an offer that is Winpalack's.
    |
    | THIS IS THE ONLY PLACE THESE STRINGS LIVE. They are deliberately not
    | repeated in the Blade view, the renderer or the admin UI — change them here
    | and every one of those follows.
    |
    | Scope: this template ONLY. Subscription, verify, per-site promotion and
    | warmup emails still resolve per-site and must keep doing so.
    |
    | Literals rather than env() lookups: this is a product decision about which
    | brand the email carries, not a per-environment setting. A staging box
    | rendering a different brand here would be testing a different email.
    |
    | NOT here, and never to be moved here: {{unsubscribe_url}} and {{email}}.
    | Both are per-subscriber — see PostVerificationPromotionEmailService.
    */
    'after_verification' => [
        'site_name'     => 'Winpalack',
        'site_url'      => 'https://winpalack.com',
        // Bare domain, no scheme: footer copy reads "confirmed at winpalack.com",
        // where "https://" would look wrong.
        'site_domain'   => 'winpalack.com',
        'contact_email' => 'info@winpalack.com',
        // The registered site whose admin "Social Links" fill the footer's
        // Follow row — the brand's own accounts, whichever site the subscriber
        // confirmed on. Inactive links are left out.
        'social_site_slug' => 'winpalack',
    ],

];
