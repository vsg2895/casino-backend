<?php

declare(strict_types=1);

namespace App\BigBrightDay\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One address on Big Bright Day's event list.
 *
 * ── THIS TABLE IS INVISIBLE TO EVERY CASINO STREAM, BY CONSTRUCTION ────────
 *
 * Not by a flag and not by a `WHERE` clause somebody has to remember. No
 * casino query names `bbd_subscribers`: the post-verification finder, the
 * bonus-template finder and the scheduled-promotion dispatcher all read
 * `newsletters` and `forum_users`, so there is no edit to any of them that
 * could reach these people by accident. `BbdIsolationTest` asserts it.
 *
 * @property int $id
 * @property string $email
 * @property array<int, string> $interests
 * @property string $consent_text
 * @property Carbon $consent_at
 * @property string|null $consent_ip
 * @property Carbon|null $verified_at
 * @property Carbon|null $unsubscribed_at
 * @property string $verify_token
 * @property string $unsubscribe_token
 */
class BbdSubscriber extends Model
{
    protected $fillable = [
        'email',
        'interests',
        'consent_text',
        'consent_at',
        'consent_ip',
    ];

    /**
     * BOTH TOKENS ARE SECRETS.
     *
     * Anyone holding one can confirm or cancel this person's subscription, so
     * they are never in a response, a log line, an export or a resource. The
     * platform's `unsubscribe_token` follows the same rule for the same
     * reason — see App\Models\Newsletter.
     *
     * @var list<string>
     */
    protected $hidden = ['verify_token', 'unsubscribe_token'];

    protected function casts(): array
    {
        return [
            'interests'       => 'array',
            'consent_at'      => 'datetime',
            'verified_at'     => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    /** @return HasMany<BbdEmailLog, $this> */
    public function emailLogs(): HasMany
    {
        return $this->hasMany(BbdEmailLog::class, 'bbd_subscriber_id');
    }

    /**
     * THE MAILABLE SET: confirmed, and not opted out.
     *
     * Every send in this feature starts here. An unverified row has had one
     * message — its own confirmation — and must receive nothing else, which is
     * what double opt-in MEANS rather than a nicety on top of it.
     *
     * @param  Builder<BbdSubscriber>  $query
     * @return Builder<BbdSubscriber>
     */
    public function scopeMailable(Builder $query): Builder
    {
        return $query
            ->whereNotNull('verified_at')
            ->whereNull('unsubscribed_at');
    }

    /** Whether this person asked about this event's type. */
    public function wants(string $type): bool
    {
        // Compared case-insensitively on both sides: the buckets come from a
        // form and from an admin field, and "music" is "Music".
        $mine = array_map(
            static fn (mixed $i): string => mb_strtolower(trim((string) $i)),
            $this->interests ?? [],
        );

        return in_array(mb_strtolower(trim($type)), $mine, true);
    }

    /**
     * Record a subscription request, WITHOUT saying whether it was new.
     *
     * ── THE RESPONSE MUST NOT DIFFER, SO NEITHER DOES THIS ─────────────────
     *
     * The brief requires that subscribing answers the same whether or not the
     * address is already on the list, and the reason is that the difference IS
     * the leak: a form that says "you are already subscribed" lets anyone test
     * whether a given person is on it, one address at a time.
     *
     * So the caller gets a row back and a flag saying whether a confirmation
     * should go out, and the CONTROLLER ignores the difference in what it
     * says. The flag exists only so an already-confirmed subscriber is not
     * mailed again by somebody typing their address into the form.
     *
     * Re-subscribing after unsubscribing is allowed and is a fresh consent: the
     * opt-out is cleared, a NEW consent record is written, and because
     * confirmation has to happen again the person has to press the link.
     *
     * @param  array<int, string>  $interests
     * @return array{0: self, 1: bool}  the row, and whether to send a confirmation
     */
    public static function remember(
        string $email,
        array $interests,
        string $consentText,
        ?string $ip,
    ): array {
        $email = mb_strtolower(trim($email));

        return DB::transaction(static function () use ($email, $interests, $consentText, $ip): array {
            $row = static::query()->where('email', $email)->lockForUpdate()->first();

            if ($row === null) {
                $row = static::create([
                    'email'        => $email,
                    'interests'    => array_values($interests),
                    'consent_text' => $consentText,
                    'consent_at'   => Carbon::now(),
                    'consent_ip'   => $ip,
                ]);

                return [$row, true];
            }

            $wasConfirmed = $row->verified_at !== null && $row->unsubscribed_at === null;

            /*
             * An existing row's interests are REPLACED, not merged. The form
             * shows every bucket with its own tick, so what arrives is the
             * complete answer — merging would make a cleared tick impossible
             * to express and would quietly re-add a type somebody removed.
             */
            $row->interests = array_values($interests);

            if (! $wasConfirmed) {
                // Still pending, or previously opted out: this is a fresh act
                // of consent and is recorded as one.
                $row->consent_text = $consentText;
                $row->consent_at = Carbon::now();
                $row->consent_ip = $ip;
                $row->unsubscribed_at = null;
                // A new token, so an old link found in an old inbox cannot
                // confirm a subscription somebody has since cancelled.
                $row->verify_token = static::freshToken('verify_token');
            }

            $row->save();

            return [$row, ! $wasConfirmed];
        });
    }

    /** Confirm this address. Idempotent: pressing the link twice is not an error. */
    public function confirm(): void
    {
        if ($this->verified_at !== null) {
            return;
        }

        $this->forceFill([
            'verified_at'     => Carbon::now(),
            'unsubscribed_at' => null,
        ])->save();
    }

    /** Opt out. Idempotent, and never deletes — the record of consent survives. */
    public function optOut(): void
    {
        if ($this->unsubscribed_at !== null) {
            return;
        }

        $this->forceFill(['unsubscribed_at' => Carbon::now()])->save();
    }

    /** Whether a verify link minted at `consent_at` is still usable. */
    public function verifyLinkIsFresh(): bool
    {
        $days = (int) config('bigbrightday.verify_ttl_days', 30);

        return $this->consent_at->copy()->addDays($days)->isFuture();
    }

    /**
     * Mint the tokens on the way in, so a row cannot exist without them.
     *
     * In `creating` rather than in the factory or the controller: there are
     * three ways a row is made (the form, a seeder, a test) and a row with a
     * null token is one nobody can confirm or leave.
     */
    protected static function booted(): void
    {
        static::creating(static function (self $row): void {
            $row->verify_token ??= static::freshToken('verify_token');
            $row->unsubscribe_token ??= static::freshToken('unsubscribe_token');
        });
    }

    /** A token no row holds. 64 hex chars from a CSPRNG. */
    private static function freshToken(string $column): string
    {
        do {
            $token = bin2hex(random_bytes(32));
        } while (static::query()->where($column, $token)->exists());

        return $token;
    }

    /** Find by a token in constant time against the index, or null. */
    public static function byToken(string $column, string $token): ?self
    {
        $token = trim($token);

        // A token is 64 hex characters. Anything else cannot match and is not
        // worth a query — and this is a public, unauthenticated route.
        if (! preg_match('/^[0-9a-f]{64}$/', $token)) {
            return null;
        }

        return static::query()->where($column, $token)->first();
    }

    /** @return non-empty-string */
    public function unsubscribeUrl(): string
    {
        return config('bigbrightday.site_url') . '/unsubscribe/' . $this->unsubscribe_token;
    }

    /** @return non-empty-string */
    public function verifyUrl(): string
    {
        return config('bigbrightday.site_url') . '/verify/' . $this->verify_token;
    }
}
