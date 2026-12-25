<?php

declare(strict_types=1);

namespace App\Modules\Media\Support;

/**
 * The size in pixels a picture is shown at, read from its own bytes. A phone keeps an upright photo
 * as a lying one plus a turn in its EXIF data; browsers and the image CDN apply the turn, so the
 * size stored to reserve its room on the page has to be the turned one. Only a JPEG's turn is read.
 */
final class PictureSize
{
    /** EXIF orientations that lay the picture on its side: a quarter turn, mirrored or not. */
    private const array QUARTER_TURNS = [5, 6, 7, 8];

    /**
     * Nulls when the bytes are not a picture, or cannot be read as one.
     *
     * @return array{0: int|null, 1: int|null}
     */
    public static function of(string $bytes): array
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false) {
            return [null, null];
        }

        return $info[2] === IMAGETYPE_JPEG && in_array(self::orientation($bytes), self::QUARTER_TURNS, true)
            ? [$info[1], $info[0]]
            : [$info[0], $info[1]];
    }

    private static function orientation(string $bytes): int
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            return 1;
        }

        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream); // false, with a warning, for a photo without EXIF data
        } finally {
            fclose($stream);
        }
        $orientation = $exif === false ? null : ($exif['Orientation'] ?? null);

        return is_int($orientation) ? $orientation : 1;
    }
}
