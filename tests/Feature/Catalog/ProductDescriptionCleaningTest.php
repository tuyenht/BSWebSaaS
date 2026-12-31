<?php

declare(strict_types=1);

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Shared\Support\RichTextSanitizer;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;

/*
 * A product description is printed on the product page as it is stored, so the models clean it on every
 * write: whoever saves it, and whether or not the caller cleaned it first.
 */

beforeEach(fn () => seedTenancy());

const PDC_RAW = '<p onclick="x()">Mô tả <strong>chắc</strong></p><script>x()</script><p><a href="javascript:x()">xem</a><img src="https://files.test/a.png" alt="Ảnh" onerror="x()"></p>';

it('stores a clean description on every road through the models', function (Closure $write): void {
    $stored = app(Tenancy::class)->enter(1, function () use ($write): string {
        $product = Product::query()->create(['status' => 'published']);

        return (string) $write($product)->refresh()->description;
    });

    expect($stored)->toContain('Mô tả <strong>chắc</strong>', 'src="https://files.test/a.png"')
        ->not->toContain('script', 'onclick', 'onerror')
        ->toBe(app(RichTextSanitizer::class)->full(PDC_RAW));
})->with([
    'create' => fn (Product $product) => $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may', 'description' => PDC_RAW]),
    'update' => function (Product $product) {
        $row = $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may', 'description' => '<p>Cũ</p>']);
        $row->update(['description' => PDC_RAW]);

        return $row;
    },
    'a property set, then saved' => function (Product $product) {
        $row = new ProductTranslation(['product_id' => $product->id, 'locale' => 'vi', 'name' => 'Máy', 'slug' => 'may']);
        $row->description = PDC_RAW;
        $row->save();

        return $row;
    },
    'a copy of a row from before the cast' => function (Product $product) {
        $old = $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may']);
        DB::table('product_translations')->where('id', $old->getKey())->update(['description' => PDC_RAW]);
        $copy = $old->refresh()->replicate()->fill(['locale' => 'en', 'slug' => 'machine', 'description' => PDC_RAW]);
        $copy->save();

        return $copy;
    },
    'the waiting language version' => fn (Product $product) => ProductTranslationDraft::query()->updateOrCreate(['product_id' => $product->id, 'locale' => 'en'], ['name' => 'Machine', 'slug' => 'machine', 'description' => PDC_RAW]),
]);

it('leaves an empty description, a clean one and the one already stored as they are', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $product = Product::query()->create(['status' => 'published']);
        $clean = app(RichTextSanitizer::class)->full('<h2>Thông số</h2><table><tbody><tr><td>Nặng</td><td>5 &amp; 6 kg</td></tr></tbody></table><p>Dài 2 &lt; 3 m</p>');
        $row = $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may', 'description' => $clean]);
        expect($row->refresh()->description)->toBe($clean);

        $row->description = $clean;
        expect($row->isDirty())->toBeFalse();

        $row->update(['description' => null]);
        expect($row->refresh()->description)->toBeNull();

        // a row from before the cast is not rewritten by a save that only sets its own text back
        DB::table('product_translations')->where('id', $row->getKey())->update(['description' => '<p class="cu">Cũ</p>']);
        $row->refresh()->fill(['description' => '<p class="cu">Cũ</p>', 'name' => 'Máy mới'])->save();
        expect($row->refresh()->description)->toBe('<p class="cu">Cũ</p>')->and($row->name)->toBe('Máy mới');
    });
});
