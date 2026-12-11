<?php

declare(strict_types=1);

use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Finder\Finder;

/*
 * Every reason a file or a link can be refused has its sentence in every interface language — the
 * upload screens show MediaRejectedException::userMessage() as it is, so a missing key would put a
 * raw "media.err_…" key in front of the person uploading.
 */

it('has a sentence for every refusal reason in every interface language', function (): void {
    $locales = array_map(static fn (string $file): string => basename($file, '.json'), glob(lang_path('*.json')) ?: []);
    expect($locales)->not->toBeEmpty();

    foreach ($locales as $locale) {
        app()->setLocale($locale);
        foreach (MediaRejectedException::REASONS as $reason) {
            $message = new MediaRejectedException($reason, ['status' => 404])->userMessage();

            expect($message)->not->toStartWith('media.', "{$locale}: {$reason}")
                ->and($message)->not->toContain(':status', "{$locale}: {$reason}");
        }
    }
});

it('leaves one line in the app log when storage did not keep a file, naming the website and the step', function (): void {
    Log::spy();

    $e = app(Tenancy::class)->enter(1, fn () => MediaRejectedException::storageFailed('upload'));

    expect($e->reason)->toBe('storage_failed');
    Log::shouldHaveReceived('warning')
        ->with('Media storage did not keep a file', ['step' => 'upload', 'site_id' => 1, 'disk' => MediaKey::disk()])
        ->once();
});

it('still leaves the line when no website is in context', function (): void {
    Log::spy();

    MediaRejectedException::storageFailed('fetch');

    Log::shouldHaveReceived('warning')
        ->with('Media storage did not keep a file', ['step' => 'fetch', 'site_id' => null, 'disk' => MediaKey::disk()])
        ->once();
});

it('builds every storage refusal through the helper that logs it', function (): void {
    // The media disk swallows its failures, so a refusal built by hand would reach the person and
    // nobody else: the operator would have no line to look for after a deploy.
    // Any spelling of the class (imported, fully qualified, self inside the class) and a named argument.
    $byHand = '/new\s+(?:\\\\?(?:\w+\\\\)*MediaRejectedException|self|static)\(\s*(?:reason\s*:\s*)?[\'"]storage_failed/';
    foreach ([
        "new MediaRejectedException('storage_failed')",
        'new \\App\\Modules\\Media\\Exceptions\\MediaRejectedException("storage_failed")',
        "new MediaRejectedException(reason: 'storage_failed')",
        "new self('storage_failed')",
    ] as $spelling) {
        expect(preg_match($byHand, $spelling))->toBe(1, $spelling);
    }

    $bare = [];
    $helper = app_path('Modules/Media/Exceptions/MediaRejectedException.php');
    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        if ($file->getRealPath() !== $helper && preg_match($byHand, $file->getContents()) === 1) {
            $bare[] = $file->getRelativePathname();
        }
    }

    expect($bare)->toBe([]);
});
