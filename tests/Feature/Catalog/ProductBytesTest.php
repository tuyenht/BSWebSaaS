<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Support\ProductBytes;
use App\Modules\Catalog\Support\ProductTrash;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use Illuminate\Support\Facades\DB;

/*
 * What the website's products take of its storage (ProductBytes, `products.bytes`): every write of a
 * product or of one of its languages moves it by what it adds or takes away; the Trash still counts; a
 * delete for good takes its languages off too; and the nightly recount finds nothing to correct.
 */

beforeEach(function (): void {
    seedTenancy();
    enableCatalog(1);
    enableCatalog(2);
});

/**
 * $work in website $site, in a transaction of its own.
 *
 * @template T
 *
 * @param  Closure(): T  $work
 * @return T
 */
function pbIn(Closure $work, int $site = 1): mixed
{
    return app(Tenancy::class)->enter($site, $work);
}

/** The website's total, as committed. */
function pbTotal(int $site = 1): int
{
    return pbIn(fn (): int => app(SiteCounters::class)->read([ProductBytes::METRIC])['values'][ProductBytes::METRIC], $site);
}

/** What the rows of $site really hold, column by column, read past RLS. */
function pbTrue(int $site = 1): int
{
    return (int) DB::connection('pgsql_admin')->scalar(<<<'SQL'
        SELECT (SELECT coalesce(sum(octet_length(meta::text)), 0) FROM products WHERE site_id = :a)
            + (SELECT coalesce(sum(octet_length(name) + octet_length(coalesce(description, '')) + octet_length(coalesce(summary, ''))
                + octet_length(coalesce(seo_title, '')) + octet_length(coalesce(seo_description, ''))), 0) FROM product_translations WHERE site_id = :b)
        SQL, ['a' => $site, 'b' => $site]);
}

function pbProduct(string $name = 'Máy tiện'): Product
{
    $product = Product::query()->create(['status' => 'draft', 'price' => 1500000, 'meta' => ['specs' => [['k' => 'Độ chính xác', 'v' => '0,01 mm']], 'ratio' => 1.5]]);
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => "sp-{$product->id}", 'description' => '<p>Mô tả "đầy đủ"</p>',
        'summary' => 'Tóm tắt', 'seo_title' => 'Google', 'seo_description' => 'Mô tả Google']);

    return $product;
}

it('counts a new product, its languages and what each save changes', function (): void {
    $product = pbIn(fn (): Product => pbProduct());
    expect(pbTotal())->toBe(pbTrue())->toBeGreaterThan(100);

    pbIn(fn () => ProductTranslation::query()->where('product_id', $product->id)->firstOrFail()->update(['description' => str_repeat('dài ', 300), 'summary' => null]));
    expect(pbTotal())->toBe(pbTrue())->toBeGreaterThan(1400);
    pbIn(fn () => Product::query()->findOrFail($product->id)->update(['meta' => []]));
    expect(pbTotal())->toBe(pbTrue());

    $one = pbTotal();
    pbIn(fn () => $product->translations()->create(['locale' => 'en', 'name' => 'Lathe', 'slug' => 'lathe']));
    expect(pbTotal())->toBe($one + strlen('Lathe'));
    pbIn(fn () => ProductTranslation::query()->where('locale', 'en')->firstOrFail()->delete());
    expect(pbTotal())->toBe($one);
});

it('counts a product made without data, and one read without the column it changes', function (): void {
    $product = pbIn(function (): Product {
        $product = Product::query()->create(['status' => 'draft']);
        $product->update(['meta' => ['a' => 'b']]);

        return $product;
    });
    expect(pbTotal())->toBe(pbTrue())->toBe(strlen('{"a": "b"}'));

    pbIn(fn () => Product::query()->whereKey($product->id)->firstOrFail(['id', 'status'])->update(['meta' => ['a' => 'dài hơn']]));
    expect(pbTotal())->toBe(pbTrue())->toBe(strlen('{"a": "dài hơn"}'));
});

it('asks nothing for a new price, stock or status', function (): void {
    $product = pbIn(fn (): Product => pbProduct());
    $asked = 0;
    DB::listen(function ($query) use (&$asked): void {
        $asked += str_contains($query->sql, 'octet_length') || in_array(ProductBytes::METRIC, $query->bindings, true) ? 1 : 0;
    });

    pbIn(fn () => Product::query()->findOrFail($product->id)->update(['price' => 2, 'stock' => 5, 'status' => 'published', 'published_at' => now()]));

    expect($asked)->toBe(0);
    pbIn(fn () => ProductTranslation::query()->where('product_id', $product->id)->firstOrFail()->update(['name' => 'Tên mới']));
    expect($asked)->toBe(1); // a new name moves the total, in one statement
});

it('keeps counting a product in the Trash until it is deleted for good, one read for the chunk', function (): void {
    $gone = pbIn(fn (): array => array_map(fn (int $i): Product => pbProduct("Cũ {$i}"), range(1, 4)));
    $kept = pbIn(fn (): Product => pbProduct('Còn lại'));
    $all = pbTotal();

    pbIn(function () use ($gone, $kept): void {
        $kept->delete();
        foreach ($gone as $product) {
            $product->delete();
        }
    });
    expect(pbTotal())->toBe($all);
    pbIn(function () use ($kept): void {
        Product::withTrashed()->findOrFail($kept->id)->restore();
        Product::onlyTrashed()->toBase()->update(['deleted_at' => now()->subDays(ProductTrash::DAYS + 1)]);
    });
    expect(pbTotal())->toBe($all);

    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'octet_length') ? 1 : 0;
    });
    $this->artisan('products:purge-trash')->assertSuccessful();

    expect($reads)->toBe(1)
        ->and(pbIn(fn (): int => Product::withTrashed()->count()))->toBe(1)
        ->and(pbTotal())->toBe(pbTrue())->toBeGreaterThan(0)->toBeLessThan($all);
    pbIn(fn () => $kept->fresh()?->forceDelete());
    expect(pbTotal())->toBe(0);
});

it('adds nothing for a write whose savepoint rolled back, and never moves another website\'s total', function (): void {
    pbIn(fn () => pbProduct());
    $before = pbTotal();
    pbIn(function (): void {
        try {
            DB::transaction(function (): void {
                pbProduct('Không lưu');
                throw new RuntimeException('this row fails');
            });
        } catch (RuntimeException) {
        }
    });
    pbIn(fn () => pbProduct('Website 2'), 2);

    expect(pbTotal())->toBe($before)->toBe(pbTrue())
        ->and(pbTotal(2))->toBe(pbTrue(2))->toBeGreaterThan(0);
});

it('leaves nothing for the nightly recount after a mixed series, and fills a total never counted', function (): void {
    [$a, $b] = pbIn(fn (): array => [pbProduct('A'), pbProduct('B')]);
    pbIn(fn () => $a->translations()->firstOrFail()->update(['name' => 'A đổi tên', 'description' => null]));
    pbIn(fn () => $a->fresh()?->delete());
    pbIn(fn () => Product::withTrashed()->findOrFail($a->id)->restore());
    pbIn(fn () => $b->fresh()?->forceDelete());
    pbIn(fn () => pbProduct('Website 2'), 2);
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();

    $counted = pbTotal();
    DB::connection('pgsql_admin')->table('site_counters')->where('metric', ProductBytes::METRIC)->where('site_id', 1)->delete();
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 1')->assertSuccessful();
    expect(pbTotal())->toBe($counted)->toBe(pbTrue())->toBeGreaterThan(0);
});
