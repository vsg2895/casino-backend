<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Contracts\SignupGeoLocatable;
use App\Models\ForumUser;
use App\Models\Newsletter;
use App\Services\IpInfo\IpInfoService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue, SerializesModels};

/**
 * Attaches a country to one signup — a newsletter subscriber or a forum member.
 *
 * ON `low`, because nobody is waiting: the visitor has already been told their
 * subscription worked, and the admin reads the country minutes or days later.
 * On `high` a burst of signups would sit in front of the welcome and verify
 * email, which ARE what somebody is waiting for.
 *
 * NEVER FAILS THE SIGNUP. The row and its address are written in the request;
 * this job only decorates them. Every provider error is swallowed inside
 * {@see IpInfoService}, and "no geography" is an ordinary outcome here: an
 * address with no country is a correct record of what we know.
 *
 * ── Why a subject string and not the model ─────────────────────────────────
 *
 * The two tables spell these columns differently and the models own that (see
 * {@see SignupGeoLocatable}). The job carries a FIXED discriminator plus an id
 * rather than a serialized model, so the queue payload can only ever name one
 * of the two classes below — a class name taken from the payload would be a
 * class name an attacker with queue access gets to choose.
 */
class ResolveSignupGeo implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const string ON_QUEUE = 'low';

    /** A newsletter subscriber. */
    public const string SUBJECT_SUBSCRIBER = 'subscriber';

    /** A forum member's registration. */
    public const string SUBJECT_MEMBER = 'member';

    /**
     * Three attempts with a widening gap — a provider blip is worth retrying,
     * a quota wall is not worth retrying forever.
     */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /**
     * Well below the `low` queue's retry_after (1200s on redis). One row means
     * one lookup, itself capped at 5s, so this is an upper bound with a wide
     * margin rather than an expected duration.
     */
    public int $timeout = 60;

    public function __construct(
        public readonly string $subject,
        public readonly int $id,
    ) {
        $this->onQueue(self::ON_QUEUE);
    }

    /** Queue geography for whichever of the two kinds of signup this row is. */
    public static function for(SignupGeoLocatable $row): void
    {
        $subject = match (true) {
            $row instanceof Newsletter => self::SUBJECT_SUBSCRIBER,
            $row instanceof ForumUser  => self::SUBJECT_MEMBER,
            default                    => null,
        };

        if ($subject === null) {
            return;
        }

        /** @var Model $row */
        self::dispatch($subject, (int) $row->getKey());
    }

    public function handle(): void
    {
        $service = IpInfoService::make();

        // Nothing configured: the address is already stored, so there is no
        // work to do and no reason to burn two retries discovering that. The
        // row keeps a NULL `…geo_resolved_at`, so turning a token on later and
        // running `signups:resolve-geo` picks it up.
        if (! $service->isEnabled()) {
            return;
        }

        $row = $this->row();

        if ($row === null || $row->signupGeoAttempted()) {
            return;
        }

        $ip = $row->signupGeoIp();

        if ($ip === null) {
            return;
        }

        /*
         * IpInfoUnavailable is deliberately NOT caught.
         *
         * applySignupGeo(null) STAMPS the attempt, and the stamp is what
         * signupGeoAttempted() reads to make sure an address is never
         * re-bought. That is correct for a real miss and wrong for a provider
         * that simply did not answer: it would write off the subscriber's
         * country over a quota wall or a five-second timeout, with no way back
         * short of clearing the stamp by hand.
         *
         * Letting it out fails the job, and the queue retries it on this
         * class's own backoff. The same `signups:resolve-geo` command that
         * exists for an unconfigured provider then picks up anything that
         * exhausted its retries.
         */
        $geo = $service->lookup($ip);

        // Null here is a REAL miss — the provider answered and cannot place
        // this address — so stamping it as attempted is right.
        $row->applySignupGeo($geo === null ? null : [
            'country_code' => $geo['country_code'],
            'country'      => $geo['country'],
            'region'       => $geo['region'],
            'city'         => $geo['city'],
        ]);
    }

    private function row(): ?SignupGeoLocatable
    {
        return match ($this->subject) {
            // withTrashed on BOTH: a subscriber can be soft-deleted and a
            // member can be removed between the signup and the worker picking
            // this up, and the admin still shows those rows. Skipping them
            // would leave the one row an operator is most likely to be
            // investigating as the only one with no country.
            self::SUBJECT_SUBSCRIBER => Newsletter::withTrashed()->find($this->id),
            self::SUBJECT_MEMBER     => ForumUser::withTrashed()->find($this->id),
            default                  => null,
        };
    }
}
