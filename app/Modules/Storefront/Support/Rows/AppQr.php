<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Shared\Support\Cast;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;

/**
 * The QR code of a link to an app, as SVG a row prints as it is: dark modules on a white plate with its quiet
 * zone, so it scans on a row of any colour. It holds shapes only and is hidden from screen readers: the link
 * beside it says it all. Drawing one takes milliseconds, so it is kept in the cache under the link's hash;
 * nothing of a website is in the key, and the same link is the same picture.
 */
final class AppQr
{
    /** Its side on the page, in pixels. */
    public const int SIZE = 84;

    private const int DAYS = 30;

    public static function svg(string $link): string
    {
        return Cast::string(Cache::remember('storefront:app-qr:v1:'.hash('sha256', $link), now()->addDays(self::DAYS), static function () use ($link): string {
            $svg = new Writer(new ImageRenderer(new RendererStyle(self::SIZE), new SvgImageBackEnd))->writeString($link);

            // without the XML declaration, which has no place inside a page
            return str_replace('<svg ', '<svg class="sf-rw__qr" aria-hidden="true" focusable="false" ', trim(substr($svg, (int) strpos($svg, '<svg'))));
        }));
    }
}
