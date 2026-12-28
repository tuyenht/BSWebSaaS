<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Livewire\Catalog\Index;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EditTargetKind;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * A product somebody else has open in the editor: the list says who, leaves only reading and copying on the
 * row and refuses the rest on the server; the editor shows the strip. A courtesy: nothing is locked in the data.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->travelTo('2026-12-24 03:45:00'); // 10:45 in Vietnam
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'catalog', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

/** @param  list<string>  $rights */
function cppMember(string $name, array $rights = ['catalog.view', 'catalog.manage']): User
{
    $user = User::factory()->create(['name' => $name]);
    cppIn(fn () => grantRole($user, 'cpp-'.substr(md5(implode(',', $rights)), 0, 10), $rights));

    return $user->fresh() ?? $user;
}

/** Inside website 1, from a clean container as every request has. */
function cppIn(Closure $run): mixed
{
    app()->forgetScopedInstances();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();

    return app(Tenancy::class)->enter(1, $run);
}

function cppProduct(string $name = 'Đồ gá hàn', string $status = 'draft'): Product
{
    return cppIn(function () use ($name, $status): Product {
        $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now()->subDay() : null]);
        $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'sp-'.uniqid()]);

        return $product->fresh() ?? $product;
    });
}

/** $user has $product open: the beat's own write. */
function cppHold(User $user, Product $product): void
{
    cppIn(fn () => app(EditPresence::class)->touch(EditTargetKind::Product, $product->id, $user));
}

function cppList(User $viewer): Testable
{
    return Livewire::actingAs($viewer)->test(Index::class);
}

/** Everything a refused action could have written. */
function cppStored(string $on = 'pgsql_admin'): string
{
    $admin = DB::connection($on);

    return json_encode([
        $admin->table('products')->orderBy('id')->get(['id', 'status', 'deleted_at', 'is_featured', 'is_bestseller'])->all(),
        $admin->table('product_translations')->orderBy('id')->get(['product_id', 'name', 'slug'])->all(),
        $admin->table('product_taxonomies')->orderBy('product_id')->orderBy('taxonomy_id')->get()->all(),
    ], JSON_THROW_ON_ERROR);
}

it('says who has a product open, and leaves the row only to be read and copied', function (): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $product = cppProduct();
    cppHold($nam, $product);

    cppIn(function () use ($me, $product): void {
        cppList($me)
            ->assertSee('Anh Nam đang sửa')
            ->assertSeeHtml('title="Anh Nam đang sửa sản phẩm này · từ 10:45"')
            ->assertSee('Anh Nam đang sửa sản phẩm này · từ 10:45')
            ->assertSeeHtml('data-row-held')
            ->assertSeeHtml('aria-disabled="true"')
            ->assertSeeHtml('aria-describedby="why-'.$product->ulid.'-trash"')
            ->assertSeeHtml('id="why-'.$product->ulid.'-trash"')
            ->assertDontSee(route('admin.catalog.edit', ['ulid' => $product->ulid]))
            ->assertDontSeeHtml('setStatus(')
            ->assertDontSeeHtml('toggleFlag(')
            ->assertDontSeeHtml("trash('".$product->ulid."')")
            ->assertDontSeeHtml("openCategory('".$product->ulid."')")
            ->assertDontSeeHtml('list-slug-edit')
            ->assertDontSeeHtml('list-qe');
    });
});

it('names the first who came and counts the others, and never names the platform\'s staff', function (): void {
    [$me, $nam, $minh, $lan] = [cppMember('Chị Hoa'), cppMember('Anh Nam'), cppMember('Anh Minh'), cppMember('Chị Lan')];
    $staff = User::factory()->create(['name' => 'Phúc Kỹ Thuật']);
    cppIn(fn () => app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support')));
    [$many, $desk] = [cppProduct('Khuôn đúc'), cppProduct('Mũi khoan')];
    cppHold($nam, $many);
    $this->travel(5)->seconds();
    cppHold($minh, $many);
    cppHold($lan, $many);
    cppHold($staff, $desk);

    cppIn(function () use ($me): void {
        cppList($me)
            ->assertSee('Anh Nam và 2 người khác đang sửa')
            ->assertSee(__('admin.support.staff').' đang sửa')
            ->assertDontSee('Phúc Kỹ Thuật');
    });
});

it('holds nothing for the viewer\'s own session, one that ended, or another website\'s row', function (): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $product = cppProduct();
    cppHold($me, $product);
    DB::connection('pgsql_admin')->table('edit_sessions')->insert([
        'site_id' => 2, 'product_id' => $product->id, 'user_id' => $nam->id, 'started_at' => now(), 'seen_at' => now(),
    ]);

    cppIn(function () use ($me, $product): void {
        cppList($me)->assertDontSeeHtml('data-guide="row-lock"')->assertSee(route('admin.catalog.edit', ['ulid' => $product->ulid]));
    });

    cppHold($nam, $product);
    $this->travel(EditPresence::LIVE_SECONDS + 1)->seconds();
    cppIn(function () use ($me, $product): void {
        cppList($me)->assertDontSeeHtml('data-guide="row-lock"')->call('setStatus', $product->ulid, 'published');
    });
    expect(DB::connection('pgsql_admin')->table('products')->where('id', $product->id)->value('status'))->toBe('published');
});

it('refuses on the server what a held row does not offer, with the same reason', function (string $method, array $args, string $key = 'catalog.held_refused'): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $product = cppProduct();
    cppHold($nam, $product);
    $before = cppStored();

    cppIn(function () use ($me, $product, $method, $args, $key): void {
        cppList($me)->call($method, $product->ulid, ...$args)
            ->assertSet('toastMsg', __($key, ['why' => 'Anh Nam đang sửa sản phẩm này']));
    });

    expect(cppStored())->toBe($before);
})->with([
    'status' => ['setStatus', ['published']],
    'quick name' => ['saveName', ['Tên khác'], 'catalog.held_unsaved'],
    'address' => ['saveSlug', ['dia-chi-khac'], 'catalog.held_unsaved'],
    'label' => ['toggleFlag', ['featured', true]],
    'trash' => ['trash', []],
    'category dialog' => ['openCategory', []],
]);

it('keeps the field, and says nothing was saved, when typed text is refused', function (string $method, string $typed): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $product = cppProduct();

    cppIn(function () use ($me, $nam, $product, $method, $typed): void {
        $list = cppList($me);
        app(EditPresence::class)->touch(EditTargetKind::Product, $product->id, $nam);
        $list->call($method, $product->ulid, $typed)
            ->assertReturned(fn (array $r): bool => $r['ok'] === false && $r['keep'] === true && ($r['held'] ?? false) === true && str_contains($r['error'], 'chưa được lưu'))
            ->assertSeeHtml('x-ref="nameInput"')
            ->assertSeeHtml('wire:key="product-'.$product->ulid.'"')
            ->assertDontSeeHtml('list-qe-i');
    });
})->with([
    'name' => ['saveName', 'Tên khác'],
    'address' => ['saveSlug', 'dia-chi-khac'],
]);

it('does not undo a change while somebody else has the product open', function (string $method, array $args): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $product = cppProduct();

    cppIn(function () use ($me, $nam, $product, $method, $args): void {
        $list = cppList($me);
        if ($method === 'restore') {
            $list->call('trash', $product->ulid);
        }
        $list->call($method, $product->ulid, ...$args)->assertNotSet('undoOp', null);
        app(EditPresence::class)->touch(EditTargetKind::Product, $product->id, $nam);
        $before = cppStored(DB::getDefaultConnection()); // the writes above are not committed yet

        $list->call('undoLast')
            ->assertSet('toastMsg', __('catalog.held_refused', ['why' => 'Anh Nam đang sửa sản phẩm này']))
            ->assertSet('undoOp', null);
        expect(cppStored(DB::getDefaultConnection()))->toBe($before);
    });
})->with([
    'restore' => ['restore', []],
    'status' => ['setStatus', ['published']],
    'quick name' => ['saveName', ['Tên khác']],
    'address' => ['saveSlug', ['dia-chi-khac']],
    'label' => ['toggleFlag', ['featured', true]],
]);

it('leaves a held product out of a bulk undo, and counts it', function (string $kind): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    [$held, $free] = [cppProduct('Một'), cppProduct('Hai')];
    $category = cppIn(fn () => app(CreateTaxonomy::class)->handle('product_cat', null, new TaxonomyData(names: ['vi' => 'Đồ gá'])));

    cppIn(function () use ($me, $nam, $held, $free, $category, $kind): void {
        $ulids = [$held->ulid, $free->ulid];
        $list = cppList($me)->call('toggleSelect', $ulids);
        match ($kind) {
            'bulk_status' => $list->call('bulkPublish'),
            'bulk_category' => $list->call('openCategory')->call('changeCategory', $category->ulid),
            'bulk_retrash' => $list->call('bulkTrash')->set('tab', 'trash')->call('toggleSelect', $ulids)->call('bulkRestore'),
        };
        $list->assertSet('undoOp.kind', $kind);
        app(EditPresence::class)->touch(EditTargetKind::Product, $held->id, $nam);
        $stored = fn (): string => json_encode([
            DB::table('products')->where('id', $held->id)->get(['status', 'deleted_at'])->all(),
            DB::table('product_taxonomies')->where('product_id', $held->id)->get()->all(),
        ], JSON_THROW_ON_ERROR);
        $before = $stored();

        $list->call('undoLast')->assertSet('undoOp', null);

        expect($list->get('toastMsg'))->toContain(__('catalog.bulk_held', ['count' => 1]))
            ->and($stored())->toBe($before);
    });
})->with(['bulk_status', 'bulk_category', 'bulk_retrash']);

it('counts a ticked product the category dialog left out', function (): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    [$held, $free] = [cppProduct('Một'), cppProduct('Hai')];
    cppHold($nam, $held);
    $category = cppIn(fn () => app(CreateTaxonomy::class)->handle('product_cat', null, new TaxonomyData(names: ['vi' => 'Đồ gá'])));

    cppIn(function () use ($me, $held, $free, $category): void {
        $list = cppList($me)->call('toggleSelect', [$held->ulid, $free->ulid])->call('openCategory')
            ->call('changeCategory', $category->ulid);

        expect($list->get('toastMsg'))->toContain(__('catalog.bulk_held', ['count' => 1]));
    });

    expect(DB::connection('pgsql_admin')->table('product_taxonomies')->where('product_id', $held->id)->count())->toBe(0);
});

it('skips a product opened after the category dialog was', function (): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $product = cppProduct();
    $category = cppIn(fn () => app(CreateTaxonomy::class)->handle('product_cat', null, new TaxonomyData(names: ['vi' => 'Đồ gá'])));

    cppIn(function () use ($me, $nam, $product, $category): void {
        $list = cppList($me)->call('openCategory', $product->ulid)->assertSet('catOpen', true);
        app(EditPresence::class)->touch(EditTargetKind::Product, $product->id, $nam);
        $list->call('changeCategory', $category->ulid)
            ->assertSet('toastMsg', __('catalog.bulk_none_can', ['label' => __('catalog.bulk_category'), 'why' => '1 sản phẩm đang có người khác sửa']));
    });

    expect(DB::connection('pgsql_admin')->table('product_taxonomies')->where('product_id', $product->id)->count())->toBe(0);
});

it('leaves a held product out of each bulk action, and counts it', function (string $action, string $labelKey, ?string $skipLine): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $status = $action === 'bulkArchive' ? 'published' : 'draft';
    [$held, $free, $other] = [cppProduct('Một', $status), cppProduct('Hai', $status), cppProduct('Ba', $status)];
    cppHold($nam, $held);

    cppIn(function () use ($me, $held, $free, $other, $action, $labelKey, $skipLine): void {
        cppList($me)
            ->call('toggleSelect', [$held->ulid, $free->ulid, $other->ulid])
            ->assertSee(__('catalog.bulk_label_n', ['label' => __($labelKey), 'count' => 2]))
            // the line under the bar names only the first action that leaves rows out; for «take off» that is
            // «publish» (all three are live), so there the button's own title says it skips one
            ->assertSee($skipLine ?? __('catalog.bulk_title_skip', ['label' => __($labelKey), 'count' => 2, 'skipped' => 1]))
            ->call($action)
            ->assertSee('Bỏ qua 1 sản phẩm đang có người khác sửa.');
    });

    $row = DB::connection('pgsql_admin')->table('products')->where('id', $held->id)->first();
    expect($row?->status)->toBe($status)->and($row?->deleted_at)->toBeNull();
})->with([
    'publish' => ['bulkPublish', 'catalog.bulk_publish', '1 sản phẩm đang có người khác sửa'],
    'take off' => ['bulkArchive', 'catalog.bulk_archive', null],
    'trash' => ['bulkTrash', 'catalog.bulk_trash', '1 sản phẩm đang có người khác sửa'],
]);

it('says why when every ticked product is held', function (): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $product = cppProduct();
    cppHold($nam, $product);
    $before = cppStored();

    cppIn(function () use ($me, $product): void {
        foreach (['bulkPublish' => 'catalog.bulk_publish', 'bulkTrash' => 'catalog.bulk_trash', 'openCategory' => 'catalog.bulk_category'] as $action => $label) {
            cppList($me)->call('toggleSelect', [$product->ulid])->call($action)
                ->assertSet('toastMsg', __('catalog.bulk_none_can', ['label' => __($label), 'why' => '1 sản phẩm đang có người khác sửa']));
        }
    });

    expect(cppStored())->toBe($before);
});

it('reads who is there once, however many rows are held', function (): void {
    [$me, $nam] = [cppMember('Chị Hoa'), cppMember('Anh Nam')];
    $products = array_map(fn (int $i): Product => cppProduct('Sản phẩm '.$i), range(1, 20));
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    $count = function () use ($me, &$statements): array {
        cppIn(fn () => cppList($me)); // warms what is read once
        $statements = [];
        cppIn(fn () => cppList($me));

        return [count($statements), count(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"edit_sessions"')))];
    };

    cppHold($nam, $products[0]);
    $one = $count();
    foreach (array_slice($products, 1) as $product) {
        cppHold($nam, $product);
    }

    expect($one[1])->toBe(1)->and($count())->toBe($one);
});

it('puts the strip on the editor of a saved product for who may change it, and on no other', function (): void {
    $me = cppMember('Chị Hoa');
    $reader = cppMember('Chị Lan', ['catalog.view']);
    $product = cppProduct();

    cppIn(function () use ($me, $reader, $product): void {
        Livewire::actingAs($me)->test(Editor::class, ['ulid' => $product->ulid])
            ->assertSeeHtml('data-edit-presence')
            ->assertViewHas('presence', fn (?array $presence): bool => $presence !== null
                && $presence['kind'] === 'product' && $presence['ulid'] === $product->ulid
                && $presence['words']['here'] === ':name đang sửa sản phẩm này (từ :time)'
                && $presence['words']['hereSub'] === __('entries.ed.here_sub'));
        Livewire::actingAs($reader)->test(Editor::class, ['ulid' => $product->ulid])->assertDontSeeHtml('data-edit-presence');
        Livewire::actingAs($me)->test(Editor::class)->assertDontSeeHtml('data-edit-presence');
    });
});
