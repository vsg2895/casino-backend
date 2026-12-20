<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use App\BonusTemplates\Models\BonusTemplate;
use App\Models\Casino;
use Illuminate\Support\Collection;

/**
 * The offer list of a `multi` campaign: freezing it, and rendering it.
 *
 * ── What a row is ───────────────────────────────────────────────────────────
 *
 * A casino, and the LINES AN EDITOR WROTE about what it is giving away —
 * "🎁 19% Cashback", "💵 Valid for up to €10.000", "🖊 Bonus Code: AGBLAZE19".
 * Those lines are copy, not columns: `casinos` has one `bonuses` string and
 * none of the per-campaign terms a newsletter row states, so they cannot be
 * derived and the operator types them.
 *
 * What IS taken from the casino is its name, its logo and its link — the three
 * things nobody should have to paste per row, and the three that must point at
 * the right brand.
 *
 * ── Frozen, like the single layout's snapshot ───────────────────────────────
 *
 * {@see resolve()} writes the resolved name, logo and link INTO the row. A
 * casino deleted or renamed a month later therefore cannot change a message
 * that is halfway through a list — which is the same promise
 * {@see BonusSnapshot} makes, for the same reason.
 *
 * The one difference: the link and logo are re-resolved on EVERY save, not
 * only when the casino changes. They are not copy — a stale affiliate URL is a
 * lost commission and a stale logo is a broken image, and an operator pressing
 * Save is not asking to keep either.
 */
final class BonusRows
{
    /**
     * Freeze a submitted list of rows.
     *
     * Every row comes back in the SAME shape, with every key present: the
     * renderer, the API Resource and the editor all read these, and an absent
     * key would have each of them guess differently.
     *
     * `$brandingSiteId` decides each row's link, exactly as it decides the
     * single layout's — see {@see BonusSnapshot::linkFor()}.
     *
     * @param  array<int, mixed>  $input
     * @return list<array<string, mixed>>
     */
    public static function resolve(array $input, ?int $brandingSiteId): array
    {
        $rows = array_values(array_filter($input, static fn (mixed $row): bool => is_array($row)));
        $rows = array_slice($rows, 0, BonusTemplate::MAX_BONUS_ROWS);

        $casinos = self::casinos($rows);

        $out = [];

        foreach ($rows as $row) {
            $casinoId = isset($row['casino_id']) && $row['casino_id'] !== '' && $row['casino_id'] !== null
                ? (int) $row['casino_id']
                : null;

            $lines = self::lines($row['lines'] ?? []);

            /*
             * A row with no casino, no name and no lines is not an offer. It
             * is dropped HERE as well as at render time, so an empty row left
             * behind in the form never becomes a stored row the editor shows
             * again on the next load.
             */
            if ($casinoId === null && trim((string) ($row['casino_name'] ?? '')) === '' && $lines === []) {
                continue;
            }

            $casino = $casinoId === null ? null : $casinos->get($casinoId);

            // The operator's own value wins over the casino's for all three,
            // so a row can advertise a brand this network does not carry at
            // all — which is what the "no casino" row is for.
            $name = trim((string) ($row['casino_name'] ?? ''));
            $logo = trim((string) ($row['logo_url'] ?? ''));
            $url = trim((string) ($row['button_url'] ?? ''));

            $out[] = [
                'casino_id'   => $casino === null ? null : (int) $casino->id,
                'casino_name' => $name !== '' ? $name : (string) ($casino->name ?? ''),
                'logo_url'    => $logo !== '' ? $logo : self::logoFor($casino),
                // The casino's headline bonus, frozen beside the row so the
                // renderer has something to show when the operator wrote no
                // lines at all. Never shown INSTEAD of their lines.
                'bonus'       => trim((string) ($casino->bonuses ?? '')),
                'lines'       => $lines,
                'button_text' => trim((string) ($row['button_text'] ?? '')),
                // The operator's override, kept apart from the resolved link
                // below so that clearing it returns the row to the casino's.
                'button_url'  => $url,
                'url'         => $casino === null
                    ? $url
                    : BonusSnapshot::linkFor($casino, $brandingSiteId),
            ];
        }

        return $out;
    }

    /**
     * The rows as the Blade draws them, with placeholders resolved.
     *
     * A row with nothing to say — no name and no lines — is dropped rather
     * than rendered as an empty box beside a button, the same rule the offer
     * ticket's columns follow.
     *
     * @param  array<int, mixed>  $rows
     * @param  callable(?string): string  $replace
     * @return list<array{name: string, logo: string, url: string, button_text: string, lines: list<array{icon: string, text: string}>}>
     */
    public static function render(array $rows, callable $replace, string $defaultButton, string $fallbackUrl): array
    {
        $out = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $lines = [];

            foreach (self::lines($row['lines'] ?? []) as $line) {
                $text = trim($replace($line['text']));

                if ($text !== '') {
                    $lines[] = ['icon' => trim($replace($line['icon'])), 'text' => $text];
                }
            }

            $name = trim($replace((string) ($row['casino_name'] ?? '')));

            // Nothing written for this row: fall back to the casino's own
            // bonus line, which is the one fact the row carries without the
            // operator typing anything.
            if ($lines === []) {
                $bonus = trim($replace((string) ($row['bonus'] ?? '')));

                if ($bonus !== '') {
                    $lines[] = ['icon' => '', 'text' => $bonus];
                }
            }

            if ($name === '' && $lines === []) {
                continue;
            }

            // The row's own override, then the casino's resolved link, then
            // wherever the rest of the message points. A button that goes
            // nowhere is worse than one that goes somewhere plausible.
            $url = trim($replace((string) ($row['button_url'] ?? '')));

            if ($url === '') {
                $url = trim($replace((string) ($row['url'] ?? '')));
            }

            if ($url === '') {
                $url = $fallbackUrl;
            }

            $label = trim($replace((string) ($row['button_text'] ?? '')));

            $out[] = [
                'name'        => $name,
                'logo'        => trim($replace((string) ($row['logo_url'] ?? ''))),
                'url'         => $url,
                'button_text' => $label !== '' ? $label : $defaultButton,
                'lines'       => $lines,
            ];
        }

        return $out;
    }

    /**
     * The casinos named by a set of rows, in ONE query.
     *
     * `sites:id` rides along because {@see BonusSnapshot::linkFor()} reads this
     * brand's `casino_site` override from it — without the relation loaded that
     * is a query per row, on a form that may carry twelve.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return Collection<int, Casino>
     */
    private static function casinos(array $rows): Collection
    {
        $ids = [];

        foreach ($rows as $row) {
            $id = $row['casino_id'] ?? null;

            if ($id !== null && $id !== '') {
                $ids[] = (int) $id;
            }
        }

        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            /** @var Collection<int, Casino> $empty */
            $empty = new Collection();

            return $empty;
        }

        // The SELECTABLE set, like the single-casino picker: a campaign must
        // not advertise a casino the network has switched off.
        return BonusSnapshot::selectable(Casino::query())
            ->with('sites:id')
            ->whereIn('casinos.id', $ids)
            ->get()
            ->keyBy('id');
    }

    /**
     * One row's lines, normalised.
     *
     * Bounded by {@see BonusTemplate::MAX_ROW_LINES} and stripped of entries
     * with no text: an icon on its own is a bullet pointing at nothing.
     *
     * @param  mixed  $lines
     * @return list<array{icon: string, text: string}>
     */
    private static function lines(mixed $lines): array
    {
        $out = [];

        foreach ((array) $lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $text = trim((string) ($line['text'] ?? ''));

            if ($text === '') {
                continue;
            }

            $out[] = ['icon' => trim((string) ($line['icon'] ?? '')), 'text' => $text];

            if (count($out) >= BonusTemplate::MAX_ROW_LINES) {
                break;
            }
        }

        return $out;
    }

    /**
     * A casino's mark for the tile beside its terms.
     *
     * The SQUARE image first here, the opposite of {@see BonusImage}: that one
     * picks the 600-wide banner because it fills the top of an email, and this
     * is a 90px tile where a banner would be letterboxed into a sliver.
     */
    private static function logoFor(?Casino $casino): string
    {
        if ($casino === null) {
            return '';
        }

        $logo = BonusImage::url($casino->image_path);

        return $logo !== '' ? $logo : BonusImage::url($casino->banner_image);
    }
}
