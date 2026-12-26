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
 * before anything is decoded, then the server draws the picture again on a canvas of its own and keeps
 * those bytes. The object lives on the media disk under the platform's own folder (MediaKey::SYSTEM_SEGMENT)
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
     * Why these bytes cannot be the logo, as the key of its message; null when they may be decoded. Read
     * from the length and the PNG header alone, so nothing larger than the limits is ever decoded.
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
     * The picture drawn again by the server, see-through parts kept: the same pixels always give the same
     * bytes, and nothing else of the file is in them. Null when problem() refuses the file or it cannot be
     * read to its end.
     */
    public static function redraw(string $bytes): ?string
    {
        if (self::problem($bytes) !== null) {
            return null;
        }
        $picture = self::decode($bytes);
        if ($picture === null || [imagesx($picture), imagesy($picture)] !== self::size($bytes)) {
            return null;
        }
        // GD leaves out of a copy the one colour a picture declares see-through
        $canvas = self::canvas(imagesx($picture), imagesy($picture));

        imagecopy($canvas, $picture, 0, 0, 0, 0, imagesx($picture), imagesy($picture));

        return self::encode($canvas);
    }

    /** A small sample of a redrawn logo as a data: address, so an unsaved picture is never served from an address of its own. */
    public static function sample(string $png): string
    {
        $picture = self::decode($png);
        if ($picture === null) {
            return '';
        }
        $width = imagesx($picture);
        $height = imagesy($picture);
        $scale = min(1, self::SAMPLE_SIDE / max($width, $height));
        $small = self::canvas(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagecopyresampled($small, $picture, 0, 0, 0, 0, imagesx($small), imagesy($small), $width, $height);
        $sample = self::encode($small);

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

    /** An empty, fully see-through canvas that takes over a copied pixel's see-through part as it is. */
    private static function canvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 255, 255, 255, 127));

        return $canvas;
    }

    private static function encode(GdImage $picture): ?string
    {
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            return null;
        }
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
