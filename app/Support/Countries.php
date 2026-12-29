<?php

declare(strict_types=1);

namespace App\Support;

/**
 * ISO 3166-1 alpha-2, with the English name of each place.
 *
 * WHY THIS EXISTS. A subscriber may now state their own country on the signup
 * form. That answer has to be validated against a closed set — a free-text
 * country field collects "usa", "U.S.A.", "united states" and "Murica" and is
 * then worth nothing to segment on — and it has to be renderable as a name in
 * the admin, in an export and anywhere else the code alone would be a riddle.
 *
 * WHY IT IS BAKED IN RATHER THAN READ FROM ICU AT RUNTIME. The list was
 * GENERATED from this machine's ICU region data (`ResourceBundle` for `en`),
 * then written here as a literal. Reading ICU live would make the set of
 * accepted values a property of whatever ICU the container happens to ship —
 * so an image upgrade could start rejecting a country the form still offers,
 * or rename one out from under rows already stored. A literal moves when
 * somebody decides it should.
 *
 * WHAT WAS LEFT OUT, and why these and not others: ICU's 264 two-letter
 * regions include things that are not places a person lives in — the
 * groupings EU, EZ, UN and QO, the pseudo-locales XA and XB, the placeholder
 * ZZ ("Unknown Region"), and the exceptional reservations AC, CP, DG, EA, IC
 * and TA, which are dependencies already reachable under their sovereign's
 * code. XK (Kosovo) IS kept: it is user-assigned rather than official, but it
 * is what Cloudflare reports for those visitors, and a detected country the
 * list cannot hold would silently fall back to "no selection".
 *
 * NOT a database table. `countries` exists and is a different thing: it is the
 * 85-row marketing list of places the network writes casino guides for, it
 * carries a slug, a continent and a flag, and it contains a row called
 * "Europe". Validating a subscriber's own answer against it would reject most
 * of the world.
 */
final class Countries
{
    /**
     * Code => English name, sorted by code.
     *
     * @var array<string, string>
     */
    private const array NAMES = [
        'AD' => 'Andorra',
        'AE' => 'United Arab Emirates',
        'AF' => 'Afghanistan',
        'AG' => 'Antigua & Barbuda',
        'AI' => 'Anguilla',
        'AL' => 'Albania',
        'AM' => 'Armenia',
        'AO' => 'Angola',
        'AQ' => 'Antarctica',
        'AR' => 'Argentina',
        'AS' => 'American Samoa',
        'AT' => 'Austria',
        'AU' => 'Australia',
        'AW' => 'Aruba',
        'AX' => 'Åland Islands',
        'AZ' => 'Azerbaijan',
        'BA' => 'Bosnia & Herzegovina',
        'BB' => 'Barbados',
        'BD' => 'Bangladesh',
        'BE' => 'Belgium',
        'BF' => 'Burkina Faso',
        'BG' => 'Bulgaria',
        'BH' => 'Bahrain',
        'BI' => 'Burundi',
        'BJ' => 'Benin',
        'BL' => 'St. Barthélemy',
        'BM' => 'Bermuda',
        'BN' => 'Brunei',
        'BO' => 'Bolivia',
        'BQ' => 'Caribbean Netherlands',
        'BR' => 'Brazil',
        'BS' => 'Bahamas',
        'BT' => 'Bhutan',
        'BV' => 'Bouvet Island',
        'BW' => 'Botswana',
        'BY' => 'Belarus',
        'BZ' => 'Belize',
        'CA' => 'Canada',
        'CC' => 'Cocos (Keeling) Islands',
        'CD' => 'Congo - Kinshasa',
        'CF' => 'Central African Republic',
        'CG' => 'Congo - Brazzaville',
        'CH' => 'Switzerland',
        'CI' => 'Côte d’Ivoire',
        'CK' => 'Cook Islands',
        'CL' => 'Chile',
        'CM' => 'Cameroon',
        'CN' => 'China',
        'CO' => 'Colombia',
        'CQ' => 'Sark',
        'CR' => 'Costa Rica',
        'CU' => 'Cuba',
        'CV' => 'Cape Verde',
        'CW' => 'Curaçao',
        'CX' => 'Christmas Island',
        'CY' => 'Cyprus',
        'CZ' => 'Czechia',
        'DE' => 'Germany',
        'DJ' => 'Djibouti',
        'DK' => 'Denmark',
        'DM' => 'Dominica',
        'DO' => 'Dominican Republic',
        'DZ' => 'Algeria',
        'EC' => 'Ecuador',
        'EE' => 'Estonia',
        'EG' => 'Egypt',
        'EH' => 'Western Sahara',
        'ER' => 'Eritrea',
        'ES' => 'Spain',
        'ET' => 'Ethiopia',
        'FI' => 'Finland',
        'FJ' => 'Fiji',
        'FK' => 'Falkland Islands',
        'FM' => 'Micronesia',
        'FO' => 'Faroe Islands',
        'FR' => 'France',
        'GA' => 'Gabon',
        'GB' => 'United Kingdom',
        'GD' => 'Grenada',
        'GE' => 'Georgia',
        'GF' => 'French Guiana',
        'GG' => 'Guernsey',
        'GH' => 'Ghana',
        'GI' => 'Gibraltar',
        'GL' => 'Greenland',
        'GM' => 'Gambia',
        'GN' => 'Guinea',
        'GP' => 'Guadeloupe',
        'GQ' => 'Equatorial Guinea',
        'GR' => 'Greece',
        'GS' => 'South Georgia & South Sandwich Islands',
        'GT' => 'Guatemala',
        'GU' => 'Guam',
        'GW' => 'Guinea-Bissau',
        'GY' => 'Guyana',
        'HK' => 'Hong Kong SAR China',
        'HM' => 'Heard & McDonald Islands',
        'HN' => 'Honduras',
        'HR' => 'Croatia',
        'HT' => 'Haiti',
        'HU' => 'Hungary',
        'ID' => 'Indonesia',
        'IE' => 'Ireland',
        'IL' => 'Israel',
        'IM' => 'Isle of Man',
        'IN' => 'India',
        'IO' => 'British Indian Ocean Territory',
        'IQ' => 'Iraq',
        'IR' => 'Iran',
        'IS' => 'Iceland',
        'IT' => 'Italy',
        'JE' => 'Jersey',
        'JM' => 'Jamaica',
        'JO' => 'Jordan',
        'JP' => 'Japan',
        'KE' => 'Kenya',
        'KG' => 'Kyrgyzstan',
        'KH' => 'Cambodia',
        'KI' => 'Kiribati',
        'KM' => 'Comoros',
        'KN' => 'St. Kitts & Nevis',
        'KP' => 'North Korea',
        'KR' => 'South Korea',
        'KW' => 'Kuwait',
        'KY' => 'Cayman Islands',
        'KZ' => 'Kazakhstan',
        'LA' => 'Laos',
        'LB' => 'Lebanon',
        'LC' => 'St. Lucia',
        'LI' => 'Liechtenstein',
        'LK' => 'Sri Lanka',
        'LR' => 'Liberia',
        'LS' => 'Lesotho',
        'LT' => 'Lithuania',
        'LU' => 'Luxembourg',
        'LV' => 'Latvia',
        'LY' => 'Libya',
        'MA' => 'Morocco',
        'MC' => 'Monaco',
        'MD' => 'Moldova',
        'ME' => 'Montenegro',
        'MF' => 'St. Martin',
        'MG' => 'Madagascar',
        'MH' => 'Marshall Islands',
        'MK' => 'North Macedonia',
        'ML' => 'Mali',
        'MM' => 'Myanmar (Burma)',
        'MN' => 'Mongolia',
        'MO' => 'Macao SAR China',
        'MP' => 'Northern Mariana Islands',
        'MQ' => 'Martinique',
        'MR' => 'Mauritania',
        'MS' => 'Montserrat',
        'MT' => 'Malta',
        'MU' => 'Mauritius',
        'MV' => 'Maldives',
        'MW' => 'Malawi',
        'MX' => 'Mexico',
        'MY' => 'Malaysia',
        'MZ' => 'Mozambique',
        'NA' => 'Namibia',
        'NC' => 'New Caledonia',
        'NE' => 'Niger',
        'NF' => 'Norfolk Island',
        'NG' => 'Nigeria',
        'NI' => 'Nicaragua',
        'NL' => 'Netherlands',
        'NO' => 'Norway',
        'NP' => 'Nepal',
        'NR' => 'Nauru',
        'NU' => 'Niue',
        'NZ' => 'New Zealand',
        'OM' => 'Oman',
        'PA' => 'Panama',
        'PE' => 'Peru',
        'PF' => 'French Polynesia',
        'PG' => 'Papua New Guinea',
        'PH' => 'Philippines',
        'PK' => 'Pakistan',
        'PL' => 'Poland',
        'PM' => 'St. Pierre & Miquelon',
        'PN' => 'Pitcairn Islands',
        'PR' => 'Puerto Rico',
        'PS' => 'Palestinian Territories',
        'PT' => 'Portugal',
        'PW' => 'Palau',
        'PY' => 'Paraguay',
        'QA' => 'Qatar',
        'RE' => 'Réunion',
        'RO' => 'Romania',
        'RS' => 'Serbia',
        'RU' => 'Russia',
        'RW' => 'Rwanda',
        'SA' => 'Saudi Arabia',
        'SB' => 'Solomon Islands',
        'SC' => 'Seychelles',
        'SD' => 'Sudan',
        'SE' => 'Sweden',
        'SG' => 'Singapore',
        'SH' => 'St. Helena',
        'SI' => 'Slovenia',
        'SJ' => 'Svalbard & Jan Mayen',
        'SK' => 'Slovakia',
        'SL' => 'Sierra Leone',
        'SM' => 'San Marino',
        'SN' => 'Senegal',
        'SO' => 'Somalia',
        'SR' => 'Suriname',
        'SS' => 'South Sudan',
        'ST' => 'São Tomé & Príncipe',
        'SV' => 'El Salvador',
        'SX' => 'Sint Maarten',
        'SY' => 'Syria',
        'SZ' => 'Eswatini',
        'TC' => 'Turks & Caicos Islands',
        'TD' => 'Chad',
        'TF' => 'French Southern Territories',
        'TG' => 'Togo',
        'TH' => 'Thailand',
        'TJ' => 'Tajikistan',
        'TK' => 'Tokelau',
        'TL' => 'Timor-Leste',
        'TM' => 'Turkmenistan',
        'TN' => 'Tunisia',
        'TO' => 'Tonga',
        'TR' => 'Türkiye',
        'TT' => 'Trinidad & Tobago',
        'TV' => 'Tuvalu',
        'TW' => 'Taiwan',
        'TZ' => 'Tanzania',
        'UA' => 'Ukraine',
        'UG' => 'Uganda',
        'UM' => 'U.S. Outlying Islands',
        'US' => 'United States',
        'UY' => 'Uruguay',
        'UZ' => 'Uzbekistan',
        'VA' => 'Vatican City',
        'VC' => 'St. Vincent & Grenadines',
        'VE' => 'Venezuela',
        'VG' => 'British Virgin Islands',
        'VI' => 'U.S. Virgin Islands',
        'VN' => 'Vietnam',
        'VU' => 'Vanuatu',
        'WF' => 'Wallis & Futuna',
        'WS' => 'Samoa',
        'XK' => 'Kosovo',
        'YE' => 'Yemen',
        'YT' => 'Mayotte',
        'ZA' => 'South Africa',
        'ZM' => 'Zambia',
        'ZW' => 'Zimbabwe',
    ];

    /**
     * Every code, for a validation rule.
     *
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::NAMES);
    }

    /**
     * The continent each country belongs to, keyed by the SAME codes as
     * {@see self::NAMES} and valued with the SAME slugs the `continents` table
     * uses — `europe`, `america`, `africa`, `asia`, `australia-oceania`, plus
     * `antarctica` for the five uninhabited territories that table has no row
     * for.
     *
     * ── WHY THIS LIVES HERE AND NOT IN THE DATABASE ────────────────────────
     *
     * Email targeting asks one question of a subscriber's country: IS IT
     * EUROPEAN. The obvious place to ask it is `countries.continent_id`, and
     * that is the wrong place for two reasons.
     *
     * First, `countries` is a MARKETING LIST, not a reference list. It held 84
     * of the world's countries when this was written, with most of Europe
     * absent — Spain, France, Iceland and Albania among them — so a subscriber
     * declaring Spain was not European as far as any query could tell.
     * (CompleteEuropeCountrySeeder closes that gap for Europe; it does not
     * change the fact that the list is editable and partial.)
     *
     * Second, and worse: that table is EDITED BY OPERATORS. Positions are
     * reordered and rows are switched off from the admin as a matter of course.
     * Deriving "is this person European" from it means that hiding Germany from
     * a public country grid silently re-routes Germany's email to the Default
     * tier — a content decision quietly changing who receives what. Reference
     * data and editorial data must not be the same rows.
     *
     * So the authority on where a country IS sits beside the authority on what
     * it is CALLED, which is this class, and the marketing grid stays free to
     * be edited without consequence. The two are checked against each other by
     * CountryContinentTest, which asserts every coded row of `countries` agrees
     * with the map below — 83 of them did on 2026-12-28, the only exceptions
     * being the two pseudo-rows (`europe` and `worldwide`), which are not
     * countries.
     *
     * ── THE FOUR CODES THAT COULD GO EITHER WAY ────────────────────────────
     *
     * Turkey, Cyprus and Russia span two continents, and Kazakhstan,
     * Azerbaijan, Armenia and Georgia are placed differently by different
     * standards. Each is resolved the way the operator's own `countries` table
     * already resolved it — TR, CY and RU in `europe`; AZ, KZ, AM and GE in
     * `asia` — so the two never disagree about a country the operator has an
     * opinion on.
     *
     * Grouped by UN M49 / CLDR territory containment otherwise. ICU is not read
     * at runtime for exactly the reason {@see self::NAMES} is not: a container
     * upgrade must not be able to move a country between continents under rows
     * already targeted.
     *
     * @var array<string, string>
     */
    private const array CONTINENTS = [
        'AD' => 'europe',
        'AE' => 'asia',
        'AF' => 'asia',
        'AG' => 'america',
        'AI' => 'america',
        'AL' => 'europe',
        'AM' => 'asia',
        'AO' => 'africa',
        'AQ' => 'antarctica',
        'AR' => 'america',
        'AS' => 'australia-oceania',
        'AT' => 'europe',
        'AU' => 'australia-oceania',
        'AW' => 'america',
        'AX' => 'europe',
        'AZ' => 'asia',
        'BA' => 'europe',
        'BB' => 'america',
        'BD' => 'asia',
        'BE' => 'europe',
        'BF' => 'africa',
        'BG' => 'europe',
        'BH' => 'asia',
        'BI' => 'africa',
        'BJ' => 'africa',
        'BL' => 'america',
        'BM' => 'america',
        'BN' => 'asia',
        'BO' => 'america',
        'BQ' => 'america',
        'BR' => 'america',
        'BS' => 'america',
        'BT' => 'asia',
        'BV' => 'antarctica',
        'BW' => 'africa',
        'BY' => 'europe',
        'BZ' => 'america',
        'CA' => 'america',
        'CC' => 'australia-oceania',
        'CD' => 'africa',
        'CF' => 'africa',
        'CG' => 'africa',
        'CH' => 'europe',
        'CI' => 'africa',
        'CK' => 'australia-oceania',
        'CL' => 'america',
        'CM' => 'africa',
        'CN' => 'asia',
        'CO' => 'america',
        'CQ' => 'europe',
        'CR' => 'america',
        'CU' => 'america',
        'CV' => 'africa',
        'CW' => 'america',
        'CX' => 'australia-oceania',
        'CY' => 'europe',
        'CZ' => 'europe',
        'DE' => 'europe',
        'DJ' => 'africa',
        'DK' => 'europe',
        'DM' => 'america',
        'DO' => 'america',
        'DZ' => 'africa',
        'EC' => 'america',
        'EE' => 'europe',
        'EG' => 'africa',
        'EH' => 'africa',
        'ER' => 'africa',
        'ES' => 'europe',
        'ET' => 'africa',
        'FI' => 'europe',
        'FJ' => 'australia-oceania',
        'FK' => 'america',
        'FM' => 'australia-oceania',
        'FO' => 'europe',
        'FR' => 'europe',
        'GA' => 'africa',
        'GB' => 'europe',
        'GD' => 'america',
        'GE' => 'asia',
        'GF' => 'america',
        'GG' => 'europe',
        'GH' => 'africa',
        'GI' => 'europe',
        'GL' => 'america',
        'GM' => 'africa',
        'GN' => 'africa',
        'GP' => 'america',
        'GQ' => 'africa',
        'GR' => 'europe',
        'GS' => 'antarctica',
        'GT' => 'america',
        'GU' => 'australia-oceania',
        'GW' => 'africa',
        'GY' => 'america',
        'HK' => 'asia',
        'HM' => 'antarctica',
        'HN' => 'america',
        'HR' => 'europe',
        'HT' => 'america',
        'HU' => 'europe',
        'ID' => 'asia',
        'IE' => 'europe',
        'IL' => 'asia',
        'IM' => 'europe',
        'IN' => 'asia',
        'IO' => 'africa',
        'IQ' => 'asia',
        'IR' => 'asia',
        'IS' => 'europe',
        'IT' => 'europe',
        'JE' => 'europe',
        'JM' => 'america',
        'JO' => 'asia',
        'JP' => 'asia',
        'KE' => 'africa',
        'KG' => 'asia',
        'KH' => 'asia',
        'KI' => 'australia-oceania',
        'KM' => 'africa',
        'KN' => 'america',
        'KP' => 'asia',
        'KR' => 'asia',
        'KW' => 'asia',
        'KY' => 'america',
        'KZ' => 'asia',
        'LA' => 'asia',
        'LB' => 'asia',
        'LC' => 'america',
        'LI' => 'europe',
        'LK' => 'asia',
        'LR' => 'africa',
        'LS' => 'africa',
        'LT' => 'europe',
        'LU' => 'europe',
        'LV' => 'europe',
        'LY' => 'africa',
        'MA' => 'africa',
        'MC' => 'europe',
        'MD' => 'europe',
        'ME' => 'europe',
        'MF' => 'america',
        'MG' => 'africa',
        'MH' => 'australia-oceania',
        'MK' => 'europe',
        'ML' => 'africa',
        'MM' => 'asia',
        'MN' => 'asia',
        'MO' => 'asia',
        'MP' => 'australia-oceania',
        'MQ' => 'america',
        'MR' => 'africa',
        'MS' => 'america',
        'MT' => 'europe',
        'MU' => 'africa',
        'MV' => 'asia',
        'MW' => 'africa',
        'MX' => 'america',
        'MY' => 'asia',
        'MZ' => 'africa',
        'NA' => 'africa',
        'NC' => 'australia-oceania',
        'NE' => 'africa',
        'NF' => 'australia-oceania',
        'NG' => 'africa',
        'NI' => 'america',
        'NL' => 'europe',
        'NO' => 'europe',
        'NP' => 'asia',
        'NR' => 'australia-oceania',
        'NU' => 'australia-oceania',
        'NZ' => 'australia-oceania',
        'OM' => 'asia',
        'PA' => 'america',
        'PE' => 'america',
        'PF' => 'australia-oceania',
        'PG' => 'australia-oceania',
        'PH' => 'asia',
        'PK' => 'asia',
        'PL' => 'europe',
        'PM' => 'america',
        'PN' => 'australia-oceania',
        'PR' => 'america',
        'PS' => 'asia',
        'PT' => 'europe',
        'PW' => 'australia-oceania',
        'PY' => 'america',
        'QA' => 'asia',
        'RE' => 'africa',
        'RO' => 'europe',
        'RS' => 'europe',
        'RU' => 'europe',
        'RW' => 'africa',
        'SA' => 'asia',
        'SB' => 'australia-oceania',
        'SC' => 'africa',
        'SD' => 'africa',
        'SE' => 'europe',
        'SG' => 'asia',
        'SH' => 'africa',
        'SI' => 'europe',
        'SJ' => 'europe',
        'SK' => 'europe',
        'SL' => 'africa',
        'SM' => 'europe',
        'SN' => 'africa',
        'SO' => 'africa',
        'SR' => 'america',
        'SS' => 'africa',
        'ST' => 'africa',
        'SV' => 'america',
        'SX' => 'america',
        'SY' => 'asia',
        'SZ' => 'africa',
        'TC' => 'america',
        'TD' => 'africa',
        'TF' => 'antarctica',
        'TG' => 'africa',
        'TH' => 'asia',
        'TJ' => 'asia',
        'TK' => 'australia-oceania',
        'TL' => 'asia',
        'TM' => 'asia',
        'TN' => 'africa',
        'TO' => 'australia-oceania',
        'TR' => 'europe',
        'TT' => 'america',
        'TV' => 'australia-oceania',
        'TW' => 'asia',
        'TZ' => 'africa',
        'UA' => 'europe',
        'UG' => 'africa',
        'UM' => 'australia-oceania',
        'US' => 'america',
        'UY' => 'america',
        'UZ' => 'asia',
        'VA' => 'europe',
        'VC' => 'america',
        'VE' => 'america',
        'VG' => 'america',
        'VI' => 'america',
        'VN' => 'asia',
        'VU' => 'australia-oceania',
        'WF' => 'australia-oceania',
        'WS' => 'australia-oceania',
        'XK' => 'europe',
        'YE' => 'asia',
        'YT' => 'africa',
        'ZA' => 'africa',
        'ZM' => 'africa',
        'ZW' => 'africa',
    ];

    /** The continent slug Europe is filed under, and the only tier that asks. */
    public const string CONTINENT_EUROPE = 'europe';

    /**
     * The continent slug for a code, or null for anything unrecognised.
     *
     * Normalised through {@see self::normalise()}, so a stored value, a
     * `cf-ipcountry` header and something typed into a form all answer the
     * same.
     */
    public static function continentOf(?string $code): ?string
    {
        $key = self::normalise($code);

        return $key === null ? null : (self::CONTINENTS[$key] ?? null);
    }

    /**
     * Whether this country is in Europe.
     *
     * The ONE definition behind the selector's Europe tier. An unknown or
     * unstated country is NOT European — it falls to the Default tier, which is
     * what "unknown country goes directly to C" means.
     */
    public static function isEuropean(?string $code): bool
    {
        return self::continentOf($code) === self::CONTINENT_EUROPE;
    }

    /** Code => name, for a dropdown or an export legend. */
    public static function all(): array
    {
        return self::NAMES;
    }

    /**
     * The name for a code, or null.
     *
     * Case-insensitive and whitespace-tolerant because the input can be a
     * stored value, a `cf-ipcountry` header or something typed into a form,
     * and null for anything unrecognised — including the empty string, which
     * is what an untouched `<select>` posts.
     */
    public static function name(?string $code): ?string
    {
        $key = strtoupper(trim((string) $code));

        return self::NAMES[$key] ?? null;
    }

    /** Whether this is a code we accept. {@see name()} for the normalisation. */
    public static function isValid(?string $code): bool
    {
        return self::name($code) !== null;
    }

    /**
     * The stored form of a submitted value, or null.
     *
     * One place decides that, so the request, the job and anything importing
     * rows cannot disagree about whether "de" and "DE" are the same country.
     */
    public static function normalise(?string $code): ?string
    {
        $key = strtoupper(trim((string) $code));

        return isset(self::NAMES[$key]) ? $key : null;
    }
}
