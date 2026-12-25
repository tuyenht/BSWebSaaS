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
use Illuminate\Support\Facades\DB;

/*
 * The orders of a product block that put parts one after the other (the featured first, those out of stock last)
 * and the order by name: each is one list, so what it skips, counts and says about "more" is taken over all of it.
 */

beforeEach(function (): void {
    seedTenancy();
    app()->setLocale('vi');
    $this->travelTo(CarbonImmutable::parse('2026-05-10 02:00', 'UTC'));
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
});

/** The names used below, in the order of the Vietnamese alphabet. */
const PGO_NAMES = ['An', 'Ăn', 'Ân', 'Da', 'Đa', 'Oc', 'Ốc', 'Ơc', 'Ưng'];

/**
 * number => [name, featured, stock, price, sale price, day published]; two share a day, two a price, two a name.
 *
 * @return array<int, array{0: string, 1: bool, 2: int|null, 3: int|null, 4: int|null, 5: int}>
 */
function pgoRows(): array
{
    return [
        1 => ['An', true, 0, 500, null, 5],
        2 => ['Đa', false, null, 300, null, 5],
        3 => ['Da', false, 5, 300, null, 7],
        4 => ['Da', true, 0, null, null, 3],
        5 => ['Ốc', false, 0, 900, 100, 9],
        6 => ['Ân', true, 5, 800, 300, 1],
        7 => ['Ưng', true, null, null, null, 9],
        8 => ['Oc', false, 0, 300, null, 2],
        9 => ['Ăn', false, 0, null, null, 8],
        10 => ['Ơc', false, 7, 100, null, 4],
    ];
}

/** @param  array<string, mixed>  $values */
function pgoProduct(int $n, string $name, array $values = [], ?string $english = null): Product
{
    $product = Product::query()->create($values + ['status' => 'published', 'published_at' => '2026-03-01 08:00:00']);
    foreach (['vi' => $name] + ($english === null ? [] : ['en' => $english]) as $locale => $said) {
        $product->translations()->create(['locale' => $locale, 'name' => $said, 'slug' => "pgo-{$n}-{$locale}"]);
        SiteRoute::query()->create(['locale' => $locale, 'path' => "/pgo-{$n}", 'product_id' => $product->id]);
    }

    return $product;
}

/** @param  array<string, mixed>  $display */
function pgoMode(string $mode, array $display = []): void
{
    foreach (['mode' => ['value' => $mode], 'display' => $display] as $key => $value) {
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => $key], ['value' => $value]);
    }
}

/** The products above, 1, 3, 4, 5, 6 and 8 of them in one category, beside a draft and another website's product. */
function pgoSeed(): Taxonomy
{
    app(Tenancy::class)->enter(2, fn (): Product => pgoProduct(99, 'A', ['is_featured' => true, 'price' => 1]));

    return app(Tenancy::class)->enter(1, function (): Taxonomy {
        $category = Taxonomy::query()->create(['vocabulary' => 'product_cat']);
        $category->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga']);
        foreach (pgoRows() as $n => [$name, $featured, $stock, $price, $sale, $day]) {
            $product = pgoProduct($n, $name, ['is_featured' => $featured, 'stock' => $stock, 'price' => $price, 'sale_price' => $sale, 'published_at' => sprintf('2026-03-%02d 08:00:00', $day)]);
            if (in_array($n, [1, 3, 4, 5, 6, 8], true)) {
                $product->assignCategories([$category->id]);
            }
        }
        pgoProduct(98, 'A', ['is_featured' => true, 'status' => 'draft']);

        return $category->refresh();
    });
}

/**
 * The numbers of the products drawn, in order; the panel's count has to agree.
 *
 * @param  array<string, mixed>  $props
 * @return list<int>
 */
function pgoDrawn(array $props, string $locale = 'vi'): array
{
    $props += ['limit' => 20, 'locale' => $locale];
    $drawn = array_map(static fn (array $item): int => (int) preg_replace('/.*pgo-/', '', $item['url']), app(ProductGridComponent::class)->data($props)['items']);
    expect(app(ProductGridComponent::class)->listCount($props, $locale))->toBe(count($drawn));

    return $drawn;
}

/**
 * The whole list these choices make, worked out row by row.
 *
 * @param  array<string, mixed>  $props
 * @return list<int>
 */
function pgoExpected(array $props): array
{
    $rows = array_filter(pgoRows(), static fn (array $row, int $n): bool => (! isset($props['source']) || in_array($n, [1, 3, 4, 5, 6, 8], true))
        && (! ($props['featured_only'] ?? false) || $row[1])
        && (! ($props['on_sale_only'] ?? false) || $row[4] !== null)
        && ($props['out_of_stock'] !== 'hide' || $row[2] !== 0), ARRAY_FILTER_USE_BOTH);
    $sort = $props['sort'];
    $numbers = array_keys($rows);
    usort($numbers, static function (int $a, int $b) use ($rows, $sort, $props): int {
        [$x, $y] = [$rows[$a], $rows[$b]];
        $shown = static fn (array $row): ?int => $row[4] ?? $row[3];
        $place = $props['out_of_stock'] === 'last' ? ($x[2] === 0) <=> ($y[2] === 0) : 0;
        $place = $place !== 0 || $sort !== 'featured' ? $place : $y[1] <=> $x[1];
        $up = in_array($sort, ['oldest', 'price_asc', 'title'], true) ? 1 : -1;
        $by = match ($sort) {
            'title' => array_search($x[0], PGO_NAMES, true) <=> array_search($y[0], PGO_NAMES, true),
            'price_asc', 'price_desc' => ($shown($x) === null) <=> ($shown($y) === null) ?: $up * ($shown($x) <=> $shown($y)),
            default => $up * ($x[5] <=> $y[5]),
        };

        return $place !== 0 ? $place : ($by !== 0 ? $by : $up * ($a <=> $b));
    });

    return $numbers;
}

it('draws one list from its parts, whatever is chosen together, and skips and cuts over all of it', function (string $sort): void {
    $category = pgoSeed();
    app(Tenancy::class)->enter(1, function () use ($sort, $category): void {
        pgoMode('commerce');
        foreach (['show', 'last', 'hide'] as $out) {
            foreach ([[], ['featured_only' => true], ['on_sale_only' => true]] as $filter) {
                foreach ([[], ['source' => 'category', 'taxonomy_key' => $category->ulid]] as $source) {
                    $props = $source + $filter + ['sort' => $sort, 'out_of_stock' => $out];
                    $whole = pgoExpected($props);
                    $said = json_encode($props);

                    expect(pgoDrawn($props))->toBe($whole, $said)
                        ->and(pgoDrawn(['offset' => 2, 'limit' => 3] + $props))->toBe(array_slice($whole, 2, 3), $said)
                        ->and(pgoDrawn(['offset' => 5, 'limit' => 4] + $props))->toBe(array_slice($whole, 5, 4), $said);
                }
            }
        }
    });
})->with(['newest', 'oldest', 'price_asc', 'price_desc', 'featured', 'title']);

it('fills a list the products in stock leave room in with those out of stock, also when it starts among the first', function (string $sort, array $whole): void {
    pgoSeed();
    app(Tenancy::class)->enter(1, function () use ($sort, $whole): void {
        pgoMode('commerce');
        $props = ['sort' => $sort, 'out_of_stock' => 'last'];

        // five are in stock: a list they fill to the last place, one they do not, one across the border, one past it
        expect(pgoDrawn(['limit' => 5] + $props))->toBe(array_slice($whole, 0, 5))
            ->and(pgoDrawn(['limit' => 6] + $props))->toBe(array_slice($whole, 0, 6))
            ->and(pgoDrawn(['offset' => 3, 'limit' => 4] + $props))->toBe(array_slice($whole, 3, 4))
            ->and(pgoDrawn(['offset' => 6, 'limit' => 4] + $props))->toBe(array_slice($whole, 6, 4));
    });
})->with([
    'newest' => ['newest', [7, 3, 2, 10, 6, 5, 9, 1, 4, 8]],
    'cheapest' => ['price_asc', [10, 2, 3, 6, 7, 5, 8, 1, 4, 9]],
    'featured' => ['featured', [7, 6, 3, 2, 10, 1, 4, 5, 9, 8]],
    'by name' => ['title', [6, 3, 2, 10, 7, 1, 9, 4, 8, 5]],
]);

it('says there is more only when the parts together hold more', function (): void {
    pgoSeed();
    app(Tenancy::class)->enter(1, function (): void {
        pgoMode('commerce');
        $more = static fn (array $props): bool => app(ProductGridComponent::class)->data($props + ['locale' => 'vi', 'layout' => 'grid', 'out_of_stock' => 'last'])['display']['view_all'];

        foreach (['featured', 'title', 'price_asc', 'newest'] as $sort) {
            expect($more(['sort' => $sort, 'limit' => 9]))->toBeTrue()
                ->and($more(['sort' => $sort, 'limit' => 10]))->toBeFalse()
                ->and($more(['sort' => $sort, 'limit' => 4, 'offset' => 5]))->toBeTrue()
                ->and($more(['sort' => $sort, 'limit' => 4, 'offset' => 6]))->toBeFalse();
        }
    });
});

it('follows the names of the page\'s language, however it finds that language\'s products', function (bool $few): void {
    app(Tenancy::class)->enter(1, function () use ($few): void {
        pgoProduct(1, 'An', english: 'Zinc');
        pgoProduct(2, 'Ưng', english: 'Anvil');
        pgoProduct(3, 'Ba');
        pgoProduct(4, 'Ca', english: '');
        app(ProductsInLanguage::class)->learn('en', $few);

        expect(pgoDrawn(['sort' => 'title']))->toBe([1, 3, 4, 2])
            ->and(pgoDrawn(['sort' => 'title'], 'en'))->toBe([2, 1]);
    });
})->with(['few versions' => true, 'many' => false]);

it('lets the website decide first about products that are out of stock', function (): void {
    pgoSeed();
    $all = pgoExpected(['sort' => 'newest', 'out_of_stock' => 'show']);
    $inStock = pgoExpected(['sort' => 'newest', 'out_of_stock' => 'hide']);
    // each step as a request of its own
    $site = static function (Closure $step): mixed {
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, $step);
    };

    // a website that shows no stock says nothing about it
    $site(fn () => pgoMode('brochure', ['reference_price' => true, 'out_of_stock' => 'hide']));
    foreach (['last', 'hide'] as $choice) {
        expect($site(fn (): array => pgoDrawn(['out_of_stock' => $choice])))->toBe($all)
            ->and($site(fn (): string => ProductGridComponent::soldOut(['out_of_stock' => $choice])))->toBe('show');
    }

    // one that hides them hides them here too
    $site(fn () => pgoMode('commerce', ['out_of_stock' => 'hide']));
    foreach (['show', 'last', 'hide'] as $choice) {
        expect($site(fn (): array => pgoDrawn(['out_of_stock' => $choice])))->toBe($inStock);
    }

    $site(fn () => pgoMode('commerce'));
    $site(function () use ($all): void {
        $keys = array_map(static fn (int $n): string => (string) SiteRoute::query()->where('path', "/pgo-{$n}")->join('products', 'products.id', '=', 'routes.product_id')->value('products.ulid'), [5, 3, 1]);

        expect(pgoDrawn([]))->toBe($all)
            ->and(pgoDrawn(['out_of_stock' => 'gone', 'sort' => 'position']))->toBe($all)
            ->and(pgoDrawn(['out_of_stock' => ['hide']]))->toBe($all)
            ->and(pgoDrawn(['source' => 'picked', 'product_keys' => $keys, 'out_of_stock' => 'hide', 'sort' => 'title']))->toBe([5, 3, 1]);
    });
});

it('reads no more statements for the new choices, and counts blocks that differ in them apart', function (): void {
    pgoSeed();
    app(Tenancy::class)->enter(1, function (): void {
        pgoMode('commerce');
        $count = static function (array $props): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(ProductGridComponent::class)->data($props + ['limit' => 6, 'locale' => 'vi']);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $count([]);
        $plain = $count([]);
        foreach ([['sort' => 'featured'], ['sort' => 'title'], ['out_of_stock' => 'last'], ['out_of_stock' => 'hide'], ['sort' => 'price_desc', 'out_of_stock' => 'last', 'offset' => 2]] as $props) {
            expect($count($props))->toBe($plain);
        }

        $counts = app(ListCount::class);
        expect($counts->of('product_grid', ['limit' => 20], 'vi'))->toBe(10)
            ->and($counts->of('product_grid', ['limit' => 20, 'out_of_stock' => 'hide'], 'vi'))->toBe(5);
    });
});

it('counts the end of a sale that ends at the moment the list is read as a change to come', function (array $props): void {
    app(Tenancy::class)->enter(1, function () use ($props): void {
        pgoMode('commerce');
        pgoProduct(1, 'An', ['price' => 500, 'sale_price' => 100, 'sale_ends_at' => now()]);
        app(ProductGridComponent::class)->data($props + ['locale' => 'vi']);

        expect(app(NextPriceChange::class)->at()?->equalTo(now()))->toBeTrue()
            ->and(app(PageEndTime::class)->secondsLeft())->toBe(1);
    });
})->with(['on a card' => [[]], 'of a product the list does not show' => [['on_sale_only' => true, 'offset' => 20]], 'both' => [['sort' => 'price_asc']]]);

it('does not count a sale that starts at the moment the list is read, which its prices show already', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgoMode('commerce');
        pgoProduct(1, 'An', ['price' => 500, 'sale_price' => 100, 'sale_starts_at' => now()]);
        $items = app(ProductGridComponent::class)->data(['on_sale_only' => true, 'locale' => 'vi'])['items'];

        expect($items[0]['offer']['amount'])->toBe(100)->and(app(NextPriceChange::class)->at())->toBeNull();
    });
});

it('reads the clock once for a draw, and once for a product\'s own offer', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        pgoMode('commerce');
        $starts = CarbonImmutable::now()->addDay();
        pgoProduct(1, 'An', ['price' => 500, 'sale_price' => 100, 'sale_starts_at' => $starts]);
        $product = pgoProduct(2, 'Ba', ['price' => 300, 'sale_price' => 100, 'sale_starts_at' => $starts])->refresh();
        // the sale has started by the second time the catalog's own code asks for the time
        $clock = static function (Closure $draw) use ($starts): mixed {
            app()->forgetInstance(NextPriceChange::class);
            $asked = 0;
            CarbonImmutable::setTestNow(static function () use (&$asked, $starts): CarbonImmutable {
                // who asks: the first caller behind Carbon, now() and the Date facade. A stored date read by Eloquent
                // asks the test clock too, and is no reading of the time.
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                    $file = $frame['file'] ?? '';
                    if ($file !== '' && preg_match('#/vendor/nesbot/carbon/|/Illuminate/(?:Foundation/helpers|Support/(?:functions|DateFactory|Facades/(?:Date|Facade)))\.php$#', $file) !== 1) {
                        $asked += str_contains($file, '/app/Modules/Catalog/') ? 1 : 0;

                        break;
                    }
                }

                return $asked > 1 ? $starts->addMinute() : $starts->subMinute();
            });

            try {
                return $draw();
            } finally {
                CarbonImmutable::setTestNow($starts->subMinute());
                expect($asked)->toBe(1);
            }
        };
        $noted = static fn (): bool => app(NextPriceChange::class)->at()?->equalTo($starts) === true;
        $draw = static fn (array $props): array => app(ProductGridComponent::class)->data($props + ['locale' => 'vi'])['items'];

        expect($clock(static fn (): ?array => app(CatalogMode::class)->offer($product))['amount'])->toBe(300)->and($noted())->toBeTrue();
        // no card asks here, so only the read of the next change can have noted it
        expect($clock(static fn (): array => $draw(['on_sale_only' => true])))->toBe([])->and($noted())->toBeTrue();
        expect(array_column(array_column($clock(static fn (): array => $draw(['sort' => 'price_asc'])), 'offer'), 'amount'))->toBe([300, 500])->and($noted())->toBeTrue();
        expect(array_column(array_column($clock(static fn (): array => $draw(['variant' => 'overlay'])), 'offer'), 'amount'))->toBe([300, 500])->and($noted())->toBeTrue();
    });
});

it('has the edge drop the pages of the website when what orders a block changes', function (Closure $change): void {
    $product = app(Tenancy::class)->enter(1, fn (): Product => pgoProduct(1, 'An', ['stock' => 5]));
    $edge = edgeCacheRecorder();
    app(Tenancy::class)->enter(1, fn () => $change($product->fresh()));

    expect($edge->calls)->toBe([['hosts', ['a.test']]]);
})->with([
    'sold out' => [fn (Product $product) => $product->update(['stock' => 0])],
    'featured' => [fn (Product $product) => $product->update(['is_featured' => true])],
    'renamed' => [fn (Product $product) => $product->translations()->first()?->update(['name' => 'Ba'])],
]);
