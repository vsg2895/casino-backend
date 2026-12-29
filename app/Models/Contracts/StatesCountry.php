<?php

declare(strict_types=1);

namespace App\Models\Contracts;

/**
 * A row that carries BOTH answers to "which country is this person in".
 *
 * There are always two of them and they are different kinds of fact:
 *
 *   SELECTED  the person said so, on a form. A CLAIM.
 *   DETECTED  a geo provider placed their address. A MEASUREMENT.
 *
 * The interesting case is when they DISAGREE — an address in Frankfurt and a
 * subscriber who says Austria is either a traveller or a VPN — so the two are
 * stored separately and neither is ever written over the other. See the
 * `declared_country_code` migration, which argues that at length.
 *
 * Two tables answer this and, as with {@see SignupGeoLocatable}, they spell it
 * differently: a subscriber carries `declared_country_code` / `country_code`, a
 * member carries `declared_country_code` / `registration_country_code`. Neither
 * spelling is wrong and neither is worth a migration to unify, so the column
 * names stay on the MODELS and {@see \App\Support\EffectiveCountry} knows none
 * of them.
 *
 * Both methods return an ISO 3166-1 alpha-2 code already normalised by
 * {@see \App\Support\Countries::normalise()}, or null for "not stated" /
 * "not placed". NULL IS THE NORMAL CASE for the selected one: the form field is
 * optional by product decision, and most rows will never carry it.
 */
interface StatesCountry
{
    /** The country this person CHOSE on a form, or null if they chose none. */
    public function selectedCountryCode(): ?string;

    /** The country a geo lookup placed them in, or null if none ever did. */
    public function detectedCountryCode(): ?string;
}
