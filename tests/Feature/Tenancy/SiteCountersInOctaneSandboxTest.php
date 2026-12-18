<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\EntryCounts;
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
