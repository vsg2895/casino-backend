<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Contracts\SignupGeoLocatable;
use App\Models\Contracts\StatesCountry;
use App\Support\Countries;
use App\Support\EffectiveCountry;
use App\Support\SchemaGuard;
use Illuminate\Database\Eloquent\{Builder, SoftDeletes, Model};
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Newsletter extends Model implements SignupGeoLocatable, StatesCountry
{
    use SoftDeletes;

    protected $fillable = [
        'site_id',
        'email',
        'full_name',
        /*
         * The country the subscriber CHOSE, and the one column on this row
         * about where they are that is mass-assignable — because it is the
         * only one that was SUBMITTED. `country_code`, `country`, `region`,
         * `city`, `geo_resolved_at` and `signup_device` are all deliberately
         * absent below: those are observed, and a request must never be able
         * to state them. Normalised by App\Support\Countries::normalise()
         * before it ever reaches here, so what is stored is always a code this
         * application recognises, upper-cased.
         */
        'declared_country_code',
        'verified',
        'unsubscribe_token',
        'promotion_unsubscribe_token',
        'verify_unsubscribe_token',
        'verification_promotion_unsubscribe_token',
    ];

    protected function casts(): array
    {
        return [
            'verified' => 'boolean',
            // When the subscriber clicked the verify link. NULL means they never
            // did (or predate the column). This is what the post-verification
            // promotion delay is measured from.
            'verified_at' => 'datetime',
            // Set by the atomic claim in SendVerificationPromotionJob, never by
            // mass assignment — hence cast but deliberately absent from
            // $fillable. Non-null means the post-verification promotion has been
            // claimed (and, unless a send failed and released it, delivered).
            'verification_promotion_sent_at' => 'datetime',
            // When geography was last ATTEMPTED for `ip_address`, successful or
            // not. Like the two above it is never mass-assigned: the origin of
            // a signup is observed, never submitted.
            'geo_resolved_at' => 'datetime',
            // What the browser was. Same rule as the geo columns and absent
            // from $fillable for the same reason — it is observed, not
            // submitted, and only DeviceProfile decides its shape.
            'signup_device' => 'array',
            /*
             * The SNAPSHOT of what the offer they subscribed from promised.
             *
             * Cast and deliberately absent from $fillable, like everything else
             * about where a signup came from: these are DERIVED — the job reads
             * them off the offer the source path names — and a request must
             * never be able to state what somebody was promised.
             *
             * The boolean cast is not cosmetic: every caller asks
             * `=== true`, and MySQL hands back the int 1, which fails that
             * comparison silently. Found by SubscriptionSourceTest, 2026-12-28.
             */
            'signup_is_free_spin_offer' => 'boolean',
            'signup_free_spins_type_id' => 'integer',
            'special_offer_id'          => 'integer',
        ];
    }

    /** Unsubscribe tokens are secrets — never expose them in any response. */
    protected $hidden = [
        'unsubscribe_token',
        'promotion_unsubscribe_token',
        'verify_unsubscribe_token',
        'verification_promotion_unsubscribe_token',
    ];

    /**
     * Maps each unsubscribe category to the column holding that template's token.
     *
     * ONE token per template a subscriber can receive, so the opt-out it produces
     * can be attributed to the exact template it came from. Send-gating is global
     * (see {@see Unsubscribe::hasAny()}); this map is what makes detection precise.
     *
     * @return array<string, string>
     */
    public static function tokenColumns(): array
    {
        return [
            Unsubscribe::TYPE_SUBSCRIPTION                 => 'unsubscribe_token',
            Unsubscribe::TYPE_PROMOTION                    => 'promotion_unsubscribe_token',
            Unsubscribe::TYPE_VERIFY                       => 'verify_unsubscribe_token',
            Unsubscribe::TYPE_PROMOTION_AFTER_VERIFICATION => 'verification_promotion_unsubscribe_token',
        ];
    }

    protected static function booted(): void
    {
        // Every subscriber gets a stable, unguessable one-click unsubscribe token
        // per template (subscription, promotion, verify, promotion-after-
        // verification) so an opt-out can be attributed to the exact template it
        // came from, without ever exposing the address in the URL.
        static::creating(function (Newsletter $newsletter): void {
            foreach (self::tokenColumns() as $column) {
                if (empty($newsletter->{$column})) {
                    $newsletter->{$column} = self::generateUnsubscribeToken();
                }
            }
        });
    }

    public static function generateUnsubscribeToken(): string
    {
        return Str::random(64);
    }

    /** The opaque unsubscribe token for a given template (Unsubscribe::TYPE_*). */
    public function unsubscribeTokenFor(string $type): string
    {
        $column = self::tokenColumns()[$type] ?? 'unsubscribe_token';

        return (string) $this->{$column};
    }

    /**
     * The template an unsubscribe token belongs to, or null if it matches none.
     *
     * Compared with hash_equals against each template's token column, so the
     * exact template a subscriber unsubscribed through can be recorded. The
     * single definition used by both the one-click and the page-based endpoints.
     */
    public function unsubscribeTypeForToken(string $token): ?string
    {
        foreach (self::tokenColumns() as $type => $column) {
            $stored = (string) $this->{$column};
            if ($stored !== '' && hash_equals($stored, $token)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Resolve the subscriber a token belongs to, optionally scoped to a site.
     *
     * A single query ORs across every template's token column; tokens are
     * globally unique, so it resolves the subscriber (and, via
     * {@see unsubscribeTypeForToken()}, the template) unambiguously.
     */
    public static function findByUnsubscribeToken(string $token, ?int $siteId = null): ?self
    {
        return static::query()
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))
            ->where(function ($query) use ($token): void {
                foreach (self::tokenColumns() as $column) {
                    $query->orWhere($column, $token);
                }
            })
            ->first();
    }

    /**
     * Record WHERE this signup came from, and say whether geography is now owed.
     *
     * Called on every subscribe, including a re-subscribe by somebody already
     * on the list — a fresh opt-in is a fresh observation, and a subscriber who
     * has moved country since last year should not be filed under the old one.
     *
     * An UNCHANGED address writes nothing and returns false. That is what keeps
     * a visitor who submits the form three times from buying three lookups, and
     * it is why the method answers "is a lookup owed" rather than just mutating:
     * the decision depends on state only this row can see.
     *
     * A CHANGED address clears the previous verdict rather than keeping it
     * beside the new address. Half-stale geography — last year's city against
     * this year's IP — is worse than none, because nothing on the row says
     * which half is which.
     *
     * @param  string|null  $ip      The visitor's address, already classified as public.
     * @param  string|null  $source  Which claim it came from (SpecialOfferVisitIp::SERVER_TYPES).
     * @param  string|null  $hint    Cloudflare's own country verdict, free and instant.
     * @return bool Whether a geo lookup should be queued for this row.
     */
    /**
     * Record what the subscriber's browser was, if we learned anything.
     *
     * Written on every subscribe INCLUDING a repeat, for the same reason
     * {@see recordSignupOrigin()} is: re-subscribing is a fresh opt-in and
     * therefore a fresh observation, and somebody who has changed phone since
     * last year should not stay filed under the old one.
     *
     * A null profile never clears what is on file. "We learned nothing this
     * time" — an old client, JavaScript off, a request that carried no device
     * block — is not evidence that the previous observation was wrong, and
     * blanking it would lose the only record we have.
     *
     * @param  array<string, mixed>|null  $profile  already normalised by DeviceProfile
     */
    public function recordSignupDevice(?array $profile): void
    {
        if ($profile === null || ! SchemaGuard::hasColumn('newsletters', 'signup_device')) {
            return;
        }

        $this->forceFill(['signup_device' => $profile])->save();
    }

    public function recordSignupOrigin(?string $ip, ?string $source, ?string $hint): bool
    {
        if ($ip === null) {
            return false;
        }

        if ($this->ip_address === $ip) {
            // Same address, so the verdict on file still belongs to it. The
            // only thing worth writing is a country we did not have — the hint
            // is free, and a row sitting behind a backed-up queue should not
            // be blank when Cloudflare already said where it was.
            if ($this->country_code === null && $hint !== null) {
                $this->forceFill(['country_code' => $hint])->save();
            }

            return false;
        }

        $this->forceFill([
            'ip_address'      => $ip,
            'ip_source'       => $source,
            'country_code'    => $hint,
            'country'         => null,
            'region'          => null,
            'city'            => null,
            'geo_resolved_at' => null,
        ])->save();

        return true;
    }

    public function signupGeoIp(): ?string
    {
        return $this->ip_address;
    }

    public function signupGeoAttempted(): bool
    {
        return $this->geo_resolved_at !== null;
    }

    public function applySignupGeo(?array $geo): void
    {
        if ($geo === null) {
            // Stamped even on a miss, or every retry re-buys the same dead
            // address. Whatever country the Cloudflare hint already wrote stays.
            $this->forceFill(['geo_resolved_at' => now()])->save();

            return;
        }

        $this->forceFill(array_filter([
            'country_code' => $geo['country_code'],
            'country'      => $geo['country'],
            'region'       => $geo['region'],
            'city'         => $geo['city'],
        ], static fn (?string $value): bool => $value !== null) + [
            'geo_resolved_at' => now(),
        ])->save();
    }

    /**
     * Rows with an address and no verdict yet — what the backfill command walks.
     *
     * @param  Builder<Newsletter>  $query
     * @return Builder<Newsletter>
     */
    /** {@see \App\Models\Contracts\SignupGeoLocatable::clearSignupGeoStamp()} */
    public function clearSignupGeoStamp(): void
    {
        $this->forceFill(['geo_resolved_at' => null])->save();
    }

    public function scopeAwaitingSignupGeo(Builder $query): Builder
    {
        return $query->whereNotNull('ip_address')->whereNull('geo_resolved_at');
    }

    /**
     * Rows that WERE attempted and got no country — the ones a refused lookup
     * wrote off before {@see \App\Services\IpInfo\IpInfoUnavailable} existed.
     *
     * Deliberately separate from the scope above rather than folded into it.
     * That one is the ordinary backlog and is safe to walk; this one is a
     * REPAIR, every row of it is a billed lookup, and most of its rows on a
     * healthy system are addresses the provider genuinely cannot place. It is
     * only reached through an explicit flag.
     *
     * @param  Builder<Newsletter>  $query
     * @return Builder<Newsletter>
     */
    public function scopeWrittenOffSignupGeo(Builder $query): Builder
    {
        return $query->whereNotNull('ip_address')
            ->whereNotNull('geo_resolved_at')
            ->whereNull('country_code');
    }

    /**
     * The offer this subscription came from, or null.
     *
     * nullOnDelete, so this is null for a subscriber whose offer has since been
     * deleted — while the SNAPSHOT beside it survives. That asymmetry is the
     * point: "which offer was it" is an editorial question that may stop having
     * an answer, and "what were they promised" must never stop having one.
     */
    public function specialOffer(): BelongsTo
    {
        return $this->belongsTo(SpecialOffer::class);
    }

    /**
     * The KIND of free spins they were promised, snapshot at signup.
     *
     * restrictOnDelete, unlike the offer above: nulling this would destroy the
     * fact itself — the row would say "this person had a free-spin offer" with
     * no way to say which, and would match every free-spin template instead of
     * one. So a type cannot be deleted while any subscriber's snapshot names it.
     */
    public function signupFreeSpinsType(): BelongsTo
    {
        return $this->belongsTo(FreeSpinsType::class, 'signup_free_spins_type_id');
    }

    /**
     * {@see StatesCountry::selectedCountryCode()} — what the subscriber chose.
     *
     * Normalised on the way IN (the Form Request upper-cases before storing) so
     * this is a read, not a repair. Put through normalise() all the same,
     * because rows written by an import or by hand are not covered by that
     * guarantee and a lower-case code must not become a second country.
     */
    public function selectedCountryCode(): ?string
    {
        return Countries::normalise($this->declared_country_code);
    }

    /**
     * {@see StatesCountry::detectedCountryCode()} — where the signup address was.
     *
     * Returned WHATEVER `ip_source` says. An unattributable address — one the
     * admin greys out because it is probably our own infrastructure — is still
     * the only measurement there is, and dropping it here would move those
     * people to the Default tier without anything saying so. The resolved value
     * records that the country came from an address rather than from a person
     * ({@see EffectiveCountry::SOURCE_IP}), which is the honest signal, and the
     * send log carries it.
     */
    public function detectedCountryCode(): ?string
    {
        return Countries::normalise($this->country_code);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
