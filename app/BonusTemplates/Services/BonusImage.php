<?php

declare(strict_types=1);

namespace App\BonusTemplates\Services;

use Illuminate\Support\Facades\Storage;

/**
 * A bonus's artwork, as something an email client can load.
 *
 * `special_offers.banner_image` and `image_path` hold a path on the public
 * disk (`offers/69…-banner.jpg`), which is fine for a page that knows its own
 * origin and useless in an inbox. Every URL that leaves this module is
 * absolute.
 */
final class BonusImage
{
    /** A stored path, or an already-absolute URL, as an absolute URL. '' for nothing. */
    public static function url(?string $path): string
    {
        $path = trim((string) $path);

        if ($path === '') {
            return '';
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return Storage::disk('public')->url(ltrim($path, '/'));
    }

    /**
     * The banner to show for a bonus: its banner image, then its square one.
     *
     * The banner is the 600-wide artwork an offer email wants; the square
     * image is a usable second choice and far better than a message with a
     * hole where the artwork goes.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function fromSnapshot(array $snapshot): string
    {
        foreach (['banner_image', 'image_path'] as $field) {
            $url = self::url(isset($snapshot[$field]) ? (string) $snapshot[$field] : null);

            if ($url !== '') {
                return $url;
            }
        }

        return '';
    }
}
