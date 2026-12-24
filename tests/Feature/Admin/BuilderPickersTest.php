<?php

use App\Modules\Admin\Livewire\Entries\Editor;
use App\Modules\Catalog\Models\Product;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Components\BlockIcons;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Trình dựng»'s choices in place of typed codes (board 27): the products of a grid picked by name,
 * a form block's form picked from the list, a list item's icon picked from one dialog. Saved values
 * keep their shape.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

function pickerBuilder(array $permissions = ['entries.create', 'entries.edit.any', 'catalog.view']): Testable
{
    $user = User::factory()->create();
    grantRole($user, 'editor', $permissions);

    return Livewire::actingAs($user->fresh())->test(Editor::class)
        ->set('title', 'Trang chọn '.Str::lower(Str::random(8)))
        ->call('openBuilder')
        ->assertSet('builderOpen', true);
}

function pickerProduct(string $name, string $status = 'published'): Product
{
    $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now() : null]);
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => Str::slug($name).'-'.Str::lower(Str::random(4))]);

    return $product;
}

/** @param  list<mixed>  $keys */
function pickerGrid(array $keys = []): array
{
    return [['type' => 'product_grid', 'props' => ['source' => 'picked', 'product_keys' => $keys]]];
}

it('searches products by name without accents and saves the chosen keys in order', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $a = pickerProduct('Trục vít chính xác');
        $b = pickerProduct('Bánh răng côn');
        $draft = pickerProduct('Trục nháp', 'draft');

        $c = pickerBuilder()->set('blocks', pickerGrid())
            ->assertSee('Chưa chọn sản phẩm nào')
            ->set('productQuery.0', 'truc vit')
            ->assertSee('Trục vít chính xác')
            ->assertDontSee('Bánh răng côn')
            ->call('addPickedProduct', 0, $a->ulid)
            ->call('addPickedProduct', 0, $b->ulid)
            ->call('addPickedProduct', 0, $b->ulid)
            ->call('addPickedProduct', 0, $draft->ulid)
            ->call('addPickedProduct', 0, 'not-a-key');
        expect($c->get('blocks.0.props.product_keys'))->toBe([strtoupper($a->ulid), strtoupper($b->ulid)]);

        $c->call('moveItemUp', 0, 'product_keys', 1);
        expect($c->get('blocks.0.props.product_keys'))->toBe([strtoupper($b->ulid), strtoupper($a->ulid)]);
        $c->set('productQuery.0', 'khong co gi het')->assertSee('Không tìm thấy');
        expect($c->html())->not->toContain('wire:model="blocks.0.props.product_keys.0"');
    });
});

it('keeps a gone product with its notice and never names another website\'s product', function (): void {
    $foreign = app(Tenancy::class)->enter(2, fn (): string => pickerProduct('Hàng của website khác')->ulid);
    app(Tenancy::class)->enter(1, function () use ($foreign): void {
        pickerBuilder()->set('blocks', pickerGrid([$foreign]))
            ->assertSee('Sản phẩm không còn')
            ->assertDontSee('Hàng của website khác')
            ->set('productQuery.0', 'Hang cua website')
            ->assertDontSee('Hàng của website khác')
            ->call('addPickedProduct', 0, $foreign)
            ->assertSet('blocks.0.props.product_keys', [$foreign]);
    });
});

it('names and adds no product for a member who may not see products', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $a = pickerProduct('Trục vít chính xác');
        $b = pickerProduct('Bánh răng côn');
        pickerBuilder(['entries.create', 'entries.edit.any'])->set('blocks', pickerGrid([$a->ulid]))
            ->assertSee('Sản phẩm bạn không có quyền xem')
            ->assertDontSee('Trục vít chính xác')
            ->assertDontSee('Bánh răng côn')
            ->call('addPickedProduct', 0, $b->ulid)
            ->assertSet('blocks.0.props.product_keys', [$a->ulid]);
    });
});

it('stops at the most a grid holds', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = [];
        for ($n = 0; $n < 12; $n++) {
            $keys[] = strtoupper(pickerProduct("Hàng số {$n}")->ulid);
        }
        $more = pickerProduct('Hàng thứ mười ba');
        pickerBuilder()->set('blocks', pickerGrid($keys))
            ->assertSee('Đã đủ 12')
            ->call('addPickedProduct', 0, $more->ulid)
            ->assertSet('blocks.0.props.product_keys', $keys);
    });
});

it('reads the chosen products\' names in one query however many grids and products there are', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $keys = [pickerProduct('Một')->ulid, pickerProduct('Hai')->ulid, pickerProduct('Ba')->ulid];
        $nameReads = static function (Closure $draw): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $draw();
            $log = DB::getQueryLog();
            DB::disableQueryLog();

            return count(array_filter($log, static fn (array $q): bool => str_contains($q['query'], 'name_main') && ! str_contains($q['query'], '"category"')));
        };
        $c = pickerBuilder();
        $blocks = [...pickerGrid([$keys[0]]), ...pickerGrid([$keys[1], $keys[2]])];
        $blocks[0]['props']['source'] = $blocks[1]['props']['source'] = 'latest';
        app()->forgetScopedInstances();
        expect($nameReads(fn () => $c->set('blocks', $blocks)))->toBe(1);
    });
});

it('lists the forms by name, marks a gone one and keeps the saved key', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        Form::query()->create(['key' => 'bao-gia', 'status' => 'active', 'name' => ['vi' => 'Yêu cầu báo giá']]);
        Form::query()->create(['key' => 'tat', 'status' => 'inactive', 'name' => ['vi' => 'Biểu mẫu đã tắt']]);

        $c = pickerBuilder()->set('blocks', [['type' => 'form', 'props' => ['form_key' => 'bao-gia']]])
            ->assertSee('Yêu cầu báo giá')
            ->assertDontSee('Biểu mẫu đã tắt')
            ->assertDontSee('Biểu mẫu không còn trên website')
            ->assertDontSee('Mở màn Biểu mẫu');
        expect($c->html())->toContain('wire:model.live="blocks.0.props.form_key"');
        $c->set('blocks.0.props.form_key', 'tat')->assertSee('Biểu mẫu không còn trên website');

        Form::query()->delete();
        app()->forgetScopedInstances();
        pickerBuilder()->set('blocks', [['type' => 'form', 'props' => ['form_key' => 'bao-gia']]])
            ->assertSee('Website chưa có biểu mẫu nào');
    });
});

it('writes an icon only from the list\'s own set and never prints an unknown one', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $c = pickerBuilder()->set('blocks', [
            ['type' => 'features', 'props' => ['items' => [['title' => 'A', 'icon' => 'ri-khong-co']]]],
            ['type' => 'quick_links', 'props' => ['items' => [['label' => 'B', 'icon' => 'phone']]]],
        ]);
        expect($c->html())->toContain('aria-label="Chọn biểu tượng: Điện thoại"')
            ->not->toContain('class="ri-khong-co')
            ->not->toContain('wire:model="blocks.0.props.items.0.icon"');

        $c->call('setBlockIcon', 0, 'items', 0, 'truck')->assertSet('blocks.0.props.items.0.icon', 'truck')
            ->call('setBlockIcon', 0, 'items', 0, 'phone')->assertSet('blocks.0.props.items.0.icon', 'truck')
            ->call('setBlockIcon', 0, 'items', 0, '')->assertSet('blocks.0.props.items.0.icon', '')
            ->call('setBlockIcon', 1, 'items', 0, 'none')->assertSet('blocks.1.props.items.0.icon', 'none')
            ->call('setBlockIcon', 1, 'items', 0, '')->assertSet('blocks.1.props.items.0.icon', 'none')
            ->call('setBlockIcon', 1, 'items', 5, 'map')->assertSet('blocks.1.props.items.0.icon', 'none')
            ->call('setBlockIcon', 1, 'label', 0, 'map')->assertSet('blocks.1.props.items.0.icon', 'none');
    });
});

it('draws and names every icon it offers, in every admin language', function (): void {
    foreach ([BlockIcons::FEATURES => 'theme::partials.icon', BlockIcons::LINKS => 'theme::partials.sf-icon'] as $set => $view) {
        foreach (BlockIcons::glyphs($set) as $glyph) {
            expect(view($view, ['name' => $glyph])->render())->toContain('<svg');
            foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
                expect(trans()->has('entries.icon_name.'.$glyph, $locale, false))->toBeTrue("{$glyph} {$locale}")
                    ->and(trans()->has('entries.icon_words.'.$glyph, $locale, false))->toBeTrue("{$glyph} {$locale}");
            }
        }
    }
    preg_match_all("/^    '([a-z]+)' => '</m", (string) file_get_contents(base_path('themes/default/partials/icon.blade.php')), $drawn);
    expect($drawn[1])->toEqualCanonicalizing(BlockIcons::glyphs(BlockIcons::FEATURES));
});
