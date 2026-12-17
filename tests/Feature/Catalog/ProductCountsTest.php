<?php

use App\Modules\Catalog\Actions\ChangeProductStatus;
use App\Modules\Catalog\Actions\ForceDeleteProducts;
use App\Modules\Catalog\Actions\UnpublishExpiredProduct;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Facades\Log;

/*
 * The website's product totals on "Tổng quan" (ProductCounts): every write of a product moves them in
 * its own transaction, whichever action makes it; another website's totals never move; and
 * counters:reconcile corrects a total that drifted.
 */

beforeEach(function (): void {
    seedTenancy();
    enableCatalog(1);
    enableCatalog(2);
});

/** @return array{0: int, 1: int} products not in the Trash, products on sale */
function pcTotals(int $site = 1): array
{
    $read = fn (): array => array_values(app(SiteCounters::class)->read([ProductCounts::TOTAL, ProductCounts::PUBLIC])['values']);

    return app(CurrentSite::class)->hasId() ? $read() : app(Tenancy::class)->enter($site, $read);
}

function pcProduct(string $status = 'draft', array $extra = []): Product
{
    $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now()->subDay() : null, ...$extra]);
    $product->translations()->create(['locale' => 'vi', 'name' => "Sản phẩm {$product->id}", 'slug' => "san-pham-{$product->id}"]);

    return $product->refresh();
}

it('moves the totals with a new product, a status change, an end time, trash, restore and a delete for good', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $draft = pcProduct();
        $live = pcProduct('published');
        expect(pcTotals())->toBe([2, 1]);

        app(ChangeProductStatus::class)->handle($draft->fresh(), 'published');
        expect(pcTotals())->toBe([2, 2]);
        app(ChangeProductStatus::class)->handle($draft->fresh(), 'archived');
        expect(pcTotals())->toBe([2, 1]);

        // its end time passing takes it off sale
        $live->forceFill(['expires_at' => now()->subSecond()])->save();
        expect(app(UnpublishExpiredProduct::class)->handle($live->fresh()))->toBeTrue();
        expect(pcTotals())->toBe([2, 0]);

        app(ChangeProductStatus::class)->handle($draft->fresh(), 'published');
        $draft->fresh()?->delete();
        expect(pcTotals())->toBe([1, 0]);
        Product::withTrashed()->whereKey($draft->id)->firstOrFail()->restore();
        expect(pcTotals())->toBe([2, 1]);

        // purged: one from the Trash (nothing more), one straight away
        $live->fresh()?->delete();
        expect(pcTotals())->toBe([1, 1]);
        expect(app(ForceDeleteProducts::class)->handle([Product::withTrashed()->findOrFail($live->id), $draft->fresh()]))->toBe(2);
        expect(pcTotals())->toBe([0, 0]);
    });
});

it('never moves another website\'s product totals', function (): void {
    app(Tenancy::class)->enter(1, fn () => pcProduct('published'));

    expect(pcTotals(1))->toBe([1, 1])->and(pcTotals(2))->toBe([0, 0]);
});

it('corrects drifted product totals on the nightly reconcile', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pcProduct('published');
        pcProduct();
        app(SiteCounters::class)->addMany([ProductCounts::TOTAL => 4, ProductCounts::PUBLIC => -1]);
    });
    expect(pcTotals())->toBe([6, 0]);

    Log::spy();
    $this->artisan('counters:reconcile')->assertSuccessful();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Site counter drifted' && $context['metric'] === ProductCounts::TOTAL);

    expect(pcTotals())->toBe([2, 1]);
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
});
