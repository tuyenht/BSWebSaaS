<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\MediaUsageLocator;
use App\Modules\Admin\Support\Settings\BranchList;
use App\Modules\Admin\Support\Settings\FloatingContactInput;
use App\Modules\Admin\Support\Settings\HeadingDecorInput;
use App\Modules\Catalog\Actions\ForceDeleteProducts;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\BlockMediaUsage;
use App\Modules\Cms\Support\ContentBlockMediaReconciler;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\Mediable;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteProfile;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Livewire\Livewire;

/*
 * A picture a product's description shows is in use: the library's tile, filter, drawer and Trash
 * question say so alike, and someone who may delete only their own unused files may not send it to the
 * Trash, whatever language shows it.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Storage::fake('r2');
    app()->setLocale('vi');
    config(['media.driver' => 'cloudflare', 'media.cloudflare.base' => 'https://files.test']);
});

/** A member of site 1 holding exactly what the shipped role template of that name grants. */
function dulUser(string $role): User
{
    $spec = PermissionRegistry::tenantRoleTemplates('corporate')[$role]['permissions'];
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, $spec === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $spec));

    return $user->fresh() ?? $user;
}

function dulFile(string $name, ?User $by = null, int $site = 1): Media
{
    $key = ($site === 1 ? 'aaaaaa' : 'bbbbbb')."/{$name}-ab12.png";

    return app(Tenancy::class)->enter($site, fn (): Media => Media::query()->create([
        'collection' => 'library', 'slug' => $name, 'hash' => hash('sha256', $key), 'storage_key' => $key,
        'original_filename' => "{$name}.png", 'disk' => 'r2', 'mime' => 'image/png', 'size' => 2048, 'created_by' => $by?->id,
    ]));
}

/** A product whose description in that language shows the file. Call inside the site. */
function dulProduct(Media $file, string $slug = 'may-mau', string $locale = 'vi', ?string $sku = 'VMC-850'): Product
{
    $product = Product::query()->create(['status' => 'published', 'sku' => $sku]);
    $product->translations()->create(['locale' => $locale, 'name' => 'Máy '.$slug, 'slug' => $slug,
        'description' => '<p><img src="https://files.test/'.$file->storage_key.'?w=1280" alt=""></p>']);

    return $product;
}

/**
 * What the three readers say of a file: listed places, counted places, in the filter's «Dùng ở», kept
 * from the Trash. The two forms of used and unused are checked to be each other's opposite.
 *
 * @return array{listed: list<string>, count: int, filter: bool, kept: bool}
 */
function dulSays(Media $file): array
{
    $locator = app(MediaUsageLocator::class);
    $is = function (bool $used, bool $live) use ($file, $locator): bool {
        $query = Media::withTrashed()->whereKey($file->id);
        $locator->constrain($query, $used, liveOwners: $live);

        return $query->exists();
    };
    expect($is(false, true))->toBe(! $is(true, true))->and($is(false, false))->toBe(! $is(true, false));

    return [
        'listed' => array_column($locator->usagesFor($file, 'vi'), 'role'),
        'count' => $locator->countsFor([$file])[$file->id],
        'filter' => $is(true, true),
        'kept' => $is(true, false),
    ];
}

it('lists, counts and filters a picture a description shows, one place for each product', function (): void {
    $file = dulFile('anh');
    $unused = dulFile('khong-dung');

    app(Tenancy::class)->enter(1, function () use ($file, $unused): void {
        $product = dulProduct($file);
        $product->translations()->create(['locale' => 'en', 'name' => 'Machine', 'slug' => 'machine', 'description' => '<img src="https://files.test/'.$file->storage_key.'">']);
        expect(dulSays($file))->toBe(['listed' => ['description'], 'count' => 1, 'filter' => true, 'kept' => true])
            ->and(app(MediaUsageLocator::class)->usagesFor($file, 'vi'))->toBe([[
                'kind' => 'product', 'role' => 'description', 'label' => 'Máy may-mau',
                'url' => route('admin.catalog.edit', ['ulid' => $product->ulid]), 'sub' => 'VMC-850',
            ]]);

        dulProduct($file, 'hai', sku: null);
        expect(dulSays($file))->toBe(['listed' => ['description', 'description'], 'count' => 2, 'filter' => true, 'kept' => true])
            ->and(dulSays($unused))->toBe(['listed' => [], 'count' => 0, 'filter' => false, 'kept' => false]);

        // the gallery of the same product is a place of its own
        $product->images()->create(['media_id' => $file->id, 'position' => 0]);
        expect(dulSays($file))->toBe(['listed' => ['gallery', 'description', 'description'], 'count' => 3, 'filter' => true, 'kept' => true]);
    });
});

it('says «Chưa dùng» while the product is in the Trash, keeps the picture from deletion, and lets it go with the product', function (): void {
    $file = dulFile('anh');

    app(Tenancy::class)->enter(1, function () use ($file): void {
        $product = dulProduct($file);
        $product->delete();
        expect(dulSays($file))->toBe(['listed' => [], 'count' => 0, 'filter' => false, 'kept' => true]);

        $product->restore();
        expect(dulSays($file))->toBe(['listed' => ['description'], 'count' => 1, 'filter' => true, 'kept' => true]);

        $product->delete();
        app(ForceDeleteProducts::class)->handle(Product::onlyTrashed()->get());
        expect(dulSays($file))->toBe(['listed' => [], 'count' => 0, 'filter' => false, 'kept' => false]);
    });
});

it('counts no row that names another website’s product, no product at all, or another kind of owner', function (): void {
    $file = dulFile('anh');
    $fileOfB = dulFile('cua-b', site: 2);
    $theirs = app(Tenancy::class)->enter(2, fn (): Product => dulProduct($fileOfB));
    $row = fn (array $row): array => $row + ['media_id' => $file->id, 'site_id' => 1, 'collection' => 'description', 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()];
    DB::connection('pgsql_admin')->table('mediables')->insert([
        $row(['mediable_type' => 'product', 'mediable_id' => $theirs->id]),
        $row(['mediable_type' => 'product', 'mediable_id' => 999999]),
        $row(['mediable_type' => 'site_setting', 'mediable_id' => 1]),
    ]);
    // a purged file's row keeps no id: it must not turn «unused» off for every file
    DB::connection('pgsql_admin')->table('mediables')->insert(['media_id' => null] + $row(['mediable_type' => 'product', 'mediable_id' => $theirs->id]));

    app(Tenancy::class)->enter(1, function () use ($file): void {
        expect(dulSays($file))->toBe(['listed' => [], 'count' => 0, 'filter' => false, 'kept' => false]);
    });
    // the same number as a product of this website, but another kind of owner, or another kind of row
    $mine = app(Tenancy::class)->enter(1, fn (): Product => Product::query()->create(['status' => 'published']));
    DB::connection('pgsql_admin')->table('mediables')->insert([
        $row(['mediable_type' => 'site_setting', 'mediable_id' => $mine->id]),
        ['collection' => 'khac'] + $row(['mediable_type' => 'product', 'mediable_id' => $mine->id]),
    ]);
    app(Tenancy::class)->enter(1, function () use ($file): void {
        expect(dulSays($file))->toBe(['listed' => [], 'count' => 0, 'filter' => false, 'kept' => false]);
    });
    $own = app(Tenancy::class)->enter(1, fn (): Product => Product::query()->create(['status' => 'published']));
    DB::connection('pgsql_admin')->table('mediables')->insert(['media_id' => null] + $row(['mediable_type' => 'product', 'mediable_id' => $own->id]));
    app(Tenancy::class)->enter(1, function () use ($file): void {
        expect(dulSays($file))->toBe(['listed' => [], 'count' => 0, 'filter' => false, 'kept' => false]);
    });
});

it('keeps «own» from sending a picture a description shows to the Trash, until the description drops it', function (string $locale): void {
    $me = dulUser('author');
    $file = dulFile('cua-toi', $me);

    app(Tenancy::class)->enter(1, function () use ($me, $file, $locale): void {
        $product = dulProduct($file, locale: $locale);
        Livewire::actingAs($me)->test(Library::class)
            ->call('togglePick', $file->ulid)->call('trashPicked')
            ->assertSet('toastTone', 'error')
            ->call('confirmTrash');
        $drawer = Livewire::actingAs($me)->test(Library::class)->call('openDetail', $file->ulid)
            ->assertSee(__('media.drw.why_used', ['n' => 1]))
            ->assertSee(__('media.drw.g_description'))
            ->assertDontSeeHtml('wire:click="trashDetail"');
        $drawer->call('trashDetail')->call('confirmTrash');
        expect(Media::onlyTrashed()->count())->toBe(0);

        $product->translations()->firstOrFail()->update(['description' => '<p>Không còn ảnh</p>']);
        Livewire::actingAs($me)->test(Library::class)->call('togglePick', $file->ulid)->call('trashPicked');
        expect(Media::onlyTrashed()->pluck('id')->all())->toBe([$file->id]);
    });
})->with(['vi', 'en']);

it('asks «any» before sending such a picture to the Trash, and sends it when told to', function (): void {
    $me = dulUser('editor');
    $file = dulFile('cua-toi', $me);

    app(Tenancy::class)->enter(1, function () use ($me, $file): void {
        dulProduct($file);
        Livewire::actingAs($me)->test(Library::class)
            ->call('togglePick', $file->ulid)->call('trashPicked')->assertSet('askTrashOpen', true)
            ->call('confirmTrash');
        expect(Media::onlyTrashed()->pluck('id')->all())->toBe([$file->id]);
    });
});

it('gives someone without a delete right no way to it, used or not', function (): void {
    $me = dulUser('contributor');
    $file = dulFile('cua-toi', $me);

    app(Tenancy::class)->enter(1, function () use ($me, $file): void {
        dulProduct($file);
        Livewire::actingAs($me)->test(Library::class)->call('openDetail', $file->ulid)->call('trashDetail')->assertForbidden();
        expect(Media::onlyTrashed()->count())->toBe(0);
    });
});

it('shows the place in the drawer and in the picker, in every language of the admin', function (string $locale): void {
    $me = dulUser('admin');
    $file = dulFile('anh');
    app()->setLocale($locale);

    app(Tenancy::class)->enter(1, function () use ($me, $file): void {
        $product = dulProduct($file);
        SiteProfile::query()->updateOrCreate([], ['favicon_media_id' => $file->id]);
        foreach (['media.drw.g_description', 'media.picker_role_description'] as $key) {
            expect(__($key))->not->toBe($key);
        }
        Livewire::actingAs($me)->test(Library::class)->call('openDetail', $file->ulid)
            ->assertSeeHtml(e(__('media.drw.g_description')).' · 1')
            ->assertSeeHtmlInOrder([e(__('media.drw.g_description')).' · 1', e(__('media.drw.g_brand')).' · 1'])
            ->assertSeeHtml('Máy may-mau')->assertSeeHtml('VMC-850')
            // a long name wraps and its code stays readable: never cut with «…»
            ->assertSeeHtml('<span class="min-w-0 grow basis-32 [overflow-wrap:anywhere]">Máy may-mau</span>')
            ->assertSeeHtml('[overflow-wrap:anywhere]">VMC-850</span>')
            ->assertDontSeeHtml('truncate">Máy may-mau')
            ->assertSeeHtml('href="'.route('admin.catalog.edit', ['ulid' => $product->ulid]).'"');
        Livewire::actingAs($me)->test(Editor::class)->call('openImagePicker', 'gallery')->call('openPickerDetail', $file->ulid)
            ->assertSee(__('media.picker_role_description'))->assertSee('Máy may-mau')
            // one heading whose count matches the rows (the favicon is listed last, as the website's picture),
            // the row carries the product's code, and choosing a file is all the picker does: no link out
            ->assertSeeHtml('>'.e(__('media.picker_detail_used_count', ['count' => 2])).'</p>')
            ->assertSeeHtmlInOrder([e(__('media.picker_role_description')), e(__('media.drw.g_brand'))])
            ->assertDontSeeHtml('>'.e(__('media.picker_detail_used_in')).'</div>')
            ->assertSeeHtmlInOrder([e(__('media.picker_role_description')), 'Máy may-mau', '>VMC-850</span>'])
            ->assertDontSeeHtml('href="'.route('admin.catalog.edit', ['ulid' => $product->ulid]).'"');
    });
})->with(['vi', 'en', 'ja', 'zh']);

it('writes the row with the product editor’s save in each language, from the text as it is stored', function (): void {
    $me = dulUser('admin');
    $vi = dulFile('tieng-viet');
    $en = dulFile('tieng-anh');
    $theirs = dulFile('cua-b', site: 2);

    app(Tenancy::class)->enter(1, function () use ($me, $vi, $en, $theirs): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $product = Product::query()->create(['status' => 'draft', 'sku' => 'AV-1']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may']);
        $editor = fn (string $locale, string $description) => Livewire::actingAs($me)->test(Editor::class, ['ulid' => $product->ulid, 'locale' => $locale])
            ->set('name', 'Máy')->set('slug', 'may')->set('description', $description)->call('save')->assertHasNoErrors();
        $img = fn (Media $file): string => '<p><img src="https://files.test/'.$file->storage_key.'?w=1280" alt="" /></p>';

        // only what the sanitizer keeps: a picture inside a removed attribute or tag is not in the stored text
        $editor('vi', $img($vi).'<script>"<img src=https://files.test/'.$en->storage_key.'>"</script><p title=\'<img src="https://files.test/'.$en->storage_key.'">\'>x</p>');
        expect(dulSays($vi)['count'])->toBe(1)->and(dulSays($en)['count'])->toBe(0);

        $editor('en', $img($en).$img($theirs));
        expect(dulSays($vi)['count'])->toBe(1)->and(dulSays($en)['count'])->toBe(1);
        $stored = ProductTranslation::query()->where('product_id', $product->id)->where('locale', 'en')->value('description');
        expect($stored)->toContain($theirs->storage_key)
            ->and(DB::table('mediables')->where('media_id', $theirs->id)->exists())->toBeFalse();

        $editor('vi', '<p>Không còn ảnh</p>');
        expect(dulSays($vi)['count'])->toBe(0)->and(dulSays($en)['count'])->toBe(1);
    });
});

it('looks the pictures of one save of the product editor up once', function (): void {
    $me = dulUser('admin');
    $files = array_map(fn (int $i): Media => dulFile("anh-{$i}"), range(1, 5));

    app(Tenancy::class)->enter(1, function () use ($me, $files): void {
        $product = Product::query()->create(['status' => 'draft']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may']);
        $page = Livewire::actingAs($me)->test(Editor::class, ['ulid' => $product->ulid])
            ->set('description', implode('', array_map(fn (Media $file): string => '<p><img src="https://files.test/'.$file->storage_key.'" alt=""></p>', $files)));
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page->call('save')->assertHasNoErrors();
        $lookups = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains($sql, "meta->>'moved_from'"));
        DB::disableQueryLog();

        expect($lookups)->toHaveCount(1)->and(array_sum(app(MediaUsageLocator::class)->countsFor($files)))->toBe(5);
    });
});

it('lists the first products of many, counts all of them, and says how many more there are', function (string $locale): void {
    $me = dulUser('author');
    $admin = dulUser('admin');
    $file = dulFile('logo', $me);
    $max = MediaUsageLocator::LISTED;
    // in the language of this round, whatever the last request left set
    $say = fn (string $key, array $with = []): string => __($key, $with, $locale);

    app(Tenancy::class)->enter(1, function () use ($me, $admin, $file, $max, $locale, $say): void {
        $products = [];
        foreach (range(1, $max) as $i) {
            $products[] = dulProduct($file, "sp-{$i}", sku: null);
        }
        // in the Trash it counts nowhere, though its row is kept
        $trashed = dulProduct($file, 'rac', sku: null);
        $trashed->delete();
        // rewritten, the first product's row lies behind the others in the table
        // (in this transaction: the rows are not committed yet)
        expect(DB::table('mediables')->where('collection', 'description')->where('mediable_id', $products[0]->id)->update(['sort_order' => 1]))->toBe(1);
        $locator = app(MediaUsageLocator::class);
        $places = $locator->placesOf($file, 'vi');
        expect($places['more'])->toBe(['gallery' => 0, 'description' => 0, 'cover' => 0, 'content' => 0])->and($places['total'])->toBe($max)->and($places['listed'])->toHaveCount($max);
        app()->setLocale($locale);
        Livewire::actingAs($me)->test(Library::class)->call('openDetail', $file->ulid)
            ->assertSeeHtml(e($say('media.drw.g_description')).' · '.$max.'<')
            ->assertDontSeeHtml(e(trans_choice('media.more_products', 0, ['n' => 0], $locale)));

        $products[] = dulProduct($file, 'them-1', sku: null);
        $products[] = dulProduct($file, 'them-2', sku: null);
        $products[0]->images()->create(['media_id' => $file->id, 'position' => 0]);
        $places = $locator->placesOf($file, 'vi');
        $shown = array_map(fn (Product $product): string => route('admin.catalog.edit', ['ulid' => $product->ulid]), array_slice($products, 0, $max));
        expect($places['more'])->toBe(['gallery' => 0, 'description' => 2, 'cover' => 0, 'content' => 0])->and($places['total'])->toBe($max + 3)
            ->and($places['total'])->toBe($locator->countsFor([$file])[$file->id])
            ->and($locator->usagesFor($file, 'vi'))->toBe($places['listed'])
            ->and(array_column($places['listed'], 'url'))->toBe([$shown[0], ...$shown])
            ->and(array_column($places['listed'], 'role'))->toBe(['gallery', ...array_fill(0, $max, 'description')]);

        $more = '>'.e(trans_choice('media.more_products', 2, ['n' => 2], $locale)).'</p>';
        expect($more)->toContain('2')->not->toContain('media.more_products')->not->toContain('|');
        app()->setLocale($locale);
        Livewire::actingAs($me)->test(Library::class)->call('openDetail', $file->ulid)
            ->assertSee($say('media.drw.used', ['n' => $max + 3]))
            ->assertSee($say('media.drw.why_used', ['n' => $max + 3]))
            ->assertSeeHtml(e($say('media.drw.g_product')).' · 1<')
            ->assertSeeHtml(e($say('media.drw.g_description')).' · '.($max + 2).'<')
            ->assertSeeHtml($more);
        app()->setLocale($locale);
        Livewire::actingAs($admin)->test(Editor::class)->call('openImagePicker', 'gallery')->call('openPickerDetail', $file->ulid)
            ->assertSee($say('media.picker_detail_used_count', ['count' => $max + 3]))
            ->assertSeeHtml($more);
        app()->setLocale($locale);
        Livewire::actingAs($admin)->test(Library::class)->call('togglePick', $file->ulid)->call('trashPicked')
            ->assertSet('askTrashOpen', true);
    });
})->with(['vi', 'en', 'ja', 'zh']);

it('lists the first products of many galleries too, counts all of them, and says how many more there are', function (string $locale): void {
    $me = dulUser('author');
    $admin = dulUser('admin');
    $file = dulFile('logo', $me);
    $max = MediaUsageLocator::LISTED;

    app(Tenancy::class)->enter(1, function () use ($me, $admin, $file, $max, $locale): void {
        $products = [];
        foreach (range(1, $max + 1) as $i) {
            $product = Product::query()->create(['status' => 'published']);
            $product->translations()->create(['locale' => 'vi', 'name' => "Máy {$i}", 'slug' => "may-{$i}"]);
            $product->images()->create(['media_id' => $file->id, 'position' => 0]);
            $products[] = $product;
        }
        // in the Trash it counts nowhere, though its gallery row is kept
        $trashed = Product::query()->create(['status' => 'published']);
        $trashed->images()->create(['media_id' => $file->id, 'position' => 0]);
        $trashed->delete();
        // rewritten, the first product's gallery row lies behind the others in the table
        expect(DB::table('product_images')->where('product_id', $products[0]->id)->update(['position' => 1]))->toBe(1);
        // and two descriptions show it too
        dulProduct($file, 'mo-ta-1', sku: null);
        dulProduct($file, 'mo-ta-2', sku: null);

        $locator = app(MediaUsageLocator::class);
        // read as the rows lie in the table (a plan the site-led index would hide), the first product comes last
        DB::statement('set local enable_indexscan = off');
        DB::statement('set local enable_bitmapscan = off');
        $places = $locator->placesOf($file, 'vi');
        DB::statement('set local enable_indexscan = on');
        DB::statement('set local enable_bitmapscan = on');
        $shown = array_map(fn (Product $product): string => route('admin.catalog.edit', ['ulid' => $product->ulid]), array_slice($products, 0, $max));
        expect($places['more'])->toBe(['gallery' => 1, 'description' => 0, 'cover' => 0, 'content' => 0])
            ->and($places['total'])->toBe($max + 3)
            ->and($places['total'])->toBe($locator->countsFor([$file])[$file->id])
            ->and(array_slice(array_column($places['listed'], 'url'), 0, $max))->toBe($shown)
            ->and(array_count_values(array_column($places['listed'], 'role')))->toBe(['gallery' => $max, 'description' => 2]);

        // one more, in the plural forms of the language
        $one = '>'.e(trans_choice('media.more_products', 1, ['n' => 1], $locale)).'</p>';
        app()->setLocale($locale);
        Livewire::actingAs($me)->test(Library::class)->call('openDetail', $file->ulid)
            ->assertSee(__('media.drw.used', ['n' => $max + 3], $locale))
            ->assertSeeHtml(e(__('media.drw.g_product', [], $locale)).' · '.($max + 1).'<')
            ->assertSeeHtml(e(__('media.drw.g_description', [], $locale)).' · 2<')
            ->assertSeeHtml($one);
        app()->setLocale($locale);
        Livewire::actingAs($admin)->test(Editor::class)->call('openImagePicker', 'gallery')->call('openPickerDetail', $file->ulid)
            ->assertSee(__('media.picker_detail_used_count', ['count' => $max + 3], $locale))
            ->assertSeeHtml($one);
    });
})->with(['vi', 'en']);

it('says how many more products there are in the plural forms of each language', function (string $locale, string $one, string $two): void {
    expect(trans_choice('media.more_products', 1, ['n' => 1], $locale))->toBe($one)
        ->and(trans_choice('media.more_products', 2, ['n' => 2], $locale))->toBe($two);
})->with([
    ['vi', 'Và 1 sản phẩm khác.', 'Và 2 sản phẩm khác.'],
    ['en', 'And 1 more product.', 'And 2 more products.'],
    ['ja', 'ほかに 1 件の商品で使われています。', 'ほかに 2 件の商品で使われています。'],
    ['zh', '另有 1 个产品。', '另有 2 个产品。'],
]);

it('reads of the products only what a row shows, and of one file the same number of statements however many products show it', function (): void {
    $file = dulFile('logo');
    app(Tenancy::class)->enter(1, function () use ($file): void {
        $product = dulProduct($file, 'mot');
        $product->images()->create(['media_id' => $file->id, 'position' => 0]);
        $log = function () use ($file): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(MediaUsageLocator::class)->placesOf($file, 'vi');
            $sql = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();

            return $sql;
        };
        $one = $log();
        $of = fn (string $start): array => array_values(array_filter($one, fn (string $sql): bool => str_starts_with($sql, $start)));
        expect($of('select "id", "ulid", "sku" from "products"'))->toHaveCount(1)
            ->and($of('select "id", "product_id", "locale", "name" from "product_translations"'))->toHaveCount(1)
            ->and(implode("\n", $one))->not->toContain('select * from "products"')->not->toContain('select * from "product_translations"');

        foreach (range(1, MediaUsageLocator::LISTED + 3) as $i) {
            dulProduct($file, "sp-{$i}", sku: null);
        }
        expect($log())->toHaveCount(count($one));
    });
});

it('asks for unused files file by file, through the index that leads with the file', function (bool $live): void {
    app(Tenancy::class)->enter(1, function () use ($live): void {
        $sql = function (bool $used) use ($live): string {
            $query = Media::query();
            app(MediaUsageLocator::class)->constrain($query, $used, $live);

            return $query->toSql();
        };
        expect($sql(false))->toMatch('/not exists \(select 1 from "mediables" where "mediables"\."mediable_type" = \? and "mediables"\."collection" = \? and exists \(select 1 from "products".* and "mediables"\."media_id" = "media"\."id"/')
            ->and($sql(true))->not->toContain('"mediables"."media_id" = "media"."id"');
    });
})->with([true, false]);

it('says of the pictures not counted that they are in posts and pages, not in products', function (string $locale, string $product): void {
    $note = __('media.drw.inline_note', [], $locale);
    foreach (['media.drw.inline_note', 'media.more_products'] as $key) {
        expect(__($key, [], $locale))->not->toBe($key)->not->toContain('…');
    }
    expect(mb_strtolower($note))->not->toContain($product)
        ->and(__('media.more_products', [], $locale))->toContain(':n')->toContain($product);
})->with([['vi', 'sản phẩm'], ['en', 'product'], ['ja', '商品'], ['zh', '产品']]);

it('keeps the library on a flat number of queries, however many descriptions show its files', function (): void {
    $me = dulUser('admin');
    $first = dulFile('dau');
    app(Tenancy::class)->enter(1, fn () => dulProduct($first));
    $this->actingAs($me)->get('http://a.test/admin/media')->assertOk(); // warm the per-process caches first
    $one = countQueries(fn () => $this->actingAs($me)->get('http://a.test/admin/media')->assertOk());

    foreach (range(1, 15) as $i) {
        $file = dulFile("anh-{$i}");
        app(Tenancy::class)->enter(1, fn () => dulProduct($file, "sp-{$i}", sku: null));
    }
    expect(countQueries(fn () => $this->actingAs($me)->get('http://a.test/admin/media')->assertOk()))->toBe($one);
});

it('lists the first covers and contents of many, counts all of them, and says how many more places there are', function (string $locale): void {
    $me = dulUser('author');
    $admin = dulUser('admin');
    $file = dulFile('logo', $me);
    $max = MediaUsageLocator::LISTED;
    $say = fn (string $key, array $with = []): string => __($key, $with, $locale);

    app(Tenancy::class)->enter(1, function () use ($me, $admin, $file, $max, $locale, $say): void {
        // cover: as many posts as are listed, then two categories; a post in the Trash counts nowhere
        foreach (range(1, $max) as $i) {
            Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $file->id, 'meta' => []]);
        }
        Entry::query()->create(['type' => 'post', 'status' => 'published', 'cover_media_id' => $file->id, 'meta' => []])->delete();
        $categories = [];
        foreach ([1, 2] as $i) {
            $categories[] = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => $i, 'cover_media_id' => $file->id]);
        }
        // content: one page more than are listed, a category's own slot and the site's own slots
        foreach (range(1, $max + 1) as $i) {
            $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'meta' => []]);
            Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'entry', 'mediable_id' => $page->id, 'collection' => BlockMediaUsage::COLLECTION]);
        }
        Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'taxonomy', 'mediable_id' => $categories[0]->id, 'collection' => BlockMediaUsage::COLLECTION]);
        Mediable::query()->create(['media_id' => $file->id, 'mediable_type' => 'site_setting', 'mediable_id' => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => []])->id, 'collection' => BlockMediaUsage::COLLECTION]);

        $locator = app(MediaUsageLocator::class);
        $places = $locator->placesOf($file, 'vi');
        $roles = array_count_values(array_column($places['listed'], 'role'));
        expect($places['more'])->toBe(['gallery' => 0, 'description' => 0, 'cover' => 2, 'content' => 3])
            ->and($roles)->toBe(['cover' => $max, 'content' => $max])
            ->and($places['total'])->toBe(2 * $max + 5)
            ->and($places['total'])->toBe($locator->countsFor([$file])[$file->id])
            // the pages come first, by when they were made
            ->and(array_column(array_filter($places['listed'], fn (array $u): bool => $u['role'] === 'content'), 'kind'))->toBe(array_fill(0, $max, 'page'));

        $two = '>'.e(trans_choice('media.more_places', 2, ['n' => 2], $locale)).'</p>';
        $three = '>'.e(trans_choice('media.more_places', 3, ['n' => 3], $locale)).'</p>';
        expect($two)->toContain('2')->not->toContain('media.more_places')->not->toContain('|');
        app()->setLocale($locale);
        Livewire::actingAs($me)->test(Library::class)->call('openDetail', $file->ulid)
            ->assertSee($say('media.drw.used', ['n' => 2 * $max + 5]))
            ->assertSeeHtml(e($say('media.drw.g_cover')).' · '.($max + 2).'<')
            ->assertSeeHtml(e($say('media.drw.g_content')).' · '.($max + 3).'<')
            ->assertSeeHtml($two)->assertSeeHtml($three)
            ->assertDontSeeHtml(e(trans_choice('media.more_products', 2, ['n' => 2], $locale)));
        app()->setLocale($locale);
        Livewire::actingAs($admin)->test(Editor::class)->call('openImagePicker', 'gallery')->call('openPickerDetail', $file->ulid)
            ->assertSee($say('media.picker_detail_used_count', ['count' => 2 * $max + 5]))
            ->assertSeeHtml($two)->assertSeeHtml($three);
    });
    // a count of a thousand or more is written the way the language writes numbers
    expect(Number::format(1840, locale: 'vi'))->toBe('1.840')->and(Number::format(1840, locale: 'en'))->toBe('1,840');
})->with(['vi', 'en', 'ja', 'zh']);

it('names the picker detail panel\'s close button in every language', function (string $locale): void {
    $admin = dulUser('admin');
    $file = dulFile('logo', $admin);
    app()->setLocale($locale);

    app(Tenancy::class)->enter(1, function () use ($admin, $file, $locale): void {
        $close = e(__('media.picker_detail_close', [], $locale));
        expect($close)->not->toBe('media.picker_detail_close');
        Livewire::actingAs($admin)->test(Editor::class)->call('openImagePicker', 'gallery')->call('openPickerDetail', $file->ulid)
            ->assertSeeHtml('wire:click="closePickerDetail" aria-label="'.$close.'" title="'.$close.'"');
    });
})->with(['vi', 'en', 'ja', 'zh']);

it('lists every kind of content place with few of them, a category under both its groups, and shared blocks by name', function (): void {
    $me = dulUser('author');
    $file = dulFile('logo', $me);
    $max = MediaUsageLocator::LISTED;

    app(Tenancy::class)->enter(1, function () use ($file, $max): void {
        $use = fn (string $type, int $id, string $collection = BlockMediaUsage::COLLECTION) => Mediable::query()->create(
            ['media_id' => $file->id, 'mediable_type' => $type, 'mediable_id' => $id, 'collection' => $collection]);
        $category = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0, 'cover_media_id' => $file->id]);
        $use('taxonomy', $category->id);
        $setting = SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'layout_blocks', 'value' => []]);
        foreach ([BlockMediaUsage::COLLECTION, BranchList::COLLECTION, FloatingContactInput::ICON_COLLECTION, HeadingDecorInput::MASK_COLLECTION] as $collection) {
            $use('site_setting', $setting->id, $collection);
        }
        // more shared blocks than are listed, made in the reverse order of their names
        foreach (range($max + 1, 1) as $i) {
            $block = ContentBlock::query()->create(['key' => "khoi-{$i}", 'name' => sprintf('Khối %03d', $i), 'region' => 'inline', 'status' => 'published']);
            $use(ContentBlockMediaReconciler::OWNER, $block->id);
        }

        $locator = app(MediaUsageLocator::class);
        $places = $locator->placesOf($file, 'vi');
        $content = array_values(array_filter($places['listed'], fn (array $u): bool => $u['role'] === 'content'));
        $blocks = array_values(array_filter($content, fn (array $u): bool => $u['kind'] === 'block'));
        expect($places['more'])->toBe(['gallery' => 0, 'description' => 0, 'cover' => 0, 'content' => 6])
            ->and($places['total'])->toBe($locator->countsFor([$file])[$file->id])
            ->and($places['total'])->toBe(1 + 1 + 4 + $max + 1)
            ->and(array_column(array_filter($places['listed'], fn (array $u): bool => $u['role'] === 'cover'), 'kind'))->toBe(['category'])
            // the site's four places and the category's slot come before the shared blocks
            ->and(array_column(array_slice($content, 0, 5), 'kind'))->toBe(['site', 'site', 'site', 'site', 'category'])
            ->and($content)->toHaveCount($max)
            ->and(array_column($blocks, 'label'))->toBe(array_map(fn (int $i): string => __('media.usage_block', ['name' => sprintf('Khối %03d', $i)]), range(1, $max - 5)));
    });
});

it('counts a picture placed only in a language’s draft as in use, until the draft drops it', function (): void {
    $me = dulUser('admin');
    $author = dulUser('author');
    $file = dulFile('chi-trong-nhap', $author);

    app(Tenancy::class)->enter(1, function () use ($me, $author, $file): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $product = Product::query()->create(['status' => 'draft', 'sku' => 'AV-2']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may']);
        // what «Dịch bằng AI» leaves: a draft of the language, waiting for «Đăng»
        ProductTranslationDraft::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Machine', 'slug' => 'machine']);
        $img = '<p><img src="https://files.test/'.$file->storage_key.'?w=1280" alt="" /></p>';
        $editor = fn () => Livewire::actingAs($me)->test(Editor::class, ['ulid' => $product->ulid, 'locale' => 'en']);

        // «Lưu nháp» with the picture: in use, though no visible version shows it
        $editor()->set('description', $img)->call('save')->assertHasNoErrors();
        expect(ProductTranslation::query()->where('product_id', $product->id)->where('locale', 'en')->exists())->toBeFalse()
            ->and(dulSays($file)['count'])->toBe(1)
            ->and(dulSays($file)['kept'])->toBeTrue();
        Livewire::actingAs($author)->test(Library::class)->call('togglePick', $file->ulid)->call('trashPicked')->assertSet('toastTone', 'error');
        expect(Media::onlyTrashed()->count())->toBe(0);

        // published: the visible version shows it now, still in use
        $editor()->call('publishDraft')->assertHasNoErrors();
        expect(ProductTranslationDraft::query()->where('product_id', $product->id)->exists())->toBeFalse()
            ->and(dulSays($file)['count'])->toBe(1);

        // a draft that drops the picture lets it go once no version shows it
        $product->translations()->where('locale', 'en')->firstOrFail()->update(['description' => '<p>Không còn ảnh</p>']);
        expect(dulSays($file)['count'])->toBe(0);
        $draft = ProductTranslationDraft::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Machine', 'slug' => 'machine', 'description' => $img]);
        expect(dulSays($file)['count'])->toBe(1);
        $draft->update(['description' => '<p>Không còn ảnh</p>']);
        expect(dulSays($file)['count'])->toBe(0);
        $draft->update(['description' => $img]);
        $draft->delete();
        expect(dulSays($file)['count'])->toBe(0);
    });
});

it('lets a picture go once «Đăng» publishes a draft the member took it out of', function (): void {
    $me = dulUser('admin');
    $author = dulUser('author');
    $file = dulFile('bo-khoi-nhap', $author);

    app(Tenancy::class)->enter(1, function () use ($me, $author, $file): void {
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        app(SiteLanguages::class)->forget();
        $product = Product::query()->create(['status' => 'draft', 'sku' => 'AV-3']);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy', 'slug' => 'may']);
        ProductTranslationDraft::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Machine', 'slug' => 'machine']);
        $img = '<p><img src="https://files.test/'.$file->storage_key.'?w=1280" alt="" /></p>';
        $editor = fn () => Livewire::actingAs($me)->test(Editor::class, ['ulid' => $product->ulid, 'locale' => 'en']);

        // the draft shows the picture: in use
        $editor()->set('description', $img)->call('save')->assertHasNoErrors();
        expect(dulSays($file)['count'])->toBe(1);

        // the member takes it out and publishes: neither the version nor any draft shows it
        $editor()->set('description', '<p>Không còn ảnh</p>')->call('publishDraft')->assertHasNoErrors();
        expect(ProductTranslation::query()->where('product_id', $product->id)->where('locale', 'en')->value('description'))->toBe('<p>Không còn ảnh</p>')
            ->and(ProductTranslationDraft::query()->where('product_id', $product->id)->exists())->toBeFalse()
            ->and(dulSays($file)['count'])->toBe(0)
            ->and(dulSays($file)['kept'])->toBeFalse();
        Livewire::actingAs($author)->test(Library::class)->call('togglePick', $file->ulid)->call('trashPicked')->assertSet('toastTone', 'success');
        expect(Media::onlyTrashed()->count())->toBe(1);
    });
});
