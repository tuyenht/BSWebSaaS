<?php

use App\Modules\Catalog\Actions\ForceDeleteProducts;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductDescriptionUsage;
use App\Modules\Media\Actions\PurgeMedia;
use App\Modules\Media\Models\Media;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * The pictures a product's descriptions show by address have an "in use" row each (mediables, owner
 * product, collection description), made from the descriptions of every language in the transaction of
 * the save, and made or corrected for stored descriptions by catalog:description-usage.
 */

beforeEach(function (): void {
    seedTenancy();
    Storage::fake('r2');
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://files.test']);
});

/** @param  array<string, mixed>  $attrs */
function pduFile(string $name, int $site = 1, array $attrs = []): Media
{
    $key = ($site === 1 ? 'aaaaaa' : 'bbbbbb')."/{$name}-ab12.png";

    return app(Tenancy::class)->enter($site, fn (): Media => Media::query()->create(array_merge([
        'collection' => 'library', 'slug' => $name, 'hash' => hash('sha256', $key), 'storage_key' => $key,
        'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
    ], $attrs)));
}

/** A description that shows these files. */
function pduHtml(Media ...$files): string
{
    return '<p>Mô tả</p>'.implode('', array_map(fn (Media $file): string => '<p><img src="https://files.test/'.$file->storage_key.'?w=1280" alt="Ảnh"></p>', $files));
}

/** @param  array<string, string|null>  $descriptions */
function pduProduct(array $descriptions, string $slug = 'may-mau'): Product
{
    $product = Product::query()->create(['status' => 'published']);
    foreach ($descriptions as $locale => $html) {
        $product->translations()->create(['locale' => $locale, 'name' => 'Máy mẫu', 'slug' => $slug, 'description' => $html]);
    }

    return $product;
}

/** @return list<array{0: int, 1: int}> every description row of the site: [product id, media id], read outside the tenant context */
function pduRows(int $site = 1): array
{
    return DB::connection('pgsql_admin')->table('mediables')->where('site_id', $site)->where('mediable_type', 'product')->where('collection', 'description')
        ->orderBy('mediable_id')->orderBy('media_id')->get(['mediable_id', 'media_id'])
        ->map(fn (object $row): array => [(int) $row->mediable_id, (int) $row->media_id])->all();
}

/** Put a description past the models, as it was stored before the rows existed. */
function pduStore(Product $product, string $locale, ?string $html): void
{
    DB::connection('pgsql_admin')->table('product_translations')->where('product_id', $product->id)->where('locale', $locale)->update(['description' => $html]);
}

/** @param  array<string, mixed>  $options  @return array{0: int, 1: string} */
function pduRun(array $options = []): array
{
    $exit = Artisan::call('catalog:description-usage', $options);

    return [$exit, Artisan::output()];
}

it('adds, keeps, replaces and drops the rows with the pictures of a description', function (): void {
    $a = pduFile('a');
    $b = pduFile('b');
    $c = pduFile('c');
    [$product, $vi] = app(Tenancy::class)->enter(1, function () use ($a, $b): array {
        $product = pduProduct(['vi' => pduHtml($a, $b)]);

        return [$product, $product->translations()->where('locale', 'vi')->firstOrFail()];
    });
    expect(pduRows())->toBe([[$product->id, $a->id], [$product->id, $b->id]]);
    $kept = DB::connection('pgsql_admin')->table('mediables')->where('media_id', $a->id)->value('id');

    app(Tenancy::class)->enter(1, fn () => $vi->update(['description' => pduHtml($a, $c)]));
    expect(pduRows())->toBe([[$product->id, $a->id], [$product->id, $c->id]])
        ->and(DB::connection('pgsql_admin')->table('mediables')->where('media_id', $a->id)->value('id'))->toBe($kept);

    app(Tenancy::class)->enter(1, fn () => $vi->update(['description' => '<p>Không còn ảnh</p>']));
    expect(pduRows())->toBe([]);

    app(Tenancy::class)->enter(1, fn () => $vi->update(['description' => pduHtml($b)]));
    app(Tenancy::class)->enter(1, fn () => $vi->update(['description' => null]));
    expect(pduRows())->toBe([]);
});

it('gives a picture one row, however often and in however many sizes the description shows it', function (): void {
    $a = pduFile('a');
    $product = app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => pduHtml($a, $a).'<img src="https://files.test/'.$a->storage_key.'"><img src="/media/'.$a->storage_key.'">']));

    expect(pduRows())->toBe([[$product->id, $a->id]]);
});

it('counts the pictures of every language: saving or removing one never drops what another shows', function (): void {
    $a = pduFile('a');
    $b = pduFile('b');
    $both = pduFile('both');
    $product = app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => pduHtml($a, $both), 'en' => pduHtml($b, $both)]));
    expect(pduRows())->toBe([[$product->id, $a->id], [$product->id, $b->id], [$product->id, $both->id]]);

    app(Tenancy::class)->enter(1, fn () => $product->translations()->where('locale', 'vi')->firstOrFail()->update(['description' => '<p>Chữ</p>']));
    expect(pduRows())->toBe([[$product->id, $b->id], [$product->id, $both->id]]);

    app(Tenancy::class)->enter(1, fn () => $product->translations()->where('locale', 'vi')->firstOrFail()->update(['description' => pduHtml($a)]));
    // a language removed through a row read without its description
    app(Tenancy::class)->enter(1, fn () => $product->translations()->where('locale', 'en')->firstOrFail(['id', 'site_id', 'product_id', 'locale'])->delete());
    expect(pduRows())->toBe([[$product->id, $a->id]]);

    app(Tenancy::class)->enter(1, fn () => $product->translations()->where('locale', 'vi')->firstOrFail()->delete());
    expect(pduRows())->toBe([]);
});

it('follows a language row moved to another product', function (): void {
    $a = pduFile('a');
    [$from, $to] = app(Tenancy::class)->enter(1, fn (): array => [pduProduct(['vi' => pduHtml($a)]), pduProduct([], 'khac')]);
    app(Tenancy::class)->enter(1, fn () => $from->translations()->firstOrFail()->update(['product_id' => $to->id]));

    expect(pduRows())->toBe([[$to->id, $a->id]]);
});

it('writes nothing when the pictures did not change, and reads nothing when there are none', function (): void {
    $a = pduFile('a');
    app(Tenancy::class)->enter(1, function () use ($a): void {
        $vi = pduProduct(['vi' => pduHtml($a)])->translations()->firstOrFail();
        $plain = pduProduct(['vi' => '<p>Chữ</p>'], 'chu')->translations()->firstOrFail();
        $log = function (Closure $save): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $save();
            $sql = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return $sql;
        };

        $same = $log(fn () => $vi->update(['description' => '<h2>Chữ mới</h2>'.pduHtml($a)]));
        expect(implode("\n", $same))->not->toMatch('/(insert into|update|delete from) "?mediables/')
            // the lock, the descriptions, one lookup of all the addresses and the rows, beside the save's own statements
            ->and(count(array_filter($same, fn (string $sql): bool => str_contains($sql, 'moved_from'))))->toBe(1)
            ->and($log(fn () => $vi->update(['summary' => 'Tóm tắt'])))->each->not->toContain('moved_from')
            ->and(implode("\n", $log(fn () => $vi->update(['name' => 'Tên mới']))))->not->toContain('mediables')
            ->and(implode("\n", $log(fn () => $plain->update(['description' => '<p>Chữ khác</p>']))))->not->toContain('mediables')->not->toContain('moved_from');
    });
});

it('costs a save with many pictures the same number of statements as one with a single picture', function (): void {
    $files = array_map(fn (int $i): Media => pduFile("anh-{$i}"), range(1, 12));
    app(Tenancy::class)->enter(1, function () use ($files): void {
        $count = function (string $slug, Media ...$shown): int {
            $vi = pduProduct(['vi' => '<p>Chữ</p>'], $slug)->translations()->firstOrFail();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $vi->update(['description' => pduHtml(...$shown)]);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $one = $count('mot', $files[0]);

        // the save itself, then: lock, descriptions, lookup, rows, insert
        expect($one)->toBeLessThanOrEqual(7)->and($count('nhieu', ...$files))->toBe($one);
    });
});

it('locks the product row, reads every language’s description after it and changes the rows last', function (): void {
    $a = pduFile('a');
    $b = pduFile('b');
    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $vi = pduProduct(['vi' => pduHtml($a)])->translations()->firstOrFail();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $vi->update(['description' => pduHtml($b)]);
        $sql = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $at = function (string $pattern) use ($sql): int {
            foreach ($sql as $i => $statement) {
                if (preg_match($pattern, trim($statement)) === 1) {
                    return $i;
                }
            }

            return -1;
        };
        $save = $at('/^update "product_translations"/');
        $lock = $at('/^select sku from products .* for no key update$/s');
        $read = $at('/^select product_id, description from product_translations/');
        $insert = $at('/^insert into mediables\s.*\sfor key share of m\s/s');
        $delete = $at('/^delete from mediables/');
        expect($save)->toBeGreaterThan(-1)
            ->and($lock)->toBeGreaterThan($save)
            ->and($read)->toBeGreaterThan($lock)
            ->and($insert)->toBeGreaterThan($read)
            ->and($delete)->toBeGreaterThan($insert);
    });
});

it('never changes the stored text, byte for byte, nor the product', function (): void {
    $a = pduFile('a');
    $html = "<p>Mô tả  &amp; <b>đậm</b>\r\n\t<img alt='x' src='https://files.test/{$a->storage_key}?w=1280'>"
        .'<img src="https://files.test/../x.png"><img src="https://files.test/a%2Fb.png"><img src="https://files.test/'.$a->storage_key.'?v=1"> 😀 &nbsp;<br>';
    [$product, $before] = app(Tenancy::class)->enter(1, function () use ($html): array {
        $product = pduProduct(['vi' => $html]);

        return [$product, (array) DB::table('products')->where('id', $product->id)->first()];
    });

    expect(pduRows())->toBe([[$product->id, $a->id]])
        ->and(DB::connection('pgsql_admin')->table('product_translations')->where('product_id', $product->id)->value('description'))->toBe($html);

    DB::connection('pgsql_admin')->table('product_translations')->where('product_id', $product->id)
        ->update(['updated_at' => '2026-01-01 00:00:00+00', 'content_changed_at' => '2026-01-01 00:00:00+00']);
    $text = (array) DB::connection('pgsql_admin')->table('product_translations')->where('product_id', $product->id)->first();
    DB::connection('pgsql_admin')->table('mediables')->delete();
    [$exit] = pduRun(['--apply' => true]);

    expect($exit)->toBe(0)->and(pduRows())->toBe([[$product->id, $a->id]])
        ->and((array) DB::connection('pgsql_admin')->table('product_translations')->where('product_id', $product->id)->first())->toEqual($text)
        ->and((array) DB::connection('pgsql_admin')->table('products')->where('id', $product->id)->first())->toEqual($before);
});

it('keeps the rows of a product through the Trash and back, follows a description saved there, and drops them when it is deleted for good', function (): void {
    $a = pduFile('a');
    $b = pduFile('b');
    $product = app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => pduHtml($a)]));
    $other = app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => pduHtml($a)], 'khac'));

    app(Tenancy::class)->enter(1, fn () => $product->delete());
    expect(pduRows())->toBe([[$product->id, $a->id], [$other->id, $a->id]]);

    app(Tenancy::class)->enter(1, fn () => Product::onlyTrashed()->findOrFail($product->id)->translations()->firstOrFail()->update(['description' => pduHtml($b)]));
    expect(pduRows())->toBe([[$product->id, $b->id], [$other->id, $a->id]]);

    app(Tenancy::class)->enter(1, fn () => Product::onlyTrashed()->findOrFail($product->id)->restore());
    expect(pduRows())->toBe([[$product->id, $b->id], [$other->id, $a->id]]);

    // a row of another kind on the same product is not this class's to drop, nor are another product's rows
    DB::connection('pgsql_admin')->table('mediables')->insert(['site_id' => 1, 'media_id' => $a->id, 'mediable_type' => 'product', 'mediable_id' => $product->id, 'collection' => 'khac', 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function () use ($product): void {
        Product::query()->findOrFail($product->id)->translations()->firstOrFail()->update(['description' => '<p>Chữ</p>']);
        expect(DB::table('mediables')->where('collection', 'khac')->count())->toBe(1);
        Product::query()->findOrFail($product->id)->translations()->firstOrFail()->update(['description' => pduHtml(Media::query()->orderBy('id')->firstOrFail())]);

        $product->refresh()->delete();
        expect(app(ForceDeleteProducts::class)->handle(Product::onlyTrashed()->get()))->toBe(1)
            ->and(DB::table('mediables')->where('collection', 'khac')->count())->toBe(1);
    });
    expect(pduRows())->toBe([[$other->id, $a->id]]);
});

it('drops the rows of every product deleted for good in one statement', function (): void {
    $a = pduFile('a');
    app(Tenancy::class)->enter(1, function () use ($a): void {
        foreach (['mot', 'hai', 'ba'] as $slug) {
            pduProduct(['vi' => pduHtml($a)], $slug)->delete();
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(ForceDeleteProducts::class)->handle(Product::onlyTrashed()->get(), scheduled: true);
        $drops = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, 'delete from mediables'));
        DB::disableQueryLog();

        expect($drops)->toHaveCount(1);
    });
    expect(pduRows())->toBe([]);
});

it('drops the rows of a file deleted for good and makes none for it later, without failing the save', function (): void {
    $a = pduFile('a');
    $b = pduFile('b');
    $product = app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => pduHtml($a, $b)]));
    app(Tenancy::class)->enter(1, function () use ($a): void {
        Media::query()->findOrFail($a->id)->delete();
        app(PurgeMedia::class)->handle(Media::onlyTrashed()->whereKey($a->id)->get());
    });
    expect(pduRows())->toBe([[$product->id, $b->id]]);

    app(Tenancy::class)->enter(1, fn () => $product->translations()->firstOrFail()->update(['description' => '<h2>Mới</h2>'.pduHtml($a, $b)]));
    expect(pduRows())->toBe([[$product->id, $b->id]]);
});

it('adds no row for a file gone or of another website since it was found', function (): void {
    $mine = pduFile('cua-minh');
    $theirs = pduFile('cua-nguoi-khac', 2);
    $product = app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => '<p>Chữ</p>']));

    app(Tenancy::class)->enter(1, fn () => ProductDescriptionUsage::write(1, ['add' => [[$product->id, $theirs->id], [$product->id, 999999], [$product->id, $mine->id]], 'drop' => []]));
    app(Tenancy::class)->enter(1, fn () => ProductDescriptionUsage::write(1, ['add' => [[$product->id, $mine->id]], 'drop' => []]));

    expect(pduRows())->toBe([[$product->id, $mine->id]])->and(pduRows(2))->toBe([]);
});

it('never writes a row for another website’s file or product', function (): void {
    $theirs = pduFile('cua-site-b', 2);
    $mine = pduFile('cua-site-a');
    $theirProduct = app(Tenancy::class)->enter(2, fn (): Product => pduProduct(['vi' => pduHtml($theirs)]));
    app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => pduHtml($theirs).'<img src="https://files.b.test/'.$mine->storage_key.'">']));
    expect(pduRows(1))->toBe([])->and(pduRows(2))->toBe([[$theirProduct->id, $theirs->id]]);

    // called with another website's product: its row is not there to lock, and its rows are left alone
    app(Tenancy::class)->enter(1, fn () => ProductDescriptionUsage::sync(1, $theirProduct->id));
    expect(pduRows(1))->toBe([])->and(pduRows(2))->toBe([[$theirProduct->id, $theirs->id]]);
});

it('asks for the website of a file itself, without the database’s row rule', function (): void {
    $theirs = pduFile('cua-nguoi-khac', 2);
    $product = app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => '<p>Chữ</p>']));
    DB::usingConnection('pgsql_admin', fn () => ProductDescriptionUsage::write(1, ['add' => [[$product->id, $theirs->id]], 'drop' => []]));

    expect(pduRows())->toBe([])->and(pduRows(2))->toBe([]);
});

it('drops what a product that is gone left when it is asked about', function (): void {
    $a = pduFile('a');
    DB::connection('pgsql_admin')->table('mediables')->insert(['site_id' => 1, 'media_id' => $a->id, 'mediable_type' => 'product', 'mediable_id' => 999999, 'collection' => 'description', 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, fn () => ProductDescriptionUsage::sync(1, 999999));

    expect(pduRows())->toBe([]);
});

it('adds the rows when a text without pictures gets one, and asks nothing for a new text without', function (): void {
    $a = pduFile('a');
    $product = app(Tenancy::class)->enter(1, function () use ($a): Product {
        $product = pduProduct([]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $vi = $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may', 'description' => '<p>Chữ</p>']);
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        expect($sql)->not->toContain('mediables')->not->toContain('moved_from');
        $vi->update(['description' => pduHtml($a)]);

        return $product;
    });

    expect(pduRows())->toBe([[$product->id, $a->id]]);
});

it('rolls the rows back with the save', function (): void {
    $a = pduFile('a');
    try {
        app(Tenancy::class)->enter(1, function () use ($a): void {
            pduProduct(['vi' => pduHtml($a)]);

            throw new RuntimeException('the save fails');
        });
    } catch (RuntimeException) {
    }

    expect(pduRows())->toBe([])->and(DB::connection('pgsql_admin')->table('products')->count())->toBe(0);
});

it('compares every website in a dry run and writes nothing until --apply, then finds nothing more', function (): void {
    $a = pduFile('a');
    $b = pduFile('b');
    $moved = pduFile('moved', attrs: ['meta' => ['moved_from' => 'an-vinh/library/moved.png']]);
    $theirs = pduFile('theirs', 2);
    [$vi, $trashed] = app(Tenancy::class)->enter(1, fn (): array => [pduProduct(['vi' => pduHtml($b), 'en' => null]), pduProduct(['vi' => null], 'rac')]);
    $second = app(Tenancy::class)->enter(2, fn (): Product => pduProduct(['vi' => null]));
    app(Tenancy::class)->enter(1, fn () => $trashed->delete());
    pduStore($vi, 'vi', pduHtml($a, $a, $theirs).'<img src="https://files.test/aaaaaa/khong-co.png"><img src="https://b.test/media/x/y.png"><img src="https://cdn.example.test/z.png">');
    pduStore($vi, 'en', '<img src="https://files.test/an-vinh/library/moved.png">');
    pduStore($trashed, 'vi', pduHtml($a));
    pduStore($second, 'vi', pduHtml($theirs));
    $before = pduRows();

    [$exit, $output] = pduRun();
    expect($exit)->toBe(0)
        ->and($output)->toContain('Dry run')
        ->toContain('Site 1: 2 product(s) read, 3 picture(s) found, 3 row(s) to add, 1 row(s) to remove, 1 address(es) not found, 2 address(es) of another site.')
        ->toContain('Site 2: 1 product(s) read, 1 picture(s) found, 1 row(s) to add, 0 row(s) to remove, 0 address(es) not found, 0 address(es) of another site.')
        ->and(pduRows())->toBe($before)->and(pduRows(2))->toBe([]);

    [$exit, $output] = pduRun(['--apply' => true]);
    $after = [[$vi->id, $a->id], [$vi->id, $moved->id], [$trashed->id, $a->id]];
    expect($exit)->toBe(0)
        ->and($output)->not->toContain('Dry run')->toContain('3 row(s) to add, 1 row(s) to remove')
        ->and(pduRows())->toBe($after)->and(pduRows(2))->toBe([[$second->id, $theirs->id]]);

    foreach ([[], ['--apply' => true]] as $options) {
        [$exit, $output] = pduRun($options);
        expect($exit)->toBe(0)
            ->and($output)->toContain('Site 1: 2 product(s) read, 3 picture(s) found, 0 row(s) to add, 0 row(s) to remove')
            ->and(pduRows())->toBe($after);
    }
});

it('walks the products a batch at a time, of one website or from a product or website on', function (): void {
    $a = pduFile('a');
    $products = app(Tenancy::class)->enter(1, fn (): array => array_map(fn (int $i): Product => pduProduct(['vi' => null], "sp-{$i}"), range(1, 5)));
    $second = app(Tenancy::class)->enter(2, fn (): Product => pduProduct(['vi' => null]));
    $theirs = pduFile('b', 2);
    array_walk($products, fn (Product $product) => pduStore($product, 'vi', pduHtml($a)));
    pduStore($second, 'vi', pduHtml($theirs));

    [, $output] = pduRun(['--apply' => true, '--site' => 1, '--after' => $products[2]->id, '--chunk' => 1]);
    expect($output)->toContain('Site 1: 2 product(s) read')->not->toContain('Site 2')
        ->and(array_column(pduRows(), 0))->toBe([$products[3]->id, $products[4]->id]);

    [, $output] = pduRun(['--apply' => true, '--from-site' => 2]);
    expect($output)->toContain('Site 2: 1 product(s) read')->not->toContain('Site 1')->and(pduRows(2))->toHaveCount(1);

    [, $output] = pduRun(['--apply' => true, '--chunk' => 2]);
    expect($output)->toContain('Site 1: 5 product(s) read, 5 picture(s) found, 3 row(s) to add')->and(pduRows())->toHaveCount(5);

    [$exit, $output] = pduRun(['--after' => 3]);
    expect($exit)->toBe(1)->and($output)->toContain('--after goes with --site.');
});

it('keeps the batches done when one is stopped, says where to go on, still does the other websites, and goes on from there', function (): void {
    $a = pduFile('a');
    $products = app(Tenancy::class)->enter(1, fn (): array => array_map(fn (int $i): Product => pduProduct(['vi' => null], "sp-{$i}"), range(1, 4)));
    $second = app(Tenancy::class)->enter(2, fn (): Product => pduProduct(['vi' => null]));
    $theirs = pduFile('b', 2);
    array_walk($products, fn (Product $product) => pduStore($product, 'vi', pduHtml($a)));
    pduStore($second, 'vi', pduHtml($theirs));

    // the third product's row cannot be had: another connection holds it
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    // a run that waits for ever would hang this test: the holder is cut off and the row comes free instead
    $admin->statement("set local idle_in_transaction_session_timeout = '15s'");
    $admin->table('products')->where('id', $products[2]->id)->lockForUpdate()->value('id');
    try {
        [$exit, $output] = pduRun(['--apply' => true, '--chunk' => 2]);
    } finally {
        $admin->rollBack();
    }
    expect($exit)->toBe(1)
        ->and($output)->toContain("stopped after product {$products[1]->id}")->toContain("--site=1 --after={$products[1]->id}")
        ->toContain('Site 2: 1 product(s) read')
        ->and(array_column(pduRows(), 0))->toBe([$products[0]->id, $products[1]->id])
        ->and(pduRows(2))->toHaveCount(1);

    [$exit] = pduRun(['--apply' => true, '--site' => 1, '--after' => $products[1]->id]);
    expect($exit)->toBe(0)->and(array_column(pduRows(), 0))->toBe(array_map(fn (Product $product): int => $product->id, $products));
});

it('takes no lock on products in a dry run and locks each batch in id order with --apply', function (): void {
    $a = pduFile('a');
    $product = app(Tenancy::class)->enter(1, fn (): Product => pduProduct(['vi' => pduHtml($a)]));
    $log = function (array $options): string {
        DB::flushQueryLog();
        DB::enableQueryLog();
        pduRun($options + ['--site' => 1]);
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        return strtolower($sql);
    };

    expect($log([]))->not->toContain('for no key update')->not->toContain('for key share')
        ->and($log(['--apply' => true]))->toMatch('/order by "products"."id" asc limit \d+ for no key update/')->toContain('lock_timeout')
        ->and($product->exists)->toBeTrue();
});
