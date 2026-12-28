<?php

use App\Modules\Forms\Actions\StoreLeadFile;
use App\Modules\Forms\Actions\SubmitForm;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Media\Actions\UploadMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Support\ContentBytes;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
 * A website's used storage is its media library plus its content (MediaStorage::usage()). Content
 * takes its part of the plan first: only a new file can be refused, once the library would pass what
 * the content leaves. A visitor's form is received whatever the storage says.
 */

const CST_MB = 1048576;

beforeEach(function (): void {
    seedTenancy();
    Storage::fake('r2');
    Storage::fake('leads');
    Notification::fake();
    Mail::fake();
    config(['media.storage_enforce' => true]);
    cstIn(fn () => SiteFeature::query()->create(['feature_key' => MediaStorage::FEATURE, 'value' => 1]));
});

/**
 * $work in website 1, in a transaction of its own.
 *
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function cstIn(Closure $work): mixed
{
    return app(Tenancy::class)->enter(1, $work);
}

/** @param  array<string, int>  $bytes  metric => bytes more */
function cstHold(array $bytes): void
{
    cstIn(fn () => app(SiteCounters::class)->addMany($bytes));
}

/** A PNG of $size bytes uploaded: null when it is taken, else why not. */
function cstUpload(int $size): ?string
{
    $png = str_pad((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true), $size, 'x');
    try {
        cstIn(fn (): Media => app(UploadMedia::class)->handle(UploadedFile::fake()->createWithContent('anh.png', $png)));
    } catch (MediaRejectedException $e) {
        return $e->reason;
    }

    return null;
}

it('adds the content to the library in what the website uses, in one statement', function (): void {
    cstHold([MediaStorage::BYTES => 1000, MediaStorage::TRASH => 400, ContentBytes::ENTRIES => 30, ContentBytes::PRODUCTS => 5, ContentBytes::LEADS => 7]);

    cstIn(function (): void {
        $storage = app(MediaStorage::class);
        $sql = [];
        DB::listen(function ($query) use (&$sql): void {
            $sql[] = $query->sql;
        });

        expect($storage->usage())->toBe(['used' => 1042, 'media' => 1000, 'content' => 42, 'trash' => 400, 'limit' => CST_MB])
            ->and($sql)->toHaveCount(1);
    });
});

it('refuses a new file past what the content leaves of the plan, to the byte', function (int $spare, ?string $why): void {
    cstHold([MediaStorage::BYTES => CST_MB - 900 - 200 - $spare, ContentBytes::ENTRIES => 400, ContentBytes::PRODUCTS => 300, ContentBytes::LEADS => 200]);

    expect(cstIn(fn (): bool => app(MediaStorage::class)->fits(200)))->toBe($why === null)
        ->and(cstUpload(200))->toBe($why)
        ->and(cstIn(fn (): int => Media::query()->count()))->toBe($why === null ? 1 : 0);
})->with([
    'one byte to spare' => [1, null],
    'exactly full' => [0, null],
    'one byte past' => [-1, 'storage_full'],
]);

it('refuses every new file once the content alone fills the plan, and still takes a replacement no larger', function (): void {
    cstHold([MediaStorage::BYTES => 5000, ContentBytes::ENTRIES => 2 * CST_MB]);

    expect(cstUpload(100))->toBe('storage_full');
    cstIn(function (): void {
        $storage = app(MediaStorage::class);
        $storage->replaced(1000, 1000);
        $storage->replaced(1000, 600);
        expect($storage->fits(0))->toBeTrue()->and($storage->fits(-400))->toBeTrue()
            ->and(fn () => $storage->replaced(600, 601))->toThrow(MediaRejectedException::class);
    });

    expect(cstIn(fn (): int => app(MediaStorage::class)->usage()['media']))->toBe(4600);
});

it('takes every file while nothing is refused, whatever the content holds', function (): void {
    config(['media.storage_enforce' => false]);
    cstHold([ContentBytes::ENTRIES => 5 * CST_MB]);

    expect(cstUpload(200))->toBeNull();
});

it('receives a visitor\'s form and its file on a website far past its plan', function (): void {
    cstHold([MediaStorage::BYTES => 3 * CST_MB, ContentBytes::ENTRIES => 3 * CST_MB]);
    $before = cstIn(fn (): int => app(MediaStorage::class)->usage()['content']);

    $file = cstIn(function (): ?FormSubmissionFile {
        $form = Form::query()->create(['key' => 'lien-he', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active']);
        $lead = app(SubmitForm::class)->handle($form, ['name' => 'Bình', 'phone' => '0901234567', 'message' => 'Cần báo giá']);

        return app(StoreLeadFile::class)->handle($lead, 'cv', 'cv', UploadedFile::fake()->createWithContent('ho-so.pdf', "%PDF-1.4\n".str_repeat('x', 300)), 3);
    });

    expect($file?->status)->toBe(FormSubmissionFile::STORED)
        ->and(cstIn(fn (): int => app(MediaStorage::class)->usage()['content']))->toBeGreaterThan($before + 309);
});
