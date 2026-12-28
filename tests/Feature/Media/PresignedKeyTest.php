<?php

declare(strict_types=1);

use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\WhitespacePathNormalizer;

/*
 * The address handed out for an upload names the very key the file is read back under when it is
 * registered: reads fold empty path segments, the signed address does not.
 */

beforeEach(function (): void {
    seedTenancy();
    config([
        'media.disk' => 'signing',
        'filesystems.disks.signing' => [
            'driver' => 's3', 'key' => 'test', 'secret' => 'test', 'region' => 'auto', 'bucket' => 'media',
            'endpoint' => 'https://storage.test', 'use_path_style_endpoint' => true, 'throw' => false,
        ],
    ]);
    Storage::forgetDisk('signing');
});

it('signs the key the file is read back under, whatever the website is called', function (string $name, string $folder): void {
    $signed = app(Tenancy::class)->enter(1, fn (): array => app(PresignMediaUpload::class)->handle('a.png', 'image/png', 10, $name));

    expect($signed['tempKey'])->toStartWith(MediaKey::STAGING_SEGMENT.'/'.$folder.'/')
        ->and((new WhitespacePathNormalizer)->normalizePath($signed['tempKey']))->toBe($signed['tempKey'])
        ->and(parse_url($signed['url'], PHP_URL_PATH))->toBe('/media/'.$signed['tempKey']);
})->with([
    'Vietnamese' => ['An Vĩnh', 'an-vinh'],
    'Japanese' => ['株式会社', 'site'],
    'Chinese' => ['广州', 'site'],
    'signs only' => ['!!!', 'site'],
    'none' => ['', 'site'],
]);
