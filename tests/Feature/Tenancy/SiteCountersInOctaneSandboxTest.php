<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryCounts;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Shared\Support\ContentBytes;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Foundation\Application;
use Laravel\Octane\CurrentApplication;

/*
 * Under Octane every request runs in a clone of the booted application (the sandbox) that is made
 * current, while the event dispatcher, and so every model observer it builds, keeps the base
 * application as its container. The website's totals must still move from a request: the counts are
 * recorded in the request's own SiteCounterBatch, the one the commit writes, and nothing is left in
 * the base application for the next request. The requests here are run as Octane's Worker runs them.
 */

beforeEach(function (): void {
    seedTenancy();
    enableCatalog(1);
});

/**
 * $work in a fresh sandbox of the base application, made current as Octane's Worker does, and the
 * base made current again after it.
 *
 * @template T
 *
 * @param  Closure(Application): T  $work
 * @return T
 */
function sbRequest(Closure $work): mixed
{
    $base = app();
    $base->forgetScopedInstances();
    CurrentApplication::set($sandbox = clone $base);

    try {
        return $work($sandbox);
    } finally {
        $sandbox->flush();
        CurrentApplication::set($base);
    }
}

/** @return list<int> pages, pages on the website, products, products on sale, as committed */
function sbTotals(): array
{
    return app(Tenancy::class)->enter(1, fn (): array => array_values(app(SiteCounters::class)->read([
        EntryCounts::PAGES, EntryCounts::PAGES_PUBLIC, ProductCounts::TOTAL, ProductCounts::PUBLIC,
    ])['values']));
}

it('moves the totals from an entry and a product written in the request sandbox', function (): void {
    $base = app();
    expect(sbTotals())->toBe([0, 0, 0, 0]);

    $batch = sbRequest(function (Application $sandbox): SiteCounterBatch {
        $sandbox->make(Tenancy::class)->enter(1, function (): void {
            $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft']);
            $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'published', 'body' => ['blocks' => []]]);
            $entry->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

            $product = Product::query()->create(['status' => 'draft']);
            $product->translations()->create(['locale' => 'vi', 'name' => 'Máy tiện', 'slug' => 'may-tien']);
            $product->forceFill(['status' => 'published', 'published_at' => now()->subDay()])->save();
        });

        return $sandbox->make(SiteCounterBatch::class);
    });

    expect(sbTotals())->toBe([1, 1, 1, 1])
        ->and($base->make(SiteCounterBatch::class)->hasPending())->toBeFalse('nothing is held in the base application');

    // the next request starts with a batch of its own, holding nothing
    sbRequest(function (Application $sandbox) use ($batch): void {
        $next = $sandbox->make(SiteCounterBatch::class);
        expect($next)->not->toBe($batch)
            ->and($next->hasPending())->toBeFalse();
    });
});

it('moves what the content takes of the storage from the request sandbox', function (): void {
    $bytes = fn (): array => app(Tenancy::class)->enter(1, fn (): array => app(SiteCounters::class)->read(ContentBytes::METRICS)['values']);

    [$entry, $product] = sbRequest(fn (Application $sandbox): array => $sandbox->make(Tenancy::class)->enter(1, function (): array {
        $form = Form::query()->create(['key' => 'lien-he', 'name' => ['vi' => 'Liên hệ'], 'status' => 'active']);
        FormSubmission::query()->create(['form_id' => $form->id, 'name' => 'Bình', 'data' => [], 'status' => 'new']);

        return [
            Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => ['a' => 'b']]),
            Product::query()->create(['status' => 'draft', 'meta' => ['a' => 'bc']]),
        ];
    }));
    expect($bytes())->toBe([ContentBytes::ENTRIES => 10, ContentBytes::PRODUCTS => 11, ContentBytes::LEADS => strlen('Bình') + 2])
        ->and(app(SiteCounterBatch::class)->hasPending())->toBeFalse('nothing is held in the base application');

    sbRequest(fn (Application $sandbox) => $sandbox->make(Tenancy::class)->enter(1, function () use ($entry, $product): void {
        Entry::query()->findOrFail($entry->id)->update(['meta' => ['a' => 'bcd']]);
        Product::query()->findOrFail($product->id)->forceDelete();
    }));
    expect($bytes())->toBe([ContentBytes::ENTRIES => 12, ContentBytes::PRODUCTS => 0, ContentBytes::LEADS => strlen('Bình') + 2]);
});

it('follows a page\'s languages from the request sandbox: shown while one is published, gone with the last', function (): void {
    $work = static fn (Closure $do): mixed => sbRequest(static fn (Application $sandbox): mixed => $sandbox->make(Tenancy::class)->enter(1, $do));
    $id = $work(function (): int {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft']);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'published', 'body' => ['blocks' => []]]);
        $entry->forceFill(['status' => 'published', 'published_at' => now()->subMinute()])->save();

        return $entry->id;
    });
    $work(fn () => Entry::query()->findOrFail($id)->translations()->create(['locale' => 'en', 'title' => 'About', 'slug' => 'about', 'status' => 'published', 'body' => ['blocks' => []]]));
    expect(array_slice(sbTotals(), 0, 2))->toBe([1, 1]);

    $work(fn () => Entry::query()->findOrFail($id)->translations()->where('locale', 'vi')->firstOrFail()->delete());
    expect(array_slice(sbTotals(), 0, 2))->toBe([1, 1]);

    $work(fn () => Entry::query()->findOrFail($id)->translations()->where('locale', 'en')->firstOrFail()->delete());
    expect(array_slice(sbTotals(), 0, 2))->toBe([1, 0]);
});
