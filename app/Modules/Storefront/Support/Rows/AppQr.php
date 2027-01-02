<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support\Rows;

use App\Modules\Shared\Support\Cast;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;

/**
 * The QR code of a link to an app, as SVG a row prints as it is: dark modules on a white plate with its quiet
 * zone, so it scans on a row of any colour. It holds shapes only and is hidden from screen readers: the link
 * beside it says it all. Drawing one takes milliseconds, so it is kept in the cache under the link's hash
 * (not for a link nobody has saved: svg(keep: false)); nothing of a website is in the key, and the same link is
 * the same picture. A longer link has finer squares, so its code is drawn larger: a square, the quiet zone
 * counted, is never under two pixels.
 */
final class AppQr
{
    /** Its smallest side on the page, in pixels. */
    public const int SIZE = 84;

    private const int MODULE = 2;

    private const int QUIET = 4;

    private const int DAYS = 30;

    /** @param  bool  $keep  false = draw it and leave nothing in the cache: a preview of a link that may never be saved */
    public static function svg(string $link, bool $keep = true): string
    {
        return $keep
            ? Cast::string(Cache::remember('storefront:app-qr:v2:'.hash('sha256', $link), now()->addDays(self::DAYS), static fn (): string => self::draw($link)))
            : self::draw($link);
    }

    private static function draw(string $link): string
    {
        $modules = Encoder::encode($link, ErrorCorrectionLevel::L())->getMatrix()->getWidth();
        $side = max(self::SIZE, self::MODULE * ($modules + 2 * self::QUIET));
        $svg = new Writer(new ImageRenderer(new RendererStyle($side, self::QUIET), new SvgImageBackEnd))->writeString($link);

        // without the XML declaration, which has no place inside a page
        return str_replace('<svg ', '<svg class="sf-rw__qr" aria-hidden="true" focusable="false" ', trim(substr($svg, (int) strpos($svg, '<svg'))));
    }
}
