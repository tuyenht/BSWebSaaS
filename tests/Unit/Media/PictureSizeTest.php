<?php

declare(strict_types=1);

use App\Modules\Media\Support\PictureSize;

/** A 40 × 20 JPEG; with an orientation, the EXIF block a phone writes for a turned photo. */
function jpegOf40x20(?int $orientation = null): string
{
    ob_start();
    imagejpeg(imagecreatetruecolor(40, 20));
    $jpeg = (string) ob_get_clean();
    if ($orientation === null) {
        return $jpeg;
    }
    // one TIFF directory holding one entry: tag 0x0112 (orientation), SHORT, count 1
    $exif = "Exif\0\0II*\0".pack('V', 8).pack('v', 1).pack('vvVvv', 0x0112, 3, 1, $orientation, 0).pack('V', 0);

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

it('reads the size a picture is shown at', function (?int $orientation, array $size): void {
    expect(PictureSize::of(jpegOf40x20($orientation)))->toBe($size);
})->with([
    'no EXIF data' => [null, [40, 20]],
    'upright' => [1, [40, 20]],
    'upside down' => [3, [40, 20]],
    'a quarter turn, mirrored' => [5, [20, 40]],
    'a quarter turn to the right' => [6, [20, 40]],
    'a quarter turn to the left' => [8, [20, 40]],
    'a value the standard does not have' => [99, [40, 20]],
]);

it('says nothing about bytes that are no picture, and keeps the size of one with broken EXIF data', function (): void {
    expect(PictureSize::of('%PDF-1.7'))->toBe([null, null])
        ->and(PictureSize::of(''))->toBe([null, null]);

    $jpeg = jpegOf40x20();
    $broken = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', 12)."Exif\0\0II*\xFF".substr($jpeg, 2);
    expect(PictureSize::of($broken))->toBe([40, 20]);
});
