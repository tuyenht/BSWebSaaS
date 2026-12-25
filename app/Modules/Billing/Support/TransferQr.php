<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The QR image of a bank transfer, as an SVG a page prints as it is: $text is what VietQrPayload wrote, and
 * the image holds shapes only, never a text. Drawn here, so no outside service sees an order.
 */
final class TransferQr
{
    /** The side of the drawing; a page scales it as it needs. */
    private const int SIZE = 192;

    public static function svg(string $text): string
    {
        return new Writer(new ImageRenderer(new RendererStyle(self::SIZE), new SvgImageBackEnd))->writeString($text);
    }
}
