<?php

declare(strict_types=1);

use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\RegisterMediaUpload;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\ExternalImageFetcher;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * An upright phone photo is kept as a lying picture plus a turn. Whichever way it enters the library,
 * its row holds the size it is shown at.
 */

beforeEach(function (): void {
    seedTenancy();
    Storage::fake('r2');
});

it('keeps the size a turned photo is shown at', function (Closure $upload): void {
    $media = app(Tenancy::class)->enter(1, fn (): Media => $upload(jpegOf40x20(6)));

    expect([$media->mime, $media->width, $media->height])->toBe(['image/jpeg', 20, 40]);
})->with([
    'sent by the browser' => [function (string $jpeg): Media {
        Storage::disk('r2')->put('_incoming/a/01turn.jpg', $jpeg);
        Cache::put(PresignMediaUpload::ownershipKey('_incoming/a/01turn.jpg'), 1, now()->addMinutes(5));

        return app(RegisterMediaUpload::class)->handle('_incoming/a/01turn.jpg', 'turn.jpg');
    }],
    'sent through the server' => [fn (string $jpeg): Media => app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('turn.jpg', $jpeg))],
]);

it('shows the preview of a link with the size of the turned photo', function (): void {
    Http::fake(['https://93.184.216.34/turn.jpg' => Http::response(jpegOf40x20(6), 200)]);

    $preview = app(Tenancy::class)->enter(1, fn (): array => app(ExternalImageFetcher::class)->handle('https://93.184.216.34/turn.jpg', 'A'));

    expect([$preview['width'], $preview['height']])->toBe([20, 40]);
});
