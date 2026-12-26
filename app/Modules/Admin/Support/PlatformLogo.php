<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\SafeLink;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The logo staff uploaded for the platform («Thương hiệu trắng»): its address for every page that draws
 * the platform's logo, and the way from an uploaded file to a stored one.
 *
 * Only a PNG is taken, and it is never stored as it came: its kind and size are read from its first bytes
 * before anything is decoded, then the server draws the picture again on a canvas of its own, no larger than
 * pages need, and keeps those bytes. The object lives on the media disk under the platform's own folder (MediaKey::SYSTEM_SEGMENT)
 * with a name made of its content, so it belongs to no website, has no media row and counts towards nobody's
 * storage; the clean-ups of the media disk read media rows or the upload folder and never reach it. A logo
 * that is replaced or removed stays stored: pages already open still show it.
 */
final class PlatformLogo
{
    public const int MAX_BYTES = 1_048_576;

    public const int MIN_HEIGHT = 80;

    public const int MAX_HEIGHT = 1000;

    public const int MAX_WIDTH = 2000;

    public const string MIME = 'image/png';

    /** The widest a page shows it is about 200 px, asked for at three times that for sharp screens. */
    private const int SHOWN_WIDTH = 640;

    /** The box a stored logo is drawn into, smaller ones as they are: twice the width pages ask for, eight times the height. */
    private const int STORED_WIDTH = 1280;

    private const int STORED_HEIGHT = 400;

    /** The parts of a PNG that make up its picture; the others may unpack to far more than the file weighs. */
    private const array PICTURE_PARTS = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'];

    /** The side of the sample on the settings page (58 px), for sharp screens. */
    private const int SAMPLE_SIDE = 116;

    /**
     * The address of the uploaded logo; null when there is none or its address cannot be built: the page
     * then draws the server's logo. Asks the database nothing beyond PlatformBrand's row, and storage never.
     */
    public static function url(): ?string
    {
        $key = app(PlatformBrand::class)->logoKey();

        return $key === null ? null : self::address($key);
    }

    /** The public address of a stored logo, null when it cannot be built. Never throws: error pages ask it. */
    public static function address(string $key): ?string
    {
        try {
            return SafeLink::web(app(MediaUrlResolver::class)->url($key, self::SHOWN_WIDTH));
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Why these bytes cannot be the logo, as the key of its message; null when redraw() may read them.
     * Judged from the length and the PNG header alone, before anything is decoded.
     */
    public static function problem(string $bytes): ?string
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            return 'admin.whitelabel.logo.err_weight';
        }
        [$width, $height] = self::size($bytes);

        return match (true) {
            $width < 1 || $height < 1 => 'admin.whitelabel.logo.err_kind',
            $height < self::MIN_HEIGHT => 'admin.whitelabel.logo.err_low',
            $height > self::MAX_HEIGHT || $width > self::MAX_WIDTH => 'admin.whitelabel.logo.err_big',
            default => null,
        };
    }

    /**
     * Width and height as the PNG header says; zeros for anything that does not start as a PNG does.
     *
     * @return array{0: int, 1: int}
     */
    public static function size(string $bytes): array
    {
        if (! str_starts_with($bytes, "\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR") || strlen($bytes) < 33) {
            return [0, 0];
        }
        $size = unpack('Nwidth/Nheight', $bytes, 16);

        return is_array($size) && is_int($size['width']) && is_int($size['height']) ? [$size['width'], $size['height']] : [0, 0];
    }

    /**
     * The file cut down to the parts that make up its picture: only these reach the decoder, so the
     * memory it takes is bounded by the size in the header and its time by the file's weight. Null when the
     * parts do not run on to the end mark.
     */
    public static function picture(string $bytes): ?string
    {
        $picture = substr($bytes, 0, 8);
        for ($at = 8; strlen($bytes) - $at >= 12;) {
            $part = unpack('Nlength/a4type', $bytes, $at);
            if (! is_array($part) || ! is_int($part['length']) || $part['length'] > strlen($bytes) - $at - 12) {
                return null;
            }
            $length = $part['length'] + 12; // with its length, its type and its checksum
            if (in_array($part['type'], self::PICTURE_PARTS, true)) {
                $picture .= substr($bytes, $at, $length);
            }
            if ($part['type'] === 'IEND') {
                return $picture;
            }
            $at += $length;
        }

        return null;
    }

    /**
     * The picture drawn again by the server, see-through parts kept, a larger one brought down to the box
     * it is stored in: the same pixels always give the same bytes, and nothing else of the file is in them. Null when problem() refuses the file or it cannot be
     * read to its end.
     */
    public static function redraw(string $bytes): ?string
    {
        if (self::problem($bytes) !== null) {
            return null;
        }
        $parts = self::picture($bytes);
        $picture = $parts === null ? null : self::decode($parts);
        if ($picture === null || [imagesx($picture), imagesy($picture)] !== self::size($bytes)) {
            return null;
        }
        // GD leaves out of a plain copy the one colour a picture declares see-through; a scaled one would keep it
        $canvas = self::canvas(imagesx($picture), imagesy($picture));
        imagecopy($canvas, $picture, 0, 0, 0, 0, imagesx($picture), imagesy($picture));

        return self::encode(self::within($canvas, self::STORED_WIDTH, self::STORED_HEIGHT));
    }

    /** A small sample of a redrawn logo as a data: address, so an unsaved picture is never served from an address of its own. */
    public static function sample(string $png): string
    {
        $picture = self::decode($png);
        if ($picture === null) {
            return '';
        }
        $sample = self::encode(self::within($picture, self::SAMPLE_SIDE, self::SAMPLE_SIDE));

        return $sample === null ? '' : 'data:'.self::MIME.';base64,'.base64_encode($sample);
    }

    /** The key a redrawn logo is stored under: a fixed name and its content, nothing of the uploaded file's name. */
    public static function key(string $png): string
    {
        return MediaKey::SYSTEM_SEGMENT.'/logo-'.substr(hash('sha256', $png), 0, 12).'.png';
    }

    /** Stores a redrawn logo and gives its key; null when storage did not take it (reported). */
    public static function store(string $png): ?string
    {
        $key = self::key($png);
        try {
            MediaKey::assertConfigured();
            if (Storage::disk(MediaKey::disk())->put($key, $png, MediaKey::objectOptions(self::MIME)) !== false) {
                return $key;
            }
            logger()->error('The platform logo was not stored.', ['disk' => MediaKey::disk(), 'key' => $key]);
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }

    private static function decode(string $bytes): ?GdImage
    {
        $picture = @imagecreatefromstring($bytes); // false, with a warning, for a file cut short or damaged

        return $picture === false ? null : $picture;
    }

    /** The picture in proportion inside a box; one that fits already is given back as it is. */
    private static function within(GdImage $picture, int $boxWidth, int $boxHeight): GdImage
    {
        $width = imagesx($picture);
        $height = imagesy($picture);
        $scale = min($boxWidth / $width, $boxHeight / $height);
        if ($scale >= 1) {
            return $picture;
        }
        $small = self::canvas((int) round($width * $scale), (int) round($height * $scale));
        imagecopyresampled($small, $picture, 0, 0, 0, 0, imagesx($small), imagesy($small), $width, $height);

        return $small;
    }

    /** An empty, fully see-through canvas that takes over a copied pixel's see-through part as it is. */
    private static function canvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagealphablending($canvas, false);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 255, 255, 255, 127));

        return $canvas;
    }

    private static function encode(GdImage $picture): ?string
    {
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            return null;
        }
        imagesavealpha($picture, true);
        try {
            if (! imagepng($picture, $stream, 9)) {
                return null;
            }
            rewind($stream);
            $png = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        return is_string($png) && $png !== '' ? $png : null;
    }
}
