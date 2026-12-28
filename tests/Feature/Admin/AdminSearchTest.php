<?php

use App\Modules\Admin\Http\Controllers\QuickSearchController;
use App\Modules\Admin\Livewire\Entries\Index as EntriesIndex;
use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Admin\Support\LangName;
use App\Modules\Admin\Support\Search\AdminSearch;
use App\Modules\Admin\Support\Search\SearchContext;
use App\Modules\Admin\Support\Search\SearchCursor;
use App\Modules\Admin\Support\Search\SearchGroup;
use App\Modules\Admin\Support\Search\SearchHit;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The admin top-bar search (AdminSearch and its sources, the quick JSON route): what each group finds,
 * accents and case aside; that every group asks the member's right and the site's module; that a site
 * never sees another's rows; the Trash; the bounded counts; the keyset of «Xem thêm»; the route's guards
 * and its query budget.
 */

/** Every right the search groups ask for. */
const ADMIN_FIND_RIGHTS = ['entries.view', 'entries.edit.any', 'catalog.view', 'users.manage', 'settings.manage'];

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $rows = [];
    foreach ([1, 2] as $site) {
        foreach (['catalog', 'users', 'settings'] as $module) {
            $rows[] = ['site_id' => $site, 'module_key' => $module, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()];
        }
    }
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore($rows);
});

/**
 * The site's Pages section and a news section on its own category; returns the category. Call inside the site.
 */
function adminFindSections(): Taxonomy
{
    ContentSection::query()->create(['key' => 'pages', 'label' => 'Trang', 'entry_type' => 'page', 'permission_prefix' => 'entries', 'sort_order' => 0]);
    $news = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
    $news->translations()->create(['locale' => 'vi', 'name' => 'Tin tức', 'slug' => 'tin-tuc']);
    ContentSection::query()->create(['key' => 'tin-tuc', 'label' => 'Tin tức', 'entry_type' => 'post', 'taxonomy_id' => $news->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);

    return $news;
}

/** A page or post of the current site with a Vietnamese title (a post filed under $category). */
function adminFindEntry(string $title, string $status = 'draft', ?User $author = null, ?Taxonomy $category = null, string $type = 'page'): Entry
{
    $entry = Entry::query()->create(['type' => $category === null ? $type : 'post', 'status' => $status, 'author_id' => $author?->id]);
    $entry->translations()->create(['locale' => 'vi', 'title' => $title, 'slug' => Str::slug($title).'-'.$entry->id, 'status' => in_array($status, ['draft', 'pending', 'published', 'archived'], true) ? $status : 'draft', 'body' => ['blocks' => []]]);
    if ($category !== null) {
        $entry->taxonomies()->attach($category->id, ['site_id' => $entry->site_id, 'position' => 0]);
    }

    return $entry;
}

/** A product category of the current site. */
function adminFindProductCategory(string $name): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => 'product_cat', 'position' => 0]);
    $category->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => Str::slug($name).'-'.$category->id]);

    return $category;
}

function adminFindProduct(string $name, ?string $sku = null, string $status = 'published'): Product
{
    $product = Product::query()->create(['status' => $status, 'sku' => $sku]);
    $product->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => 'sp-'.$product->id]);

    return $product;
}

/** A member of $site holding $permissions (a role of their own). */
function adminFindMember(int $site, array $permissions, string $name = 'Người dùng'): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter($site, function () use ($user, $permissions): void {
        grantRole($user, 'r'.Str::lower(Str::random(8)), $permissions);
    });

    return $user->fresh() ?? $user;
}

/**
 * The results page's groups for $user on $site, as key => titles.
 *
 * @return array<string, list<string>>
 */
function adminFindOverview(int $site, User $user, string $q, ?string $locale = null): array
{
    test()->actingAs($user);

    return app(Tenancy::class)->enter($site, function () use ($user, $q, $locale): array {
        $out = [];
        foreach (app(AdminSearch::class)->overview(SearchQuery::from($q, $locale), $user) as $group) {
            $out[$group->key] = array_map(static fn (SearchHit $hit): string => $hit->title, $group->hits);
        }

        return $out;
    });
}

/** @return array<string, SearchGroup> */
function adminFindGroups(int $site, User $user, string $q): array
{
    test()->actingAs($user);

    return app(Tenancy::class)->enter($site, function () use ($user, $q): array {
        $out = [];
        foreach (app(AdminSearch::class)->overview(SearchQuery::from($q), $user) as $group) {
            $out[$group->key] = $group;
        }

        return $out;
    });
}

/**
 * Where each row of the results page opens, as key => title => "editor {ulid}" or "list {section} {q}".
 *
 * @return array<string, array<string, string>>
 */
function adminFindOpens(int $site, User $user, string $q): array
{
    $out = [];
    foreach (adminFindGroups($site, $user, $q) as $key => $group) {
        foreach ($group->hits as $hit) {
            $path = (string) parse_url($hit->url, PHP_URL_PATH);
            parse_str((string) parse_url($hit->url, PHP_URL_QUERY), $query);
            $out[$key][$hit->title] = preg_match('#/content/([0-9A-Z]{26})/edit$#', $path, $m) === 1
                ? "editor {$m[1]}"
                : (str_ends_with($path, '/content') ? 'list '.($query['section'] ?? '').' '.($query['q'] ?? '') : $hit->url);
        }
    }

    return $out;
}

function adminFindMore(int $site, User $user, string $q, string $group, ?string $after): ?SearchGroup
{
    test()->actingAs($user);

    return app(Tenancy::class)->enter($site, fn (): ?SearchGroup => app(AdminSearch::class)->more(SearchQuery::from($q), $user, $group, $after));
}

/** Whether a walk's «Xem thêm» cursor is absent (nothing follows) or names one of $visible. */
function adminFindNextIsOneOf(?string $next, array $visible): bool
{
    return $next === null || in_array(SearchCursor::parse($next)?->ulid, $visible, true);
}

it('finds pages, posts, products, members, screens and settings, each in its group', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS, 'Quản trị');
    adminFindMember(1, ['entries.view'], 'Thu Khuôn Hà');
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $news = adminFindSections();
        adminFindEntry('Khuôn mẫu chính xác', 'published', $admin);
        adminFindEntry('Gia công khuôn mẫu', 'draft', $admin, $news);
        adminFindEntry('Giới thiệu công ty', 'published', $admin);
        adminFindProduct('Khuôn mẫu ép nhựa', 'AB-270E5');
    });

    $found = adminFindOverview(1, $admin, 'khuôn');
    expect($found)->toHaveKeys(['type:pages', 'type:tin-tuc', 'products', 'members'])
        ->and($found['type:pages'])->toBe(['Khuôn mẫu chính xác'])
        ->and($found['type:tin-tuc'])->toBe(['Gia công khuôn mẫu'])
        ->and($found['products'])->toBe(['Khuôn mẫu ép nhựa'])
        ->and($found['members'])->toBe(['Thu Khuôn Hà']);

    // a screen of the menu and a settings section, matched on their names (and a section's description)
    test()->actingAs($admin);
    $section = app(Tenancy::class)->enter(1, fn (): array => SettingsMenu::sections()[0]);
    expect(adminFindOverview(1, $admin, $section['label'])['settings'] ?? [])->toContain($section['label'])
        ->and(adminFindOverview(1, $admin, (string) __('admin.catalog'))['screens'] ?? [])->toContain(__('admin.catalog').' · '.__('admin.list'));
});

it('matches word starts in any order, accents and case aside, and the endings of a product code', function (string $q, array $pages, array $products): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        adminFindEntry('Khuôn Mẫu Chính Xác', 'draft', $admin);
        adminFindEntry('Mẫu nhà xưởng', 'draft', $admin);
        adminFindProduct('Vòng bi chịu nhiệt', 'AB-270E5');
    });

    $found = adminFindOverview(1, $admin, $q);
    expect($found['type:pages'] ?? [])->toEqualCanonicalizing($pages)
        ->and($found['products'] ?? [])->toBe($products);
})->with([
    'no accents' => ['khuon mau', ['Khuôn Mẫu Chính Xác'], []],
    'upper case, any order' => ['MẪU KHUÔN', ['Khuôn Mẫu Chính Xác'], []],
    'word starts' => ['kh ma', ['Khuôn Mẫu Chính Xác'], []],
    'one word, two items' => ['mau', ['Khuôn Mẫu Chính Xác', 'Mẫu nhà xưởng'], []],
    'a code ending' => ['270e', [], ['Vòng bi chịu nhiệt']],
    'a name' => ['vong bi', [], ['Vòng bi chịu nhiệt']],
    'a word inside, not a start' => ['huon', [], []],
]);

it('finds a post through its category name, without the words in its title', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $news = adminFindSections();
        $jobs = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $news->id, 'position' => 0]);
        $jobs->translations()->create(['locale' => 'vi', 'name' => 'Tuyển dụng', 'slug' => 'tuyen-dung']);
        adminFindEntry('Kỹ sư cơ khí', 'published', $admin, $jobs);
    });

    expect(adminFindOverview(1, $admin, 'tuyen dung')['type:tin-tuc'] ?? [])->toBe(['Kỹ sư cơ khí']);
});

it('finds every status but the Trash, for pages, posts and products', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        foreach (['draft', 'scheduled', 'pending', 'private', 'published', 'archived'] as $status) {
            adminFindEntry("Bơm {$status}", $status, $admin);
        }
        adminFindEntry('Bơm bỏ đi', 'published', $admin)->delete();
        adminFindProduct('Bơm nước', 'P-1', 'draft');
        adminFindProduct('Bơm dầu bỏ đi', 'P-2')->delete();
    });

    $groups = adminFindGroups(1, $admin, 'bom');
    $pages = adminFindMore(1, $admin, 'bom', 'type:pages', null);
    expect($groups['type:pages']->count)->toBe(6)
        ->and(array_map(fn (SearchHit $h): ?string => $h->status, $pages->hits))->toEqualCanonicalizing(['draft', 'scheduled', 'pending', 'private', 'published', 'archived'])
        ->and(array_map(fn (SearchHit $h): string => $h->title, $groups['products']->hits))->toBe(['Bơm nước']);
});

it('says of a live row what visitors can open: «Chưa đăng», or the other languages it is published in', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        SiteLocale::query()->updateOrCreate(['locale' => 'en'], ['is_default' => false, 'enabled' => true, 'is_public' => true]);
        adminFindEntry('Bơm một', 'published', $admin);
        adminFindEntry('Bơm hai', 'published', $admin)->translations()->update(['status' => 'draft']);
        SiteLocale::query()->updateOrCreate(['locale' => 'ja'], ['is_default' => false, 'enabled' => true, 'is_public' => false]);
        $closed = adminFindEntry('Bơm bốn', 'published', $admin);
        $closed->translations()->update(['status' => 'draft']);
        $closed->translations()->create(['locale' => 'ja', 'title' => 'ポンプ', 'slug' => 'ponpu', 'status' => 'published', 'body' => ['blocks' => []]]);
        $english = adminFindEntry('Bơm ba', 'published', $admin);
        $english->translations()->update(['status' => 'draft']);
        $english->translations()->create(['locale' => 'en', 'title' => 'Pump', 'slug' => 'pump', 'status' => 'published', 'body' => ['blocks' => []]]);
    });

    // each looked for by its own name: a group shows five rows, one for every language that matches
    $said = function (string $title) use ($admin): array {
        $hit = collect(adminFindGroups(1, $admin, $title)['type:pages']->hits)->firstOrFail(fn (SearchHit $hit): bool => $hit->title === $title);

        return [$hit->status, $hit->statusText];
    };
    expect($said('Bơm một'))->toBe(['published', null])
        ->and($said('Bơm hai'))->toBe(['draft', __('entries.status_not_public')])
        ->and($said('Bơm bốn'))->toBe(['draft', __('entries.status_not_public')])
        ->and($said('Bơm ba'))->toBe(['published', __('entries.status_published_langs', ['names' => LangName::short('en')])]);
});

it('shows what the list shows: the editor on a row it would open, the list searching for its title on any other', function (): void {
    $writer = adminFindMember(1, ['entries.view', 'entries.edit.own']);
    $viewer = adminFindMember(1, ['entries.view']);
    $other = adminFindMember(1, ['entries.view', 'entries.edit.any']);
    $editOnly = adminFindMember(1, ['entries.edit.own']);
    [$mine, $theirs] = app(Tenancy::class)->enter(1, function () use ($writer, $other): array {
        adminFindSections();

        return [adminFindEntry('Bảng giá của tôi', 'draft', $writer)->ulid, adminFindEntry('Bảng giá của người khác', 'draft', $other)->ulid];
    });
    $toList = static fn (string $title): string => 'list pages '.$title;

    expect(adminFindOpens(1, $writer, 'bang gia'))->toBe(['type:pages' => ['Bảng giá của người khác' => $toList('Bảng giá của người khác'), 'Bảng giá của tôi' => "editor {$mine}"]])
        ->and(adminFindOpens(1, $viewer, 'bang gia'))->toBe(['type:pages' => ['Bảng giá của người khác' => $toList('Bảng giá của người khác'), 'Bảng giá của tôi' => $toList('Bảng giá của tôi')]])
        ->and(adminFindOpens(1, $other, 'bang gia'))->toBe(['type:pages' => ['Bảng giá của người khác' => "editor {$theirs}", 'Bảng giá của tôi' => "editor {$mine}"]])
        // the menu shows no content to a member without entries.view: no group either
        ->and(adminFindOpens(1, $editOnly, 'bang gia'))->toBe([]);

    // the list the row opens shows it to the member who may edit only their own (no «Của tôi» over a search)
    $url = adminFindGroups(1, $writer, 'bang gia')['type:pages']->hits[0]->url;
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $rows = app(Tenancy::class)->enter(1, fn (): array => collect(Livewire::withQueryParams($query)->actingAs($writer->fresh())->test(EntriesIndex::class)
        ->assertOk()->viewData('rows')->items())->map(fn (array $row): string => (string) $row['entry']->translations->firstWhere('locale', 'vi')?->title)->all());
    expect($query)->toBe(['section' => 'pages', 'q' => 'Bảng giá của người khác'])
        ->and($rows)->toBe(['Bảng giá của người khác']);
});

it('opens the editor only on posts inside a limited member’s categories, and finds no more without the list', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    $listed = adminFindMember(1, ['entries.view', 'entries.edit.any']);
    $unlisted = adminFindMember(1, ['forms.view', 'entries.edit.any']);
    $ulids = app(Tenancy::class)->enter(1, function () use ($admin, $listed, $unlisted): array {
        $news = adminFindSections();
        $jobs = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'parent_id' => $news->id, 'position' => 0]);
        $jobs->translations()->create(['locale' => 'vi', 'name' => 'Tuyển dụng', 'slug' => 'tuyen-dung']);
        foreach ([$listed, $unlisted] as $member) {
            DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $member->id, 'taxonomy_id' => $jobs->id]);
        }

        return [
            'inside' => adminFindEntry('Máy tiện tuyển dụng', 'draft', $admin, $jobs)->ulid,
            'outside' => adminFindEntry('Máy tiện tin tức', 'draft', $admin, $news)->ulid,
            'page' => adminFindEntry('Máy tiện trang', 'draft', $admin)->ulid,
        ];
    });
    app(CategoryScopes::class)->forget();

    // with the list: every row, the editor only on the post inside the limits
    expect(adminFindOpens(1, $listed, 'may tien'))->toEqualCanonicalizing([
        'type:pages' => ['Máy tiện trang' => 'list pages Máy tiện trang'],
        'type:tin-tuc' => ['Máy tiện tuyển dụng' => "editor {$ulids['inside']}", 'Máy tiện tin tức' => 'list tin-tuc Máy tiện tin tức'],
    ]);

    // without the list (the sections ask forms.view here): only the post inside the limits, no page
    app(Tenancy::class)->enter(1, fn () => ContentSection::query()->update(['permission_prefix' => 'forms']));
    expect(adminFindOpens(1, $unlisted, 'may tien'))->toBe(['type:tin-tuc' => ['Máy tiện tuyển dụng' => "editor {$ulids['inside']}"]]);
});

it('finds for a member limited to some product categories only the products inside them', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    $limited = adminFindMember(1, ['catalog.view']);
    app(Tenancy::class)->enter(1, function () use ($limited): void {
        [$moulds, $jigs] = [adminFindProductCategory('Khuôn'), adminFindProductCategory('Đồ gá')];
        DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $limited->id, 'taxonomy_id' => $moulds->id]);
        adminFindProduct('Bàn kẹp khuôn', 'BK-1')->assignCategories([$moulds->id]);
        adminFindProduct('Bàn kẹp gá', 'BK-2')->assignCategories([$jigs->id]);
        adminFindProduct('Bàn kẹp lẻ', 'BK-3');
    });
    app(CategoryScopes::class)->forget();

    expect(adminFindOverview(1, $limited, 'ban kep')['products'] ?? [])->toBe(['Bàn kẹp khuôn'])
        ->and(adminFindOverview(1, $admin, 'ban kep')['products'] ?? [])->toHaveCount(3);
});

it('reads no title of a section the member may not view, nor hands its posts to another section', function (): void {
    $member = adminFindMember(1, ['entries.view', 'entries.edit.any']);
    $admin = adminFindMember(1, [...ADMIN_FIND_RIGHTS, 'forms.view']);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $news = adminFindSections();
        $projects = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $projects->translations()->create(['locale' => 'vi', 'name' => 'Dự án', 'slug' => 'du-an']);
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $projects->id, 'permission_prefix' => 'forms', 'sort_order' => 2]);
        // a post section that covers no category: it takes the posts no section's categories hold
        ContentSection::query()->create(['key' => 'bai-viet', 'label' => 'Bài viết', 'entry_type' => 'post', 'permission_prefix' => 'entries', 'sort_order' => 3]);
        adminFindEntry('Cầu trục dự án', 'draft', $admin, $projects);
        adminFindEntry('Cầu trục tin tức', 'draft', $admin, $news);
        adminFindEntry('Cầu trục chưa xếp', 'draft', $admin, null, 'post');
    });

    expect(adminFindOverview(1, $member, 'cau truc'))->toBe(['type:tin-tuc' => ['Cầu trục tin tức'], 'type:bai-viet' => ['Cầu trục chưa xếp']])
        ->and(adminFindOverview(1, $admin, 'cau truc'))->toBe(['type:tin-tuc' => ['Cầu trục tin tức'], 'type:du-an' => ['Cầu trục dự án'], 'type:bai-viet' => ['Cầu trục chưa xếp']]);
});

it('keeps the walk going on only from an item the member may see', function (): void {
    $member = adminFindMember(1, ['entries.view', 'entries.edit.any']);
    $limited = adminFindMember(1, ['catalog.view']);
    [[$match, $hidden], [$kept, $outside]] = app(Tenancy::class)->enter(1, function () use ($member, $limited): array {
        adminFindSections();
        $projects = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $projects->translations()->create(['locale' => 'vi', 'name' => 'Dự án', 'slug' => 'du-an']);
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $projects->id, 'permission_prefix' => 'forms', 'sort_order' => 2]);
        $moulds = adminFindProductCategory('Khuôn');
        DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $limited->id, 'taxonomy_id' => $moulds->id]);

        // one match each, its first word more common than the gather limit: the newest items are walked
        $entry = adminFindEntry('Phớt chặn dầu', 'draft', $member);
        DB::statement("insert into entry_search_words (site_id, locale, word, entry_id, weight)
            select 1, 'vi', 'pho' || lpad(g::text, 5, '0'), ?, 3 from generate_series(1, ?) as g", [$entry->id, SearchContext::GATHER + 1]);
        $product = adminFindProduct('Phớt chịu nhiệt', 'PH-1');
        $product->assignCategories([$moulds->id]);
        DB::statement("insert into product_search_words (site_id, word, product_id)
            select 1, 'pho' || lpad(g::text, 5, '0'), ? from generate_series(1, ?) as g", [$product->id, SearchContext::GATHER + 1]);

        // older than the match, as many as one walk examines: posts of a section the member may not
        // view, products outside the limits
        DB::statement("insert into entries (ulid, site_id, type, status, created_at, updated_at)
            select 'H' || lpad(g::text, 25, '0'), 1, 'post', 'draft', now(), now() - interval '1 day' - g * interval '1 second' from generate_series(1, ?) as g", [SearchContext::EXAMINE]);
        DB::statement("insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position, created_at, updated_at)
            select 1, e.id, ?, 0, now(), now() from entries e where e.site_id = 1 and e.ulid like 'H%'", [$projects->id]);
        DB::statement("insert into products (ulid, site_id, status, created_at, updated_at)
            select 'O' || lpad(g::text, 25, '0'), 1, 'draft', now(), now() - interval '1 day' - g * interval '1 second' from generate_series(1, ?) as g", [SearchContext::EXAMINE]);

        return [
            [$entry->ulid, DB::table('entries')->where('site_id', 1)->where('ulid', 'like', 'H%')->count()],
            [$product->ulid, DB::table('products')->where('site_id', 1)->where('ulid', 'like', 'O%')->count()],
        ];
    });
    app(CategoryScopes::class)->forget();

    $pages = adminFindGroups(1, $member, 'pho')['type:pages'];
    $products = adminFindGroups(1, $limited, 'pho')['products'];
    // the only item each member may see is the match: nothing follows, or it goes on from that match
    expect($pages->lower)->toBeTrue()
        ->and(array_map(fn (SearchHit $h): string => $h->title, $pages->hits))->toBe(['Phớt chặn dầu'])
        ->and($hidden)->toBe(SearchContext::EXAMINE)
        ->and(adminFindNextIsOneOf($pages->next, [$match]))->toBeTrue()
        ->and($products->lower)->toBeTrue()
        ->and(array_map(fn (SearchHit $h): string => $h->title, $products->hits))->toBe(['Phớt chịu nhiệt'])
        ->and($outside)->toBe(SearchContext::EXAMINE)
        ->and(adminFindNextIsOneOf($products->next, [$kept]))->toBeTrue();
});

it('goes on past the first items the member may see, from one of them, to the older matches', function (): void {
    $member = adminFindMember(1, ['entries.view', 'entries.edit.any']);
    [$match, $visible] = app(Tenancy::class)->enter(1, function () use ($member): array {
        $news = adminFindSections();
        $projects = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $projects->translations()->create(['locale' => 'vi', 'name' => 'Dự án', 'slug' => 'du-an']);
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $projects->id, 'permission_prefix' => 'forms', 'sort_order' => 2]);

        // the match, older than every other item, its first word more common than the gather limit
        $entry = adminFindEntry('Phớt chặn dầu', 'draft', $member, $news);
        DB::table('entries')->where('id', $entry->id)->update(['updated_at' => now()->subDays(3)]);
        DB::statement("insert into entry_search_words (site_id, locale, word, entry_id, weight)
            select 1, 'vi', 'pho' || lpad(g::text, 5, '0'), ?, 3 from generate_series(1, ?) as g", [$entry->id, SearchContext::GATHER + 1]);
        // newer than it, interleaved: more news posts than one walk examines, and as many of a section
        // the member may not view
        foreach ([['V', $news->id, 0, SearchContext::EXAMINE + 100], ['H', $projects->id, 1, SearchContext::EXAMINE]] as [$prefix, $category, $odd, $n]) {
            DB::statement("insert into entries (ulid, site_id, type, status, created_at, updated_at)
                select ? || lpad(g::text, 25, '0'), 1, 'post', 'draft', now(), now() - interval '1 day' - (2 * g + ?) * interval '1 second' from generate_series(1, ?) as g", [$prefix, $odd, $n]);
            DB::statement('insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position, created_at, updated_at)
                select 1, e.id, ?, 0, now(), now() from entries e where e.site_id = 1 and e.ulid like ?', [$category, $prefix.'%']);
        }

        return [$entry->ulid, DB::table('entries')->where('site_id', 1)->where('ulid', 'like', 'V%')->pluck('ulid')->all()];
    });

    // the first page examines the newest news posts the member may see, none of them a match
    $first = adminFindMore(1, $member, 'pho', 'type:tin-tuc', null);
    expect($first?->hits)->toBe([])
        ->and($first?->lower)->toBeTrue()
        ->and($first?->next)->not->toBeNull()
        ->and(adminFindNextIsOneOf($first?->next, $visible))->toBeTrue();

    // the next page goes on from there and reaches the match
    $second = adminFindMore(1, $member, 'pho', 'type:tin-tuc', $first?->next);
    expect(array_map(fn (SearchHit $h): string => $h->title, $second?->hits ?? []))->toBe(['Phớt chặn dầu'])
        ->and(adminFindNextIsOneOf($second?->next, [...$visible, $match]))->toBeTrue();
});

it('reads at most SCAN items a page for a member who may see few of them, and goes on only from one they may see', function (): void {
    $member = adminFindMember(1, ['entries.view', 'entries.edit.any']);
    [$newest, $hidden] = app(Tenancy::class)->enter(1, function () use ($member): array {
        $news = adminFindSections();
        $projects = Taxonomy::query()->create(['vocabulary' => 'post_cat', 'position' => 0]);
        $projects->translations()->create(['locale' => 'vi', 'name' => 'Dự án', 'slug' => 'du-an']);
        ContentSection::query()->create(['key' => 'du-an', 'label' => 'Dự án', 'entry_type' => 'post', 'taxonomy_id' => $projects->id, 'permission_prefix' => 'forms', 'sort_order' => 2]);

        // a match the member may see, the newest item; another one older than SCAN items they may not see
        $entry = adminFindEntry('Phớt chặn dầu', 'draft', $member, $news);
        DB::statement("insert into entry_search_words (site_id, locale, word, entry_id, weight)
            select 1, 'vi', 'pho' || lpad(g::text, 5, '0'), ?, 3 from generate_series(1, ?) as g", [$entry->id, SearchContext::GATHER + 1]);
        $old = adminFindEntry('Phớt chịu nhiệt', 'draft', $member, $news);
        DB::table('entries')->where('id', $old->id)->update(['updated_at' => now()->subDays(3)]);
        DB::statement("insert into entries (ulid, site_id, type, status, created_at, updated_at)
            select 'H' || lpad(g::text, 25, '0'), 1, 'post', 'draft', now(), now() - interval '1 day' - g * interval '1 second' from generate_series(1, ?) as g", [SearchContext::SCAN]);
        DB::statement("insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position, created_at, updated_at)
            select 1, e.id, ?, 0, now(), now() from entries e where e.site_id = 1 and e.ulid like 'H%'", [$projects->id]);

        return [$entry->ulid, DB::table('entries')->where('site_id', 1)->where('ulid', 'like', 'H%')->count()];
    });

    // the window is full after the newest match: the walk goes on from it, never from a hidden item
    $first = adminFindMore(1, $member, 'pho', 'type:tin-tuc', null);
    expect($hidden)->toBe(SearchContext::SCAN)
        ->and(array_map(fn (SearchHit $h): string => $h->title, $first?->hits ?? []))->toBe(['Phớt chặn dầu'])
        ->and(SearchCursor::parse($first?->next)?->ulid)->toBe($newest);

    // the next window holds only items the member may not see: it stops there (the older match is past
    // what one page reads; the count already says "at least")
    $second = adminFindMore(1, $member, 'pho', 'type:tin-tuc', $first?->next);
    expect($second?->hits)->toBe([])
        ->and($second?->next)->toBeNull();
});

it('walks only the member’s own items when they see no list and edit only their own', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    // the sections ask forms.view: the member sees them without the list (entries.view)
    $writer = adminFindMember(1, ['forms.view', 'entries.edit.own']);
    $own = app(Tenancy::class)->enter(1, function () use ($admin, $writer): string {
        $news = adminFindSections();
        ContentSection::query()->update(['permission_prefix' => 'forms']);
        // the member's match, older than as many posts of another member as one walk examines
        $entry = adminFindEntry('Phớt chặn dầu', 'draft', $writer, $news);
        DB::table('entries')->where('id', $entry->id)->update(['updated_at' => now()->subDays(3)]);
        DB::statement("insert into entry_search_words (site_id, locale, word, entry_id, weight)
            select 1, 'vi', 'pho' || lpad(g::text, 5, '0'), ?, 3 from generate_series(1, ?) as g", [$entry->id, SearchContext::GATHER + 1]);
        DB::statement("insert into entries (ulid, site_id, type, status, author_id, created_at, updated_at)
            select 'A' || lpad(g::text, 25, '0'), 1, 'post', 'draft', ?, now(), now() - interval '1 day' - g * interval '1 second' from generate_series(1, ?) as g", [$admin->id, SearchContext::EXAMINE]);
        DB::statement("insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position, created_at, updated_at)
            select 1, e.id, ?, 0, now(), now() from entries e where e.site_id = 1 and e.ulid like 'A%'", [$news->id]);

        return $entry->ulid;
    });

    $groups = adminFindGroups(1, $writer, 'pho');
    expect($groups)->toHaveKey('type:tin-tuc')
        ->and(array_map(fn (SearchHit $h): string => $h->title, $groups['type:tin-tuc']->hits))->toBe(['Phớt chặn dầu'])
        ->and(adminFindNextIsOneOf($groups['type:tin-tuc']->next, [$own]))->toBeTrue();
});

it('leaves out a group without its right, and without its module on the site', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS, 'Quản trị viên');
    $plain = adminFindMember(1, ['entries.view', 'entries.edit.any'], 'Trần Quản Lý');
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        adminFindEntry('Quản lý chất lượng', 'draft', $admin);
        adminFindProduct('Quản lý kho', 'QL-1');
    });

    $all = adminFindOverview(1, $admin, 'quan');
    expect($all)->toHaveKeys(['type:pages', 'products', 'members']);

    // no catalog.view, no users.manage, no settings.manage: those groups are gone, and no email anywhere
    $found = adminFindGroups(1, $plain, 'quan');
    expect(array_keys($found))->not->toContain('products', 'members', 'settings')
        ->and(json_encode(array_map(static fn (SearchGroup $g): array => $g->toArray(), $found)))->not->toContain('@');
    $settings = adminFindGroups(1, $plain, (string) __('admin.gs.title'));
    expect(array_keys($settings))->not->toContain('settings');

    // the site no longer carries the catalog and the members modules: no group, whatever the rights
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->whereIn('module_key', ['catalog', 'users'])->delete();
    $this->app->forgetInstance(Entitlement::class);
    expect(array_keys(adminFindOverview(1, $admin, 'quan')))->toBe(['type:pages']);
});

it('shows a site’s own members only to who may manage them there, as the members screen judges it', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS, 'Quản trị');
    adminFindMember(1, ['entries.view'], 'Khuôn Site Một');
    adminFindMember(2, ['entries.view'], 'Khuôn Site Hai');
    // a platform super_admin who is only an editor on site 1 manages nobody there (MembershipLock)
    $staff = adminFindMember(1, ['entries.view', 'entries.edit.any'], 'Nhân viên hỗ trợ');
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    $members = adminFindGroups(1, $admin, 'khuon site')['members'];
    parse_str((string) parse_url($members->hits[0]->url, PHP_URL_QUERY), $query);
    expect(array_map(fn (SearchHit $h): string => $h->title, $members->hits))->toBe(['Khuôn Site Một'])
        // the members screen searching for the name: no email in an address (access logs)
        ->and($query)->toBe(['q' => 'Khuôn Site Một'])
        ->and($members->hits[0]->url)->not->toContain('@')->not->toContain('%40')
        ->and(adminFindGroups(1, $staff->fresh() ?? $staff, 'khuon site'))->not->toHaveKey('members');
});

it('never returns another site’s rows, and nothing without a site', function (): void {
    $a = adminFindMember(1, ADMIN_FIND_RIGHTS);
    $b = adminFindMember(2, ADMIN_FIND_RIGHTS);
    $ulids = [];
    foreach ([1 => $a, 2 => $b] as $site => $user) {
        $ulids[$site] = app(Tenancy::class)->enter($site, function () use ($user, $site): array {
            adminFindSections();

            return [adminFindEntry("Máy phay site {$site}", 'draft', $user)->ulid, adminFindProduct("Máy phay sp {$site}", "MP-{$site}")->ulid];
        });
    }

    $groups = adminFindGroups(1, $a, 'may phay');
    $json = json_encode(array_map(static fn (SearchGroup $g): array => $g->toArray(), $groups));
    expect($json)->toContain($ulids[1][0], $ulids[1][1])
        ->not->toContain($ulids[2][0])->not->toContain($ulids[2][1])->not->toContain('site 2')->not->toContain('sp 2');

    // no site context: nothing at all (fail closed), never another site's rows
    expect(app(AdminSearch::class)->overview(SearchQuery::from('may phay'), $a))->toBe([]);
});

it('counts up to the cap and says when it stopped there', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        foreach (range(1, AdminSearch::CAP + 3) as $i) {
            adminFindEntry("Ống thép {$i}", 'draft', $admin);
        }
        foreach (range(1, 3) as $i) {
            adminFindProduct("Ống nhựa {$i}", "ON-{$i}");
        }
    });

    $groups = adminFindGroups(1, $admin, 'ong');
    expect($groups['type:pages']->count)->toBe(AdminSearch::CAP)
        ->and($groups['type:pages']->capped)->toBeTrue()
        ->and($groups['type:pages']->hits)->toHaveCount(AdminSearch::PAGE_ROWS)
        ->and($groups['type:pages']->lower)->toBeFalse()
        ->and($groups['products']->count)->toBe(3)
        ->and($groups['products']->capped)->toBeFalse()
        ->and($groups['products']->next)->toBeNull();
});

it('goes on after the last row shown, with no gap and no repeat while rows are added and edited', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    $entries = app(Tenancy::class)->enter(1, function () use ($admin): array {
        adminFindSections();
        $out = [];
        foreach (range(1, 12) as $i) {
            $entry = adminFindEntry("Van công nghiệp {$i}", 'draft', $admin);
            DB::table('entries')->where('id', $entry->id)->update(['updated_at' => now()->subMinutes(100 - $i)]);
            $out[] = $entry;
        }

        return $out;
    });

    $first = adminFindGroups(1, $admin, 'van')['type:pages'];
    expect($first->hits)->toHaveCount(5)->and($first->next)->not->toBeNull();

    // meanwhile: a new match (newest of all) and a row already shown edited again
    app(Tenancy::class)->enter(1, function () use ($admin, $entries): void {
        adminFindEntry('Van mới thêm', 'draft', $admin);
        DB::table('entries')->where('id', $entries[11]->id)->update(['updated_at' => now()]);
    });

    $second = adminFindMore(1, $admin, 'van', 'type:pages', $first->next);
    $titles = [...array_map(fn (SearchHit $h): string => $h->title, $first->hits), ...array_map(fn (SearchHit $h): string => $h->title, $second->hits)];
    expect($second->hits)->toHaveCount(7)
        ->and($titles)->toHaveCount(12)
        ->and(array_unique($titles))->toHaveCount(12)
        ->and($titles)->toEqualCanonicalizing(array_map(fn (int $i): string => "Van công nghiệp {$i}", range(1, 12)))
        ->and($second->next)->toBeNull();

    // a cursor naming another site's item, or a forged one, continues nothing
    $foreign = app(Tenancy::class)->enter(2, function () use ($admin): string {
        adminFindSections();

        return adminFindEntry('Van site B', 'draft', $admin)->ulid;
    });
    $forged = preg_replace('/[0-9A-Za-z]{26}$/', $foreign, (string) $first->next);
    expect(adminFindMore(1, $admin, 'van', 'type:pages', $forged)->hits)->toBe([])
        ->and(adminFindMore(1, $admin, 'van', 'type:pages', '1.2.3')->hits)->toBe([])
        ->and(adminFindMore(1, $admin, 'van', 'type:nope', null))->toBeNull();
});

it('walks the newest items when even the rarest word is too common, and says the count is a floor', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        adminFindSections();
        $entry = adminFindEntry('Phớt chặn dầu', 'draft', $admin);
        // more word rows starting with "pho" than the gather limit (one item, many words)
        DB::statement("insert into entry_search_words (site_id, locale, word, entry_id, weight)
            select 1, 'vi', 'pho' || lpad(g::text, 5, '0'), ?, 3 from generate_series(1, ?) as g", [$entry->id, SearchContext::GATHER + 1]);
    });

    $groups = adminFindGroups(1, $admin, 'pho');
    expect($groups['type:pages']->lower)->toBeTrue()
        ->and(array_map(fn (SearchHit $h): string => $h->title, $groups['type:pages']->hits))->toBe(['Phớt chặn dầu']);
});

it('counts the word rows of each needle in the order of their key, up to one past the gather limit', function (): void {
    $member = adminFindMember(1, ['catalog.view']);
    // on website 1 a word with 20 rows more than the limit and one of 40 rows; website 2 has more of both
    foreach ([1 => [SearchContext::GATHER + 20, 40], 2 => [SearchContext::GATHER + 50, 90]] as $site => [$common, $rare]) {
        app(Tenancy::class)->enter($site, function () use ($site, $common, $rare): void {
            $product = adminFindProduct('Hàng mẫu');
            DB::statement("insert into product_search_words (site_id, word, product_id)
                select ?, 'pho' || lpad(g::text, 5, '0'), ? from generate_series(1, ?) as g", [$site, $product->id, $common]);
            DB::statement("insert into product_search_words (site_id, word, product_id)
                select ?, 'zoang' || lpad(g::text, 5, '0'), ? from generate_series(1, ?) as g", [$site, $product->id, $rare]);
        });
    }
    $sent = [];
    DB::listen(function (QueryExecuted $query) use (&$sent): void {
        $sent[] = $query->sql;
    });

    $plan = app(Tenancy::class)->enter(1, fn (): array => (new SearchContext(SearchQuery::from('pho zoang'), $member, 1, ['vi'], 'vi'))->plan());

    $counted = array_values(array_filter($sent, fn (string $sql): bool => str_contains($sql, 'from product_search_words')));
    expect($counted)->toHaveCount(1)
        // a limit without an order lets the planner read the whole table when a website has far more matches
        ->and(substr_count($counted[0], 'from product_search_words where'))->toBe(2)
        ->and(preg_match_all('/from product_search_words where [^()]* order by word limit \? *\)/', $counted[0]))->toBe(2)
        // the longest needle first, each stopped one past the limit
        ->and($plan['products'])->toBe([40, SearchContext::GATHER + 1]);
});

it('reads at most 100 characters and 8 words of what was typed', function (): void {
    $q = SearchQuery::from('  '.str_repeat('alpha beta gamma delta epsilon zeta eta theta iota kappa ', 4).'  ');
    expect(mb_strlen($q->text))->toBeLessThanOrEqual(SearchQuery::MAX_LENGTH)
        ->and($q->needles)->toHaveCount(SearchQuery::MAX_WORDS)
        ->and(SearchQuery::from('a')->searchable())->toBeFalse()
        ->and(SearchQuery::from("\xff\xfe")->searchable())->toBeFalse()
        ->and(SearchQuery::from('khuôn khu')->needles)->toBe(['khuon']);
});

it('answers the quick results as JSON with ulid addresses and no numeric id', function (): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $news = adminFindSections();
        adminFindEntry('Dao phay hợp kim', 'draft', $admin);
        adminFindEntry('Dao phay ngón', 'draft', $admin, $news);
        adminFindProduct('Dao phay ren', 'DP-1');
    });

    $json = $this->actingAs($admin)->getJson('http://a.test/admin/search/quick?q='.urlencode('  dao phay  '))->assertOk()->json();
    $raw = json_encode($json);
    expect($json['q'])->toBe('dao phay')
        ->and(array_column($json['groups'], 'key'))->toBe(['type:pages', 'type:tin-tuc', 'products'])
        ->and($raw)->not->toContain('"id"')->not->toContain('"count"')
        ->and($raw)->not->toMatch('#/\d+/edit#');
    foreach ($json['groups'] as $group) {
        foreach ($group['hits'] as $hit) {
            expect($hit['url'])->toMatch('#/(content|catalog)/[0-9A-Z]{26}/edit$#');
        }
    }
});

it('keeps guests out of the quick results', function (): void {
    // the admin sends every guest to its sign-in page, a fetch() included
    $this->getJson('http://a.test/admin/search/quick?q=dao')->assertRedirect(route('admin.login'));
    $this->get('http://a.test/admin/search/quick?q=dao')->assertRedirect(route('admin.login'));
});

it('refuses a query longer than 100 characters once its spaces are squeezed', function (): void {
    $member = adminFindMember(1, ['entries.view']);
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q='.str_repeat('a', SearchQuery::MAX_LENGTH + 1))
        ->assertUnprocessable()->assertJsonValidationErrors('q');
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q='.str_repeat('a', SearchQuery::MAX_LENGTH))->assertOk();
    // the length is judged on the text as it is read: spaces squeezed, padding trimmed
    $padded = '  '.str_repeat('a', 50).str_repeat(' ', 60).str_repeat('b', 49).'  ';
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q='.rawurlencode($padded))
        ->assertOk()->assertJsonPath('q', str_repeat('a', 50).' '.str_repeat('b', 49));
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q[]=a')->assertUnprocessable();
});

it('answers 429 past 60 quick searches a minute for one member', function (): void {
    expect(QuickSearchController::PER_MINUTE)->toBe(60);
    $member = adminFindMember(1, ['entries.view']);
    $other = adminFindMember(1, ['entries.view']);
    for ($i = 1; $i <= QuickSearchController::PER_MINUTE; $i++) {
        $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q=')->assertOk();
    }
    $this->actingAs($member)->getJson('http://a.test/admin/search/quick?q=')->assertStatus(429);
    $this->actingAs($other)->getJson('http://a.test/admin/search/quick?q=')->assertOk();
});

it('answers the quick results on a flat query budget when the content fills the drop-down, whatever the number of matches', function (int $per): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    foreach (range(1, $per) as $i) {
        adminFindMember(1, ['entries.view'], "Lò hơi thành viên {$i}");
    }
    app(Tenancy::class)->enter(1, function () use ($admin, $per): void {
        $news = adminFindSections();
        foreach (range(1, $per) as $i) {
            adminFindEntry("Lò hơi trang {$i}", 'draft', $admin);
            adminFindEntry("Lò hơi bài {$i}", 'draft', $admin, $news);
            adminFindProduct("Lò hơi sản phẩm {$i}", "LH-{$i}");
        }
    });
    // warm the shared caches (permissions, the address limit) as a second search would find them
    $this->actingAs($admin)->getJson('http://a.test/admin/search/quick?q=lo+hoi')->assertOk();

    $count = countQueries(fn () => $this->actingAs($admin)->getJson('http://a.test/admin/search/quick?q=lo+hoi')->assertOk()
        ->assertJsonPath('groups.0.key', 'type:pages'));

    // measured 9 for 3 and for 30 matches of each kind: the request's tenant stack (its transaction, the
    // dev/CI tenancy check, the site), the member's roles, the menu's sections and the search's, the
    // plan, one statement for every content group, one for the products; the drop-down is full by then,
    // so the members and the settings are not read
    expect($count)->toBeLessThanOrEqual(9);
})->with([3, 30]);

it('answers the quick results on a flat query budget when the members are read too, whatever the number of matches', function (int $per): void {
    $admin = adminFindMember(1, ADMIN_FIND_RIGHTS);
    foreach (range(1, $per) as $i) {
        adminFindMember(1, ['entries.view'], "Lò hơi thành viên {$i}");
    }
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $news = adminFindSections();
        // one page, one post, one product: the drop-down has room left for the members
        adminFindEntry('Lò hơi trang', 'draft', $admin);
        adminFindEntry('Lò hơi bài', 'draft', $admin, $news);
        adminFindProduct('Lò hơi sản phẩm', 'LH-1');
    });
    // warm the shared caches (permissions, the address limit) as a second search would find them
    $this->actingAs($admin)->getJson('http://a.test/admin/search/quick?q=lo+hoi')->assertOk();

    $count = countQueries(fn () => $this->actingAs($admin)->getJson('http://a.test/admin/search/quick?q=lo+hoi')->assertOk()
        ->assertJsonPath('groups.*.key', ['type:pages', 'type:tin-tuc', 'products', 'members']));

    // measured 10 for 3 and for 30 matching members: the 9 of a full drop-down (above) and one for the
    // members' rows (their roles are not read: a row shows the name and email only); every source runs
    expect($count)->toBeLessThanOrEqual(10);
})->with([3, 30]);

it('searches the tenant tables through their word tables only, never a pattern scan', function (): void {
    foreach (glob(app_path('Modules/Admin/Support/Search/*.php')) ?: [] as $file) {
        // the code without its comments: SQL lives in the strings
        $code = '';
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
        }
        expect(preg_match('/\b(i?like|similarity|word_similarity)\b|\s~\*?\s|\s%\s/i', $code))->toBe(0, basename($file));
    }
});
