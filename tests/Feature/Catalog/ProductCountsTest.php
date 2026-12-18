<?php

use App\Modules\Admin\Livewire\Catalog\Index as CatalogIndex;
use App\Modules\Catalog\Actions\ChangeProductStatus;
use App\Modules\Catalog\Actions\ForceDeleteProducts;
use App\Modules\Catalog\Actions\UnpublishExpiredProduct;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/*
 * The website's product totals on "Tổng quan" (ProductCounts): every write of a product, or of its
 * first or last language, moves them when its transaction commits, whichever action makes it; a row
 * of a bulk action that failed adds nothing; another website's totals never move; and
 * counters:reconcile corrects a total that drifted. Totals are read after each step committed.
 */

beforeEach(function (): void {
    seedTenancy();
    enableCatalog(1);
    enableCatalog(2);
});

/** @return array{0: int, 1: int} products not in the Trash, products on sale, as committed */
function pcTotals(int $site = 1): array
{
    expect(app(CurrentSite::class)->hasId())->toBeFalse('read the totals after the step committed');

    return app(Tenancy::class)->enter($site, fn (): array => array_values(app(SiteCounters::class)->read([ProductCounts::TOTAL, ProductCounts::PUBLIC])['values']));
}

/**
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function pcIn(Closure $work): mixed
{
    return app(Tenancy::class)->enter(1, $work);
}

function pcProduct(string $status = 'draft', array $extra = []): Product
{
    $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now()->subDay() : null, ...$extra]);
    $product->translations()->create(['locale' => 'vi', 'name' => "Sản phẩm {$product->id}", 'slug' => "san-pham-{$product->id}"]);

    return $product->refresh();
}

it('moves the totals with a new product, a status change, an end time, trash, restore and a delete for good', function (): void {
    [$draft, $live] = pcIn(fn (): array => [pcProduct(), pcProduct('published')]);
    expect(pcTotals())->toBe([2, 1]);

    pcIn(fn () => app(ChangeProductStatus::class)->handle($draft->fresh(), 'published'));
    expect(pcTotals())->toBe([2, 2]);
    pcIn(fn () => app(ChangeProductStatus::class)->handle($draft->fresh(), 'archived'));
    expect(pcTotals())->toBe([2, 1]);

    // its end time passing takes it off sale
    pcIn(fn () => $live->fresh()?->forceFill(['expires_at' => now()->subSecond()])->save());
    expect(pcIn(fn (): bool => app(UnpublishExpiredProduct::class)->handle($live->fresh())))->toBeTrue();
    expect(pcTotals())->toBe([2, 0]);

    pcIn(function () use ($draft): void {
        app(ChangeProductStatus::class)->handle($draft->fresh(), 'published');
        $draft->fresh()?->delete();
    });
    expect(pcTotals())->toBe([1, 0]);
    pcIn(fn () => Product::withTrashed()->whereKey($draft->id)->firstOrFail()->restore());
    expect(pcTotals())->toBe([2, 1]);

    // purged: one from the Trash (nothing more), one straight away
    pcIn(fn () => $live->fresh()?->delete());
    expect(pcTotals())->toBe([1, 1]);
    expect(pcIn(fn (): int => app(ForceDeleteProducts::class)->handle([Product::withTrashed()->findOrFail($live->id), $draft->fresh()])))->toBe(2);
    expect(pcTotals())->toBe([0, 0]);
});

it('counts a product on sale only while it has a language, as the storefront shows it', function (): void {
    $product = pcIn(fn (): Product => Product::query()->create(['status' => 'published', 'published_at' => now()->subDay()]));
    expect(pcTotals())->toBe([1, 0]);

    $vi = pcIn(fn () => $product->translations()->create(['locale' => 'vi', 'name' => 'Sản phẩm', 'slug' => "san-pham-{$product->id}"]));
    expect(pcTotals())->toBe([1, 1]);
    $en = pcIn(fn () => $product->translations()->create(['locale' => 'en', 'name' => 'Product', 'slug' => "product-{$product->id}"]));
    expect(pcTotals())->toBe([1, 1]);

    pcIn(fn () => $vi->delete());
    expect(pcTotals())->toBe([1, 1]);
    pcIn(fn () => $en->delete());
    expect(pcTotals())->toBe([1, 0]);

    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
});

it('adds nothing for a row of a bulk publish that failed (its address is another page\'s), nor for the undo of it', function (): void {
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    $manager = User::factory()->create();
    pcIn(fn () => grantRole($manager, 'cat-manager', ['catalog.view', 'catalog.manage']));
    app(TeamContext::class)->forget();

    [$clash, $free] = pcIn(function () use ($manager): array {
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'author_id' => $manager->id]);
        $page->translations()->create(['locale' => 'vi', 'title' => 'Giới thiệu', 'slug' => 'gioi-thieu', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/gioi-thieu', 'entry_id' => $page->id]);
        $clash = Product::query()->create(['status' => 'draft']);
        $clash->translations()->create(['locale' => 'vi', 'name' => 'Giới thiệu', 'slug' => 'gioi-thieu']);

        return [$clash, pcProduct()];
    });
    expect(pcTotals())->toBe([2, 0]);

    $test = pcIn(fn () => Livewire::actingAs($manager)->test(CatalogIndex::class)->call('toggleSelect', [$clash->ulid, $free->ulid])->call('bulkPublish'));
    expect($test->get('toastMsg'))->toContain(__('catalog.bulk_failed_route', ['count' => 1]))
        ->and(pcIn(fn () => [$clash->fresh()?->status, $free->fresh()?->status]))->toBe(['draft', 'published'])
        ->and(pcTotals())->toBe([2, 1]);

    pcIn(fn () => $test->call('undoLast'));
    expect(pcTotals())->toBe([2, 0]);
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
});

it('never moves another website\'s product totals', function (): void {
    app(Tenancy::class)->enter(1, fn () => pcProduct('published'));

    expect(pcTotals(1))->toBe([1, 1])->and(pcTotals(2))->toBe([0, 0]);
});

it('corrects drifted product totals on the nightly reconcile', function (): void {
    pcIn(function (): void {
        pcProduct('published');
        pcProduct();
    });
    pcIn(fn () => app(SiteCounters::class)->addMany([ProductCounts::TOTAL => 4, ProductCounts::PUBLIC => -1]));
    expect(pcTotals())->toBe([6, 0]);

    Log::spy();
    $this->artisan('counters:reconcile')->assertSuccessful();
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Site counter drifted' && $context['metric'] === ProductCounts::TOTAL);

    expect(pcTotals())->toBe([2, 1]);
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
});
