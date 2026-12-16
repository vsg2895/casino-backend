<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Normalising a slug a PERSON typed, as opposed to one we generated.
 *
 * The two are not the same job. A generated slug comes from a title and may be
 * flattened as hard as we like; a typed slug is a decision somebody made about
 * a public address, and rewriting it silently undoes that decision. Typing
 * `bitstarz_casino_best` and getting `bitstarz-casino-best` back, over and over,
 * with nothing on screen to explain why, is the bug this exists to prevent.
 *
 * One copy, because the rule has to be identical everywhere a link can be
 * hand-written — a casino, a special offer, a bonus category — and because the
 * Form Request regexes are written to accept exactly what this emits. If they
 * ever disagree, a field rejects its own normaliser's output.
 */
final class TypedSlug
{
    /**
     * Lowercase, ASCII, URL-safe — with the SEPARATORS LEFT ALONE.
     *
     * Underscores and hyphens survive exactly as typed. Everything else is
     * still normalised, because the result has to be a usable URL whatever is
     * pasted into the field: lowercased, transliterated to ASCII, and any other
     * run of characters — spaces above all — collapsed to a single hyphen.
     * Leading and trailing separators are trimmed.
     *
     * Returns '' for input holding nothing usable, which every caller treats as
     * an empty field — the documented "build it from the title for me" gesture,
     * not an error.
     *
     * A NOTE ON SEO: Google reads a hyphen as a word separator and an
     * underscore as a joiner, so `casino_best` is one token to a crawler.
     * Hyphens remain what the generators produce, and what an address built
     * from a title will always use. This only governs what an editor may
     * override that with.
     */
    public static function normalise(string $slug): string
    {
        return Str::of($slug)
            ->lower()
            // Before ascii(), which would drop both characters silently.
            ->replace('%', ' percent ')
            ->replace('&', ' and ')
            ->ascii()
            ->replaceMatches('/[^a-z0-9_-]+/', '-')
            ->trim('-_')
            ->value();
    }
}
