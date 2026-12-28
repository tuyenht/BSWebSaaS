<?php

use App\Modules\Admin\Livewire\Catalog\Index;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteSetting;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Livewire\Livewire;

/*
 * What a row of the products list draws: price (with a sale and its old price, or "Liên hệ báo giá"),
 * stock chip, label chips, main category with its full path in a title, SKU, thumbnail title, language
 * chips, the path line with its copy button, and the times in the website's own clock. A brochure
 * website has no price or stock anywhere.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'catalog', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'catalog', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
});

/** @param  array<string, mixed>  $attributes */
function cellProduct(string $name, array $attributes = [], ?Taxonomy $category = null): Product
{
    $product = Product::query()->create($attributes + ['status' => 'published']);
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'sp-'.$product->id]);
    if ($category !== null) {
        $product->assignCategories([$category->id]);
    }

    return $product;
}

function cellCategory(string $name, ?Taxonomy $parent = null): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'parent_id' => $parent?->id, 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'c-'.$category->id]);

    return $category;
}

function cellSelling(): void
{
    SiteSetting::query()->create(['group_name' => 'catalog', 'key' => 'mode', 'value' => ['value' => 'commerce']]);
}

function cellManager(): User
{
    $manager = User::factory()->create();
    grantRole($manager, 'cat-manager', ['catalog.view', 'catalog.manage']);

    return $manager->fresh();
}

/** The part of the page that draws one product's row. */
function cellRowOf(string $html, Product $product): string
{
    $at = strpos($html, 'wire:key="product-'.$product->ulid.'"');
    expect($at)->not->toBeFalse();
    $next = strpos($html, 'wire:key="product-', (int) $at + 10);

    return substr($html, (int) $at, $next === false ? null : $next - (int) $at);
}

/** A price as the list prints it: dot thousands, the sign on the number's line. */
function cellMoney(int $n): string
{
    return number_format($n, 0, ',', '.')."\u{00A0}₫";
}

it('shows the price of a sale with the old price struck beside it, and the end of the sale in a title', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellSelling();
        cellProduct('Máy tiện', ['price' => 1000000, 'sale_price' => 800000, 'sale_ends_at' => '2099-12-31 05:00:00+00']);

        $page = Livewire::actingAs(cellManager())->test(Index::class);

        $page->assertSeeHtml('<span class="sp-pr" data-k="v">'.cellMoney(800000).'</span>')
            ->assertSeeHtml('<span class="sp-old">'.cellMoney(1000000).'</span>')
            // the website's clock (GMT+7), not UTC
            ->assertSeeHtml('title="'.e(__('catalog.price_sale_tip', ['date' => '31/12/2099 12:00', 'price' => cellMoney(1000000)])).'"')
            ->assertSee(__('catalog.price_old_card', ['price' => cellMoney(1000000)]));
    });
});

it('words a sale with no end date plainly, and shows the regular price when the sale is over or not lower', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellSelling();
        cellProduct('Mở', ['price' => 500000, 'sale_price' => 400000]);
        cellProduct('Hết hạn', ['price' => 700000, 'sale_price' => 600000, 'sale_ends_at' => '2020-01-01 00:00:00+00']);
        cellProduct('Không rẻ hơn', ['price' => 300000, 'sale_price' => 300000]);
        $later = cellProduct('Chưa tới ngày', ['price' => 900000, 'sale_price' => 700000, 'sale_starts_at' => '2099-01-01 00:00:00+00']);

        $page = Livewire::actingAs(cellManager())->test(Index::class);

        $page->assertSeeHtml('title="'.e(__('catalog.price_sale_tip_open', ['price' => cellMoney(500000)])).'"')
            ->assertSeeHtml('<span class="sp-pr" data-k="v">'.cellMoney(700000).'</span>')
            ->assertSeeHtml('<span class="sp-pr" data-k="v">'.cellMoney(300000).'</span>')
            ->assertDontSeeHtml('<span class="sp-old">'.cellMoney(700000).'</span>')
            ->assertDontSeeHtml('<span class="sp-old">'.cellMoney(300000).'</span>');
        // one old price on the whole page: only the sale that is on
        expect(substr_count($page->html(), 'class="sp-old"'))->toBe(1);
        // a sale that has not started yet is no sale: the regular price, no old price
        expect(cellRowOf($page->html(), $later))->toContain('<span class="sp-pr" data-k="v">'.cellMoney(900000).'</span>')
            ->not->toContain('sp-old')->not->toContain(cellMoney(700000));
    });
});

it('asks for a quote when a product has no price', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellSelling();
        cellProduct('Chưa giá');

        Livewire::actingAs(cellManager())->test(Index::class)
            ->assertSeeHtml('<span class="sp-pr" data-k="ask">'.e(__('catalog.price_ask')).'</span>')
            ->assertSeeHtml('title="'.e(__('catalog.price_ask_tip', ['button' => __('storefront.request_quote', [], 'vi')])).'"');
    });
});

it('draws a stock chip of each kind: out, low, in and not tracked', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellSelling();
        $out = cellProduct('Hết', ['stock' => 0]);
        $low = cellProduct('Sắp hết', ['stock' => 5]);
        $edge = cellProduct('Vừa đủ', ['stock' => 6]);
        $many = cellProduct('Còn nhiều', ['stock' => 1234]);
        $none = cellProduct('Không đếm');

        $html = Livewire::actingAs(cellManager())->test(Index::class)->html();
        $row = fn (Product $product): string => cellRowOf($html, $product);

        expect($row($out))->toContain('data-k="out"')->toContain(__('catalog.stock_out'))
            ->and($row($low))->toContain('data-k="low"')->toContain(__('catalog.stock_left', ['n' => '5']))
            // six is already enough
            ->and($row($edge))->toContain('data-k="in"')->not->toContain('data-k="low"')->toContain(__('catalog.stock_left', ['n' => '6']))
            ->and($row($many))->toContain('data-k="in"')->toContain(__('catalog.stock_left', ['n' => Number::format(1234)]))
            ->and($row($none))->toContain('data-k="none"')->toContain(__('catalog.stock_none'));
    });
});

it('draws the label chips and a dash for a product with none', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellProduct('Cả hai nhãn', ['is_featured' => true, 'is_bestseller' => true]);
        cellProduct('Trơn');

        $html = Livewire::actingAs(cellManager())->test(Index::class)->html();

        expect(substr_count($html, 'class="sp-tag"'))->toBe(2)
            ->and($html)->toContain('data-k="featured"')->toContain('data-k="best"')
            ->and(substr_count($html, 'class="sp-none"'))->toBe(1)
            // on the line under the name the labels are one comma list
            ->and($html)->toContain(__('catalog.tag_featured').', '.__('catalog.tag_best'));
    });
});

it('names the main category, gives its whole path in a title, and says so when there is none', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $root = cellCategory('Máy công cụ');
        $mid = cellCategory('Máy tiện', $root);
        $child = cellCategory('Máy tiện đứng', $mid);
        cellProduct('Có chuyên mục', [], $child);
        cellProduct('Không chuyên mục');

        $html = Livewire::actingAs(cellManager())->test(Index::class)->html();

        expect($html)->toContain('title="Máy công cụ › Máy tiện › Máy tiện đứng"')
            ->and($html)->toContain('>Máy tiện đứng<')
            ->and($html)->toContain(__('catalog.cat_none'));
    });
});

it('draws the address with the whole category chain when the website uses category paths', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'permalinks', 'key' => 'products', 'value' => ['pattern' => 'category_path']]);
        app(PermalinkConfig::class)->flush();
        $root = cellCategory('Máy công cụ');
        $mid = cellCategory('Máy tiện', $root);
        $leaf = cellCategory('Máy tiện đứng', $mid);
        $product = cellProduct('Tiện đứng lớn', [], $leaf);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $html = Livewire::actingAs(cellManager())->test(Index::class)->html();
        $lazy = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains((string) $q['query'], '"taxonomies"') && str_contains((string) $q['query'], 'limit 1'));
        DB::disableQueryLog();
        DB::flushQueryLog();

        expect($html)->toContain('>/c-'.$root->id.'/c-'.$mid->id.'/c-'.$leaf->id.'/sp-'.$product->id.'<')
            ->and($lazy)->toHaveCount(0);
    });
});

it('shows the SKU, or says there is none, and titles the thumbnail by how many pictures there are', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $withSku = cellProduct('Có mã', ['sku' => 'MT-850']);
        cellProduct('Không mã');
        foreach ([0, 1] as $i) {
            $media = Media::query()->create([
                'collection' => 'library', 'slug' => "anh-{$i}", 'hash' => hash('sha256', "img-{$i}"),
                'storage_key' => "s/library/anh-{$i}.png", 'disk' => 'r2', 'mime' => 'image/png', 'size' => 1024,
            ]);
            $withSku->images()->create(['media_id' => $media->id, 'position' => $i]);
        }

        $html = Livewire::actingAs(cellManager())->test(Index::class)->html();

        expect($html)->toContain(__('catalog.sku_meta', ['sku' => 'MT-850']))
            ->and($html)->toContain(__('catalog.sku_none'))
            ->and($html)->toContain('title="'.e(__('catalog.thumb_n', ['n' => '2'])).'"')
            ->and($html)->toContain('title="'.e(__('catalog.thumb_none')).'"');
    });
});

it('shows no language chips and no missing-translation note on a website with one language', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellProduct('Một thứ tiếng');

        $page = Livewire::actingAs(cellManager())->test(Index::class);

        expect($page->html())->not->toContain('list-lcs')
            ->and($page->viewData('cardOptions'))->toBe(['sku', 'cat', 'slug']);
    });
});

it('shows a chip per language and the missing-translation note on a website with two languages', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true]);
        $both = cellProduct('Đủ hai thứ');
        $both->translations()->create(['locale' => 'en', 'name' => 'Both', 'slug' => 'both']);
        cellProduct('Thiếu bản dịch');

        $page = Livewire::actingAs(cellManager())->test(Index::class);
        $html = $page->html();

        // each product draws its chips twice (the line under the name and, on a narrow card, a row under the picture);
        // every one of them opens the editor in its own language, the main one without naming it
        preg_match_all('/<a href="([^"]+)" wire:navigate class="list-lc"/', $html, $links);
        $edit = route('admin.catalog.edit', ['ulid' => $both->ulid]);
        expect($links[1])->toHaveCount(8)
            ->and(array_count_values($links[1]))->toMatchArray([$edit => 2, $edit.'?locale=en' => 2])
            ->and($html)->not->toContain('<button type="button" class="list-lc"')
            ->and($html)->toContain(__('entries.lc_edit', ['lang' => __('entries.lang_inline', ['name' => __('entries.lang_short_en')])]))
            ->and(substr_count($html, 'data-for="lmiss"'))->toBe(1)
            ->and($html)->toContain(__('entries.lc_missing_note', ['names' => __('entries.lang_short_en')]))
            ->and($page->viewData('cardOptions'))->toBe(['sku', 'cat', 'slug', 'tr']);
    });
});

it('opens a written language to read for a member who may only view, says why an empty one stays shut, and locks a Trash row', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true]);
        $product = cellProduct('Chỉ xem được');
        $gone = cellProduct('Đã vào thùng');
        $gone->delete();

        $viewer = User::factory()->create();
        grantRole($viewer, 'cat-viewer', ['catalog.view']);
        $page = Livewire::actingAs($viewer->fresh())->test(Index::class);
        $html = $page->html();
        preg_match_all('/<a href="([^"]+)" wire:navigate class="list-lc"/', $html, $links);
        $edit = route('admin.catalog.edit', ['ulid' => $product->ulid]);
        $main = __('entries.lang_inline', ['name' => __('entries.lang_short_vi')]);
        expect($links[1])->toBe([$edit, $edit])
            ->and($html)->toContain('title="'.e(__('entries.lc_view_source', ['lang' => $main])).'"')
            ->and($html)->not->toContain(__('entries.lc_edit_source', ['lang' => $main]))
            ->and(substr_count($html, '<button type="button" class="list-lc"'))->toBe(2)
            ->and($html)->toContain(__('entries.lc_why_view_only', ['noun' => __('catalog.noun_one')]));

        $product->translations()->create(['locale' => 'en', 'name' => 'Read only', 'slug' => 'read-only']);
        expect($page->call('$refresh')->html())->toContain('href="'.$edit.'?locale=en"');

        $trash = Livewire::actingAs(cellManager())->test(Index::class)->set('tab', 'trash')->html();
        expect($trash)->toContain('list-lc"')->not->toContain('list-lmiss')->not->toContain('data-for="lmiss"')
            ->and($trash)->toContain(__('entries.lc_why_trashed'))->not->toContain('wire:navigate class="list-lc"');
    });
});

it('names the versions «Xem» in the language menu of a website with more than four languages, for a member who may only view', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        foreach (['en', 'ja', 'zh', 'ko'] as $locale) {
            SiteLocale::query()->create(['locale' => $locale, 'is_default' => false, 'enabled' => true]);
        }
        cellProduct('Năm thứ tiếng')->translations()->create(['locale' => 'en', 'name' => 'Five', 'slug' => 'five']);

        $viewer = User::factory()->create();
        grantRole($viewer, 'cat-viewer', ['catalog.view']);
        $actions = function (User $member): array {
            preg_match_all('/<span class="list-mi-act">([^<]+)</', Livewire::actingAs($member)->test(Index::class)->html(), $found);

            return array_values(array_unique($found[1]));
        };

        expect($actions($viewer->fresh()))->toBe([__('admin.view')])
            ->and($actions(cellManager()))->toBe([__('entries.edit_action'), __('entries.add_translation')]);
    });
});

it('leaves price and stock out of a brochure website: heads, cells, the line under the name and the column menu', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellProduct('Giới thiệu', ['price' => 100000, 'stock' => 3]);

        $page = Livewire::actingAs(cellManager())->test(Index::class);
        $html = $page->html();

        foreach (['list-c-price', 'list-c-stock', 'sp-pr', 'sp-stk', 'data-for="price"', 'data-for="stock"', 'value="price"', 'value="stock"'] as $mark) {
            expect($html)->not->toContain($mark);
        }
        expect($html)->toContain('list-c-badge')->toContain('list-c-cat')->toContain('value="badge"');
        expect(Livewire::actingAs(cellManager())->test(Index::class)->viewData('colOptions'))->toBe(['cat', 'badge']);
    });
});

it('shows the path as text with a copy button, and no copy button on a row in the Trash', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $live = cellProduct('Còn bán');
        $gone = cellProduct('Đã xoá');
        $gone->delete();

        $manager = cellManager();
        $html = Livewire::actingAs($manager)->test(Index::class)->html();
        expect($html)->toContain('>/sp-'.$live->id.'<')
            ->and(substr_count($html, 'class="list-cpy"'))->toBe(1)
            ->and($html)->toContain(e(__('catalog.copy_slug_aria', ['url' => 'localhost/sp-'.$live->id])));

        $trash = Livewire::actingAs($manager)->test(Index::class)->set('tab', 'trash')->html();
        expect($trash)->toContain('>/sp-'.$gone->id.'<')->not->toContain('list-cpy');
    });
});

it('prints the last edit in the website clock with the full time in a title, and the short form on a card', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $old = cellProduct('Cũ');
        Product::query()->whereKey($old->id)->toBase()->update(['updated_at' => '2025-03-04 17:30:00+00']);

        $html = Livewire::actingAs(cellManager())->test(Index::class)->html();

        expect($html)->toContain(__('catalog.updated_at', ['date' => '05/03/2025 00:30']))
            ->and($html)->toContain('title="'.e(__('catalog.updated_full', ['date' => '05/03/2025 00:30'])).'"')
            ->and($html)->toContain(__('admin.list.edited_other', ['date' => '05/03/2025']));
    });
});

it('words a Trash row by the days left and titles it with the day it went to the Trash', function (): void {
    $this->travelTo(Carbon::parse('2026-11-08 10:00:00', 'UTC'));
    app(Tenancy::class)->enter(1, function (): void {
        $gone = cellProduct('Đã xoá');
        $gone->delete();
        Product::withTrashed()->whereKey($gone->id)->toBase()->update(['deleted_at' => '2026-10-01 17:30:00+00']);

        $html = Livewire::actingAs(cellManager())->test(Index::class)->set('tab', 'trash')->html();

        expect($html)->toContain(__('catalog.trash_days_left', ['n' => 0]))
            ->and($html)->toContain('title="'.e(__('catalog.trashed_at_title', ['date' => '02/10/2026 00:30'])).'"');
    });
});

it('words a row edited today or yesterday in the short form of a card', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $today = cellProduct('Hôm nay đã sửa');
        $yesterday = cellProduct('Hôm qua đã sửa');
        $zone = app(SiteTime::class);
        Product::query()->whereKey($yesterday->id)->toBase()->update(['updated_at' => $zone->now()->subDay()->setTime(8, 15)->utc()->toDateTimeString().'+00']);

        $html = Livewire::actingAs(cellManager())->test(Index::class)->html();

        expect($html)->toContain(__('admin.list.edited_yesterday', ['time' => '08:15']))
            ->and($html)->toContain(__('admin.list.edited_today', ['time' => $zone->forDisplay($today->fresh()->updated_at)->format('H:i')]));
    });
});

/** The role strip above the list (board 08 .ql-role), or null when the page draws none. */
function cellStrip(string $html): ?Element
{
    return HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', LIBXML_NOERROR)->querySelector('section[data-role-strip]');
}

it('draws the role strip: the role, the selling mode with its meaning, «Đổi» to the settings, and what the member may do', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellSelling();
        cellProduct('Máy tiện', ['price' => 1000000]);
        $owner = User::factory()->create();
        grantRole($owner, 'cat-owner', ['catalog.view', 'catalog.manage', 'settings.manage']);

        $strip = cellStrip(Livewire::actingAs($owner->fresh())->test(Index::class)->html());

        expect($strip)->not->toBeNull();
        // icon, role chip, mode group, sentence: in that order, as the board draws them
        $parts = array_values(iterator_to_array($strip->children));
        expect(array_map(fn (Element $e): string => strtolower($e->tagName), $parts))->toBe(['svg', 'span', 'span', 'span'])
            ->and($strip->getAttribute('aria-label'))->toBe(__('catalog.role_aria'))
            ->and(trim($parts[1]->textContent))->toBe('cat-owner')
            ->and(trim($parts[3]->textContent))->toBe(__('catalog.role_text_manage'));

        $mode = $parts[2];
        // the group never wraps (so «Đổi» is never alone on a line) and keeps 4px below it for «Đổi»'s tap area
        expect(preg_split('/\s+/', (string) $mode->getAttribute('class')))->toContain('flex-nowrap', 'mb-1')->not->toContain('flex-wrap')
            ->and(preg_split('/\s+/', (string) $mode->querySelector('a[data-mode-change]')?->getAttribute('class')))->toContain('shrink-0');
        expect($mode->getAttribute('title'))->toBe(__('catalog.mode_tip_commerce'))
            ->and(trim((string) $mode->querySelector('[data-mode-chip]')?->textContent))->toBe(__('catalog.mode_chip_commerce'))
            ->and($mode->querySelector('[data-mode-chip] svg'))->not->toBeNull()
            // the meaning is read out, not only shown on hover
            ->and(trim((string) $mode->querySelector('.sr-only')?->textContent))->toBe(__('catalog.mode_tip_commerce'));

        $change = $mode->querySelector('a[data-mode-change]');
        expect($change)->not->toBeNull()
            ->and($change?->getAttribute('href'))->toBe(route('admin.settings.catalog').'#selling-mode')
            ->and($change?->getAttribute('aria-label'))->toBe(__('catalog.mode_change_aria'))
            ->and(trim((string) $change?->textContent))->toBe(__('catalog.mode_change'));
    });
});

it('tells a member who may only view on a brochure website so, with no «Đổi»', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellProduct('Giới thiệu');
        $viewer = User::factory()->create();
        grantRole($viewer, 'cat-viewer', ['catalog.view']);

        $strip = cellStrip(Livewire::actingAs($viewer->fresh())->test(Index::class)->html());

        expect($strip)->not->toBeNull()
            ->and(trim((string) $strip?->querySelector('[data-mode-chip]')?->textContent))->toBe(__('catalog.mode_chip_brochure'))
            ->and($strip?->querySelector('[title]')?->getAttribute('title'))->toBe(__('catalog.mode_tip_brochure', ['button' => __('storefront.request_quote', [], 'vi')]))
            ->and($strip?->querySelector('a[data-mode-change]'))->toBeNull()
            ->and(preg_split('/\s+/', (string) $strip?->querySelector('[data-mode-group]')?->getAttribute('class')))->not->toContain('mb-1')
            ->and((string) $strip?->textContent)->toContain(__('catalog.role_text_view'))->not->toContain(__('catalog.role_text_manage'));
    });
});

it('draws the role strip over an empty list too, and none over the error card', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $manager = cellManager();
        expect(cellStrip(Livewire::actingAs($manager)->test(Index::class)->html()))->not->toBeNull();

        cellProduct('Máy tiện');
        DB::beforeExecuting(function (string $query): void {
            if (str_contains($query, 'distinct on (product_id)')) {
                throw new QueryException('pgsql', $query, [], new RuntimeException('server busy'));
            }
        });
        $html = Livewire::actingAs($manager)->test(Index::class)->assertSee(__('catalog.error_title'))->html();
        expect(cellStrip($html))->toBeNull();
    });
});

it('puts the price under the SKU and path, before the languages and the stock, in the line under the name', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        cellSelling();
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true]);
        $product = cellProduct('Máy tiện', ['price' => 1000000, 'stock' => 4, 'sku' => 'MT-1']);

        $html = Livewire::actingAs(cellManager())->test(Index::class)->html();
        $meta = HTMLDocument::createFromString('<!doctype html><html><body>'.cellRowOf($html, $product).'</body></html>', LIBXML_NOERROR)->querySelector('.list-meta');
        $order = array_values(array_filter(array_map(fn (Element $e): string => (string) $e->getAttribute('data-for'), iterator_to_array($meta?->children ?? []))));

        expect(array_slice($order, 0, 5))->toBe(['sku', 'slug', 'price', 'langs', 'stock']);
    });
});

it('folds the price into its own line under the path, and lets the status column grow to its widest pill', function (): void {
    $css = (string) file_get_contents(resource_path('css/admin-list.css'));

    expect($css)->toMatch("/\\.list-rows\\[data-kind='catalog'\\]\\[data-fold~='price'\\] \\.list-m\\[data-for='price'\\]\\s*\\{\\s*flex: 0 0 100%;/")
        ->toContain('[badge] fit-content(var(--list-w-badge)) [st] minmax(11.5rem, max-content) [act] auto [end];')
        ->not->toContain('[st] 11.5rem [act]');

    // from a 1366 window up, the side columns stand only within what the table gained over 1366
    $source = (string) file_get_contents(app_path('Modules/Admin/resources/views/livewire/catalog/index.blade.php'));
    expect($source)->toContain('window.bsListFold.nameFold(')
        ->toContain('window.bsListFold.wideFold(window.bsListFold.wideSpare(list), cols, out)');
});

it('shows the price column of a presenting website with a reference price, and still no stock', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->create(['group_name' => 'catalog', 'key' => 'display', 'value' => ['reference_price' => true]]);
        cellProduct('Giới thiệu', ['price' => 100000, 'stock' => 3]);

        $page = Livewire::actingAs(cellManager())->test(Index::class);
        $html = $page->html();

        expect($html)->toContain('list-c-price')->toContain('<span class="sp-pr" data-k="v">'.cellMoney(100000).'</span>')
            ->not->toContain('list-c-stock')->not->toContain('sp-stk')->not->toContain('data-for="stock"')
            ->not->toContain(e(__('catalog.mode_tip_brochure', ['button' => __('storefront.request_quote', [], 'vi')])))
            ->and($page->viewData('colOptions'))->toBe(['cat', 'price', 'badge'])
            ->and($page->viewData('sorts'))->toBe(['updated', 'name', 'price_asc', 'price_desc'])
            ->and($page->viewData('facets')['stock'])->toBe([]);
        expect(cellStrip($html)?->querySelector('[data-mode-group]')?->getAttribute('title'))
            ->toBe(__('catalog.reference_price_help', ['button' => __('storefront.request_quote', [], 'vi')]));
    });
});
