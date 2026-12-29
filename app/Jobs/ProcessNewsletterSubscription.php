<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\{Site, Newsletter, SpecialOffer, Unsubscribe};
use App\Support\SignupSource;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Persists a newsletter subscription for the given site and, when the email is
 * brand new for that site, queues the double opt-in verify email.
 *
 * Double opt-in for EVERY site: a new subscriber is stored as unverified
 * (pending) and only becomes verified when they click the emailed verify link.
 * The opt-out list config('mail.auto_verify_slugs') (empty by default) lets a
 * specific site skip the click and be auto-verified on subscribe.
 *
 * This is the "first" subscription job and runs on the HIGH-priority queue
 * (worker: --queue=high,low). The (site_id, email) unique index makes
 * firstOrCreate idempotent, so retries/duplicate submits are safe.
 */
class ProcessNewsletterSubscription implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Priority queue this job runs on (worker: --queue=high,low). */
    public const string ON_QUEUE = 'high';

    /**
     * Below the queue's retry_after (1200 s). 60 is the worker default production
     * already applied; declared so the job no longer depends on worker flags.
     */
    public int $timeout = 60;

    public function __construct(
        public readonly int $siteId,
        public readonly string $email,
        public readonly ?string $fullName = null,
        /**
         * The SendGrid verdict that let this address through, decided in the
         * request before this job was queued. Null when validation was skipped,
         * failed open, or is switched off — which is why NULL on the subscriber
         * row means "never validated" and never "failed validation": a failed
         * verdict produces no job at all.
         */
        public readonly ?string $validationVerdict = null,
        public readonly ?float $validationScore = null,
        /**
         * WHERE the signup came from, resolved in the request.
         *
         * Resolved there and carried here because a queued job has no request:
         * by the time a worker picks this up the only address available is the
         * worker's own. See {@see \App\Services\VisitorIpResolver} for why
         * the one the site states beats everything a proxy chain claims.
         */
        public readonly ?string $signupIp = null,
        public readonly ?string $signupIpSource = null,
        /** Cloudflare's own country verdict — free, instant, and often all there is. */
        public readonly ?string $signupCountryHint = null,
        /**
         * WHAT the signup came from, normalised in the request.
         *
         * Normalised there rather than here for the same reason the IP is
         * resolved there: a queued job has no request, so the User-Agent half
         * of it would be gone by the time a worker runs. Already through
         * {@see \App\Support\DeviceProfile}, so what travels on the queue is
         * a fixed, bounded shape and never the raw client payload.
         *
         * @var array<string, mixed>|null
         */
        public readonly ?array $signupDevice = null,
        /**
         * The country the subscriber CHOSE on the form, or null.
         *
         * Unlike every other "where from" value on this constructor this one
         * is a CLAIM, not an observation: it was submitted, it needs no
         * lookup, and it is written straight to its own column rather than
         * through recordSignupOrigin(). Validated and upper-cased in the
         * request against {@see \App\Support\Countries}, so a worker never
         * has to decide whether it is a country.
         *
         * Last, and defaulted, so a job already on the queue when this
         * deploys unserialises without it instead of failing.
         */
        public readonly ?string $declaredCountryCode = null,
        /*
         * The page they subscribed from, exactly as the client stated it — a
         * path, an absolute URL, or null. Normalised and parsed in handle();
         * App\Support\SignupSource is the one place that decides what a stored
         * path looks like and which offer, if any, it names.
         *
         * NOTHING about free spins is a constructor argument, and that is the
         * design: the only thing a client may state is where it was. What a
         * visitor was PROMISED is read off the offer by this job.
         */
        public readonly ?string $sourcePath = null,
    ) {
        $this->onQueue(self::ON_QUEUE);
    }

    public function handle(): void
    {
        $fullName = $this->normalizedFullName();

        // Include soft-deleted rows: the (site_id, email) unique index still
        // covers them, so a re-subscribe must restore the trashed row rather
        // than INSERT a duplicate.
        $newsletter = Newsletter::withTrashed()->firstOrCreate(
            ['site_id' => $this->siteId, 'email' => $this->email],
            ['full_name' => $fullName],
        );

        $this->stampValidation($newsletter);

        /*
         * WHERE FROM, recorded on every subscribe including a repeat.
         *
         * A re-subscribe is a fresh opt-in and therefore a fresh observation —
         * somebody who has moved country since last year must not stay filed
         * under the old one. The row itself decides whether that is actually a
         * change and whether a lookup is owed, because only it can see the
         * address already on file; see Newsletter::recordSignupOrigin().
         *
         * Before the restore below on purpose: a trashed row being brought
         * back is still the row whose origin this is.
         */
        if ($newsletter->recordSignupOrigin($this->signupIp, $this->signupIpSource, $this->signupCountryHint)) {
            ResolveSignupGeo::for($newsletter);
        }

        // WHAT it came from, beside where. Unlike the origin above this needs
        // no follow-up lookup — the browser already told us everything.
        $newsletter->recordSignupDevice($this->signupDevice);

        /*
         * WHAT THEY SAID about where they are.
         *
         * Only written when this signup actually stated one. A re-subscribe
         * that leaves the box empty must not erase an answer given last time:
         * the field is optional, so "not selected" is the normal case, and
         * treating it as "clear what you told us before" would lose the datum
         * on the second visit of most subscribers who ever gave it.
         *
         * A new answer DOES replace an old one — the same reasoning that makes
         * recordSignupOrigin() re-observe on every subscribe. Somebody who has
         * moved should not stay filed under the old country.
         */
        if ($this->declaredCountryCode !== null
            && $newsletter->declared_country_code !== $this->declaredCountryCode) {
            $newsletter->declared_country_code = $this->declaredCountryCode;
            $newsletter->save();
        }

        $this->recordSource($newsletter);

        $resubscribed = $newsletter->trashed();
        if ($resubscribed) {
            $newsletter->restore();
        }

        // Keep the name fresh when a returning subscriber supplies one.
        if ($fullName !== null && $newsletter->full_name !== $fullName) {
            $newsletter->full_name = $fullName;
            $newsletter->save();
        }

        // Re-consent: subscribing again is a fresh opt-in, so it clears ANY prior
        // opt-out (of any template) — the opt-out is global, so a partial clear
        // would leave the subscriber blocked from all mail despite re-subscribing.
        $reactivated = Unsubscribe::where('site_id', $this->siteId)
            ->where('email', $this->email)
            ->delete() > 0;

        $isNewOrReactivated = $newsletter->wasRecentlyCreated || $resubscribed || $reactivated;

        if ($isNewOrReactivated) {
            // Double opt-in: a fresh/reactivated subscriber starts unverified
            // (pending) and must click the emailed link — unless this site is in
            // the auto-verify opt-out list. Only touched on this transition so a
            // still-active subscriber re-submitting keeps their verified state.
            // On an auto-verify site there is no link to click, so the moment of
            // subscribing IS the moment of verification — stamp it, otherwise
            // those subscribers would carry a NULL verified_at and could never
            // become eligible for the post-verification promotion. A site that
            // uses the normal double opt-in gets NULL here and is stamped by
            // VerifyController when the subscriber actually clicks.
            $autoVerified = $this->autoVerifies();

            $newsletter->forceFill([
                'verified'    => $autoVerified,
                'verified_at' => $autoVerified ? Carbon::now() : null,
            ])->save();
        }

        // Send the verify email for a new/reactivated subscriber, AND re-send it
        // to an existing subscriber who is still pending (unverified) so they can
        // finish confirming. A verified subscriber never reaches here (blocked at
        // validation) — and the guard keeps it that way defensively.
        //
        // `newsletter_emails_enabled` is checked LAST, so everything above still
        // happens with it off: the row is written, a re-subscribe still clears a
        // prior opt-out, the name is still refreshed. Only the send stops.
        // The subscriber therefore stays PENDING — no email means no link to
        // click, and marking them verified would invent a consent record.
        if ($isNewOrReactivated || ! $newsletter->verified) {
            if ($this->siteSendsEmail()) {
                SendNewsletterWelcomeEmail::dispatch($this->siteId, $this->email);
            } else {
                // Logged rather than silent: "subscribed but never received
                // anything" is otherwise indistinguishable from a broken mailer,
                // and this is the line that tells the two apart.
                Log::info('Newsletter email suppressed: sending is off for this site', [
                    'site_id' => $this->siteId,
                ]);
            }
        }
    }

    /**
     * Record the verdict on the subscriber row.
     *
     * Denormalised from `email_validation_logs` so later sending logic can
     * filter the audience without joining a table that gets pruned — the log
     * ageing out must not change who is mailed.
     *
     * Only ever written, never cleared: a re-subscribe with validation switched
     * off should not erase the verdict from when it was on.
     */
    /**
     * Record WHICH PAGE this subscription came from, and what that page promised.
     *
     * ── THE SNAPSHOT IS TAKEN HERE, FROM THE OFFER, NEVER FROM THE REQUEST ──
     *
     * The client states a path. This method parses the offer slug out of it,
     * LOADS the offer and copies its free-spin data onto the subscriber. So a
     * tampered body cannot claim 100 free spins, and editing the offer next
     * month cannot retroactively change what a past subscriber was promised —
     * which is the whole point of storing a copy rather than a join.
     *
     * ── WHAT A REPEAT SUBSCRIPTION DOES ────────────────────────────────────
     *
     * A fresh opt-in is a fresh attribution, exactly as it is a fresh
     * observation for {@see Newsletter::recordSignupOrigin()} and
     * {@see Newsletter::recordSignupDevice()}: somebody subscribing again from
     * a different offer's page is telling us what they are interested in NOW,
     * and filing them under last year's offer would be worse.
     *
     * But a subscription carrying NO page learns nothing, and silently clears
     * nothing. A visitor who subscribed from an offer page in March and again
     * from the footer in June keeps the March attribution — "we were not told
     * this time" is not evidence that the earlier answer was wrong. Same rule
     * recordSignupDevice() follows, for the same reason.
     *
     * A page that is not an offer page — the home page, a casino review — DOES
     * update the path (it is a fact about this subscription) and CLEARS the
     * offer snapshot, because this time we were told where they were and it was
     * not an offer. That is a real answer, not an absence.
     *
     * ── DOUBLE OPT-IN ──────────────────────────────────────────────────────
     *
     * Nothing in the verify flow touches these columns, so attribution survives
     * confirmation by construction — the row is the same row.
     */
    private function recordSource(Newsletter $newsletter): void
    {
        $path = SignupSource::normalisePath($this->sourcePath);

        if ($path === null) {
            // Nothing was stated. Keep whatever is on file — see the docblock.
            return;
        }

        $slug = SignupSource::offerSlug($path);

        /*
         * The offer, with only the three columns this needs.
         *
         * withTrashed() is deliberately NOT used: a deleted offer is not on the
         * page any more, so a path naming one describes a page that no longer
         * exists and there is nothing honest to snapshot from it. The path is
         * still recorded.
         *
         * No `active` or expiry check either, and that is the other half of the
         * same argument: if the visitor was on that page and it showed them an
         * offer, what it promised is what they were promised. Whether the
         * operator has since paused it is a later fact.
         */
        $offer = $slug === null
            ? null
            : SpecialOffer::query()
                ->where('slug', $slug)
                ->first(['id', 'is_free_spin_offer', 'free_spins_type_id']);

        $snapshot = $offer !== null && $offer->givesKnownFreeSpins();

        /*
         * forceFill, because none of these is mass-assignable and must not be:
         * three of the four are DERIVED, and the one that is submitted
         * (`source_path`) is only stored after SignupSource has decided its
         * shape. A request must not be able to write any of them directly.
         */
        $newsletter->forceFill([
            'source_path'               => $path,
            'special_offer_id'          => $offer?->id,
            'signup_is_free_spin_offer' => $snapshot,
            // Both halves together, or neither. A type without the flag is a
            // leftover and a flag without a type matches every free-spin
            // template instead of one — see SpecialOffer::givesKnownFreeSpins().
            'signup_free_spins_type_id' => $snapshot ? $offer->free_spins_type_id : null,
        ])->save();
    }

    private function stampValidation(Newsletter $newsletter): void
    {
        if ($this->validationVerdict === null) {
            return;
        }

        $newsletter->forceFill([
            'validation_verdict' => $this->validationVerdict,
            'validation_score'   => $this->validationScore,
            'validated_at'       => Carbon::now(),
        ])->save();
    }

    /** Trimmed name, or null when blank/omitted (the field is optional). */
    private function normalizedFullName(): ?string
    {
        $name = trim((string) $this->fullName);

        return $name === '' ? null : $name;
    }

    /**
     * Whether this site is currently allowed to mail its subscribers.
     *
     * Read at SEND time, not at dispatch time: the switch may have been flipped
     * in the seconds between the visitor submitting and a worker picking this
     * up, and the answer that matters is the one at the moment of sending.
     */
    private function siteSendsEmail(): bool
    {
        return (bool) Site::whereKey($this->siteId)->value('newsletter_emails_enabled');
    }

    /**
     * Whether this site skips the verify-link step (auto-verify on subscribe).
     * Default false — every site is double opt-in unless its slug is opted out
     * via config('mail.auto_verify_slugs').
     */
    private function autoVerifies(): bool
    {
        $slug = Site::whereKey($this->siteId)->value('slug');

        return $slug !== null
            && in_array($slug, (array) config('mail.auto_verify_slugs', []), true);
    }
}
