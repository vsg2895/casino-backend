<?php

declare(strict_types=1);

namespace App\Support\Spreadsheet;

use App\Models\CasinoDetail;

/**
 * The column set for the operator-profile spreadsheet — THE single definition.
 *
 * Export writes it and import reads it, both through this class, so the file you
 * download and the file the importer expects cannot drift apart. Adding a
 * profile field means one entry here plus the migration; neither the exporter
 * nor the importer changes.
 *
 * Three cell conventions, all chosen so a human editing in Excel is not fighting
 * the format:
 *
 *  - LIST fields are comma-separated in one cell ("Visa, Skrill, Bitcoin").
 *  - TRISTATE fields accept yes/no/true/false/1/0, and a BLANK cell means "not
 *    checked" — which is a different claim from "no", and the difference is
 *    preserved end to end.
 *  - Everything else is plain text.
 *
 * A blank cell always means NULL, never "leave whatever is already stored".
 * That is the only coherent rule for a full-sheet round trip: the export hands
 * back the complete current picture, so what comes back IS the intended state,
 * and a blank that silently kept an old value would make clearing a wrong figure
 * impossible from the sheet.
 */
final class CasinoProfileSheet
{
    /** Written by the export, matched by the import. Slug is the row key. */
    public const string KEY_COLUMN = 'casino_slug';

    /**
     * The countries column, which is NOT one of {@see fields()} and must not be.
     *
     * ── IT IS NOT A PROFILE FIELD ──────────────────────────────────────────
     *
     * Every entry in fields() is a column on `casino_details` and is written by
     * one updateOrCreate. This one is the `casino_country` PIVOT — a different
     * table, a different write, and a different cache consequence (a country
     * attachment changes which public pages list the casino, which a profile
     * edit does not). Folding it into fields() would mean the attribute array
     * handed to the model carried a key the model has no column for.
     *
     * ── AND THE BLANK RULE CANNOT APPLY TO IT ──────────────────────────────
     *
     * This sheet's rule is "a blank cell means NULL", and the importer gets
     * there by treating a MISSING COLUMN as a blank one — which is right for a
     * profile field, where clearing a figure is the intended way to correct it.
     *
     * Applied to countries it would be a disaster: importing any older sheet,
     * exported before this column existed, would silently DETACH every country
     * from every casino in the file. So the importer distinguishes the two
     * cases for this column alone — a column that is ABSENT leaves the
     * attachments untouched, and only a column that is PRESENT and blank
     * clears them. {@see \App\Services\CasinoProfileImportService}
     */
    public const string COUNTRIES_COLUMN = 'countries';

    public const string COUNTRIES_HEADING = 'Countries (comma separated)';

    /**
     * Identifier columns. Read-only context for the editor — the importer keys
     * on the slug and ignores the rest, so renaming a casino in the sheet does
     * nothing and cannot corrupt anything.
     *
     * @return array<string, string>
     */
    public static function identifiers(): array
    {
        return [
            self::KEY_COLUMN => 'Casino slug (do not edit)',
            'casino_name'    => 'Casino name (do not edit)',
        ];
    }

    /**
     * Editable profile columns: field => [human heading, kind].
     *
     * Order is the order the columns appear in the file, grouped the way the
     * admin form and the public page group them, so an editor reading across the
     * sheet is reading the same story the visitor will.
     *
     * @return array<string, array{0: string, 1: 'text'|'int'|'list'|'tristate'}>
     */
    public static function fields(): array
    {
        return [
            // General
            'established_year'     => ['Established (year)', 'int'],
            'company'              => ['Operating company', 'text'],
            'licences'             => ['Licences (comma separated)', 'list'],
            'currencies'           => ['Currencies (comma separated)', 'list'],

            // Payments
            'payment_methods'      => ['Payment methods (comma separated)', 'list'],
            'min_deposit'          => ['Minimum deposit', 'text'],
            'min_withdrawal'       => ['Minimum withdrawal', 'text'],
            'withdrawal_limit'     => ['Withdrawal limit', 'text'],
            'pending_time'         => ['Pending time', 'text'],
            'withdrawal_time'      => ['Withdrawal time', 'text'],
            'verification_speed'   => ['Verification speed', 'text'],
            'deposit_fees'         => ['Deposit fees (yes/no)', 'tristate'],
            'withdrawal_fees'      => ['Withdrawal fees (yes/no)', 'tristate'],

            // Games
            'game_providers'       => ['Game providers (comma separated)', 'list'],
            'rng_tested'           => ['RNG tested (yes/no)', 'tristate'],
            'progressive_jackpots' => ['Progressive jackpots (yes/no)', 'tristate'],

            // Support
            'live_chat'            => ['Live chat (yes/no)', 'tristate'],
            'email_support'        => ['Email support (yes/no)', 'tristate'],
            'support_email'        => ['Support email', 'text'],
            'support_languages'    => ['Support languages (comma separated)', 'list'],

            // Safer play
            'tool_deposit_limit'   => ['Tool: deposit limit (yes/no)', 'tristate'],
            'tool_loss_limit'      => ['Tool: loss limit (yes/no)', 'tristate'],
            'tool_session_limit'   => ['Tool: session limit (yes/no)', 'tristate'],
            'tool_reality_check'   => ['Tool: reality check (yes/no)', 'tristate'],
            'tool_withdrawal_lock' => ['Tool: withdrawal lock (yes/no)', 'tristate'],
            'tool_self_exclusion'  => ['Tool: self-exclusion (yes/no)', 'tristate'],
        ];
    }

    /**
     * Header row: the identifiers, then COUNTRIES, then the profile fields.
     *
     * Countries sits third rather than at the end because it is the column an
     * editor is most likely to have come for, and because it belongs with
     * "which casino is this" rather than with "what does its cashier do".
     *
     * @return list<string>
     */
    public static function headings(): array
    {
        return [
            ...array_values(self::identifiers()),
            self::COUNTRIES_HEADING,
            ...array_map(static fn (array $spec): string => $spec[0], self::fields()),
        ];
    }

    /**
     * One export row for a casino, using its stored profile when it has one.
     *
     * `$countries` are the NAMES attached to the casino, already ordered. They
     * are passed in rather than read off a relation here, so this class stays
     * a pure column definition and the caller keeps control of the query —
     * which matters, because the export streams and a lazy relation read here
     * would be one query per row.
     *
     * @param  list<string>  $countries
     * @return list<string>
     */
    public static function row(string $slug, string $name, ?CasinoDetail $detail, array $countries = []): array
    {
        $cells = [$slug, $name, implode(', ', $countries)];

        foreach (self::fields() as $field => [, $kind]) {
            $cells[] = self::toCell($detail?->{$field}, $kind);
        }

        return $cells;
    }

    /**
     * The country NAMES in a cell, trimmed and de-duplicated, in sheet order.
     *
     * Names and not codes or ids: this file is edited by a person, and "Malta"
     * is checkable at a glance where "MT" and "134" are not. Resolution back to
     * rows is the importer's job and is case-insensitive.
     *
     * @return list<string>
     */
    public static function parseCountries(string $raw): array
    {
        $names = array_map(
            static fn (string $part): string => trim($part),
            explode(',', $raw),
        );

        return array_values(array_unique(array_filter(
            $names,
            static fn (string $part): bool => $part !== '',
        )));
    }

    /** A stored value as the string that belongs in a cell. */
    private static function toCell(mixed $value, string $kind): string
    {
        if ($value === null) {
            return '';
        }

        return match ($kind) {
            'list'     => is_array($value) ? implode(', ', $value) : '',
            // Written back as the same words the heading asks for, so a
            // round-tripped file re-imports identically.
            'tristate' => $value ? 'yes' : 'no',
            default    => (string) $value,
        };
    }

    /**
     * Parse one sheet row into an attribute array for {@see CasinoDetail}.
     *
     * @param  array<string, string>  $cells  field => raw cell text
     * @return array<string, mixed>
     */
    public static function attributes(array $cells): array
    {
        $attributes = [];

        foreach (self::fields() as $field => [, $kind]) {
            $attributes[$field] = self::fromCell($cells[$field] ?? '', $kind);
        }

        return $attributes;
    }

    private static function fromCell(string $raw, string $kind): mixed
    {
        $value = trim($raw);

        // Blank always means NULL — see the class docblock for why this is the
        // only coherent rule for a full-sheet round trip.
        if ($value === '') {
            return null;
        }

        return match ($kind) {
            'int'  => ctype_digit($value) ? (int) $value : null,
            'list' => array_values(array_filter(
                array_map(static fn (string $part): string => trim($part), explode(',', $value)),
                static fn (string $part): bool => $part !== '',
            )),
            'tristate' => self::tristate($value),
            default    => $value,
        };
    }

    /**
     * Deliberately strict about what counts as an answer.
     *
     * Anything unrecognised becomes NULL ("not checked") rather than being
     * guessed at as false. On the safer-play columns a wrong guess would publish
     * "does not offer self-exclusion" about a real operator on the strength of a
     * typo.
     */
    private static function tristate(string $value): ?bool
    {
        return match (mb_strtolower($value)) {
            'yes', 'y', 'true', '1' => true,
            'no', 'n', 'false', '0' => false,
            default => null,
        };
    }
}
