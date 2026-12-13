<?php

use App\Modules\Admin\Livewire\SearchResults;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchHighlight;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\ContentSection;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Kết quả tìm kiếm» (SearchResults, route admin.search): the same search as the top bar's drop-down,
 * in full. Its address keeps the words, the group and the language; each group shows its first rows and
 * «Xem thêm» the next ones after the last shown; the language chips only on a site with two or more;
 * every state of the board; the typed words marked, accents aside; and the member sees exactly what the
 * search lets them see, on a flat query budget.
 */

/** Every right the search groups ask for. */
const KS_PAGE_RIGHTS = ['entries.view', 'entries.edit.any', 'catalog.view', 'users.manage', 'settings.manage'];

/** The page opened with words (measured, see the budget tests below). */
const KS_PAGE_BUDGET_GET = 15;

/** One «Xem thêm». */
const KS_PAGE_BUDGET_MORE = 5;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    $rows = [];
    foreach ([1, 2] as $site) {
        foreach (['catalog', 'users', 'settings'] as $module) {
            $rows[] = ['site_id' => $site, 'module_key' => $module, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()];
        }
    }
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore($rows);
});

/** A member of $site holding $permissions (a role of their own). */
function ksPageMember(int $site, array $permissions, string $name = 'Người dùng'): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter($site, function () use ($user, $permissions): void {
        grantRole($user, 'r'.Str::lower(Str::random(8)), $permissions);
    });

    return $user->fresh() ?? $user;
}

/** The site's Pages section and a news section on its own category; returns the category. Call inside the site. */
function ksPageSections(): Taxonomy
{
    ContentSection::query()->create(['key' => 'pages', 'label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0]);
    $news = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $news->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $news->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

    return $news;
}

/** A page (or a post filed under $category) of the current site, in Vietnamese and in each of $more languages. */
function ksPageEntry(string $title, string $status = 'draft', ?User $author = null, ?Taxonomy $category = null, array $more = []): Entry
{
    $entry = Entry::query()->create(['type' => $category === null ? 'page' : 'post', 'status' => $status, 'author_id' => $author?->id]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => Str::slug($title).'-'.$entry->id, 'status' => 'draft', 'body' => ['blocks' => []]]);
    foreach ($more as $locale) {
        $entry->translations()->create(['locale' => $locale, 'title' => $title.' '.$locale, 'slug' => Str::slug($title).'-'.$locale.'-'.$entry->id, 'status' => 'draft', 'body' => ['blocks' => []]]);
    }
    if ($category !== null) {
        $entry->taxonomies()->attach($category->id, ['site_id' => $entry->site_id, 'position' => 0]);
    }

    return $entry;
}

function ksPageProduct(string $name, string $sku): Product
{
    $product = Product::query()->create(['status' => 'published', 'sku' => $sku]);
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'sp-'.$product->id]);

    return $product;
}

/** The page as a Livewire component on site 1 for $user, opened at the address $query. */
function ksPageTest(User $user, array $query = []): Testable
{
    return app(Tenancy::class)->enter(1, fn (): Testable => Livewire::withQueryParams($query)->actingAs($user->fresh() ?? $user)->test(SearchResults::class));
}

/** Run $call on the page inside site 1 (each Livewire request needs the site). */
function ksPageOn(Closure $call): mixed
{
    return app(Tenancy::class)->enter(1, $call);
}

/**
 * The groups the page draws, as key => row titles.
 *
 * @return array<string, list<string>>
 */
function ksPageShown(Testable $page): array
{
    $out = [];
    foreach ($page->viewData('shown') as $group) {
        $out[$group['key']] = array_column($group['rows'], 'title');
    }

    return $out;
}

/** Turn on a second language on site 1. */
function ksPageSecondLanguage(string $locale = 'en'): void
{
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => $locale, 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, fn () => app(SiteLocale::class)->forget());   // the languages are read once per request
}

it('keeps guests out and refuses a signed-in user who is no member of the website', function (): void {
    $this->get('http://a.test/admin/search?q=khuon')->assertRedirect(route('admin.login'));

    $stranger = User::factory()->create();
    ksPageTest($stranger, ['q' => 'khuon'])->assertForbidden();
    $this->actingAs($stranger)->get('http://a.test/admin/search?q=khuon')->assertForbidden();
});

it('opens at «Gõ từ khóa để tìm» with nothing (or one letter) typed, and reads no search', function (): void {
    $member = ksPageMember(1, ['entries.view']);
    $html = (string) $this->actingAs($member)->withSession(['locale' => 'vi'])->get('http://a.test/admin/search')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    expect(trim((string) $dom->querySelector('main h1')?->textContent))->toBe(__('admin.search_page.title'))
        ->and($dom->querySelector('[data-ks-state="start"] h2')?->textContent)->toBe(__('admin.search_page.start_title'))
        ->and($dom->querySelector('#ks-q')?->getAttribute('aria-label'))->toBe(__('admin.search_page.label'))
        ->and($dom->querySelector('#ks-q')?->getAttribute('placeholder'))->toBe(__('admin.search_page.placeholder'))
        ->and($dom->querySelector('[data-ks] [role="group"]'))->toBeNull()
        // the board's keys line, the lazy keys part, the loading block and the error block are all there
        ->and($html)->toContain(e(__('admin.search_page.keys')), 'data-bs-lazy="bsSearchPage"', 'data-ks-state="loading"', e(__('admin.search_page.error_title')));

    ksPageTest($member, ['q' => 'k'])->assertSet('groups', [])->assertSeeHtml('data-ks-state="start"');
});

it('shows each group\'s first five rows with its count, and «Xem thêm» adds the next rows after the last shown', function (): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    ksPageOn(function () use ($admin): void {
        ksPageSections();
        foreach (range(1, 7) as $i) {
            ksPageEntry("Khuôn mẫu {$i}", 'draft', $admin);
        }
        ksPageEntry('Khuôn mẫu tin', 'published', $admin, Taxonomy::query()->where('vocabulary', 'post_cat')->firstOrFail());
    });

    $page = ksPageTest($admin, ['q' => 'khuôn mẫu']);
    $shown = ksPageShown($page);
    expect(array_keys($shown))->toBe(['type:pages', 'type:tin-tuc'])
        ->and($shown['type:pages'])->toHaveCount(AdminSearch::PAGE_ROWS)
        ->and($shown['type:tin-tuc'])->toBe(['Khuôn mẫu tin']);
    $page->assertSeeText('7 kết quả')->assertSeeText('Xem thêm 2 kết quả trang')->assertSeeText('8 kết quả cho “khuôn mẫu”');

    ksPageOn(fn () => $page->call('showMore', 'type:pages'));
    $all = ksPageShown($page)['type:pages'];
    expect($all)->toHaveCount(7)
        ->and(array_unique($all))->toHaveCount(7)
        ->and(array_slice($all, 0, 5))->toBe($shown['type:pages']);
    $page->assertDontSeeText('Xem thêm');

    // «Xem thêm» of a group the page does not show reads nothing
    ksPageOn(fn () => $page->call('showMore', 'products'));
    expect(ksPageShown($page)['type:pages'])->toHaveCount(7);
});

it('keeps the words, the group and the language in the address, and opens a group alone in full', function (): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    ksPageOn(function () use ($admin): void {
        $news = ksPageSections();
        foreach (range(1, 7) as $i) {
            ksPageEntry("Khuôn mẫu {$i}", 'draft', $admin);
        }
        ksPageEntry('Khuôn mẫu tin', 'draft', $admin, $news);
    });

    // the address chooses the group: it shows alone, with every row
    $page = ksPageTest($admin, ['q' => 'khuon mau', 'type' => 'type:pages']);
    expect(array_keys(ksPageShown($page)))->toBe(['type:pages'])
        ->and(ksPageShown($page)['type:pages'])->toHaveCount(7);
    $page->assertSet('q', 'khuon mau')->assertSet('type', 'type:pages')
        ->assertSeeHtml('aria-pressed="true" wire:click="pickType(\'type:pages\')"')
        ->assertSeeText('Khớp 7 / 8 kết quả cho “khuon mau”')
        ->assertSeeText(__('admin.search_page.clear'));

    // «Bỏ lọc»: every group again; new words keep the group chosen
    ksPageOn(fn () => $page->call('clearFilters'));
    expect(array_keys(ksPageShown($page)))->toBe(['type:pages', 'type:tin-tuc']);
    $page->assertSet('type', '');
    ksPageOn(fn () => $page->call('pickType', 'type:tin-tuc'));
    ksPageOn(fn () => $page->set('q', 'khuôn'));
    $page->assertSet('type', 'type:tin-tuc');
    expect(array_keys(ksPageShown($page)))->toBe(['type:tin-tuc']);

    // a group with nothing for the words, or no group at all, reads as «Tất cả»
    expect(ksPageTest($admin, ['q' => 'khuon', 'type' => 'products'])->get('type'))->toBe('')
        ->and(ksPageTest($admin, ['q' => 'khuon', 'type' => 'không có'])->get('type'))->toBe('')
        ->and(ksPageTest($admin, ['q' => 'khuon', 'lang' => 'fr'])->get('lang'))->toBe('');
});

it('validates every call and never lets the browser set the group, the language or the rows', function (): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    $page = ksPageTest($admin, ['q' => 'khuon']);

    ksPageOn(fn () => $page->call('pickType', 'type:<b>'))->assertHasErrors('key');
    ksPageOn(fn () => $page->call('showMore', ''))->assertHasErrors('key');
    // one language only: no chip, so none may be chosen
    ksPageOn(fn () => $page->call('pickLang', 'vi'))->assertHasErrors('code');
    expect(fn () => ksPageOn(fn () => $page->set('type', 'products')))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => ksPageOn(fn () => $page->set('lang', 'en')))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => ksPageOn(fn () => $page->set('groups', [])))->toThrow(CannotUpdateLockedPropertyException::class);

    ksPageOn(fn () => $page->set('q', str_repeat('a', SearchQuery::MAX_LENGTH + 1)))->assertHasErrors('q');
    // the address is cut to the field's length instead
    expect(mb_strlen(ksPageTest($admin, ['q' => str_repeat('b', 150)])->get('q')))->toBe(SearchQuery::MAX_LENGTH);
});

it('offers the language chips only on a site with two or more languages, and filters content and products by them', function (): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    ksPageOn(function () use ($admin): void {
        ksPageSections();
        ksPageEntry('Khuôn mẫu một', 'draft', $admin);
        ksPageEntry('Khuôn mẫu hai', 'draft', $admin, null, ['en']);
    });

    ksPageTest($admin, ['q' => 'khuon'])->assertDontSee(__('admin.search_page.lang_group'))->assertSet('lang', '');

    ksPageSecondLanguage();
    $page = ksPageTest($admin, ['q' => 'khuon']);
    $page->assertSee(__('admin.search_page.lang_group'))
        ->assertSeeHtml('title="'.e(__('admin.search_page.lang_only', ['code' => 'EN'])).'"')
        ->assertSeeText(__('admin.search_page.lang_all'));
    // every language: the Vietnamese titles and the English one
    expect(ksPageShown($page)['type:pages'])->toContain('Khuôn mẫu một', 'Khuôn mẫu hai en');

    ksPageOn(fn () => $page->call('pickLang', 'en'));
    $page->assertSet('lang', 'en');
    // only the page that has an English version (found by either of its titles)
    expect(ksPageShown($page)['type:pages'])->toContain('Khuôn mẫu hai en')->not->toContain('Khuôn mẫu một');

    ksPageOn(fn () => $page->call('clearFilters'));
    $page->assertSet('lang', '');
    expect(ksPageShown($page)['type:pages'])->toContain('Khuôn mẫu một', 'Khuôn mẫu hai en');
});

it('says when nothing is found, with «Bỏ lọc» only when a filter is on', function (): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    ksPageOn(function () use ($admin): void {
        ksPageSections();
        ksPageEntry('Khuôn mẫu một', 'draft', $admin);
    });

    ksPageTest($admin, ['q' => 'zzqxw'])
        ->assertSeeHtml('data-ks-state="none"')
        ->assertSeeText(__('admin.search_page.none_title', ['q' => 'zzqxw']))
        ->assertSeeText(__('admin.search_page.none_text'))
        ->assertSeeText('0 kết quả cho “zzqxw”')
        ->assertDontSeeText(__('admin.search_page.clear'));

    ksPageSecondLanguage();
    $page = ksPageTest($admin, ['q' => 'khuon', 'lang' => 'en']);
    $page->assertSeeHtml('data-ks-state="none"')
        ->assertSeeText(__('admin.search_page.none_filtered'))
        ->assertSeeText(__('admin.search_page.clear'));
    ksPageOn(fn () => $page->call('clearFilters'));
    expect(ksPageShown($page)['type:pages'])->toBe(['Khuôn mẫu một']);
});

it('shows exactly the groups the search lets the member see, and opens no row by a numeric id', function (): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS, 'Quản trị');
    $writer = ksPageMember(1, ['entries.view']);
    ksPageMember(1, ['entries.view'], 'Thu Khuôn Hà');
    ksPageOn(function () use ($admin): void {
        $news = ksPageSections();
        ksPageEntry('Khuôn mẫu chính xác', 'published', $admin);
        ksPageEntry('Gia công khuôn mẫu', 'scheduled', $admin, $news);
        ksPageProduct('Khuôn mẫu ép nhựa', 'AB-270E5');
    });
    // a page of the other website with the same words
    app(Tenancy::class)->enter(2, function (): void {
        ContentSection::query()->create(['key' => 'pages', 'label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0]);
        ksPageEntry('Khuôn mẫu website khác');
    });

    foreach ([$admin, $writer] as $member) {
        $page = ksPageTest($member, ['q' => 'khuôn']);
        $this->actingAs($member);
        $expected = ksPageOn(function () use ($member): array {
            $out = [];
            foreach (app(AdminSearch::class)->overview(SearchQuery::from('khuôn'), $member) as $group) {
                $out[$group->key] = array_map(static fn ($hit): string => $hit->title, $group->hits);
            }

            return $out;
        });
        expect(ksPageShown($page))->toBe(array_filter($expected));
        foreach ($page->viewData('shown') as $group) {
            foreach ($group['rows'] as $row) {
                expect($row['url'])->not->toMatch('#/\d+(/|$|\?)#');
            }
        }
    }

    expect(array_keys(ksPageShown(ksPageTest($admin, ['q' => 'khuôn']))))->toBe(['type:pages', 'type:tin-tuc', 'products', 'members'])
        ->and(array_keys(ksPageShown(ksPageTest($writer, ['q' => 'khuôn']))))->toBe(['type:pages', 'type:tin-tuc']);

    // a group the member may not see cannot be chosen or read further
    $page = ksPageTest($writer, ['q' => 'khuôn', 'type' => 'products']);
    $page->assertSet('type', '');
    ksPageOn(fn () => $page->call('pickType', 'products'));
    ksPageOn(fn () => $page->call('showMore', 'members'));
    expect(array_keys(ksPageShown($page)))->toBe(['type:pages', 'type:tin-tuc']);

    // content rows carry their status; other rows none
    ksPageTest($admin, ['q' => 'khuôn'])->assertSeeHtml('data-s="published"')->assertSeeHtml('data-s="scheduled"')
        ->assertSeeText(__('entries.status_scheduled'));
});

it('marks the typed words in each title, accents and case aside', function (): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    ksPageOn(function () use ($admin): void {
        ksPageSections();
        ksPageEntry('Gia công Khuôn <mẫu>', 'draft', $admin);
    });

    ksPageTest($admin, ['q' => 'khuon'])->assertSeeHtml('>Khuôn</mark>')->assertSeeHtml(' &lt;mẫu&gt;');

    $marked = fn (string $title, string $q): string => implode('', array_map(static fn (array $p): string => $p['hit'] ? '['.$p['s'].']' : $p['s'], SearchHighlight::parts($title, $q)));
    expect($marked('Khuôn mẫu chính xác', 'khuon mau'))->toBe('[Khuôn mẫu] chính xác')
        ->and($marked('Đầu kẹp dao, đầu bơm', 'dau'))->toBe('[Đầu] kẹp dao, [đầu] bơm')
        // words found in another order are each marked
        ->and($marked('Mẫu khuôn ép', 'khuon mau'))->toBe('[Mẫu] [khuôn] ép')
        ->and($marked('Bánh răng', 'xyz'))->toBe('Bánh răng')
        ->and($marked('Bánh răng', ''))->toBe('Bánh răng')
        // a title written with combining marks keeps its letters
        ->and($marked("Khuo\u{0302}\u{0300}n", 'khuon'))->toBe('[Khuồn]');
});

it('shows «100+» where the search stopped counting', function (): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    ksPageOn(function () use ($admin): void {
        ksPageSections();
        foreach (range(1, AdminSearch::CAP + 2) as $i) {
            ksPageEntry("Lò hơi {$i}", 'draft', $admin);
        }
    });

    ksPageTest($admin, ['q' => 'lo hoi'])->assertSeeText('100+ kết quả cho “lo hoi”')->assertSeeText('Xem thêm 95+ kết quả trang');
});

it('answers 429 past 60 searches a minute for one member on one site', function (): void {
    expect(SearchResults::PER_MINUTE)->toBe(60);
    $member = ksPageMember(1, ['entries.view']);
    $other = ksPageMember(1, ['entries.view']);
    $page = ksPageTest($member, ['q' => 'ab']);   // the first search
    for ($i = 2; $i <= SearchResults::PER_MINUTE; $i++) {
        ksPageOn(fn () => $page->set('q', 'ab'.$i));
    }
    ksPageOn(fn () => $page->set('q', 'abc'))->assertStatus(429);
    ksPageTest($other, ['q' => 'ab'])->assertOk();
});

it('opens the page on a flat query budget whatever the number of matches', function (int $per): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    foreach (range(1, $per) as $i) {
        ksPageMember(1, ['entries.view'], "Lò hơi thành viên {$i}");
    }
    ksPageOn(function () use ($admin, $per): void {
        $news = ksPageSections();
        foreach (range(1, $per) as $i) {
            ksPageEntry("Lò hơi trang {$i}", 'draft', $admin);
            ksPageEntry("Lò hơi bài {$i}", 'draft', $admin, $news);
            ksPageProduct("Lò hơi sản phẩm {$i}", "LH-{$i}");
        }
    });
    // warm the shared caches (permissions, the address limit) as a second visit would find them
    $this->actingAs($admin)->withSession(['locale' => 'vi'])->get('http://a.test/admin/search?q=lo+hoi')->assertOk();

    $count = countQueries(fn () => $this->actingAs($admin)->withSession(['locale' => 'vi'])->get('http://a.test/admin/search?q=lo+hoi')->assertOk()
        ->assertSee('data-ks-row', false));

    // measured 15 for 3 and for 30 matches of each kind: the request's tenant stack (its transaction, the
    // dev/CI tenancy check, the site); the page's own 9 (the member's roles, the menu's sections and the
    // search's, one statement for the content groups' bounded counts and rows, the category branches, the
    // products, the members' rows and their bounded count, the groups' glyphs); the shell's 3 (its menu,
    // a site setting, the bell's unread count)
    expect($count)->toBeLessThanOrEqual(KS_PAGE_BUDGET_GET);
})->with([3, 30]);

it('reads «Xem thêm» on a flat query budget whatever the number of matches', function (int $per): void {
    $admin = ksPageMember(1, KS_PAGE_RIGHTS);
    ksPageOn(function () use ($admin, $per): void {
        ksPageSections();
        foreach (range(1, $per + AdminSearch::PAGE_ROWS) as $i) {
            ksPageEntry("Lò hơi trang {$i}", 'draft', $admin);
        }
    });
    $page = ksPageTest($admin, ['q' => 'lo hoi']);

    $count = countQueries(fn () => ksPageOn(fn () => $page->call('showMore', 'type:pages')));

    // measured 5 for 3 and for 30 more rows: the tenant transaction and its check, the search's sections,
    // the group's next rows, their categories; the overview is not read again
    expect(ksPageShown($page)['type:pages'])->toHaveCount(AdminSearch::PAGE_ROWS + min($per, AdminSearch::MORE_ROWS))
        ->and($count)->toBeLessThanOrEqual(KS_PAGE_BUDGET_MORE);
})->with([3, 30]);
