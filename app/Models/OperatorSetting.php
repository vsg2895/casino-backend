<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The parent brand every site in this network is operated by.
 *
 * ONE ROW for the whole platform — there is no `site_id` — fetched through
 * {@see current()}. The same shape as {@see VerificationPromotionEmail}, which
 * is the other global row in this codebase, so the admin never has to create
 * anything before it can be edited.
 *
 * ── What it is for ──────────────────────────────────────────────────────────
 *
 * Per-site branding stays exactly as it was: the header, the sender name and
 * address, and {{site_name}} in the body all still name the site somebody
 * actually subscribed to. What this adds is the one line that says who is
 * behind it, and the single domain the verify link points at.
 *
 * ── Why the verify URL is built from here ───────────────────────────────────
 *
 * {@see verifyUrl()} is the one place that decides it, and it answers the
 * operator's domain for every site. A confirmation link is the one link in the
 * network a subscriber is asked to trust before they trust anything else, so it
 * resolves on the brand that answers for it — see the note on that method for
 * what this costs.
 */
class OperatorSetting extends Model
{
    protected $fillable = [
        'operator_name',
        'operator_domain',
        'operator_address',
        'operator_line_enabled',
    ];

    /** Used when the row has never been saved — and as the admin form's reset. */
    public const string DEFAULT_NAME = 'Winpalack';

    public const string DEFAULT_DOMAIN = 'winpalack.com';

    protected function casts(): array
    {
        return [
            'operator_line_enabled' => 'boolean',
        ];
    }

    /**
     * The singleton row, created with defaults on first access.
     *
     * Mirrors `VerificationPromotionEmail::current()`. Not memoised: a queued
     * send and a web request are different processes, and within one process
     * the row is a single primary-key read.
     */
    public static function current(): self
    {
        return static::query()->firstOrCreate([], self::defaults());
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'operator_name'   => self::DEFAULT_NAME,
            'operator_domain' => self::DEFAULT_DOMAIN,
            // Empty on purpose. The templates used to carry a made-up
            // "123 Example Street, City 00000, Country"; an invented identity
            // line is worse than none, so this stays blank until a person
            // types the real one into the admin.
            'operator_address'      => null,
            'operator_line_enabled' => true,
        ];
    }

    /** The brand name, never empty — a blank field falls back to the default. */
    public function name(): string
    {
        $name = trim((string) $this->operator_name);

        return $name !== '' ? $name : self::DEFAULT_NAME;
    }

    /**
     * The bare host the verify link resolves on, with any scheme, path or
     * trailing slash an operator pasted in stripped off.
     *
     * Coalesced the same way as the name: an empty domain here would produce
     * `https:///verify/<token>`, which is not a link, in the one email that
     * exists to be clicked.
     */
    public function domain(): string
    {
        $domain = (string) Str::of((string) $this->operator_domain)
            ->trim()
            ->replaceMatches('#^https?://#i', '')
            ->before('/')
            ->trim();

        return $domain !== '' ? $domain : self::DEFAULT_DOMAIN;
    }

    /** The postal address, or '' — never a placeholder standing in for one. */
    public function address(): string
    {
        return trim((string) $this->operator_address);
    }

    /**
     * The absolute double opt-in verify URL for a token, on the OPERATOR's
     * domain whatever site the subscriber came from.
     *
     * THE TRADE-OFF, recorded because it is not free: the link domain no longer
     * matches the From domain, which some filters read as a weak signal, and
     * every already-sent email points at a per-site domain instead. Both are
     * handled — each site keeps its own `/verify/[token]` page, so old links go
     * on working — and what is bought is that one host serves the confirmation
     * for the whole network, so a subscriber who checks where the link goes
     * sees the brand that answers for it.
     */
    public function verifyUrl(string $token): string
    {
        return 'https://' . $this->domain() . '/verify/' . Str::of($token)->trim();
    }

    /**
     * Whether this site shows the "operated by" line: the network switch,
     * overridden by the site's own choice when it has made one.
     */
    public function lineEnabledFor(?Site $site): bool
    {
        return match ($site?->operatorLineMode()) {
            Site::OPERATOR_LINE_ON  => true,
            Site::OPERATOR_LINE_OFF => false,
            default                 => (bool) $this->operator_line_enabled,
        };
    }

    /**
     * The sentence itself, or '' when it is switched off for this site.
     *
     * Empty rather than omitted so `{{operator_line}}` can sit in any template
     * field and simply disappear — a template must never render the raw
     * placeholder, and must never render a dangling "is operated by ." either,
     * which is why a site with no name produces nothing at all.
     */
    public function lineFor(?Site $site): string
    {
        $siteName = trim((string) $site?->name);

        if ($siteName === '' || ! $this->lineEnabledFor($site)) {
            return '';
        }

        return $siteName . ' is operated by ' . $this->name() . '.';
    }

    /**
     * The four placeholders every template gains, for one site.
     *
     * One method so the live preview, "send test" and a real send cannot
     * resolve them differently — the same reason each email service has a
     * single `context()`.
     *
     * @return array<string, string>
     */
    public function placeholders(?Site $site): array
    {
        return [
            'operator_name'    => $this->name(),
            'operator_domain'  => $this->domain(),
            'operator_address' => $this->address(),
            'operator_line'    => $this->lineFor($site),
        ];
    }
}
