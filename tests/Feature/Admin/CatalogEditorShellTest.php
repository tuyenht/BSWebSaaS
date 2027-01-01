<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Catalog\Actions\ChangeProductStatus;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * The product editor's frame: the buttons each status shows (Lưu nháp · Đăng · Cập nhật · Lưu), the
 * save state beside the title, the draft that saves itself three seconds after the last change (a
 * published product never does: its changes wait for Cập nhật), the leave dialog's words, and the
 * short summary as plain text of at most 255 characters — an older, longer or formatted summary is
 * shown with a warning and kept exactly as stored until the field is changed.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableCatalog();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');   // the words checked below are the Vietnamese ones
});

function shellManager(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'cat-manager', ['catalog.view', 'catalog.manage']));

    return $user->fresh();
}

/** A product of the current site with its vi translation. */
function shellProduct(string $status = 'draft', array $translation = []): Product
{
    $product = Product::query()->create(['status' => $status, 'published_at' => $status === 'published' ? now() : null]);
    $product->translations()->create($translation + ['locale' => 'vi', 'name' => 'Đồ gá hàn', 'slug' => 'do-ga-han']);

    return $product->fresh();
}

describe('buttons and title per status', function (): void {
    it('offers Lưu nháp and Đăng on a new product, titled Thêm sản phẩm, never saved yet', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            Livewire::actingAs($user)->test(Editor::class)
                ->assertViewHas('actions', ['secondary' => 'Lưu nháp', 'primary' => 'Đăng', 'primaryAction' => 'publish', 'primaryIcon' => 'ri-global'])
                ->assertSee('Thêm sản phẩm')
                ->assertSee('Thêm mới')
                ->assertSee('Chưa lưu lần nào')
                ->assertSee('Chưa đăng lần nào — tự ghi khi bấm Đăng lần đầu')
                ->assertSee('Chưa — sản phẩm không hiện trên website')
                ->assertSee('Sản phẩm này chưa được lưu. Rời trang này bây giờ thì phần vừa viết sẽ mất.')
                ->assertSee('Lưu nháp và rời đi');
        });
    });

    it('offers Lưu nháp and Đăng on a draft, with the draft wording in the leave dialog', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->assertViewHas('actions', ['secondary' => 'Lưu nháp', 'primary' => 'Đăng', 'primaryAction' => 'publish', 'primaryIcon' => 'ri-global'])
                ->assertSee('Sửa sản phẩm')
                ->assertSee('Thay đổi vừa rồi chưa kịp tự lưu. Rời trang bây giờ thì thay đổi này sẽ mất.')
                ->assertSee('Lưu nháp và rời đi');
        });
    });

    it('offers only Cập nhật on a published product, which says how visitors see it', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('published');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->assertViewHas('actions', ['secondary' => null, 'primary' => 'Cập nhật', 'primaryAction' => 'publish', 'primaryIcon' => 'ri-refresh'])
                ->assertDontSee('Lưu nháp')
                ->assertSee('(ghi lần đăng đầu)')
                ->assertSee('Có — không kèm giá, nút “Yêu cầu báo giá”')   // a brochure site, the default
                ->assertSee('Rời trang này bây giờ thì phần vừa sửa sẽ mất.')
                ->assertSee('Cập nhật và rời đi');
        });
    });

    it('offers Lưu and Đăng on a product taken off the website', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('archived');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->assertViewHas('actions', ['secondary' => 'Lưu', 'primary' => 'Đăng', 'primaryAction' => 'publish', 'primaryIcon' => 'ri-global'])
                ->assertSee('Đã gỡ khỏi website')
                ->assertSee('Lưu và rời đi');
        });
    });
});

describe('saving and publishing', function (): void {
    it('never takes the status from the browser', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            Livewire::actingAs($user)->test(Editor::class)->set('status', 'published');
        });
    })->throws(CannotUpdateLockedPropertyException::class);

    it('keeps a draft a draft on Lưu nháp, and publishes it on Đăng with its first publication date', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $editor = Livewire::actingAs($user)->test(Editor::class)
                ->set('name', 'Đồ gá hàn khung')
                ->call('save')
                ->assertHasNoErrors()
                ->assertSet('status', 'draft')
                ->assertSet('savedKind', 'saved')
                ->assertDispatched('bs-toast')
                ->assertNoRedirect();

            $product = Product::query()->sole();
            expect($product->status)->toBe('draft')
                ->and($product->published_at)->toBeNull()
                ->and($editor->get('ulid'))->toBe($product->ulid);   // the same form edits it from now on

            $editor->call('publish')->assertHasNoErrors()->assertSet('status', 'published');

            expect($product->fresh()->status)->toBe('published')
                ->and($product->fresh()->published_at)->not->toBeNull()
                ->and(Product::query()->count())->toBe(1);
        });
    });

    it('keeps a published product published on Cập nhật', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('published');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->set('name', 'Đồ gá hàn mới')
                ->call('publish')
                ->assertHasNoErrors();

            expect($product->fresh()->status)->toBe('published')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Đồ gá hàn mới');
        });
    });

    it('puts the status back when publishing fails, and says the form has fields to fix', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            Livewire::actingAs($user)->test(Editor::class)
                ->set('name', '')
                ->call('publish')
                ->assertHasErrors('name')
                ->assertSet('status', 'draft')
                ->assertSet('saveFailed', true)
                ->assertSee('Chưa lưu — còn ô cần sửa')
                ->set('name', 'Đồ gá')
                ->call('publish')
                ->assertHasNoErrors()
                ->assertSet('saveFailed', false);

            expect(Product::query()->sole()->status)->toBe('published');
        });
    });

    it('counts the changes not saved yet, and drops them on Bỏ thay đổi', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('published', ['summary' => 'Tóm tắt']);

            $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid]);
            expect($editor->viewData('changes'))->toBe(0);

            $editor->set('name', 'Tên khác')->set('summary', 'Tóm tắt khác')->set('sku', 'DG-9');
            expect($editor->viewData('changes'))->toBe(3);

            $editor->call('resetChanges')
                ->assertSet('name', 'Đồ gá hàn')
                ->assertSet('summary', 'Tóm tắt')
                ->assertSet('sku', null);
            expect($editor->viewData('changes'))->toBe(0)
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Đồ gá hàn');
        });
    });
});

describe('saving a draft by itself', function (): void {
    it('saves a changed draft, says it saved it by itself, and keeps it a draft', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->set('name', 'Đồ gá hàn khung')
                ->call('autosave')
                ->assertHasNoErrors()
                ->assertSet('savedKind', 'auto')
                ->assertNotDispatched('bs-toast')
                ->assertSee('Đã tự lưu nháp lúc');

            expect($product->fresh()->status)->toBe('draft')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Đồ gá hàn khung');
        });
    });

    it('saves a new product as a draft by itself once it has a name', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            Livewire::actingAs($user)->test(Editor::class)
                ->set('name', 'Máy tiện')
                ->call('autosave')
                ->assertHasNoErrors();

            expect(Product::query()->sole()->status)->toBe('draft');
        });
    });

    it('leaves the fields as typed while storing tidy text, and a blank address follows the name until a button save', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $editor = Livewire::actingAs($user)->test(Editor::class)
                ->set('name', 'Máy ')
                ->set('summary', "Dòng một\n")
                ->call('autosave')
                ->assertHasNoErrors()
                ->assertSet('name', 'Máy ')            // the space before the next word stays
                ->assertSet('summary', "Dòng một\n")
                ->assertSet('slug', '');
            expect($editor->viewData('changes'))->toBe(0);

            $product = Product::query()->sole();
            expect($product->translationFor('vi')?->name)->toBe('Máy')
                ->and($product->translationFor('vi')?->summary)->toBe('Dòng một')
                ->and($product->translationFor('vi')?->slug)->toBe('may');

            $editor->set('name', 'Máy tiện CNC')->call('autosave')->assertHasNoErrors();
            expect($product->fresh()->translationFor('vi')?->slug)->toBe('may-tien-cnc');

            $editor->call('publish')->assertHasNoErrors()->assertSet('slug', 'may-tien-cnc');
            expect($product->fresh()->status)->toBe('published');
        });
    });

    it('never saves a published product by itself', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('published');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->set('name', 'Tên chưa muốn cho khách thấy')
                ->call('autosave')
                ->assertSet('savedKind', null)
                ->assertSee('bấm Cập nhật để khách thấy');

            expect($product->fresh()->translationFor('vi')?->name)->toBe('Đồ gá hàn');
        });
    });

    it('never saves a product taken off the website by itself', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('archived');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->set('name', 'Tên khác')
                ->call('autosave')
                ->assertSet('savedKind', null);

            expect($product->fresh()->translationFor('vi')?->name)->toBe('Đồ gá hàn');
        });
    });

    it('writes nothing when nothing changed', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft');
            DB::table('products')->update(['updated_at' => '2026-01-01 00:00:00+00']);

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->call('autosave')
                ->assertSet('savedKind', null);

            expect($product->fresh()->updated_at?->toDateString())->toBe('2026-01-01');
        });
    });

    it('stays quiet when the form still has a field to fix, and keeps the errors already shown', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            Livewire::actingAs($user)->test(Editor::class)
                ->set('name', '')
                ->set('sku', 'DG-1')
                ->call('autosave')
                ->assertHasNoErrors()
                ->assertSet('savedKind', null)
                ->assertSet('ulid', null);

            expect(Product::query()->count())->toBe(0);

            $taken = shellProduct('draft', ['slug' => 'da-co']);
            $taken->update(['sku' => 'DG-1']);

            Livewire::actingAs($user)->test(Editor::class)
                ->set('name', 'Đồ gá')
                ->set('sku', 'DG-1')
                ->call('save')
                ->assertHasErrors('sku')
                ->call('autosave')
                ->assertHasErrors('sku');   // the message the member saw stays until it is fixed
        });
    });
});

describe('the short summary', function (): void {
    it('takes plain text up to 255 characters and refuses more', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            Livewire::actingAs($user)->test(Editor::class)
                ->set('name', 'Đồ gá')
                ->set('summary', str_repeat('ă', 256))
                ->call('save')
                ->assertHasErrors(['summary' => 'max']);

            expect(Product::query()->count())->toBe(0);

            Livewire::actingAs($user)->test(Editor::class)
                ->set('name', 'Đồ gá')
                ->set('summary', "Dòng một\nDòng <b>hai</b>".str_repeat('ă', 230))
                ->call('save')
                ->assertHasNoErrors();

            // Stored as typed: the storefront prints it as text, so the tags stay visible text.
            $product = Product::query()->sole();
            expect($product->translationFor('vi')?->summary)->toBe("Dòng một\nDòng <b>hai</b>".str_repeat('ă', 230));

            // Opened again, plain text is plain text: shown as it is, no warning, nothing changed.
            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->set('summary', "Bền & nhẹ\ndưới 5 kg")->call('save')->assertHasNoErrors();
            $again = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->assertSet('summary', "Bền & nhẹ\ndưới 5 kg")
                ->assertDontSee('Tóm tắt cũ');
            expect($again->viewData('changes'))->toBe(0);
        });
    });

    it('keeps an older summary longer than 255 characters exactly while it is left alone, and says so', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $long = str_repeat('Đồ gá chính xác. ', 20);   // 340 characters
            $product = shellProduct('draft', ['summary' => $long]);

            $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->assertSet('summary', $long)
                ->assertSee('Tóm tắt cũ dài 340 ký tự');
            expect($editor->viewData('changes'))->toBe(0);

            $editor->set('name', 'Đồ gá mới')->call('save')->assertHasNoErrors();

            expect($product->fresh()->translationFor('vi')?->summary)->toBe($long);

            // Changed, it is new text: the limit applies.
            $editor->set('summary', $long.'Thêm')->call('save')->assertHasErrors(['summary' => 'max']);
            expect($product->fresh()->translationFor('vi')?->summary)->toBe($long);
        });
    });

    it('shows an older formatted summary as plain text and keeps the stored markup until it is changed', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $html = '<p>Teaser <strong>ngắn</strong> &amp; gọn</p><p>Dòng hai</p>';
            $product = shellProduct('draft', ['summary' => $html]);

            $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->assertSet('summary', "Teaser ngắn & gọn\nDòng hai")
                ->assertSee('Tóm tắt cũ có định dạng');

            $editor->call('save')->assertHasNoErrors();
            expect($product->fresh()->translationFor('vi')?->summary)->toBe($html);

            $editor->set('summary', 'Teaser mới')->call('save')->assertHasNoErrors();
            expect($product->fresh()->translationFor('vi')?->summary)->toBe('Teaser mới');

            $inline = shellProduct('draft', ['slug' => 'do-ga-2', 'summary' => 'Bền &amp; <strong>nhẹ</strong>']);
            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $inline->ulid])
                ->assertSet('summary', 'Bền & nhẹ')
                ->assertSee('Tóm tắt cũ có định dạng');
        });
    });
});

describe('authorization', function (): void {
    it('refuses every action once the member may no longer manage products', function (string $step): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user, $step): void {
            $product = shellProduct('draft');
            $media = Media::query()->create([
                'collection' => 'library', 'slug' => 'anh-x', 'hash' => str_repeat('a', 64),
                'storage_key' => 's/library/anh-x.png', 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
            ]);
            ProductImage::query()->create(['product_id' => $product->id, 'media_id' => $media->id, 'position' => 0]);
            $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])->set('name', 'Đồ gá khác');

            $user->roles()->firstOrFail()->revokePermissionTo('catalog.manage');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            auth()->setUser($user->fresh());

            $answer = match ($step) {
                'save' => $editor->call('save'),
                'publish' => $editor->call('publish'),
                'autosave' => $editor->call('autosave'),
                'resetChanges' => $editor->call('resetChanges'),
                'removeImage' => $editor->call('removeImage', 0),
                'moveImageUp' => $editor->call('moveImageUp', 0),
                'moveImageDown' => $editor->call('moveImageDown', 0),
                'categoryId' => $editor->set('categoryId', 1),
                'price' => $editor->set('price', '1.250.000'),
                'salePrice' => $editor->set('salePrice', '1.000.000'),
                'saleStartsAt' => $editor->set('saleStartsAt', '2026-11-20T08:00'),
                'saleEndsAt' => $editor->set('saleEndsAt', '2026-11-30T08:00'),
                'stock' => $editor->set('stock', '24'),
                'sku' => $editor->set('sku', 'DG-9'),
            };

            $answer->assertForbidden();
            expect($product->fresh()->translationFor('vi')?->name)->toBe('Đồ gá hàn');
        });
    })->with(['save', 'publish', 'autosave', 'resetChanges', 'removeImage', 'moveImageUp', 'moveImageDown', 'categoryId', 'price', 'salePrice', 'saleStartsAt', 'saleEndsAt', 'stock', 'sku']);
});

describe('a product changed elsewhere while the editor is open', function (): void {
    /** An editor opened on a draft, whose product is then set to `$status` from another place (the list, another tab). */
    function staleEditor(User $user, Product $product, string $status): Testable
    {
        $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid]);
        app(ChangeProductStatus::class)->handle($product->fresh(), $status);

        return $editor;
    }

    it('does not turn a product published elsewhere back into a draft when the draft saves itself', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft');
            $editor = staleEditor($user, $product, 'published');

            $editor->set('name', 'Tên gõ muộn')->call('autosave')->assertHasNoErrors()->assertSet('status', 'published');

            expect($product->fresh()->status)->toBe('published')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Đồ gá hàn');
        });
    });

    it('keeps a product published elsewhere published on a button save, and saves the name', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft');
            $editor = staleEditor($user, $product, 'published');

            $editor->set('name', 'Tên mới')->call('save')->assertHasNoErrors()->assertSet('status', 'published')
                ->assertDispatched('bs-toast', text: 'Trạng thái sản phẩm vừa được đổi ở nơi khác (hiện: Đã đăng). Đã lưu nội dung, chưa đổi trạng thái.');

            expect($product->fresh()->status)->toBe('published')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Tên mới');
        });
    });

    it('leaves a product archived elsewhere archived, by autosave and by a button save', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft');
            $editor = staleEditor($user, $product, 'archived');

            $editor->set('name', 'Tên gõ muộn')->call('autosave')->assertSet('status', 'archived');
            expect($product->fresh()->status)->toBe('archived')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Đồ gá hàn');

            // the skipped autosave already showed the stored status, so this save has nothing to warn about
            $editor->call('save')->assertHasNoErrors()->assertSet('status', 'archived')
                ->assertNotDispatched('bs-toast', fn (string $name, array $params): bool => str_contains((string) ($params['text'] ?? ''), 'nơi khác'));
            expect($product->fresh()->status)->toBe('archived')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Tên gõ muộn');
        });
    });
});

describe('a status changed elsewhere, then a status button pressed', function (): void {
    it('after a skipped quiet save shows the stored address and first publication, not the typed address', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft', ['slug' => 'a']);
            $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid]);
            app(ChangeProductStatus::class)->handle($product->fresh(), 'published');

            $editor->set('slug', 'b')->call('autosave')->assertSet('status', 'published');

            expect($editor->get('liveUrl'))->toEndWith('a')
                ->and($editor->get('publishedAt'))->toBe($product->fresh()->published_at?->toIso8601String())
                ->and($editor->get('publishedAt'))->not->toBeNull();
        });
    });

    it('saves the content only when a published page is pressed Cập nhật after it was archived elsewhere', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('published');
            $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid]);
            app(ChangeProductStatus::class)->handle($product->fresh(), 'archived');

            $editor->set('name', 'Tên mới')->call('publish')
                ->assertHasNoErrors()
                ->assertSet('status', 'archived')
                ->assertSet('liveUrl', null)
                ->assertDispatched('bs-toast', text: 'Trạng thái sản phẩm vừa được đổi ở nơi khác (hiện: Đã gỡ khỏi website). Đã lưu nội dung, chưa đổi trạng thái.');

            expect($product->fresh()->status)->toBe('archived')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Tên mới');
        });
    });

    it('saves the content only when a draft page is pressed Đăng after it was archived elsewhere', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft');
            $editor = staleEditor($user, $product, 'archived');

            $editor->set('name', 'Tên mới')->call('publish')->assertHasNoErrors()->assertSet('status', 'archived')
                ->assertDispatched('bs-toast', text: 'Trạng thái sản phẩm vừa được đổi ở nơi khác (hiện: Đã gỡ khỏi website). Đã lưu nội dung, chưa đổi trạng thái.');

            expect($product->fresh()->status)->toBe('archived')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Tên mới');
        });
    });

    it('still publishes an unchanged draft on Đăng', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('draft');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->set('name', 'Tên mới')->call('publish')->assertHasNoErrors()->assertSet('status', 'published')
                ->assertNotDispatched('bs-toast', fn (string $name, array $params): bool => str_contains((string) ($params['text'] ?? ''), 'nơi khác'));

            expect($product->fresh()->status)->toBe('published');
        });
    });

    it('keeps an unchanged published product published on Cập nhật', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            $product = shellProduct('published');

            Livewire::actingAs($user)->test(Editor::class, ['ulid' => $product->ulid])
                ->set('name', 'Tên mới')->call('publish')->assertHasNoErrors()->assertSet('status', 'published');

            expect($product->fresh()->status)->toBe('published')
                ->and($product->fresh()->translationFor('vi')?->name)->toBe('Tên mới');
        });
    });
});

describe('words on the board', function (): void {
    it('says "Đã lưu lúc" with the time after a button save, and gives the board\'s example texts', function (): void {
        $user = shellManager();

        app(Tenancy::class)->enter(1, function () use ($user): void {
            Livewire::actingAs($user)->test(Editor::class)
                ->assertSeeHtml('placeholder="Dao phay ngón hợp kim 4 me D10"')
                ->assertSeeHtml('placeholder="Dao phay 4 me phủ AlTiN, cắt thép đến 45 HRC, bền gấp đôi dao thường."')
                ->set('name', 'Đồ gá hàn khung')
                ->call('save')
                ->assertSeeText('Đã lưu lúc');
        });
    });
});

describe('query budget', function (): void {
    it('opens the edit screen and runs one autosave request within a flat query ceiling', function (): void {
        $user = shellManager();
        $ulid = null;

        app(Tenancy::class)->enter(1, function () use (&$ulid): void {
            $ulid = shellProduct('draft')->ulid;
        });

        warmPlatformBrand(); // in production a request of the last minute has filled the shared copy of the platform's name
        warmIdleMinutes();
        $get = countQueries(fn () => $this->actingAs($user)->get("http://a.test/admin/catalog/{$ulid}/edit")->assertOk());
        // the price card names the website's clock (its time zone, read once on opening)
        expect($get)->toBeLessThanOrEqual(29); // +1: the admin address limit, read once per site and then served from the shared cache; +1: the day's first visit to the website's admin is noted (one UPDATE, then nothing for a day); +1: the account menu's security reminder (one passkey lookup on this address); +1: the payment band under the top bar, one read

        $auto = 0;
        app(Tenancy::class)->enter(1, function () use ($user, $ulid, &$auto): void {
            $editor = Livewire::actingAs($user)->test(Editor::class, ['ulid' => $ulid])->set('name', 'Đồ gá hàn khung');
            $auto = countQueries(fn () => $editor->call('autosave')->assertHasNoErrors());
        });
        // the edit right is asked about the stored product (read once per request) and the member's
        // product-category limits (read once per request); +2: the categories and the pictures stored now, compared
        // with what the form was opened on before anything is written over
        expect($auto)->toBeLessThanOrEqual(23);
    });

    it('opens the edit screen for a member limited to some product categories, and read only, within the same ceiling as an unlimited manager', function (): void {
        $lead = shellManager();
        $viewer = User::factory()->create();
        app(Tenancy::class)->enter(1, fn () => grantRole($viewer, 'cat-viewer', ['catalog.view']));
        [$ulid, $category] = app(Tenancy::class)->enter(1, function (): array {
            $category = app(CreateTaxonomy::class)->handle('product_cat', null, new TaxonomyData(names: ['vi' => 'Khuôn']));
            $product = shellProduct('draft');
            $product->assignCategories([$category->id]);

            return [$product->ulid, $category->id];
        });
        foreach ([$lead, $viewer] as $member) {
            DB::connection('pgsql_admin')->table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $member->id, 'taxonomy_id' => $category]);
        }
        app(CategoryScopes::class)->forget();
        warmPlatformBrand(); // in production a request of the last minute has filled the shared copy of the platform's name
        warmIdleMinutes();

        // the product's categories are read once, for the limits and the form both
        foreach ([$lead, $viewer] as $member) {
            $this->flushSession();
            $get = countQueries(fn () => $this->actingAs($member)->get("http://a.test/admin/catalog/{$ulid}/edit")->assertOk()->assertSee('Khuôn'));
            expect($get)->toBeLessThanOrEqual(29); // +1: the admin address limit, read once per site and then served from the shared cache; +1: the day's first visit to the website's admin is noted (one UPDATE, then nothing for a day); +1: the account menu's security reminder (one passkey lookup on this address); +1: the payment band under the top bar, one read
        }
    });
});
