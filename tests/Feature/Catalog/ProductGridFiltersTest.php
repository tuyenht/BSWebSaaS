<?php

use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Catalog\Support\NextPriceChange;
use App\Modules\Catalog\Support\ProductsInLanguage;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Storefront\EdgeCache\PageEndTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * What a product block can narrow, order and skip: featured products, products on sale, the price a visitor
 * sees. All of it in the read, so the block is full when enough products match and its count says the same.
 */

beforeEach(function (): void {
    seedTenancy();
    app()->setLocale('vi');
    $this->travelTo(CarbonImmutable::parse('2026-05-10 02:00', 'UTC'));
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
});

/** @param  array<string, mixed>  $values */
function pgfProduct(int $n, array $values = [], ?Taxonomy $category = null, bool $english = true): Product
{
    $product = Product::query()->create($values + ['status' => 'published', 'published_at' => sprintf('2026-03-%02d 08:00:00', $n)]);
    foreach ($english ? ['vi', 'en'] : ['vi'] as $locale) {
        $product->translations()->create(['locale' => $locale, 'name' => "SP {$n}", 'slug' => "sp-{$n}-{$locale}"]);
        SiteRoute::query()->create(['locale' => $locale, 'path' => "/sp-{$n}-{$locale}", 'product_id' => $product->id]);
    }
    if ($category !== null) {
        $product->assignCategories([$category->id]);
    }

    return $product->refresh();
}

function pgfMode(string $mode, bool $reference = false): void
{
    foreach (['mode' => ['value' => $mode], 'display' => ['reference_price' => $reference]] as $key => $value) {
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => $key], ['value' => $value]);
    }
}

/**
 * The numbers of the products drawn, in order; the panel's count has to agree.
 *
 * @param  array<string, mixed>  $props
 * @return list<int>
 */
function pgfDrawn(array $props, string $locale = 'vi'): array
{
    $drawn = array_map(static fn (array $item): int => (int) substr($item['title'], 3), app(ProductGridComponent::class)->data($props + ['limit' => 10, 'locale' => $locale])['items']);
    expect(app(ProductGridComponent::class)->listCount($props + ['limit' => 10], $locale))->toBe(count($drawn));

    return $drawn;
}

/** 1 featured 500; 2 no price; 3 on sale 900 -> 100; 4 featured, on sale 800 -> 300; 5 sale over 200; 6 sale to come 400; 7 featured, no price. */
function pgfSeed(): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'product_cat']);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga']);
    pgfProduct(1, ['price' => 500, 'is_featured' => true], $category);
    pgfProduct(2, [], $category);
    pgfProduct(3, ['price' => 900, 'sale_price' => 100], $category, english: false);
    pgfProduct(4, ['price' => 800, 'sale_price' => 300, 'sale_starts_at' => now()->subDay(), 'sale_ends_at' => now()->addDays(3), 'is_featured' => true], $category);
    pgfProduct(5, ['price' => 200, 'sale_price' => 50, 'sale_ends_at' => now()->subHour()]);
    pgfProduct(6, ['price' => 400, 'sale_price' => 10, 'sale_starts_at' => now()->addDay()]);
    pgfProduct(7, ['is_featured' => true]);

    return $category;
}

it('narrows and orders the products by what a visitor sees', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = pgfSeed();
        pgfMode('commerce');
        $in = ['source' => 'category', 'taxonomy_key' => $category->ulid];

        expect(pgfDrawn([]))->toBe([7, 6, 5, 4, 3, 2, 1])
            ->and(pgfDrawn(['featured_only' => true]))->toBe([7, 4, 1])
            ->and(pgfDrawn(['on_sale_only' => true]))->toBe([4, 3])
            ->and(pgfDrawn(['featured_only' => true, 'on_sale_only' => true]))->toBe([4])
            ->and(pgfDrawn(['on_sale_only' => true, 'sort' => 'oldest']))->toBe([3, 4])
            ->and(pgfDrawn(['sort' => 'price_asc']))->toBe([3, 5, 4, 6, 1, 2, 7])
            ->and(pgfDrawn(['sort' => 'price_desc']))->toBe([1, 6, 4, 5, 3, 7, 2])
            ->and(pgfDrawn(['sort' => 'price_asc', 'on_sale_only' => true]))->toBe([3, 4])
            ->and(pgfDrawn(['sort' => 'price_desc', 'featured_only' => true]))->toBe([1, 4, 7])
            ->and(pgfDrawn($in + ['sort' => 'price_asc']))->toBe([3, 4, 1, 2])
            ->and(pgfDrawn($in + ['featured_only' => true]))->toBe([4, 1])
            ->and(pgfDrawn(['sort' => 'price_asc', 'variant' => 'overlay', 'limit' => 2]))->toBe([3, 5]);
    });
});

it('skips the first products after the filters and before the limit', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgfSeed();
        pgfMode('commerce');

        expect(pgfDrawn(['offset' => 2, 'limit' => 2]))->toBe([5, 4])
            ->and(pgfDrawn(['offset' => 1, 'featured_only' => true]))->toBe([4, 1])
            ->and(pgfDrawn(['offset' => 2, 'limit' => 3, 'sort' => 'price_asc']))->toBe([4, 6, 1])
            ->and(pgfDrawn(['offset' => 5, 'sort' => 'price_desc']))->toBe([7, 2])
            ->and(pgfDrawn(['offset' => 20]))->toBe([]);

        // one more matches past the page: «view all» stays, and goes when none does
        $more = static fn (array $props): bool => app(ProductGridComponent::class)->data($props + ['locale' => 'vi', 'layout' => 'grid', 'featured_only' => true])['display']['view_all'];
        expect($more(['limit' => 2]))->toBeTrue()
            ->and($more(['limit' => 2, 'offset' => 1]))->toBeFalse()
            // in the order of the price too: 3 featured, 7 in all
            ->and($more(['limit' => 2, 'sort' => 'price_asc']))->toBeTrue()
            ->and($more(['limit' => 3, 'sort' => 'price_desc']))->toBeFalse()
            ->and($more(['limit' => 3, 'sort' => 'price_asc', 'featured_only' => false, 'offset' => 3]))->toBeTrue()
            ->and($more(['limit' => 3, 'sort' => 'price_asc', 'featured_only' => false, 'offset' => 4]))->toBeFalse();
    });
});

it('leaves out drafts, the trash and what is sold out, whatever the filter or the order', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgfSeed();
        pgfMode('commerce');
        $sale = ['price' => 700, 'sale_price' => 1, 'is_featured' => true];
        pgfProduct(8, ['status' => 'draft'] + $sale);
        pgfProduct(9, $sale)->delete();
        pgfProduct(10, ['stock' => 0] + $sale);

        expect(pgfDrawn(['featured_only' => true]))->toBe([10, 7, 4, 1])
            ->and(pgfDrawn(['sort' => 'price_asc', 'limit' => 2]))->toBe([10, 3]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'display'], ['value' => ['out_of_stock' => CatalogMode::OUT_HIDE]]);
    });
    app()->forgetScopedInstances(); // the settings are read once per request
    app(Tenancy::class)->enter(1, function (): void {
        expect(pgfDrawn(['featured_only' => true]))->toBe([7, 4, 1])
            ->and(pgfDrawn(['on_sale_only' => true]))->toBe([4, 3])
            ->and(pgfDrawn(['sort' => 'price_asc']))->toBe([3, 5, 4, 6, 1, 2, 7])
            ->and(pgfDrawn(['sort' => 'price_desc', 'on_sale_only' => true]))->toBe([4, 3]);
    });
});

it('draws nothing, and waits for no sale, in a category it cannot find', function (): void {
    $foreign = app(Tenancy::class)->enter(2, function (): string {
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat']);
        pgfProduct(9, ['price' => 5, 'sale_price' => 1], $category, english: false);

        return (string) $category->refresh()->ulid;
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        pgfSeed();
        pgfMode('commerce');

        foreach ([$foreign, '01ARZ3NDEKTSV4RRFFQ69G5FAV', 'nope', '', null, ['x']] as $key) {
            foreach (['newest', 'price_asc'] as $sort) {
                expect(pgfDrawn(['source' => 'category', 'taxonomy_key' => $key, 'sort' => $sort, 'on_sale_only' => $sort === 'newest']))->toBe([]);
            }
        }
        expect(app(NextPriceChange::class)->at())->toBeNull();
    });
});

it('takes a product in when its sale starts and lets it go when the sale is over', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgfSeed();
        pgfMode('commerce');
    });
    $at = function (string $moment): array {
        $this->travelTo(CarbonImmutable::parse($moment, 'UTC'));
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, fn (): array => [pgfDrawn(['on_sale_only' => true]), pgfDrawn(['sort' => 'price_asc', 'limit' => 4])]);
    };

    // product 6 goes on sale on the 11th at 02:00; the sale of product 4 ends on the 13th at 02:00
    expect($at('2026-05-11 01:59:59'))->toBe([[4, 3], [3, 5, 4, 6]])
        ->and($at('2026-05-11 02:00:00'))->toBe([[6, 4, 3], [6, 3, 5, 4]])
        ->and($at('2026-05-13 02:00:00'))->toBe([[6, 4, 3], [6, 3, 5, 4]])
        ->and($at('2026-05-13 02:00:01'))->toBe([[6, 3], [6, 3, 5, 1]]);
});

it('puts products of one price in the order they were made', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgfMode('commerce');
        pgfProduct(1, ['price' => 100]);
        pgfProduct(2, ['price' => 300, 'sale_price' => 100]);
        pgfProduct(3, ['price' => 100]);

        expect(pgfDrawn(['sort' => 'price_asc']))->toBe([1, 2, 3])
            ->and(pgfDrawn(['sort' => 'price_desc']))->toBe([3, 2, 1]);
    });
});

it('has nothing on sale and no order by price on a website that shows no price', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgfSeed();
        pgfMode('brochure');
        app()->forgetScopedInstances();
    });
    app(Tenancy::class)->enter(1, function (): void {
        expect(pgfDrawn(['on_sale_only' => true]))->toBe([])
            ->and(pgfDrawn(['sort' => 'price_asc']))->toBe([7, 6, 5, 4, 3, 2, 1])
            ->and(app(NextPriceChange::class)->at())->toBeNull();
        pgfMode('brochure', reference: true);
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function (): void {
        expect(pgfDrawn(['on_sale_only' => true]))->toBe([4, 3])
            ->and(pgfDrawn(['sort' => 'price_asc', 'limit' => 2]))->toBe([3, 5]);
    });
});

it('keeps to the page\'s language and website', function (bool $few): void {
    app(Tenancy::class)->enter(2, function (): void {
        pgfMode('commerce');
        pgfProduct(9, ['price' => 1, 'is_featured' => true]);
        pgfProduct(8, ['price' => 900, 'sale_price' => 2]);
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function () use ($few): void {
        pgfSeed();
        pgfMode('commerce');
        app(ProductsInLanguage::class)->learn('en', $few);

        expect(pgfDrawn(['on_sale_only' => true], 'en'))->toBe([4])
            ->and(pgfDrawn(['sort' => 'price_asc', 'offset' => 1], 'en'))->toBe([4, 6, 1, 2, 7])
            ->and(pgfDrawn(['featured_only' => true], 'en'))->toBe([7, 4, 1]);
    });
})->with(['walking the products' => false, 'its few versions first' => true]);

it('draws a block with values it does not know, or hand picked, as it did', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgfSeed();
        pgfMode('commerce');
        $all = [7, 6, 5, 4, 3, 2, 1];
        $keys = [Product::query()->where('price', 200)->value('ulid'), Product::query()->where('price', 500)->value('ulid')];

        expect(pgfDrawn(['featured_only' => 'yes', 'on_sale_only' => 1, 'sort' => 'price', 'offset' => 'x']))->toBe($all)
            ->and(pgfDrawn(['offset' => -3]))->toBe($all)
            ->and(pgfDrawn(['featured_only' => false, 'on_sale_only' => null]))->toBe($all)
            ->and(pgfDrawn(['source' => 'picked', 'product_keys' => $keys, 'featured_only' => true, 'on_sale_only' => true, 'sort' => 'price_desc', 'offset' => 1]))->toBe([5, 1]);
    });
});

it('reads no more statements with the filters on, and says when a sale next changes the list', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $category = pgfSeed();
        pgfMode('commerce');
        $count = static function (array $props): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(ProductGridComponent::class)->data($props + ['limit' => 6, 'locale' => 'vi']);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count([]);
        $plain = $count([]);

        expect($count(['featured_only' => true, 'offset' => 1]))->toBe($plain)
            ->and($count(['on_sale_only' => true, 'sort' => 'price_asc']))->toBe($plain)
            // the category's id, read from its key
            ->and($count(['source' => 'category', 'taxonomy_key' => $category->ulid]))->toBe($plain + 1)
            ->and($count(['source' => 'category', 'taxonomy_key' => $category->ulid, 'featured_only' => true, 'sort' => 'price_asc']))->toBe($plain + 1);
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function (): void {
        // product 6 is not in the list; its sale starts tomorrow
        pgfDrawn(['on_sale_only' => true, 'limit' => 1]);
        expect(app(NextPriceChange::class)->at()?->equalTo(now()->addDay()))->toBeTrue();
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function (): void {
        // an empty list too
        pgfDrawn(['on_sale_only' => true, 'offset' => 20]);
        expect(app(NextPriceChange::class)->at()?->equalTo(now()->addDay()))->toBeTrue();
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function (): void {
        // product 6 is not in this category: the next change is the end of product 4's sale
        pgfDrawn(['source' => 'category', 'taxonomy_key' => Taxonomy::query()->value('ulid'), 'sort' => 'price_desc', 'limit' => 1]);
        expect(app(NextPriceChange::class)->at()?->equalTo(now()->addDays(3)))->toBeTrue();
    });
});

it('keeps the page no longer when a sale starts while the list is being read', function (array $props): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgfSeed();
        pgfMode('commerce');
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, function () use ($props): void {
        $starts = CarbonImmutable::now()->addDay();
        $this->travelTo($starts->subMillisecond());
        // the clock passes the start of product 6's sale as soon as the list is read
        DB::listen(function (QueryExecuted $query) use ($starts): void {
            if (str_contains($query->sql, 'sale_price')) {
                $this->travelTo($starts->addMillisecond());
            }
        });
        $items = app(ProductGridComponent::class)->data($props + ['on_sale_only' => true, 'limit' => 6, 'locale' => 'vi'])['items'];

        expect(array_column($items, 'title'))->not->toContain('SP 6')
            ->and(app(NextPriceChange::class)->at()?->equalTo($starts))->toBeTrue()
            ->and(app(PageEndTime::class)->secondsLeft())->toBe(1);
    });
})->with(['a list with products' => [[]], 'an empty one' => [['offset' => 20]], 'in the order of the price' => [['sort' => 'price_asc']]]);

it('counts two blocks with different filters apart', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgfSeed();
        pgfMode('commerce');
        $counts = app(ListCount::class);

        expect($counts->of('product_grid', ['limit' => 10], 'vi'))->toBe(7)
            ->and($counts->of('product_grid', ['limit' => 10, 'featured_only' => true], 'vi'))->toBe(3)
            ->and($counts->of('product_grid', ['limit' => 10, 'on_sale_only' => true], 'vi'))->toBe(2)
            ->and($counts->of('product_grid', ['limit' => 10, 'offset' => 5], 'vi'))->toBe(2);
    });
});
