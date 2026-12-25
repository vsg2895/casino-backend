<?php

declare(strict_types=1);

namespace App\Models\Contracts;

/**
 * A row that records WHERE a person signed up from.
 *
 * Two tables answer that question and they spell it differently — a newsletter
 * subscriber carries `ip_address` / `country_code`, a forum member carries
 * `registration_ip` / `registration_country_code` on a column that is packed
 * binary rather than text. Neither spelling is wrong and neither is worth a
 * migration to unify, so the column names stay on the MODELS and
 * {@see \App\Jobs\ResolveSignupGeo} knows none of them.
 *
 * The job therefore has exactly three questions to ask, and they are the three
 * methods below.
 */
interface SignupGeoLocatable
{
    /**
     * The address to look up, in text form, or null when there is nothing to
     * look up (no address recorded, or one no provider can place).
     */
    public function signupGeoIp(): ?string;

    /**
     * Whether a lookup has already been ATTEMPTED — successful or not.
     *
     * True is a hard stop: every miss is a billed request, and the addresses
     * that miss are the ones that keep arriving, so a job retry that ignored
     * this would re-buy the same failures. Re-resolving is deliberate, and
     * clears the stamp first.
     */
    public function signupGeoAttempted(): bool;

    /**
     * Record the result and stamp the attempt.
     *
     * NULL means the lookup produced nothing, and must still stamp — see
     * above. A partial answer writes only the fields the provider actually
     * returned: an absent city is not an empty city.
     *
     * @param  array{country_code: string|null, country: string|null, region: string|null, city: string|null}|null  $geo
     */
    public function applySignupGeo(?array $geo): void;

    /**
     * Undo the attempt stamp, so this row can be resolved again.
     *
     * The REPAIR path only. `signupGeoAttempted()` is a hard stop by design —
     * every miss is a billed request — so the one way back is to state
     * explicitly that this row should be re-asked, which is what
     * `signups:resolve-geo --retry-written-off` does for rows a refused lookup
     * wrote off. It clears only the stamp: any country already on the row is
     * left alone, because such a row is not what the repair is for.
     */
    public function clearSignupGeoStamp(): void;
}
