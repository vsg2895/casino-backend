<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\SchemaGuard;
use App\Models\Contracts\SignupGeoLocatable;
use App\Models\Contracts\StatesCountry;
use App\Support\Countries;
use Illuminate\Database\Eloquent\{Builder, SoftDeletes};
use Illuminate\Database\Eloquent\Relations\{HasMany, BelongsTo};
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\{Str, Carbon};
use Laravel\Sanctum\HasApiTokens;

/**
 * A forum member.
 *
 * Authenticatable, but NOT the admin `User`: separate table, separate guard,
 * separate token lifetime. See the migration for why that separation is not
 * negotiable.
 */
class ForumUser extends Authenticatable implements SignupGeoLocatable, StatesCountry
{
    use HasApiTokens, SoftDeletes;

    public const string STATUS_ACTIVE = 'active';

    public const string STATUS_MUTED = 'muted';

    public const string STATUS_BANNED = 'banned';

    /**
     * Roles. Everyone registers as ROLE_USER.
     *
     * Separate from `status` on purpose — see the migration. `role` is what the
     * account is; `status` is what moderation has done to it.
     */
    public const string ROLE_USER = 'user';

    public const string ROLE_MODERATOR = 'moderator';

    /** @var list<string> */
    public const array ROLES = [self::ROLE_USER, self::ROLE_MODERATOR];

    /**
     * How many ACCEPTED posts a member needs before their writing publishes
     * without review. Configurable per the spec; three is the default.
     */
    /**
     * Retained but no longer consulted: every member post is moderated, so
     * there is no threshold to cross. Left in place because removing a public
     * constant is a breaking change for no benefit, and it documents what the
     * setting used to mean.
     *
     * @deprecated Every member post is pre-moderated — see isPreModerated().
     */
    public const string PREMODERATION_KEY = 'forum.premoderation_threshold';

    /** Accepted posts required before a member may post links. */
    public const int LINK_TRUST_THRESHOLD = 5;

    /**
     * `role` and `status` are ABSENT deliberately.
     *
     * Registration builds this array from request input, so a fillable `role`
     * would let anyone POST themselves a moderator account. Both are set with
     * forceFill from the admin path only.
     */
    protected $fillable = [
        'site_id',
        'display_name',
        'email',
        'password',
        'avatar_path',
        /*
         * The country the member CHOSE, and the one column on this row about
         * where they are that is mass-assignable — because it is the only one
         * that was SUBMITTED. `registration_ip`, `registration_ip_source`,
         * `registration_country_code`, `registration_country`,
         * `registration_region`, `registration_city`,
         * `registration_geo_resolved_at` and `registration_device` are all
         * deliberately absent: those are observed, and a request must never be
         * able to state them. Normalised by App\Support\Countries::normalise()
         * before it reaches here, so what is stored is always a code this
         * application recognises, upper-cased.
         */
        'declared_country_code',
    ];

    /** @var list<string> */
    protected $hidden = ['password', 'remember_token', 'registration_ip'];

    protected function casts(): array
    {
        return [
            'email_verified_at'    => 'datetime',
            'marketing_consent_at' => 'datetime',
            'verification_promotion_sent_at' => 'datetime',
            'banned_until'         => 'datetime',
            'last_seen_at'         => 'datetime',
            // When geography was last ATTEMPTED for `registration_ip`,
            // successful or not. Never mass-assigned: where somebody
            // registered from is observed, never submitted.
            'registration_geo_resolved_at' => 'datetime',
            // What the browser was at registration. Observed, never submitted,
            // so it is cast but deliberately absent from $fillable; only
            // App\Support\DeviceProfile decides its shape.
            'registration_device' => 'array',
            'password'             => 'hashed',
            'trust_level'          => 'integer',
            'posts_count'          => 'integer',
            'approved_posts_count' => 'integer',
        ];
    }

    /**
     * This member's one-click opt-out token for the post-verification promotion.
     *
     * Minted on creation, like the newsletter tokens it mirrors, and never
     * regenerated: the link lives in a delivered email forever, and rotating it
     * would break the opt-out in every message already sent.
     *
     * A member has exactly ONE token because they can receive exactly one kind
     * of marketing email. A newsletter subscriber carries four, one per
     * template, which is what lets an unsubscribe record say which email it came
     * from — there is nothing to disambiguate here.
     */
    public function unsubscribeTokenFor(string $type = Unsubscribe::TYPE_PROMOTION_AFTER_VERIFICATION): string
    {
        return (string) $this->verification_promotion_unsubscribe_token;
    }

    /**
     * Resolve a member from an opt-out token, or null.
     *
     * The public unsubscribe endpoint tries the newsletter table first and falls
     * back to this. Without it the unsubscribe link in a member's promotion
     * email would resolve to nothing — a marketing email with a dead opt-out.
     */
    public static function findByUnsubscribeToken(string $token, ?int $siteId = null): ?self
    {
        if ($token === '') {
            return null;
        }

        return static::query()
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))
            ->where('verification_promotion_unsubscribe_token', $token)
            ->first();
    }

    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            if (trim((string) $user->slug) === '') {
                $user->slug = self::uniqueSlug((int) $user->site_id, (string) $user->display_name);
            }

            /*
             * The opt-out token, minted here so EVERY member has one before any
             * email can reference it. Generated at creation rather than at send
             * time because the link has to stay valid in a delivered message
             * forever — a token created per send would invalidate the previous
             * one, breaking the opt-out in every email already out there.
             */
            if (trim((string) $user->verification_promotion_unsubscribe_token) === '') {
                $user->verification_promotion_unsubscribe_token = Str::random(64);
            }
        });
    }

    /**
     * A slug that is free on this site.
     *
     * Display names are not unique and never will be — two people called "Alex"
     * both get an account. The slug is in a URL, so it has to be unique, and the
     * suffix is appended rather than the registration refused.
     */
    public static function uniqueSlug(int $siteId, string $displayName): string
    {
        $base = Str::slug($displayName) ?: 'member';
        $slug = $base;
        $n = 1;

        while (self::withTrashed()->where('site_id', $siteId)->where('slug', $slug)->exists()) {
            $slug = $base . '-' . ++$n;
        }

        return $slug;
    }

    /**
     * {@see StatesCountry::selectedCountryCode()} — what the member chose.
     *
     * Normalised on the way IN by RegisterForumUserRequest, so this is a read
     * rather than a repair. Put through normalise() all the same: rows written
     * by the admin or by hand are not covered by that guarantee, and a
     * lower-case code must not become a second country.
     */
    public function selectedCountryCode(): ?string
    {
        return Countries::normalise($this->declared_country_code);
    }

    /**
     * {@see StatesCountry::detectedCountryCode()} — where the registration was.
     *
     * Returned WHATEVER `registration_ip_source` says, for the reason the
     * newsletter's twin gives: an unattributable address is still the only
     * measurement there is, and silently dropping it would move those members to
     * the Default tier with nothing recording why. Every member who registered
     * before `registration_ip_source` existed has NULL there, and all of them
     * would be lost.
     */
    public function detectedCountryCode(): ?string
    {
        return Countries::normalise($this->registration_country_code);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function posts(): HasMany
    {
        return $this->hasMany(ForumPost::class);
    }

    /**
     * Whether this member may post at all.
     *
     * A mute expires; a ban does not. Reading `banned_until` alone would let a
     * permanent ban (null expiry) look like an expired mute, which is why
     * `status` is the authority and the timestamp only narrows it.
     */
    /** Whether this member carries any elevated role. */
    public function isStaff(): bool
    {
        return $this->role === self::ROLE_MODERATOR;
    }

    public function isSilenced(): bool
    {
        if ($this->status === self::STATUS_BANNED) {
            return true;
        }

        if ($this->status !== self::STATUS_MUTED) {
            return false;
        }

        return $this->banned_until === null || $this->banned_until->isFuture();
    }

    /**
     * Whether this member's next post skips the moderation queue.
     *
     * Reads `approved_posts_count`, never `posts_count`: posting three times is
     * not the bar, having three posts accepted is. A spammer whose every post is
     * rejected must never graduate on volume alone.
     */
    /**
     * Whether this member's posts are held for a moderator — always true.
     *
     * It used to be `approved_posts_count < threshold`, so a member who had
     * had 3 posts accepted then posted straight to the live forum. Every
     * member post is now reviewed before it appears, so this is true for
     * everybody, forever. See ForumPostService::decideStatus for the why.
     *
     * Kept as a method because it is what the API reports to the site and what
     * the site renders its "reviewed before it appears" notice from — the
     * notice must stay accurate, and now it is accurate for every member.
     */
    public function isPreModerated(): bool
    {
        return true;
    }

    /** Whether this member is trusted enough to include links. */
    public function mayPostLinks(): bool
    {
        return $this->approved_posts_count >= self::LINK_TRUST_THRESHOLD;
    }

    /** Members seen inside this window count as online. */
    public function scopeOnlineSince(Builder $query, Carbon $since): Builder
    {
        return $query->where('last_seen_at', '>=', $since);
    }

    /**
     * `registration_ip` as text, or null.
     *
     * The column is varbinary(16) — inet_pton output — because it was built to
     * be compared, not read. It is read now, on the admin's Users screen, and
     * this is the one place that knows how to turn it back. `@inet_ntop`
     * because a row truncated by an older write is a corrupt value, not an
     * exception: the screen should show no address, not fail to render.
     */
    public function registrationIpText(): ?string
    {
        $packed = $this->registration_ip;

        if (! is_string($packed) || $packed === '') {
            return null;
        }

        $text = @inet_ntop($packed);

        return $text === false ? null : $text;
    }

    /**
     * Record WHERE this registration came from, and say whether geography is owed.
     *
     * Mirrors {@see Newsletter::recordSignupOrigin()} exactly, including the
     * rule that an unchanged address writes nothing — see that method for why
     * the decision cannot live in the caller.
     *
     * @param  string|null  $ip      The member's address, already classified as public.
     * @param  string|null  $source  Which claim it came from (SpecialOfferVisitIp::SERVER_TYPES).
     * @param  string|null  $hint    Cloudflare's own country verdict, free and instant.
     * @return bool Whether a geo lookup should be queued for this member.
     */
    /**
     * Record what the member's browser was when they registered.
     *
     * Written ONCE, at registration, and never refreshed on a later sign-in:
     * unlike a newsletter subscribe — which is a fresh opt-in every time and so
     * a fresh observation — this column answers "what did they register from",
     * and overwriting it on every login would answer a different question
     * nobody asked. Last-seen state lives in `last_seen_at`.
     *
     * A null profile never clears what is on file: "we learned nothing this
     * time" is not evidence the earlier observation was wrong.
     *
     * @param  array<string, mixed>|null  $profile  already normalised by DeviceProfile
     */
    public function recordRegistrationDevice(?array $profile): void
    {
        if ($profile === null || ! SchemaGuard::hasColumn('forum_users', 'registration_device')) {
            return;
        }

        $this->forceFill(['registration_device' => $profile])->save();
    }

    public function recordRegistrationOrigin(?string $ip, ?string $source, ?string $hint): bool
    {
        if ($ip === null) {
            return false;
        }

        if ($this->registrationIpText() === $ip) {
            if ($this->registration_country_code === null && $hint !== null) {
                $this->forceFill(['registration_country_code' => $hint])->save();
            }

            return false;
        }

        $packed = @inet_pton($ip);

        if ($packed === false) {
            return false;
        }

        $this->forceFill([
            'registration_ip'              => $packed,
            'registration_ip_source'       => $source,
            'registration_country_code'    => $hint,
            'registration_country'         => null,
            'registration_region'          => null,
            'registration_city'            => null,
            'registration_geo_resolved_at' => null,
        ])->save();

        return true;
    }

    public function signupGeoIp(): ?string
    {
        return $this->registrationIpText();
    }

    public function signupGeoAttempted(): bool
    {
        return $this->registration_geo_resolved_at !== null;
    }

    public function applySignupGeo(?array $geo): void
    {
        if ($geo === null) {
            $this->forceFill(['registration_geo_resolved_at' => now()])->save();

            return;
        }

        $this->forceFill(array_filter([
            'registration_country_code' => $geo['country_code'],
            'registration_country'      => $geo['country'],
            'registration_region'       => $geo['region'],
            'registration_city'         => $geo['city'],
        ], static fn (?string $value): bool => $value !== null) + [
            'registration_geo_resolved_at' => now(),
        ])->save();
    }

    /**
     * Members with an address and no verdict yet — what the backfill walks.
     *
     * @param  Builder<ForumUser>  $query
     * @return Builder<ForumUser>
     */
    /** {@see \App\Models\Contracts\SignupGeoLocatable::clearSignupGeoStamp()} */
    public function clearSignupGeoStamp(): void
    {
        $this->forceFill(['registration_geo_resolved_at' => null])->save();
    }

    public function scopeAwaitingSignupGeo(Builder $query): Builder
    {
        return $query->whereNotNull('registration_ip')->whereNull('registration_geo_resolved_at');
    }

    /**
     * Members that WERE attempted and got no country — the ones a refused
     * lookup wrote off before {@see \App\Services\IpInfo\IpInfoUnavailable}
     * existed.
     *
     * Deliberately separate from the scope above rather than folded into it.
     * That one is the ordinary backlog and is safe to walk; this one is a
     * REPAIR, every row of it is a billed lookup, and most of its rows on a
     * healthy system are addresses the provider genuinely cannot place. It is
     * only reached through an explicit flag.
     *
     * @param  Builder<ForumUser>  $query
     * @return Builder<ForumUser>
     */
    public function scopeWrittenOffSignupGeo(Builder $query): Builder
    {
        return $query->whereNotNull('registration_ip')
            ->whereNotNull('registration_geo_resolved_at')
            ->whereNull('registration_country_code');
    }
}
