<?php

declare(strict_types=1);

use App\Modules\Media\Actions\PresignMediaUpload;
use App\Modules\Media\Actions\RegisterMediaUpload;
use App\Modules\Media\Console\SweepStagedUploads;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\UnableToDeleteFile;

/*
 * media:sweep-staged deletes the uploads that never became a library file: only under `_incoming/`,
 * only once over an hour old, for every website in one pass. A library file, a lead's file and an
 * upload still under way stay, however old the first two are.
 */

beforeEach(function (): void {
    seedTenancy();
    Storage::fake('r2');
});

/** Puts a file at $key on the media disk, $age seconds old. */
function ssuFile(string $key, int $age): string
{
    $disk = Storage::disk('r2');
    $disk->put($key, 'x');
    touch($disk->path($key), time() - $age);
    clearstatcache();

    return $key;
}

it('deletes the staged uploads over an hour old and nothing else', function (): void {
    $old = [ssuFile('_incoming/a/01old.png', 3700), ssuFile('_incoming/b/url-01old.webp', 90000), ssuFile('_incoming/01nofolder.png', 7200)];
    $stay = [
        ssuFile('_incoming/a/01new.png', 3500),
        ssuFile('_incoming/b/01now.png', 0),
        ssuFile('abc123/logo-ab12.png', 90000),
        ssuFile('_private/leads/01file', 90000),
        ssuFile('_incoming-other/01file.png', 90000),
        ssuFile('sys/logo-ab12.png', 90000),
    ];

    $this->artisan('media:sweep-staged')->expectsOutputToContain('Deleted 3 ')->assertSuccessful();

    Storage::disk('r2')->assertMissing($old)->assertExists($stay);
    $this->artisan('media:sweep-staged')->expectsOutputToContain('Deleted 0 ')->assertSuccessful();
});

it('leaves a registered file in the library', function (): void {
    Storage::disk('r2')->put('_incoming/a/01kept.png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true));
    Cache::put(PresignMediaUpload::ownershipKey('_incoming/a/01kept.png'), 1, now()->addMinutes(5));
    $media = app(Tenancy::class)->enter(1, fn () => app(RegisterMediaUpload::class)->handle('_incoming/a/01kept.png', 'kept.png'));
    $key = (string) $media->storage_key;
    touch(Storage::disk('r2')->path($key), time() - 90000);
    clearstatcache();

    $this->artisan('media:sweep-staged')->assertSuccessful();

    Storage::disk('r2')->assertExists($key);
});

it('counts in the log what the storage would not delete, and fails so the scheduler sees it', function (): void {
    ssuFile('_incoming/a/01stuck.png', 7200);
    ssuFile('_incoming/a/02gone.png', 7200);
    $fake = Storage::disk('r2');
    $driver = Mockery::mock(Filesystem::class, [$fake->getAdapter()])->makePartial();
    $driver->shouldReceive('delete')->with('_incoming/a/01stuck.png')->andThrow(UnableToDeleteFile::atLocation('_incoming/a/01stuck.png'));
    Storage::set('r2', new FilesystemAdapter($driver, $fake->getAdapter(), ['throw' => false]));
    Log::spy();

    $this->artisan('media:sweep-staged')->expectsOutputToContain('Deleted 1 ')->assertFailed();

    $fake->assertMissing('_incoming/a/02gone.png'); // one that fails does not stop the others
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === ['count' => 1])->once();
});

it('waits longer than any staged file can still be used, and runs every hour', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'media:sweep-staged'));

    expect(SweepStagedUploads::GRACE_SECONDS)->toBeGreaterThan(30 * 60)
        ->and($event)->not->toBeNull()
        ->and($event->expression)->toBe('40 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue();
});
