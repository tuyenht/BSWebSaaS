<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\EdgeCache\PurgePlanEdgeCache;
use App\Modules\Storefront\EdgeCache\PurgeSiteEdgeCache;
use App\Modules\Storefront\Search\SearchPage;
use App\Modules\Storefront\Search\SearchText;
use App\Modules\Storefront\Search\SiteSearch;
use App\Modules\Storefront\Support\Breadcrumbs;
use App\Modules\Storefront\Support\DrawerProducts;
use App\Modules\Storefront\Support\ListPage;
use App\Modules\Storefront\Support\PostDetail;
use App\Modules\Storefront\Support\ProductDetail;
use App\Modules\Storefront\Support\SitemapRoutes;
use App\Modules\Storefront\Support\SlotContext;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

/*
 * What a website's plan does not give is hidden on the website while config('tenancy.writes_by_plan') is on:
 * the posts and categories of a closed section (PlanWrites::SECTIONS), the products and their categories. Kept
 * as stored, shown again when the plan gives the part back, and never hidden by another website's plan.
 *
 * Every item that may be hidden carries the mark «kinzz» in its name, its address and its code, so one
 * question judges a whole page: is the mark anywhere in it.
 */

const PHW_MARK = 'kinzz';

const PHW_ALL = ['module.catalog' => true, 'site.pages_max' => 100, 'sections.news' => true, 'sections.services' => true, 'sections.projects' => true, 'sections.jobs' => true, 'sections.documents' => true];

/** Without news and without jobs. */
const PHW_NO_NEWS = ['sections.news' => false, 'sections.jobs' => false] + PHW_ALL;

const PHW_NO_PRODUCTS = ['module.catalog' => false] + PHW_ALL;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
    config(['tenancy.writes_by_plan' => true]);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
});

/** What Octane does between two requests: the scoped instances and the controllers are let go. */
function phwFresh(): void
{
    app()->forgetScopedInstances();
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $route->flushController();
    }
}

/** @return mixed what $run answers inside website $site, as one new request reads its plan */
function phwIn(Closure $run, int $site = 1): mixed
{
    app()->forgetScopedInstances();

    return app(Tenancy::class)->enter($site, $run);
}

/** Website $site on a new plan of its own granting $grants. @param  array<string, bool|int>  $grants */
function phwPlan(array $grants, int $site = 1): int
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'phw-'.uniqid(), 'name' => 'Gói '.$site, 'is_active' => true, 'is_free' => false, 'sort_order' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ($grants as $key => $value) {
        $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => $key, 'value' => json_encode($value)]);
    }
    $admin->table('sites')->where('id', $site)->update(['plan_id' => $plan]);

    return $plan;
}

function phwCategory(string $name, string $slug, string $vocabulary = 'post_cat', ?Taxonomy $parent = null, ?string $list = null, ?string $section = null): Taxonomy
{
    $category = Taxonomy::query()->create(['vocabulary' => $vocabulary, 'parent_id' => $parent?->id, 'position' => 0, 'list_template' => $list]);
    foreach (['vi' => $slug, 'en' => $slug.'-en'] as $locale => $own) {
        $category->translations()->create(['locale' => $locale, 'name' => $name, 'slug' => $own]);
        SiteRoute::query()->create(['locale' => $locale, 'path' => '/'.$own, 'taxonomy_id' => $category->id]);
    }
    app(TaxonomyPaths::class)->refreshBranch($category->id);
    if ($section !== null) {
        ContentSection::query()->create(['key' => $section, 'label' => $name, 'entry_type' => 'post', 'taxonomy_id' => $category->id, 'permission_prefix' => 'entries', 'sort_order' => 1]);
    }

    return $category->refresh();
}

/** @param  list<Taxonomy>  $categories  the main one first */
function phwPost(string $title, string $slug, array $categories = [], string $type = 'post', array $blocks = []): Entry
{
    $entry = Entry::query()->create(['type' => $type, 'status' => 'published', 'published_at' => now()->subHour(), 'meta' => []]);
    foreach (['vi' => $slug, 'en' => $slug.'-en'] as $locale => $own) {
        $entry->translations()->create(['locale' => $locale, 'title' => $title, 'slug' => $own, 'status' => 'published', 'body' => ['blocks' => $blocks]]);
        SiteRoute::query()->create(['locale' => $locale, 'path' => '/'.$own, 'entry_id' => $entry->id]);
    }
    if ($categories !== []) {
        $entry->assignCategories(array_map(static fn (Taxonomy $category): int => $category->id, $categories));
    }

    return $entry->fresh();
}

function phwProduct(string $name, string $slug, Taxonomy $category): Product
{
    $product = Product::query()->create(['status' => 'published', 'sku' => strtoupper(PHW_MARK).'-'.$slug, 'published_at' => now()->subHour()]);
    foreach (['vi' => $slug, 'en' => $slug.'-en'] as $locale => $own) {
        $product->translations()->create(['locale' => $locale, 'name' => $name, 'slug' => $own]);
        SiteRoute::query()->create(['locale' => $locale, 'path' => '/'.$own, 'product_id' => $product->id]);
    }
    $product->assignCategories([$category->id]);

    return $product->fresh();
}

function phwMenuItem(Menu $menu, string $type, int $id): void
{
    MenuItem::query()->create(['menu_id' => $menu->id, 'link_type' => $type, 'routable_type' => $type, 'routable_id' => $id, 'position' => $id]);
}

/** A tag every post of $posts carries. @param  list<Entry>  $posts */
function phwTag(string $name, string $slug, array $posts): Taxonomy
{
    $tag = Taxonomy::query()->create(['vocabulary' => Taxonomy::TAG, 'position' => 0]);
    $tag->translations()->create(['locale' => 'vi', 'name' => $name, 'slug' => $slug]);
    SiteRoute::query()->create(['locale' => 'vi', 'path' => '/the/'.$slug, 'taxonomy_id' => $tag->id]);
    foreach ($posts as $post) {
        DB::table('entry_taxonomies')->insert(['site_id' => $post->site_id, 'entry_id' => $post->id, 'taxonomy_id' => $tag->id, 'position' => Entry::FACET_POSITION_BASE, 'created_at' => now(), 'updated_at' => now()]);
    }

    return $tag;
}

/**
 * Website $site with everything a plan may take away, marked, beside what always stays. Only what $part names
 * ('news' or 'products') carries the mark; the other part is there too, unmarked.
 *
 * @return array<string, mixed>
 */
function phwSite(string $part, int $site = 1): array
{
    return phwIn(function () use ($part): array {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);
        SiteModule::query()->create(['module_key' => 'catalog', 'enabled' => true]);
        $n = $part === 'news' ? PHW_MARK : 'thuong';
        $p = $part === 'products' ? PHW_MARK : 'thuong';

        $news = phwCategory("Tin {$n}", "tin-{$n}", list: 'grid-news', section: 'posts');
        $newsChild = phwCategory("Tin con {$n}", "tin-con-{$n}", parent: $news);
        // a section nested in the closed one, and a closed one nested in an open one
        $inner = phwCategory('Dự án mở', 'du-an-mo', parent: $news, list: 'grid-news', section: 'projects');
        $services = phwCategory('Dịch vụ mở', 'dich-vu-mo', list: 'grid-news', section: 'services');
        $jobs = phwCategory("Việc làm {$n}", "viec-lam-{$n}", parent: $services, section: 'jobs');
        $hand = phwCategory('Sự kiện', 'su-kien', section: 'su-kien-rieng');

        $first = phwPost("Bài gamma {$n} một", "bai-mot-{$n}", [$news, $services]);   // filed under an open one too
        $second = phwPost("Bài gamma {$n} hai", "bai-hai-{$n}", [$newsChild]);
        $job = phwPost("Tuyển gamma {$n}", "tuyen-{$n}", [$jobs]);
        $open = phwPost('Bài gamma mở', 'bai-mo', [$services, $newsChild]);   // also filed under a closed one: its own section decides
        $openInner = phwPost('Dự án gamma mở', 'du-an-gamma', [$inner]);
        $loose = phwPost('Bài gamma không mục', 'bai-khong-muc');
        $made = phwPost('Sự kiện gamma', 'su-kien-gamma', [$hand]);

        $catalog = phwCategory("Hàng {$p}", "hang-{$p}", 'product_cat', section: 'products');
        $group = phwCategory("Nhóm {$p}", "nhom-{$p}", 'product_cat', $catalog, 'grid-news');
        $product = phwProduct("Đồ gá gamma {$p} một", "do-ga-mot-{$p}", $group);
        $other = phwProduct("Đồ gá gamma {$p} hai", "do-ga-hai-{$p}", $group);
        if ($part === 'news') {
            DB::table('products')->update(['sku' => null]);
        }

        phwTag('Nhãn '.$n, 'nhan-'.$n, [$first, $second]);
        phwTag('Nhãn chung', 'nhan-chung', [$first, $second, $open]);

        $page = phwPost('Trang khối', 'trang-khoi', type: 'page', blocks: [
            ['type' => 'entry_grid', 'props' => ['heading' => 'Khối một', 'taxonomy_key' => $news->ulid, 'variant' => 'news-cards', 'tabs' => 'auto']],
            ['type' => 'entry_grid', 'props' => ['heading' => 'Khối hai', 'taxonomy_key' => $services->ulid, 'variant' => 'job', 'tabs' => 'filter', 'count_label' => '{n} việc']],
            ['type' => 'entry_grid', 'props' => ['heading' => 'Khối ba', 'taxonomy_key' => $newsChild->ulid, 'variant' => 'list']],
            ['type' => 'latest_posts', 'props' => ['heading' => 'Khối bốn', 'limit' => 20]],
            ['type' => 'product_grid', 'props' => ['heading' => 'Khối năm', 'limit' => 6]],
            ['type' => 'product_grid', 'props' => ['heading' => 'Khối sáu', 'source' => 'picked', 'product_keys' => [$product->ulid]]],
        ]);
        $plain = phwPost('Trang thường', 'trang-thuong', type: 'page');

        return compact('news', 'newsChild', 'inner', 'services', 'jobs', 'first', 'second', 'job', 'open', 'openInner', 'loose', 'made', 'catalog', 'group', 'product', 'other', 'page', 'plain');
    }, $site);
}

/** A menu naming one item of each kind, without words of its own. @param  array<string, mixed>  $at */
function phwMenu(array $at, int $site = 1): void
{
    phwIn(function () use ($at): void {
        $menu = Menu::query()->create(['handle' => 'main-vi', 'name' => 'Menu chính']);
        foreach (['news', 'newsChild', 'inner', 'catalog', 'group'] as $name) {
            phwMenuItem($menu, 'taxonomy', $at[$name]->id);
        }
        foreach (['first', 'open', 'loose', 'plain'] as $name) {
            phwMenuItem($menu, 'entry', $at[$name]->id);
        }
        phwMenuItem($menu, 'product', $at['product']->id);
        MenuAssignment::query()->create(['region_key' => 'primary', 'locale' => 'vi', 'menu_id' => $menu->id]);
    }, $site);
}

/** A page as a new visitor opens it, whatever it answers. */
function phwGet(string $path, string $host = 'a.test'): string
{
    phwFresh();

    return phwText(test()->get('http://'.$host.$path)->getContent());
}

function phwText(mixed $value): string
{
    return is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function phwStatus(string $path, string $host = 'a.test'): int
{
    phwFresh();

    return test()->get('http://'.$host.$path)->getStatusCode();
}

/** What a service answers, as text. */
function phwAsk(Closure $run, int $site = 1): string
{
    return phwText(phwIn($run, $site));
}

/*
 * Every public road: which part it shows, and what a visitor (or a search engine) reads there.
 */
dataset('roads', [
    'the page of blocks: grids of a category, newest posts' => ['news', fn (array $at): string => phwGet('/trang-khoi')],
    'an open list: posts, chips, chosen by the main category' => ['news', fn (array $at): string => phwGet('/dich-vu-mo')],
    'a tag that open posts carry too' => ['news', fn (array $at): string => phwGet('/the/nhan-chung')],
    'the breadcrumb of a section nested in the closed one' => ['news', fn (array $at): string => phwGet('/du-an-gamma')],
    'the list of a section nested in the closed one' => ['news', fn (array $at): string => phwGet('/du-an-mo')],
    'the menu' => ['news', function (array $at): string {
        phwMenu($at);

        return phwGet('/trang-thuong');
    }],
    'the search page' => ['news', fn (array $at): string => phwGet('/tim-kiem?q=gamma')],
    'the search page, one group' => ['news', fn (array $at): string => phwGet('/tim-kiem?q=gamma&nhom=tin-kinzz')],
    'the suggestions: titles' => ['news', fn (array $at): string => phwGet('/tim-kiem/goi-y?q=gamma')],
    'the suggestions: categories' => ['news', fn (array $at): string => phwText(json_decode(phwGet('/tim-kiem/goi-y?q=tin'), true)['items'] ?? null)],
    'the sitemap' => ['news', fn (array $at): string => phwGet('/sitemap.xml')],
    'the sitemap in files' => ['news', function (array $at): string {
        config(['cms.sitemap.max_urls' => 5]);
        $all = '';
        for ($n = 1; $n <= 12; $n++) {
            $all .= phwGet("/sitemap-{$n}.xml");
        }

        return $all;
    }],
    'the addresses told to search engines' => ['news', fn (array $at): string => phwAsk(fn (): array => app(SitemapRoutes::class)->changed(null, null, 500))],
    'the lists beside a post' => ['news', fn (array $at): string => phwAsk(fn (): array => app(PostDetail::class)->siblings(phwPost('Bài mới', 'bai-moi', [$at['news']]), $at['news'], 'vi', true, true)
        + app(PostDetail::class)->siblings($at['second'], $at['news'], 'vi', true, true))],
    'the category lists of the slots' => ['news', fn (array $at): string => phwAsk(fn (): array => app(SlotContext::class)->context(
        ['x' => [['type' => 'category_list', 'props' => ['source' => 'categories', 'counts' => 'show']], ['type' => 'category_list', 'props' => ['source' => 'posts']]]], $at['news'], 'vi', null))],
    'the chips of a list' => ['news', fn (array $at): string => phwAsk(fn (): array => app(ListPage::class)->chips($at['services'], 'vi'))],
    'the breadcrumb of a nested category' => ['news', fn (array $at): string => phwAsk(fn (): array => app(Breadcrumbs::class)->category($at['inner'], 'vi'))],

    'the page of blocks: product grids' => ['products', fn (array $at): string => phwGet('/trang-khoi')],
    'the menu: products' => ['products', function (array $at): string {
        phwMenu($at);

        return phwGet('/trang-thuong');
    }],
    'the search page: products' => ['products', fn (array $at): string => phwGet('/tim-kiem?q=gamma')],
    'the search page, the products group' => ['products', fn (array $at): string => phwGet('/tim-kiem?q=gamma&nhom=sp')],
    'the suggestions: products' => ['products', fn (array $at): string => phwGet('/tim-kiem/goi-y?q=gamma')],
    'the suggestions: product categories' => ['products', fn (array $at): string => phwText(json_decode(phwGet('/tim-kiem/goi-y?q=nhom'), true)['items'] ?? null)],
    'the code given as an example' => ['products', fn (array $at): string => strtolower(phwAsk(fn (): ?string => app(SearchPage::class)->exampleSku('vi')))],
    'the sitemap: products' => ['products', fn (array $at): string => phwGet('/sitemap.xml')],
    'the addresses told to search engines: products' => ['products', fn (array $at): string => phwAsk(fn (): array => app(SitemapRoutes::class)->changed(null, null, 500))],
    'the phone drawer' => ['products', fn (array $at): string => phwAsk(fn (): ?array => app(DrawerProducts::class)->tree('vi', 'vi', '/'))],
    'the shop button' => ['products', fn (array $at): string => phwAsk(fn (): ?string => app(ProductIndexLink::class)->for('vi'))],
    'the products beside a product' => ['products', fn (array $at): string => phwAsk(fn (): array => app(ProductDetail::class)->related($at['product'], $at['group'], 'vi'))],
    'the category list of a product category' => ['products', fn (array $at): string => phwAsk(fn (): array => app(SlotContext::class)->context(
        ['x' => [['type' => 'category_list', 'props' => ['source' => 'categories', 'counts' => 'show']]]], $at['group'], 'vi', null))],
]);

it('names nothing the plan does not give, and everything it gives', function (string $part, Closure $road): void {
    phwPlan(PHW_ALL);
    $at = phwSite($part);
    // each state read as its own visit; the menu of a road is made on its first read
    $given = $road($at);
    expect($given)->toContain(PHW_MARK);

    phwIn(function (): void {
        MenuAssignment::query()->delete();
        MenuItem::query()->delete();
        Menu::query()->delete();
        Entry::query()->whereHas('translations', fn ($query) => $query->where('slug', 'bai-moi'))->forceDelete();
    });
    phwPlan($part === 'news' ? PHW_NO_NEWS : PHW_NO_PRODUCTS);

    expect(mb_strtolower($road($at)))->not->toContain(PHW_MARK);
})->with('roads');

it('answers the address of a hidden item with the website\'s own 404, in every language, and opens it again when the plan gives it', function (string $part, array $paths): void {
    phwPlan(PHW_ALL);
    phwSite($part);
    foreach ($paths as $path) {
        expect([$path, phwStatus($path)])->toBe([$path, 200]);
    }

    phwPlan($part === 'news' ? PHW_NO_NEWS : PHW_NO_PRODUCTS);
    foreach ($paths as $path) {
        $answer = phwGet($path);
        expect([$path, phwStatus($path)])->toBe([$path, 404])
            // no alternate address of the item in another language on the page that says it is not there
            ->and($answer)->not->toMatch('#<link rel="alternate" hreflang="[a-z]+" href="[^"]*'.PHW_MARK.'#');
    }

    phwPlan(PHW_ALL);
    foreach ($paths as $path) {
        expect([$path, phwStatus($path)])->toBe([$path, 200]);
    }
})->with([
    'a closed section' => ['news', ['/bai-mot-kinzz', '/en/bai-mot-kinzz-en', '/bai-hai-kinzz', '/tuyen-kinzz', '/tin-kinzz', '/en/tin-kinzz-en', '/tin-con-kinzz', '/viec-lam-kinzz', '/the/nhan-kinzz']],
    'no products' => ['products', ['/do-ga-mot-kinzz', '/en/do-ga-mot-kinzz-en', '/hang-kinzz', '/nhom-kinzz', '/en/nhom-kinzz-en']],
]);

it('keeps every post of an open section, of none and of one made by hand, and every page', function (): void {
    phwPlan(['module.catalog' => false, 'sections.news' => false, 'sections.jobs' => false] + PHW_ALL);
    phwSite('news');

    // a category of an open section inside a closed one stays, as does its post
    foreach (['/bai-mo', '/du-an-gamma', '/bai-khong-muc', '/su-kien-gamma', '/dich-vu-mo', '/du-an-mo', '/su-kien', '/trang-khoi', '/trang-thuong', '/the/nhan-chung'] as $path) {
        expect([$path, phwStatus($path)])->toBe([$path, 200]);
    }
    $list = phwGet('/dich-vu-mo');
    $found = phwGet('/tim-kiem?q=gamma');
    $files = phwGet('/sitemap.xml');
    expect($list)->toContain('Bài gamma mở')
        ->and($found)->toContain('/bai-mo"')->toContain('/du-an-gamma"')->toContain('/bai-khong-muc"')->toContain('/su-kien-gamma"')
        ->and($files)->toContain('/bai-mo<')->toContain('/du-an-gamma<')->toContain('/du-an-mo<')->toContain('/bai-khong-muc<')->toContain('/su-kien-gamma<')->toContain('/trang-khoi<')
        // a post filed under a hidden category as a second one still shows in a block of newest posts
        ->and(phwGet('/trang-khoi'))->toContain('Bài gamma mở')->toContain('Dự án gamma mở');
});

it('searches inside the list of an open section nested in a closed one', function (): void {
    phwPlan(PHW_NO_NEWS);
    phwSite('news');

    expect(phwGet('/du-an-mo?q=gamma'))->toContain('Dự án gamma mở')->not->toContain(PHW_MARK);
});

it('counts for «Xem tất cả» only what the search page lists', function (): void {
    phwPlan(['module.catalog' => false, 'sections.news' => false, 'sections.jobs' => false] + PHW_ALL);
    phwSite('news');

    $counted = phwIn(fn (): array => app(SiteSearch::class)->countUpTo(SearchText::from('gamma'), 'vi', 51));
    $listed = phwIn(fn (): int => array_sum(array_map(fn ($group): int => $group->count, app(SiteSearch::class)->overview(SearchText::from('gamma'), 'vi')->groups)));

    // the open one, the nested open one, the one of no category, the one of the section made by hand
    expect($counted['count'])->toBe(4)->and($listed)->toBe(4);
});

it('gives no number beside a category in the suggestions when part of what it counts is hidden', function (): void {
    phwPlan(PHW_ALL);
    phwSite('news');
    $this->artisan('cms:reconcile-category-public-counts')->assertSuccessful();
    $row = fn (): string => phwText(collect(json_decode(phwGet('/tim-kiem/goi-y?q=dich+vu'), true)['items'])->firstWhere('url', '/dich-vu-mo')['meta'] ?? null);
    expect($row())->toMatch('/\d/');

    phwPlan(PHW_NO_NEWS);

    expect($row())->not->toMatch('/\d/')->not->toBe('null');
});

it('lets one website\'s plan hide nothing on another', function (string $part, array $without, array $paths): void {
    phwPlan($without);
    phwPlan(PHW_ALL, 2);
    phwSite($part);
    phwSite($part, 2);

    foreach ($paths as $path) {
        expect([$path, phwStatus($path), phwStatus($path, 'b.test')])->toBe([$path, 404, 200]);
    }
    foreach (['/trang-khoi', '/tim-kiem?q=gamma', '/tim-kiem/goi-y?q=gamma', '/sitemap.xml'] as $path) {
        expect(mb_strtolower(phwGet($path)))->not->toContain(PHW_MARK)
            ->and(phwGet($path, 'b.test'))->toContain(PHW_MARK);
    }
})->with([
    'a closed section' => ['news', PHW_NO_NEWS, ['/bai-mot-kinzz', '/tin-kinzz']],
    'no products' => ['products', PHW_NO_PRODUCTS, ['/do-ga-mot-kinzz', '/hang-kinzz']],
]);

it('shows a kept copy of the sitemap only to the plan it was built under', function (): void {
    config(['cms.sitemap.keep_from' => 1, 'cms.sitemap.max_urls' => 5]);
    phwPlan(PHW_ALL);
    phwSite('news');
    $files = function (): string {
        $all = phwGet('/sitemap.xml');
        for ($n = 1; $n <= 12; $n++) {
            $all .= phwGet("/sitemap-{$n}.xml");
        }

        return $all;
    };
    expect($files())->toContain('/bai-mot-kinzz<');

    phwPlan(PHW_NO_NEWS);
    expect($files())->not->toContain(PHW_MARK)->toContain('/bai-mo<');

    phwPlan(PHW_ALL);
    expect($files())->toContain('/bai-mot-kinzz<');
});

it('shows a member the preview of a hidden post, with none of its hidden neighbours', function (): void {
    phwPlan(PHW_NO_NEWS);
    $at = phwSite('news');
    $user = User::factory()->create();
    phwIn(fn () => grantRole($user, 'phw', ['entries.view', 'entries.edit.any', 'entries.publish']));
    app(TeamContext::class)->forget();
    phwFresh();

    $html = $this->actingAs($user->fresh())->withSession(['auth.password_confirmed_at' => time()])
        ->get('http://a.test/admin/content/'.$at['first']->ulid.'/preview')->getContent();

    expect($html)->toContain('Bài gamma kinzz một')
        ->not->toContain('/tin-kinzz"')->not->toContain('/bai-hai-kinzz"');
});

it('asks nothing and draws the same page while the switch is off, and reads the plan once when everything is given', function (string $path): void {
    phwPlan(['module.catalog' => false, 'sections.news' => false] + PHW_ALL);
    $at = phwSite('news');
    phwMenu($at);
    $visit = function () use ($path): array {
        phwGet($path);   // what the application keeps between requests is warm for every count
        $html = '';
        $queries = countQueries(function () use ($path, &$html): void {
            $html = phwGet($path);
        });

        return [$queries, preg_replace('/(nonce|name="_token" value|csrf-token" content|name="[a-z_]*(?:ts|time|sig)[a-z_]*" value)="[^"]*"/', '', $html)];
    };

    config(['tenancy.writes_by_plan' => false]);
    [$off, $plain] = $visit();
    config(['tenancy.writes_by_plan' => true]);
    phwPlan(PHW_ALL);
    [$given, $same] = $visit();
    phwPlan(PHW_NO_NEWS);
    [$closed] = $visit();

    expect($plain)->toContain(PHW_MARK)
        // the lines that differ, so a failure names them
        ->and(array_values(array_diff(explode("\n", $plain), explode("\n", $same))))->toBe([])
        ->and($same === $plain)->toBeTrue()
        ->and($given - $off)->toBe(1)
        // the plan's one read, then the closed sections' categories: what they cover, the tree below it (one
        // read a level) and which section takes each
        ->and($closed - $off)->toBeLessThanOrEqual(PHW_EXTRA);
})->with(['/trang-khoi', '/dich-vu-mo', '/bai-mo', '/tim-kiem?q=gamma', '/sitemap.xml']);

/** The most reads a page of a website with a closed section adds: the plan (1) and the closed categories (7). */
const PHW_EXTRA = 8;

it('empties the page cache when the plan or a value of the website changes', function (): void {
    $plan = phwPlan(PHW_NO_NEWS);
    phwPlan(PHW_ALL);
    phwSite('news');

    edgeCacheRecorder();
    Bus::fake([PurgeSiteEdgeCache::class, PurgePlanEdgeCache::class]);
    app()->forgetScopedInstances();
    app(SetSitePlan::class)->handle(1, $plan, 'Đổi gói');
    Bus::assertDispatched(PurgeSiteEdgeCache::class, fn (PurgeSiteEdgeCache $job): bool => $job->siteId === 1);

    // one purge of a website waits at a time, and the faked first one never ran to let its lock go
    (new UniqueLock(Cache::driver()))->release(new PurgeSiteEdgeCache(1));
    Bus::fake([PurgeSiteEdgeCache::class, PurgePlanEdgeCache::class]);
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('sections.news', true, null, 'Mở lại tin tức'));
    Bus::assertDispatched(PurgeSiteEdgeCache::class, fn (PurgeSiteEdgeCache $job): bool => $job->siteId === 1);
    expect(phwStatus('/bai-mot-kinzz'))->toBe(200);
});

it('tells the storefront of every website the plan backfill changes, and of no other', function (): void {
    $plan = phwPlan(PHW_NO_NEWS);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);   // website 1 is on it already

    Event::fake([PublicSiteChanged::class]);
    $this->artisan('tenancy:backfill-site-plans', ['--dry-run' => true])->assertSuccessful();
    Event::assertNotDispatched(PublicSiteChanged::class);
    $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);
    Event::assertDispatched(PublicSiteChanged::class, fn (PublicSiteChanged $event): bool => $event->siteId === 2);

    phwPlan(PHW_ALL);
    Event::fake([PublicSiteChanged::class]);
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])->assertSuccessful();
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);
    Event::assertDispatched(PublicSiteChanged::class, fn (PublicSiteChanged $event): bool => $event->siteId === 1);
});

it('says what the website shows in one place: all of it while the plans decide nothing', function (): void {
    phwPlan(['module.catalog' => false] + PHW_NO_NEWS);

    expect(phwIn(fn (): bool => app(PlanWrites::class)->productsShown()))->toBeFalse();
    config(['tenancy.writes_by_plan' => false]);
    expect(phwIn(fn (): bool => app(PlanWrites::class)->productsShown()))->toBeTrue();
});
