<?php

declare(strict_types=1);

use App\Modules\Media\Support\PictureSize;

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
