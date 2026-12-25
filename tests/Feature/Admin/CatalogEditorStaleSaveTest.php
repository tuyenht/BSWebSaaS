<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Support\Catalog\ProductLastSave;
use App\Modules\Admin\Support\Catalog\ProductVersion;
use App\Modules\Catalog\Actions\RenameProduct;
use App\Modules\Catalog\Exceptions\ProductsReadOnlyException;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslationDraft;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale as SiteLanguages;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Two members with the same product open: a save that would replace what somebody else saved since the form was
 * loaded writes nothing and asks («Sản phẩm vừa được … lưu lúc …»: Xem khác biệt · Lấy bản mới · Giữ bản của
 * tôi). The stored values decide, never a timestamp. The stock is written only when changed in this form, so
 * what an order took meanwhile is neither asked about nor put back.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $this->travelTo('2026-12-24 03:45:00'); // 10:45 in Vietnam
});

/** Two members who may manage the products of site 1. Call outside any site context. */
function pssMembers(): array
{
    $a = User::factory()->create(['name' => 'Minh Trí']);
    $b = User::factory()->create(['name' => 'Thu Hà']);
    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        foreach ([$a, $b] as $member) {
            grantRole($member, 'cat-manager', ['catalog.view', 'catalog.manage']);
        }
    });

    return [$a->fresh(), $b->fresh()];
}

function pssProduct(string $status = 'draft'): Product
{
    $product = Product::query()->create(['status' => $status, 'price' => 1000000, 'stock' => 5, 'sku' => 'AV-01',
        'published_at' => $status === 'published' ? now()->subDay() : null]);
    $product->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá hàn', 'slug' => 'do-ga-han', 'summary' => 'Gá kẹp khung']);
    $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => 'Đồ gá', 'slug' => 'do-ga']);
    $product->assignCategories([$category->id]);

    return $product->fresh();
}

function pssOpen(User $member, Product $product, string $locale = 'vi'): Testable
{
    return Livewire::actingAs($member)->test(Editor::class, ['ulid' => $product->ulid, 'locale' => $locale]);
}

function pssEnglish(): void
{
    SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
    app(SiteLanguages::class)->forget();
}

/** An order takes $count from the stock, as the storefront does: one statement on the row. */
function pssOrder(Product $product, int $count): void
{
    DB::table('products')->where('id', $product->id)->update(['stock' => DB::raw('stock - '.$count), 'updated_at' => now()]);
}

it('stops a save over what another member saved, names them, and shows both values', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product);
        $this->travel(5)->minutes();
        pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors()->assertSet('stale', null);

        $this->actingAs($b);
        $mine->set('name', 'Đồ gá hàn khung')->call('save')->assertHasNoErrors()
            ->assertSeeHtml('data-product-stale')
            ->assertSee(__('entries.ed.stale_diff_show'))
            ->assertSee(__('entries.ed.stale_take'))
            ->assertSee(__('entries.ed.stale_keep'))
            ->assertSet('name', 'Đồ gá hàn khung')
            ->assertNotDispatched('bs-toast');

        $stored = $product->fresh();
        expect($stored->price)->toBe(900000)
            ->and($stored->translationFor('vi')->name)->toBe('Đồ gá hàn');

        // the name was changed only here, so only the price is a difference
        $stale = $mine->get('stale');
        expect($stale['name'])->toBe('Minh Trí')
            ->and($stale['title'])->toBe(__('entries.ed.stale_title', ['what' => 'Sản phẩm', 'name' => 'Minh Trí', 'time' => '10:50']))
            ->and($stale['line'])->toBe(__('entries.ed.stale_line', ['name' => 'Minh Trí']))
            ->and($stale['action'])->toBe('save')
            ->and($stale['rows'])->toBe([[
                'label' => __('catalog.ed.price_label'),
                'mine' => __('catalog.ed.amount', ['amount' => '1.000.000']),
                'theirs' => __('catalog.ed.amount', ['amount' => '900.000']),
            ]]);
    });
});

it('saves over exactly the version shown on «Giữ bản của tôi», and asks again about a newer one', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product);
        pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $mine->set('name', 'Đồ gá hàn khung')->call('save');

        // a third save lands while the question is open
        pssOpen($a, $product)->set('price', '800.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $mine->call('keepMine')->assertHasNoErrors();
        expect($mine->get('stale')['rows'][0]['theirs'])->toBe(__('catalog.ed.amount', ['amount' => '800.000']))
            ->and($product->fresh()->price)->toBe(800000);

        $mine->call('keepMine')->assertHasNoErrors()->assertSet('stale', null)->assertSet('overwrite', null)->assertDispatched('bs-toast');
        expect($product->fresh()->price)->toBe(1000000)
            ->and($product->fresh()->translationFor('vi')->name)->toBe('Đồ gá hàn khung');

        // the member's own save raises no question about itself
        $mine->set('name', 'Đồ gá hàn lớn')->call('save')->assertHasNoErrors()->assertSet('stale', null);
        expect($product->fresh()->translationFor('vi')->name)->toBe('Đồ gá hàn lớn');
    });
});

it('stops every press that saves, and «Giữ bản của tôi» goes on with the same press', function (string $status, string $press, string $action, string $after): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b, $status, $press, $action, $after): void {
        $product = pssProduct($status);
        $mine = pssOpen($b, $product);
        pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();

        $this->actingAs($b);
        $mine->call($press)->assertHasNoErrors()->assertSet('status', $status)->assertSet('saveFailed', false);
        expect($mine->get('stale')['action'] ?? null)->toBe($action)
            ->and($product->fresh()->status)->toBe($status)
            ->and($product->fresh()->price)->toBe(900000);

        $mine->call('keepMine')->assertHasNoErrors()->assertSet('stale', null)->assertSet('status', $after);
        expect($product->fresh()->status)->toBe($after)
            ->and($product->fresh()->price)->toBe(1000000);
    });
})->with([
    'a draft saved' => ['draft', 'save', 'save', 'draft'],
    'a draft published' => ['draft', 'publish', 'publish', 'published'],
    'a published product updated' => ['published', 'publish', 'publish', 'published'],
    'taken off the website' => ['published', 'unpublish', 'unpublish', 'archived'],
    'an archived product back to a draft' => ['archived', 'toDraft', 'toDraft', 'draft'],
]);

it('stops «Đăng» on a language\'s draft another member changed', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        pssEnglish();
        $product = pssProduct('published');
        ProductTranslationDraft::query()->create(['product_id' => $product->id, 'locale' => 'en', 'name' => 'Welding jig', 'slug' => 'welding-jig']);
        $mine = pssOpen($b, $product, 'en');
        pssOpen($a, $product, 'en')->set('name', 'Welding fixture')->call('save')->assertHasNoErrors();

        $this->actingAs($b);
        $mine->call('publishDraft')->assertHasNoErrors();
        expect($mine->get('stale')['action'])->toBe('publishDraft')
            ->and($mine->get('stale')['rows'])->toBe([['label' => __('catalog.name_label'), 'mine' => 'Welding jig', 'theirs' => 'Welding fixture']])
            ->and($product->fresh()->translationFor('en'))->toBeNull();

        $mine->call('keepMine')->assertHasNoErrors()->assertSet('stale', null)->assertSet('langDraft', false);
        expect($product->fresh()->translationFor('en')?->name)->toBe('Welding jig')
            ->and(ProductTranslationDraft::query()->where('product_id', $product->id)->exists())->toBeFalse();
    });
});

it('never puts the old stock back over a sale, and does not ask about it', function (string $press): void {
    [, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($b, $press): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product)->set('name', 'Đồ gá hàn khung');
        pssOrder($product, 2);

        $mine->call($press)->assertHasNoErrors()->assertSet('stale', null)->assertSet('stock', '3');
        expect($product->fresh()->stock)->toBe(3)
            ->and($product->fresh()->translationFor('vi')->name)->toBe('Đồ gá hàn khung');

        // nor on the next save, after another order
        pssOrder($product, 1);
        $mine->set('summary', 'Mới')->call($press)->assertHasNoErrors()->assertSet('stale', null)->assertSet('stock', '2');
        expect($product->fresh()->stock)->toBe(2);
    });
})->with(['save', 'autosave']);

it('asks before writing a stock changed here over one an order lowered meanwhile', function (): void {
    [, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product)->set('stock', '20');
        pssOrder($product, 2);

        $mine->call('save')->assertHasNoErrors();
        expect($mine->get('stale')['name'])->toBeNull()
            ->and($mine->get('stale')['rows'])->toBe([['label' => __('catalog.ed.stock_label'), 'mine' => '20', 'theirs' => '3']])
            ->and($product->fresh()->stock)->toBe(3);

        // one more order before the answer: another number than the one shown, so it is asked again
        pssOrder($product, 1);
        $mine->call('keepMine');
        expect($mine->get('stale')['rows'][0]['theirs'])->toBe('2');
        $mine->call('keepMine')->assertSet('stale', null);
        expect($product->fresh()->stock)->toBe(20);
    });
});

it('shows a stock of 0 as 0, and no stock as empty', function (?int $stored, string $typed, string $mine, string $theirs): void {
    [, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($b, $stored, $typed, $mine, $theirs): void {
        $product = pssProduct();
        $editor = pssOpen($b, $product)->set('stock', $typed);
        DB::table('products')->where('id', $product->id)->update(['stock' => $stored]);

        $editor->call('save')->assertHasNoErrors();
        expect($editor->get('stale')['rows'] ?? null)->toBe([['label' => __('catalog.ed.stock_label'), 'mine' => $mine, 'theirs' => $theirs]]);
        $editor->call('keepMine')->assertHasNoErrors()->assertSet('stale', null);
        expect($product->fresh()->stock)->toBe($typed === '' ? null : (int) $typed);
    });
})->with([
    'sold out meanwhile' => [0, '20', '20', '0'],
    'sold out here' => [3, '0', '0', '3'],
    'no longer counted meanwhile' => [null, '20', '20', fn () => __('entries.ed.stale_empty')],
    'no longer counted here' => [0, '', fn () => __('entries.ed.stale_empty'), '0'],
]);

it('leaves the stock alone when the same number is typed again', function (): void {
    [, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product)->set('stock', '9')->set('stock', '5');
        pssOrder($product, 2);

        $mine->call('save')->assertHasNoErrors()->assertSet('stale', null)->assertSet('stock', '3');
        expect($product->fresh()->stock)->toBe(3);
    });
});

it('does not take a stock read by a refused save for one the member changed', function (): void {
    [, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($b): void {
        $product = pssProduct('archived');
        $product->forceFill(['expires_at' => now()->subHour()])->save();
        $mine = pssOpen($b, $product);
        pssOrder($product, 2);

        $mine->call('publish')->assertSet('status', 'archived')->assertSet('stock', '5');
        expect($product->fresh()->status)->toBe('archived');

        pssOrder($product, 1);
        $mine->set('expiresAt', '')->call('publish')->assertHasNoErrors()->assertSet('stale', null)->assertSet('stock', '2');
        expect($product->fresh()->stock)->toBe(2)->and($product->fresh()->status)->toBe('published');
    });
});

it('raises no question for a write that changes nothing a save writes', function (Closure $write): void {
    [, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($b, $write): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product)->set('name', 'Đồ gá hàn khung');
        $write($product);

        $mine->call('save')->assertHasNoErrors()->assertSet('stale', null);
        expect($product->fresh()->translationFor('vi')->name)->toBe('Đồ gá hàn khung');
    });
})->with([
    'the row touched by a job' => [fn (Product $product) => $product->touch()],
    'the content mark' => [fn (Product $product) => Product::markContentChanged([$product->id])],
    'a label switched in the list' => [fn (Product $product) => $product->forceFill(['is_featured' => true])->save()],
    'the same name already stored' => [fn (Product $product) => $product->translations()->where('locale', 'vi')->update(['name' => 'Đồ gá hàn khung'])],
]);

it('asks when the name was changed from the list, naming nobody', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product);
        $this->actingAs($a);
        app(RenameProduct::class)->handle($product->fresh(), 'Đồ gá kẹp', 'vi');

        $this->actingAs($b);
        $mine->set('price', '500.000')->call('save')->assertHasNoErrors();
        expect($mine->get('stale')['name'])->toBeNull()
            ->and($mine->get('stale')['title'])->toBe(__('entries.ed.stale_title_anon', ['what' => 'Sản phẩm', 'time' => '10:45']))
            ->and($mine->get('stale')['line'])->toBe(__('entries.ed.stale_line_anon'))
            ->and($product->fresh()->price)->toBe(1000000);
    });
});

it('names nobody who has no role here any more, nor the member\'s own other tab', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product);
        pssOpen($b, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();
        $mine->call('save');
        expect($mine->get('stale')['name'])->toBeNull();

        $again = pssOpen($b, $product);
        pssOpen($a, $product)->set('price', '800.000')->call('save')->assertHasNoErrors();
        $a->removeRole('cat-manager');
        $this->actingAs($b);
        $again->call('save');
        expect($again->get('stale')['name'])->toBeNull();
        $again->assertDontSee('Minh Trí');
    });
});

it('keeps an autosave from writing over another save, says it once, and keeps what was typed', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product);
        pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();

        $this->actingAs($b);
        $mine->set('name', 'Đồ gá hàn ')->set('summary', "Dòng một\n")->call('autosave')
            ->assertSet('asked', 1)->assertSet('name', 'Đồ gá hàn ')->assertSet('summary', "Dòng một\n");
        expect($mine->get('stale')['action'])->toBe('autosave')
            ->and($product->fresh()->price)->toBe(900000)
            ->and($product->fresh()->translationFor('vi')->summary)->toBe('Gá kẹp khung');

        // closed without a choice: the same version is not said again by the draft saving itself
        $mine->call('closeStale')->assertSet('stale', null)
            ->set('name', 'Đồ gá hàn khung')->call('autosave')->assertSet('stale', null)->assertSet('asked', 1);
        expect($product->fresh()->translationFor('vi')->name)->toBe('Đồ gá hàn');

        // a press asks again, and «Giữ bản của tôi» saves
        $mine->call('save')->assertSet('asked', 2)->call('keepMine')->assertSet('stale', null);
        expect($product->fresh()->translationFor('vi')->name)->toBe('Đồ gá hàn khung')
            ->and($product->fresh()->price)->toBe(1000000);
    });
});

it('takes the newer version on «Lấy bản mới», and «Hoàn tác» brings back only what was changed here', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product);
        pssOpen($a, $product)->set('price', '900.000')->set('description', '<p>Bản của Trí</p>')->call('save')->assertHasNoErrors();
        pssOrder($product, 1);

        $this->actingAs($b);
        $mine->set('name', 'Đồ gá hàn khung')->call('save')->call('takeNewer')
            ->assertSet('stale', null)
            ->assertSet('price', '900.000')
            ->assertSet('name', 'Đồ gá hàn')
            ->assertSet('stock', '4')
            ->assertSet('toastMsg', __('catalog.ed.stale_taken', ['name' => 'Minh Trí']))
            ->assertDispatched('admin-editor-set-html', target: 'description', html: '<p>Bản của Trí</p>');

        $mine->call('undoLast')->assertSet('name', 'Đồ gá hàn khung')->assertSet('price', '900.000')->assertSet('stock', '4');
        expect($product->fresh()->translationFor('vi')->name)->toBe('Đồ gá hàn');

        $mine->call('save')->assertHasNoErrors()->assertSet('stale', null);
        expect($product->fresh()->translationFor('vi')->name)->toBe('Đồ gá hàn khung')
            ->and($product->fresh()->price)->toBe(900000)
            ->and($product->fresh()->stock)->toBe(4);
    });
});

it('keeps offering what «Lấy bản mới» replaced, also after another message, until it is closed', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product);
        pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $said = __('catalog.ed.stale_taken', ['name' => 'Minh Trí']);
        $mine->set('name', 'Đồ gá hàn khung')->set('expiresAt', now()->addWeek()->format('Y-m-d\\TH:i'))->call('save')->call('takeNewer')
            ->assertSet('toastMsg', $said)->assertSet('undo', 'taken');
        // no timer: it holds the only copy of what was typed
        expect($mine->html())->toContain('undoLast')->not->toContain('this.arm(');

        // another message takes its place, then gives it back
        $mine->call('trash')->assertSet('undo', 'trash')->call('undoLast')
            ->assertSet('screen', 'form')->assertSet('toastMsg', $said)->assertSet('undo', 'taken');
        $mine->call('undoLast')->assertSet('name', 'Đồ gá hàn khung')->assertSet('price', '900.000')
            ->assertSet('undoTyped', [])->assertSet('toastMsg', '');

        // closed: gone
        pssOpen($a, $product)->set('price', '800.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $mine->call('save')->call('takeNewer')->assertSet('undo', 'taken')->call('closeToast', $mine->get('toastSeq'))
            ->assertSet('undoTyped', [])->assertSet('toastMsg', '');
    });
});

it('writes over a value the question did not show only after asking about it', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product)->set('name', 'Đồ gá hàn khung');
        pssOpen($a, $product)->set('name', 'Đồ gá kẹp')->call('save')->assertHasNoErrors();
        pssOrder($product, 2);
        $this->actingAs($b);
        $labels = fn (): array => array_column($mine->get('stale')['rows'] ?? [], 'label');
        $mine->call('save');
        expect($labels())->toBe([__('catalog.name_label')]);

        // the kept version is refused by a field, so the answer stands; the stock typed next was never asked about
        $mine->set('name', str_repeat('a', 400))->call('keepMine')->assertHasErrors('name');
        $mine->set('name', 'Đồ gá hàn khung')->set('stock', '20')->call('save');
        expect($labels())->toContain(__('catalog.ed.stock_label'))->and($product->fresh()->stock)->toBe(3);
        $mine->call('keepMine')->assertHasNoErrors()->assertSet('stale', null);
        expect($product->fresh()->stock)->toBe(20);

        // typed in the same moment as the answer: asked about first too
        pssOpen($a, $product)->set('name', 'Đồ gá kẹp')->call('save')->assertHasNoErrors();
        pssOrder($product, 5);
        $this->actingAs($b);
        $mine->set('name', 'Đồ gá hàn khung lớn')->call('save');
        $mine->set('stock', '30')->call('keepMine');
        expect($labels())->toContain(__('catalog.ed.stock_label'))->and($product->fresh()->stock)->toBe(15);
    });
});

it('puts back only what nothing newer stands in since', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product)->set('name', 'Đồ gá hàn khung')->set('summary', 'Tóm tắt của Hà')->set('price', '700.000')->set('stock', '20');
        pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $mine->call('save')->call('takeNewer')->assertSet('undo', 'taken')->assertSet('stock', '5');

        // typed again, and another price saved: both are later than what is offered back
        $mine->set('summary', 'Gõ lại')->set('price', '850.000')->call('save')->assertHasNoErrors()->assertSet('stale', null)->assertSet('undo', 'taken');
        $mine->set('summary', 'Gõ lại lần nữa');

        // a click meant for a message no longer there does nothing
        $mine->call('undoLast', $mine->get('toastSeq') - 1)->assertSet('name', 'Đồ gá hàn')->assertSet('undo', 'taken');
        $mine->call('undoLast', $mine->get('toastSeq'))
            ->assertSet('name', 'Đồ gá hàn khung')->assertSet('stock', '20')
            ->assertSet('summary', 'Gõ lại lần nữa')->assertSet('price', '850.000')->assertSet('undoTyped', [])
            ->assertSet('toastMsg', __('catalog.ed.stale_undo_left'))->assertSet('undo', null);
        expect($product->fresh()->price)->toBe(850000);
    });
});

it('keeps offering what the first «Lấy bản mới» replaced after a second one', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product)->set('name', 'Đồ gá hàn khung');
        $theirs = pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $mine->call('save')->call('takeNewer')->set('summary', 'Tóm tắt của Hà');
        $this->actingAs($a);
        $theirs->set('name', 'Đồ gá kẹp')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $mine->call('save')->call('takeNewer')->assertSet('name', 'Đồ gá kẹp')
            ->call('undoLast')->assertSet('name', 'Đồ gá hàn khung')->assertSet('summary', 'Tóm tắt của Hà')->assertSet('price', '900.000');
    });
});

it('keeps the form as it was when the plan stops taking products in the middle of a save', function (): void {
    [, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($b): void {
        $product = pssProduct();
        $stops = fn (): never => throw new ProductsReadOnlyException('Gói không có sản phẩm');

        Event::listen('eloquent.updating: '.Product::class, $stops);
        $mine = pssOpen($b, $product)->set('name', '  Tên đang gõ ')->set('price', '900.000')->call('publish')
            ->assertSet('status', 'draft')->assertSet('saveFailed', true)->assertSet('ulid', $product->ulid)
            ->assertDispatched('bs-toast', text: 'Gói không có sản phẩm');
        expect(trim($mine->get('name')))->toBe('Tên đang gõ')
            ->and($product->fresh()->status)->toBe('draft')
            ->and($product->fresh()->price)->toBe(1000000);
        // a draft saving itself does not say it again
        $mine->call('autosave')->assertNotDispatched('bs-toast')->assertSet('saveFailed', true);

        // a product not made yet stays one: the next plain save does not create it on the website
        Event::listen('eloquent.creating: '.Product::class, $stops);
        Livewire::actingAs($b)->test(Editor::class)->set('name', 'Sản phẩm mới')->call('publish')
            ->assertHasNoErrors()->assertDispatched('bs-toast', text: 'Gói không có sản phẩm')
            ->assertSet('ulid', null)->assertSet('status', 'draft')->assertSet('saveFailed', true);
        expect(Product::query()->count())->toBe(1);
    });
});

it('raises no question between two languages of one product', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        pssEnglish();
        $product = pssProduct();
        $product->translations()->create(['locale' => 'en', 'name' => 'Welding jig', 'slug' => 'welding-jig']);
        $english = pssOpen($b, $product, 'en');
        $default = pssOpen($a, $product)->set('name', 'Đồ gá kẹp')->set('price', '900.000')->call('save')->assertSet('stale', null);

        $this->actingAs($b);
        $english->set('name', 'Clamping jig')->call('save')->assertHasNoErrors()->assertSet('stale', null);
        $this->actingAs($a);
        $default->set('summary', 'Mới')->call('save')->assertHasNoErrors()->assertSet('stale', null);

        expect($product->fresh()->translationFor('en')->name)->toBe('Clamping jig')
            ->and($product->fresh()->price)->toBe(900000);
    });
});

it('answers no question for a member who may no longer change the product', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $open = [pssOpen($b, $product), pssOpen($b, $product), pssOpen($b, $product)];
        pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        foreach ($open as $editor) {
            $editor->call('save');
            expect($editor->get('stale'))->not->toBeNull();
        }

        Role::findByName('cat-manager')->syncPermissions(['catalog.view']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['keepMine', 'takeNewer', 'closeStale'] as $at => $call) {
            $open[$at]->call($call)->assertForbidden();
        }
        expect($product->fresh()->price)->toBe(900000);
    });
});

it('never takes the question, its answer or what was read from the browser', function (): void {
    [$a, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($a, $b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product);
        foreach (['storedPrint' => [], 'overwrite' => ['price' => md5('900000')], 'stale' => ['action' => 'save', 'print' => []],
            'askedFor' => [], 'asked' => 9, 'loadedAt' => null, 'undoTyped' => ['ulid' => 'x']] as $property => $value) {
            expect(fn () => $mine->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
        }

        // «Giữ bản của tôi» without a question chooses nothing, and the save after it still asks
        pssOpen($a, $product)->set('price', '900.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $fresh = pssOpen($b, $product);
        pssOpen($a, $product)->set('price', '800.000')->call('save')->assertHasNoErrors();
        $this->actingAs($b);
        $fresh->call('keepMine')->assertSet('overwrite', null)->call('takeNewer')->assertSet('price', '900.000');
        expect($product->fresh()->price)->toBe(800000);
        $fresh->call('save');
        expect($fresh->get('stale'))->not->toBeNull()
            ->and($product->fresh()->price)->toBe(800000);
    });
});

it('keeps another website\'s product and its last save out of reach', function (): void {
    [$a, $b] = pssMembers();
    $product = app(Tenancy::class)->enter(1, fn (): Product => pssProduct());
    $print = ProductVersion::print(['price' => 1]);
    $of = fn (): ?array => app(ProductLastSave::class)->of($product->ulid, 'vi', ['price'], $print, null, $b);

    app(Tenancy::class)->enter(1, function () use ($a, $product, $print, $of): void {
        app(ProductLastSave::class)->remember($product->ulid, 'vi', $a->id, $print);
        expect($of()['name'] ?? null)->toBe('Minh Trí');
    });
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(2, function () use ($product, $of): void {
        expect($of())->toBeNull()
            ->and(fn () => Product::query()->where('ulid', $product->ulid)->firstOrFail())->toThrow(ModelNotFoundException::class);
    });
});

it('reads each stored part once for the question, and takes the row lock before them', function (): void {
    [, $b] = pssMembers();

    app(Tenancy::class)->enter(1, function () use ($b): void {
        $product = pssProduct();
        $mine = pssOpen($b, $product)->set('name', 'Đồ gá hàn khung');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $mine->call('save')->assertHasNoErrors()->assertSet('stale', null);
        $sql = collect(DB::getQueryLog())->pluck('query')->values();
        DB::disableQueryLog();
        $at = fn (string $start) => $sql->filter(fn (string $query): bool => str_starts_with($query, $start));

        $version = $at('select * from "product_translations" where "product_translations"."product_id"'); // not the look for a taken address
        $pictures = $at('select "media_id" from "product_images"');
        expect($version)->toHaveCount(1)
            ->and($pictures->count())->toBeLessThanOrEqual(2) // the question's, then the gallery's own before it writes
            ->and($sql->search(fn (string $query): bool => str_contains($query, 'from "products"') && str_contains($query, 'for no key update')))
            ->toBeLessThan($version->keys()->first())
            ->and($sql->filter(fn (string $query): bool => str_starts_with($query, 'update "product_translations"')))->toHaveCount(1);
    });
});
