<?php

use App\Modules\Admin\Support\Builder\ListCount;
use App\Modules\Admin\Support\Builder\ProductPicker;
use App\Modules\Admin\Support\ButtonActions;
use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\NextPriceChange;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Cms\Routing\FormPagePaths;
use App\Modules\Cms\Support\EntryViewCounter;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\PostsInLanguage;
use App\Modules\Cms\Taxonomy\TaxonomyPaths;
use App\Modules\Forms\Models\Form;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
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
use App\Modules\Storefront\Support\TitleDisambiguator;
use App\Modules\Tenancy\Actions\ChangeDefaultSiteLocale;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Tenancy\Models\SiteLocale;
use App\Modules\Tenancy\Models\SiteModule;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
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

/**
 * $count published posts of website 1 whose main category is $main (also filed under $also), one second apart
 * from $newest back, with the words $words in language $locale: rows only, no address. Written on their own,
 * after the categories, and the tables analyzed: a category saved together with them has its posts counted
 * again before the database knows how many there are, and picks a plan that takes minutes.
 *
 * @param  list<string>  $words
 */
function phwCrowd(int $count, Taxonomy $main, string $title, array $words, CarbonInterface $newest, ?Taxonomy $also = null, string $locale = 'vi'): void
{
    phwIn(function () use ($count, $main, $title, $words, $newest, $also, $locale): void {
        $from = (int) DB::table('entries')->max('id');
        DB::insert("insert into entries (site_id, ulid, type, status, meta, published_at, created_at, updated_at)
            select 1, lpad((?::bigint + n)::text, 26, '0'), 'post', 'published', '{}', ?::timestamptz - n * interval '1 second', now(), now() from generate_series(1, ?::int) n order by n", [$from, $newest->toAtomString(), $count]);
        foreach ([$main, $also] as $position => $category) {
            if ($category !== null) {
                DB::insert('insert into entry_taxonomies (site_id, entry_id, taxonomy_id, position, created_at, updated_at) select site_id, id, ?, ?, now(), now() from entries where id > ?', [$category->id, $position, $from]);
            }
        }
        DB::insert("insert into entry_translations (site_id, entry_id, locale, title, slug, status, body, created_at, updated_at)
            select site_id, id, ?, ?||' '||id, 'dong-'||id, 'published', '{}', now(), now() from entries where id > ?", [$locale, $title, $from]);
        DB::insert('insert into entry_search_words (site_id, locale, word, entry_id, weight) select site_id, ?, w, id, 1 from entries, unnest(?::text[]) w where id > ?', [$locale, '{'.implode(',', $words).'}', $from]);
    });
    foreach (['entries', 'entry_taxonomies', 'entry_translations', 'entry_search_words'] as $table) {
        DB::connection('pgsql_admin')->statement('analyze '.$table);
    }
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
    'the text for AI tools' => ['news', fn (array $at): string => phwGet('/llms.txt')],
    'the text for AI tools, another language' => ['news', fn (array $at): string => phwGet('/en/llms.txt')],
    'an open list read as Markdown' => ['news', fn (array $at): string => phwGet('/dich-vu-mo?format=markdown')],
    'the links of a tag that open posts carry too' => ['news', fn (array $at): string => phwGet('/the/nhan-chung?format=llms')],
    'the breadcrumb of a nested category' => ['news', fn (array $at): string => phwAsk(fn (): array => app(Breadcrumbs::class)->category($at['inner'], 'vi'))],

    'the text for AI tools: products' => ['products', fn (array $at): string => phwGet('/llms.txt')],
    'the page of blocks read as Markdown: product grids' => ['products', fn (array $at): string => phwGet('/trang-khoi?format=markdown')],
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

it('gives no Markdown reading of a hidden item, by either spelling, and gives it again with the plan', function (string $part, string $path): void {
    phwPlan(PHW_ALL);
    phwSite($part);
    $asked = function () use ($path): array {
        $answers = [];
        foreach (['?format=markdown', '?format=llms', '.md'] as $reading) {
            phwFresh();
            $response = test()->get('http://a.test'.$path.$reading);
            $answers[$reading] = [$response->getStatusCode(), str_starts_with((string) $response->headers->get('Content-Type'), 'text/markdown')];
            if ($response->getStatusCode() === 404) {
                // the address asked for is all the answer may repeat
                expect(mb_strtolower(strip_tags((string) $response->getContent())))->not->toContain(PHW_MARK);
            }
        }

        return $answers;
    };
    $open = ['?format=markdown' => [200, true], '?format=llms' => [200, true], '.md' => [301, false]];
    expect($asked())->toBe($open);

    phwPlan($part === 'news' ? PHW_NO_NEWS : PHW_NO_PRODUCTS);
    expect($asked())->toBe(['?format=markdown' => [404, false], '?format=llms' => [404, false], '.md' => [404, false]]);

    phwPlan(PHW_ALL);
    expect($asked())->toBe($open);
})->with([
    'a post' => ['news', '/bai-mot-kinzz'],
    'a category' => ['news', '/tin-kinzz'],
    'a product' => ['products', '/do-ga-mot-kinzz'],
    'a product category' => ['products', '/nhom-kinzz'],
]);

it('lists the open posts in llms.txt behind more newer hidden ones than one read takes, in every language', function (string $section, array $grants): void {
    phwPlan($grants);
    [$news, $services] = phwIn(function () use ($section): array {
        SiteLocale::query()->create(['locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => true]);

        return [phwCategory('Tin kinzz', 'tin-kinzz', section: $section), phwCategory('Dịch vụ mở', 'dich-vu-mo', section: 'services')];
    });
    phwCrowd(1100, $news, 'Tin kinzz', [], now()->subMinute());
    phwCrowd(1100, $news, 'News kinzz', [], now()->subMinute(), locale: 'en');
    // more open posts than one read takes, in neither language: the older ones are found by their words
    phwCrowd(1100, $services, 'Bài không địa chỉ', [], now()->subMinutes(30), locale: 'ja');
    phwIn(function () use ($services): void {
        phwPost('Bài mở', 'bai-mo', [$services]);
        $old = phwPost('Bài mở cũ', 'bai-mo-cu', [$services]);
        DB::table('entries')->where('id', $old->id)->update(['published_at' => now()->subYear()]);
    });

    expect(phwGet('/llms.txt'))->toContain('/bai-mo-cu)')->toContain('/bai-mo)')->not->toContain(PHW_MARK)
        ->and(phwGet('/en/llms.txt'))->toContain('/en/bai-mo-cu-en)')->toContain('/en/bai-mo-en)')->not->toContain(PHW_MARK);
})->with([
    'news the plan does not give' => ['posts', PHW_NO_NEWS],
    'documents while their section is off' => ['legal_documents', ['sections.legal_documents' => false] + PHW_ALL],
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

it('finds the open posts and pages behind more newer hidden posts than one search walks', function (): void {
    phwPlan(PHW_NO_NEWS);
    [$news, $services] = phwIn(function (): array {
        $news = phwCategory('Tin kinzz', 'tin-kinzz', section: 'posts');
        $services = phwCategory('Dịch vụ mở', 'dich-vu-mo', section: 'services');
        foreach (range(1, 5) as $n) {
            phwPost("Bài gamma mở {$n}", "bai-mo-{$n}", [$services]);
        }
        phwPost('Trang gamma', 'trang-gamma', type: 'page');

        return [$news, 'c'.$services->id];
    });
    phwCrowd(SiteSearch::EXAMINE + 100, $news, 'Gamma kinzz', ['gamma'], now()->subMinute());

    $groups = phwIn(fn (): array => app(SiteSearch::class)->overview(SearchText::from('gamma'), 'vi')->groups);
    $found = array_combine(array_map(fn ($group): string => $group->key, $groups), $groups);
    expect(array_map(fn ($group): array => [$group->count, count($group->hits), $group->more], $found))
        ->toBe([$services => [5, 3, true], SiteSearch::OTHER => [1, 1, false]]);
    // «Xem thêm» goes on to the two older ones and ends there
    $next = phwIn(fn (): array => app(SiteSearch::class)->more(SearchText::from('gamma'), 'vi', $services, $found[$services]->hits[2]->ulid)->groups);
    expect([count($next[0]->hits), $next[0]->more])->toBe([2, false])
        ->and(phwIn(fn (): int => app(SiteSearch::class)->countUpTo(SearchText::from('gamma'), 'vi', 51)['count']))->toBe(6);

    foreach (['/tim-kiem?q=gamma', '/tim-kiem/goi-y?q=gamma'] as $path) {
        expect(phwGet($path))->toContain('/bai-mo-5"')->not->toContain(PHW_MARK);
    }
    expect(phwGet('/tim-kiem?q=gamma'))->toContain('/trang-gamma"')
        // the five newest are the page and four of the posts
        ->and(phwGet('/tim-kiem/goi-y?q=gamma'))->toContain('/trang-gamma"');
});

/** @return list<int> the ids of the group $key, its first rows and every «Xem thêm» after them */
function phwAllPages(string $word, string $key, int $most = 200): array
{
    return phwIn(function () use ($word, $key, $most): array {
        $search = app(SiteSearch::class);
        $q = SearchText::from($word);
        $group = collect($search->overview($q, 'vi')->groups)->firstWhere('key', $key);
        $ids = [];
        while ($group !== null) {
            array_push($ids, ...array_map(static fn ($hit): int => $hit->id, $group->hits));
            if (! $group->more || count($ids) >= $most) {
                break;
            }
            $group = $search->more($q, 'vi', $key, $group->cursor ?? $group->hits[count($group->hits) - 1]->ulid)->groups[0] ?? null;
        }

        return $ids;
    });
}

it('finds old open posts holding a word that is common only among hidden ones, on every page', function (): void {
    phwPlan(PHW_NO_NEWS);
    [$news, $services, $old] = phwIn(function (): array {
        $news = phwCategory('Tin kinzz', 'tin-kinzz', section: 'posts');
        $services = phwCategory('Dịch vụ mở', 'dich-vu-mo', section: 'services');
        $old = [];
        foreach (range(1, 15) as $n) {
            $old[] = $id = phwPost("Bài gamma cũ {$n}", "bai-cu-{$n}", [$services])->id;
            DB::table('entries')->where('id', $id)->update(['published_at' => now()->subYear()->subDays($n)]);
        }

        return [$news, $services, $old];
    });
    phwCrowd(SiteSearch::GATHER + 100, $news, 'Gamma kinzz', ['gamma'], now()->subMinute());
    // more newer open posts without the word than one search walks
    phwCrowd(SiteSearch::EXAMINE + 10, $services, 'Tin khác', ['khac'], now()->subHour());

    expect(phwAllPages('gamma', 'c'.$services->id))->toBe($old)
        ->and(phwIn(fn (): array => app(SiteSearch::class)->countUpTo(SearchText::from('gamma'), 'vi', 51)))->toBe(['count' => 15, 'lower' => false])
        ->and(phwGet('/tim-kiem?q=gamma'))->toContain('/bai-cu-1"')->not->toContain(PHW_MARK)
        ->and(phwGet('/tim-kiem/goi-y?q=gamma'))->toContain('/bai-cu-5"')->not->toContain(PHW_MARK);
});

it('finds the same open posts whichever of several common words is typed first', function (): void {
    phwPlan(PHW_NO_NEWS);
    [$news, $services, $old] = phwIn(function (): array {
        $news = phwCategory('Tin kinzz', 'tin-kinzz', section: 'posts');
        $services = phwCategory('Dịch vụ mở', 'dich-vu-mo', section: 'services');
        $old = [];
        foreach (range(1, 6) as $n) {
            $old[] = $id = phwPost("Bài gamma delta cũ {$n}", "bai-cu-{$n}", [$services])->id;
            DB::table('entries')->where('id', $id)->update(['published_at' => now()->subYear()->subDays($n)]);
        }

        return [$news, $services, $old];
    });
    // «gamma» is common among hidden posts only, «delta» among open ones too
    phwCrowd(SiteSearch::GATHER + 100, $news, 'Gamma kinzz', ['gamma', 'delta'], now()->subMinute());
    phwCrowd(SiteSearch::EXAMINE + 10, $services, 'Tin delta', ['delta'], now()->subHour());

    foreach (['gamma delta', 'delta gamma'] as $typed) {
        expect(phwAllPages($typed, 'c'.$services->id))->toBe($old, $typed)
            ->and(phwIn(fn (): array => app(SiteSearch::class)->countUpTo(SearchText::from($typed), 'vi', 51)))->toBe(['count' => 6, 'lower' => false])
            ->and(phwGet('/tim-kiem/goi-y?q='.urlencode($typed)))->toContain('/bai-cu-1"')->not->toContain(PHW_MARK);
    }

    // the rows and their total are one request: the words are counted over the open posts once
    $counted = 0;
    DB::listen(static function (QueryExecuted $query) use (&$counted): void {
        $counted += str_contains($query->sql, 'as bounded) as n0') ? 1 : 0;
    });
    expect(phwGet('/tim-kiem/goi-y?q='.urlencode('gamma delta')))->toContain('"total":6')
        ->and($counted)->toBe(1);
});

it('walks a word common among open posts too past the newer hidden ones, page after page', function (): void {
    phwPlan(PHW_NO_NEWS);
    [$news, $services, $newest] = phwIn(function (): array {
        $news = phwCategory('Tin kinzz', 'tin-kinzz', section: 'posts');
        $services = phwCategory('Dịch vụ mở', 'dich-vu-mo', section: 'services');

        return [$news, $services, phwPost('Bài gamma mở', 'bai-mo', [$services])->id];
    });
    phwCrowd(SiteSearch::EXAMINE + 100, $news, 'Gamma kinzz', ['gamma'], now()->subMinute());
    phwCrowd(SiteSearch::GATHER + 5, $services, 'Gamma mở', ['gamma'], now()->subDay());
    $open = phwIn(fn (): array => DB::table('entry_taxonomies')->join('entries', 'entries.id', '=', 'entry_taxonomies.entry_id')
        ->where('entry_taxonomies.taxonomy_id', $services->id)->orderByDesc('entries.published_at')->orderByDesc('entries.id')->limit(33)->pluck('entries.id')->all());

    // the first rows and three «Xem thêm»: newest first, none twice, none passed over
    expect($open[0])->toBe($newest)
        ->and(phwAllPages('gamma', 'c'.$services->id, 33))->toBe($open)
        ->and(phwIn(fn (): array => app(SiteSearch::class)->countUpTo(SearchText::from('gamma'), 'vi', 51)))->toBe(['count' => 51, 'lower' => true])
        ->and(phwGet('/tim-kiem/goi-y?q=gamma'))->toContain('/bai-mo"')->not->toContain(PHW_MARK);
});

it('finds the open posts of a matched category behind more hidden ones filed there too', function (): void {
    phwPlan(PHW_NO_NEWS);
    [$news, $services] = phwIn(function (): array {
        $news = phwCategory('Tin kinzz', 'tin-kinzz', section: 'posts');
        $services = phwCategory('Dịch vụ mở', 'dich-vu-mo', section: 'services');
        phwPost('Bài gamma mở', 'bai-mo', [$services]);

        return [$news, $services];
    });
    phwCrowd(SiteSearch::GATHER + 100, $news, 'Gamma kinzz', ['gamma'], now()->subMinute(), $services);

    $groups = phwIn(fn (): array => app(SiteSearch::class)->overview(SearchText::from('dich vu'), 'vi')->groups);
    expect(array_map(fn ($group): int => $group->count, $groups))->toBe([1])
        ->and(phwIn(fn (): int => app(SiteSearch::class)->countUpTo(SearchText::from('dich vu'), 'vi', 51)['count']))->toBe(1);
});

it('draws a block built on a hidden category as one on an empty category, without a read of its posts', function (array $props): void {
    phwPlan(PHW_NO_NEWS);
    $at = phwSite('news');
    $empty = phwIn(function () use ($at): Taxonomy {
        // two open categories with posts below the hidden one: enough for tabs, were it open
        phwPost('Bài gamma riêng', 'bai-rieng', [phwCategory('Mục riêng', 'muc-rieng', parent: $at['news'], section: 'muc-rieng')]);

        return phwCategory('Trống', 'trong');
    });
    $props += ['heading' => 'Khối', 'limit' => 6, 'locale' => 'vi', 'layout' => 'grid', 'count_label' => '{n} việc'];
    $draw = fn (Taxonomy $category): array => phwIn(fn (): array => Arr::except(app(EntryGridComponent::class)->data(['taxonomy_key' => $category->ulid] + $props), 'props'));
    $expected = $draw($empty);

    $read = [];
    DB::listen(function ($query) use (&$read): void {
        $read[] = $query->sql;
    });
    $drawn = $draw($at['news']);

    // the read of the category also asks how many versions the language has, over the whole website and
    // stopping at a limit: that is no read of the category's posts, so only that expression is cut out
    [$versions] = phwIn(fn (): array => app(PostsInLanguage::class)->column('vi'));
    $posts = array_filter($read, fn (string $sql): bool => preg_match('/(?:from|join) "?entr(?:ies|y_taxonomies)\b/', str_replace($versions, '', $sql)) === 1);

    expect(json_encode($drawn))->toBe(json_encode($expected))
        ->and(array_values($posts))->toBe([]);
})->with([
    'the list' => [['variant' => 'list']],
    'news cards' => [['variant' => 'news-cards']],
    'news cards in tabs' => [['variant' => 'news-cards', 'tabs' => 'auto']],
    'rows' => [['variant' => 'zigzag']],
    'jobs' => [['variant' => 'job', 'tabs' => 'filter']],
]);

it('takes in no post of a sub-category the plan hides, nor of one below it', function (string $variant): void {
    phwPlan(PHW_ALL);
    $parent = phwIn(function (): Taxonomy {
        $parent = phwCategory('Cha', 'cha', section: 'cha');
        $news = phwCategory('Tin con', 'tin-con', parent: $parent, section: 'news');
        $open = phwCategory('Mở', 'mo', parent: $parent);
        phwPost('Bài mở', 'bai-mo', [$open]);
        phwPost('Bài tin', 'bai-tin', [$news]);
        phwPost('Bài sâu', 'bai-sau', [phwCategory('Sâu', 'sau', parent: $news)]);

        return $parent;
    });
    $titles = fn (): array => phwIn(fn (): array => collect(app(EntryGridComponent::class)->data(['taxonomy_key' => $parent->ulid, 'include_children' => true, 'variant' => $variant, 'limit' => 10, 'locale' => 'vi'])['items'])->pluck('title')->sort()->values()->all());
    expect($titles())->toBe(['Bài mở', 'Bài sâu', 'Bài tin']);

    phwPlan(PHW_NO_NEWS);
    expect($titles())->toBe(['Bài mở']);
})->with(['news-cards', 'job']);

it('has no product to narrow or to order by price on a plan without products', function (array $props): void {
    phwPlan(PHW_ALL);
    $key = phwIn(function (): string {
        SiteSetting::query()->updateOrCreate(['group_name' => 'catalog', 'key' => 'mode'], ['value' => ['value' => 'commerce']]);
        $category = phwCategory('Máy', 'may', 'product_cat');
        phwProduct('Máy một', 'may-mot', $category)->update(['price' => 900, 'sale_price' => 100, 'sale_ends_at' => now()->addDay(), 'is_featured' => true]);

        return (string) $category->ulid;
    });
    $props += ['taxonomy_key' => $key, 'limit' => 6];
    $draw = fn (): array => phwIn(fn (): array => [
        array_column(app(ProductGridComponent::class)->data($props + ['locale' => 'vi'])['items'], 'title'),
        app(ListCount::class)->of('product_grid', $props, 'vi'),
        app(NextPriceChange::class)->at() !== null,
    ]);
    expect($draw())->toBe([['Máy một'], 1, true]);

    phwPlan(PHW_NO_PRODUCTS);
    expect($draw())->toBe([[], 0, false]);
})->with([
    'featured' => [['featured_only' => true]],
    'on sale' => [['on_sale_only' => true]],
    'featured first, out of stock last' => [['sort' => 'featured', 'out_of_stock' => 'last']],
    'by name' => [['sort' => 'title']],
    'by price' => [['sort' => 'price_asc']],
    'by price in a category' => [['sort' => 'price_desc', 'source' => 'category']],
]);

it('has tabs to set up for a block only while the plan shows its category', function (): void {
    phwPlan(PHW_ALL);
    $news = phwSite('news')['news'];
    phwIn(function () use ($news): void {
        foreach (['mot', 'hai'] as $n) {
            // each a section of its own, open under every plan: only the block's own category is hidden
            phwPost('Bài '.$n, 'bai-'.$n, [phwCategory('Mục '.$n, 'muc-'.$n, parent: $news, section: 'muc-'.$n)]);
        }
    });
    $tabs = fn (): bool => phwIn(fn (): bool => app(EntryGridComponent::class)->drawsTabs(['taxonomy_key' => $news->ulid, 'variant' => 'news-cards', 'tabs' => 'auto'], 'vi'));
    expect($tabs())->toBeTrue();

    phwPlan(PHW_NO_NEWS);
    expect($tabs())->toBeFalse();
});

it('tells a search engine nothing of a hidden post that was moved or put in the trash', function (): void {
    phwPlan(PHW_ALL);
    $at = phwSite('news');
    phwIn(function () use ($at): void {
        foreach ([['/bai-cu-kinzz', '/bai-hai-kinzz'], ['/bai-cu-mo', '/du-an-gamma']] as [$from, $to]) {
            Redirect::query()->create(['locale' => 'vi', 'from_path' => $from, 'to_path' => $to, 'status_code' => 301, 'source' => Redirect::SOURCE_AUTO]);
        }
        $at['first']->delete();
        $at['open']->delete();
    });
    $gone = fn (): array => array_column(phwIn(fn (): array => app(SitemapRoutes::class)->gone(now()->subMinutes(10)->getTimestamp(), 50)), 'path');
    expect($gone())->toContain('/bai-cu-kinzz', '/bai-mot-kinzz', '/bai-cu-mo', '/bai-mo');

    phwPlan(PHW_NO_NEWS);
    expect($gone())->toContain('/bai-cu-mo', '/bai-mo')->not->toContain('/bai-cu-kinzz')->not->toContain('/bai-mot-kinzz');
});

it('keeps the plain title of a page whose name only a hidden category shares', function (): void {
    phwPlan(PHW_ALL);
    phwSite('news');
    $title = fn (): string => phwIn(fn (): string => app(TitleDisambiguator::class)->title('Tin kinzz', 'Công ty', 'vi', null, null));
    expect($title())->toBe('Tin kinzz · Công ty');

    phwPlan(PHW_NO_NEWS);
    expect($title())->toBe('Tin kinzz');
});

it('leads the former default language\'s address of a hidden post to a 404, never in a circle', function (string $asked): void {
    phwPlan(PHW_ALL);
    phwSite('news');
    phwIn(function (): void {
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/bai-cu-kinzz', 'to_path' => '/bai-mot-kinzz', 'status_code' => 301]);
        app(ChangeDefaultSiteLocale::class)->handle('en');
    });
    $follow = function () use ($asked): array {
        $seen = [];
        $path = $asked;
        do {
            phwFresh();
            $response = test()->get('http://a.test'.$path);
            $again = in_array($path, $seen, true);
            $seen[] = $path;
            $path = (string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH);
        } while (! $again && $response->isRedirect() && count($seen) < 10);

        return [$response->getStatusCode(), $seen];
    };
    [$status, $seen] = $follow();
    expect([$status, end($seen)])->toBe([200, '/vi/bai-mot-kinzz'])->and(count($seen))->toBeGreaterThan(1);

    phwPlan(PHW_NO_NEWS);
    [$status, $seen] = $follow();
    expect($status)->toBe(404)->and($seen)->toBe(array_unique($seen));
})->with(['its own address' => '/bai-mot-kinzz', 'an older one, stored' => '/bai-cu-kinzz']);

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

it('says in the preview of a published item whether visitors see it: not while the plan hides it', function (string $part, array $without, string $item, string $address): void {
    phwPlan($without);
    $at = phwSite($part);
    $user = User::factory()->create();
    phwIn(fn () => grantRole($user, 'phw', ['entries.view', 'entries.edit.any', 'catalog.view', 'catalog.manage']));
    app(TeamContext::class)->forget();
    $band = function () use ($user, $address, $at, $item): string {
        phwFresh();

        return (string) $this->actingAs($user->fresh())->withSession(['auth.password_confirmed_at' => time()])
            ->get('http://a.test/admin/'.sprintf($address, $at[$item]->ulid))->assertOk()->getContent();
    };

    expect($band())->toContain(__('storefront.preview_band'))->not->toContain(__('storefront.preview_band_live'));
    config(['tenancy.writes_by_plan' => false]);
    expect($band())->toContain(__('storefront.preview_band_live'));
})->with([
    'a post' => ['news', PHW_NO_NEWS, 'first', 'content/%s/preview'],
    'a product' => ['products', PHW_NO_PRODUCTS, 'product', 'catalog/%s/preview'],
]);

it('names as the page of a form only one the plan shows', function (): void {
    phwPlan(PHW_NO_NEWS);
    $at = phwSite('news');
    $blocks = [['type' => 'form', 'props' => ['form_key' => 'bao-gia']]];
    $form = phwIn(fn (): Form => Form::query()->create(['key' => 'bao-gia', 'name' => ['vi' => 'Báo giá'], 'status' => 'active']));
    $where = fn (): array => phwIn(fn (): array => app(FormPagePaths::class)->of([$form->id], 'vi'));

    phwIn(fn (): Entry => phwPost('Bài có biểu mẫu', 'bai-bieu-mau', [$at['news']], blocks: $blocks));
    expect($where())->toBe([]);
    phwIn(fn (): Entry => phwPost('Dịch vụ có biểu mẫu', 'dich-vu-bieu-mau', [$at['services']], blocks: $blocks));
    expect($where())->toBe([$form->id => '/dich-vu-bieu-mau']);

    config(['tenancy.writes_by_plan' => false]);
    expect($where())->toBe([$form->id => '/bai-bieu-mau']);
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
    phwIn(function () use ($at): void {   // five levels more, and more beside them, under the closed section
        $above = $at['newsChild'];
        foreach (range(1, 5) as $level) {
            $above = phwCategory("Tầng {$level}", "tang-{$level}", parent: $above);
            phwCategory("Bên {$level}", "ben-{$level}", parent: $above);
        }
    });
    [$deep] = $visit();
    phwPlan(['module.catalog' => false] + PHW_NO_NEWS);
    [$bare] = $visit();

    expect($plain)->toContain(PHW_MARK)
        // the lines that differ, so a failure names them
        ->and(array_values(array_diff(explode("\n", $plain), explode("\n", $same))))->toBe([])
        ->and($same === $plain)->toBeTrue()
        ->and($given - $off)->toBe(1)
        ->and($closed - $off)->toBeLessThanOrEqual(PHW_EXTRA)
        ->and($deep - $off)->toBeLessThanOrEqual(PHW_EXTRA)
        // without products: their categories, one read more
        ->and($bare - $off)->toBeLessThanOrEqual(PHW_EXTRA + 1);
})->with(['/trang-khoi', '/trang-thuong', '/dich-vu-mo', '/bai-mo', '/do-ga-mot-thuong', '/the/nhan-chung', '/khong-co-trang-nay', '/tim-kiem?q=gamma', '/tim-kiem/goi-y?q=gamma', '/sitemap.xml', '/llms.txt']);

/** The most reads a page of a website with closed sections adds, however deep their trees: the plan (1) and the closed categories (1). */
const PHW_EXTRA = 2;

it('answers for each website by its own plan when one pass reads several', function (): void {
    $one = phwSite('news');
    $two = phwSite('news', 2);
    phwPlan(PHW_NO_NEWS);
    phwPlan(PHW_NO_PRODUCTS, 2);
    app()->forgetScopedInstances();
    $hidden = app(HiddenSections::class);   // one instance for the whole pass, as in a job over several websites
    $ask = static fn (int $site, array $at): array => app(Tenancy::class)->enter($site, static fn (): array => [
        $hidden->hidesCategory($at['newsChild']->id), $hidden->hidesPostsOf($at['news']->id), $hidden->hidesCategory($at['group']->id), $hidden->hidesPostsOf($at['services']->id),
    ]);

    expect($ask(1, $one))->toBe([true, true, false, false])
        ->and($ask(2, $two))->toBe([false, false, true, false])
        ->and($ask(1, $one))->toBe([true, true, false, false]);
});

it('offers a button no post the plan does not show, and offers it again with the plan', function (): void {
    phwPlan(PHW_ALL);
    $at = phwSite('news');
    $may = static function () use ($at): array {
        app()->forgetScopedInstances();

        return app(Tenancy::class)->enter(1, static fn (): array => array_map(
            static fn (string $name): bool => app(ButtonActions::class)->mayPick((string) $at[$name]->ulid, 'vi'),
            ['first', 'open', 'page'],
        ));
    };
    expect($may())->toBe([true, true, true]);

    phwPlan(PHW_NO_NEWS);
    expect($may())->toBe([false, true, true]);
});

it('counts no view of a post the plan does not show, and counts it again with the plan', function (): void {
    phwPlan(PHW_ALL);
    $at = phwSite('news');
    $views = app(EntryViewCounter::class);
    $views->drain(1);
    $visit = function () use ($at, $views): array {
        phwFresh();
        foreach (['first', 'open', 'page'] as $name) {
            test()->post('http://a.test/_view/'.$at[$name]->ulid)->assertNoContent();
        }

        return $views->drain(1);
    };
    $all = [$at['first']->id => 1, $at['open']->id => 1, $at['page']->id => 1];

    expect($visit())->toEqual($all);
    phwPlan(PHW_NO_NEWS);
    expect($visit())->toEqual([$at['open']->id => 1, $at['page']->id => 1]);
    phwPlan(PHW_ALL);
    expect($visit())->toEqual($all);

    // the plan's one read, then the closed sections' categories; without products alone, the plan's read only
    $reads = static function () use ($at): int {
        phwFresh();

        return countQueries(fn () => test()->post('http://a.test/_view/'.$at['open']->ulid)->assertNoContent());
    };
    config(['tenancy.writes_by_plan' => false]);
    $off = $reads();
    config(['tenancy.writes_by_plan' => true]);
    phwPlan(['module.catalog' => false] + PHW_NO_NEWS);
    expect($reads() - $off)->toBe(2);
    phwPlan(PHW_NO_PRODUCTS);
    expect($reads() - $off)->toBe(1);
});

it('tells the member before publishing of a link to a page the plan does not show', function (string $part, array $without, array $hidden): void {
    phwPlan(PHW_ALL);
    phwSite($part);
    $dead = static fn (): array => phwIn(function () use ($hidden): array {
        $blocks = array_map(static fn (string $path): array => ['type' => 'cta', 'props' => ['heading' => 'Xem', 'button_label' => 'Xem', 'button_url' => $path]],
            [...$hidden, '/bai-mo', '/dich-vu-mo', '/trang-thuong', '/khong-co-trang-nay']);

        return array_column(array_filter(app(PublishChecklist::class)->check(['vi' => $blocks]), static fn (array $item): bool => $item['level'] === 'warn'), 'index');
    });
    $unknown = count($hidden) + 3;

    expect($dead())->toBe([$unknown]);
    phwPlan($without);
    expect($dead())->toBe([...array_keys($hidden), $unknown]);
})->with([
    'news and jobs' => ['news', PHW_NO_NEWS, ['/tin-kinzz', '/bai-mot-kinzz', '/bai-hai-kinzz', '/tuyen-kinzz']],
    'products' => ['products', PHW_NO_PRODUCTS, ['/hang-kinzz', '/nhom-kinzz', '/do-ga-mot-kinzz']],
]);

it('empties the page cache when the plan or a value of the website changes', function (): void {
    $plan = phwPlan(PHW_NO_NEWS);
    phwPlan(PHW_ALL);
    phwSite('news');

    edgeCacheRecorder();   // an empty purge line
    Bus::fake([PurgeEdgeLine::class]);
    app()->forgetScopedInstances();
    app(SetSitePlan::class)->handle(1, $plan, 'Đổi gói');
    expect(edgeLineSites())->toBe([1]);

    forgetEdgePurgeLine();
    app()->forgetScopedInstances();
    app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('sections.news', true, null, 'Mở lại tin tức'));
    expect(edgeLineSites())->toBe([1]);
    expect(phwStatus('/bai-mot-kinzz'))->toBe(200);
});

it('tells the storefront of the websites whose plan a resync changes, and of none the backfill fills', function (): void {
    $plan = phwPlan(PHW_NO_NEWS);
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);   // website 1 is on it already
    $plans = fn (): array => $admin->table('sites')->whereIn('id', [1, 2])->orderBy('id')->pluck('plan_id')->all();

    // website 2 had none of its own: it was on its customer's plan before, and shows the same after
    Event::fake([PublicSiteChanged::class]);
    $this->artisan('tenancy:backfill-site-plans', ['--dry-run' => true])->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
    Event::assertNotDispatched(PublicSiteChanged::class);
    expect($plans())->toBe([$plan, $plan]);

    phwPlan(PHW_ALL);
    $admin->table('sites')->where('id', 2)->update(['plan_id' => null]);
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])->assertSuccessful();
    expect($plans())->toBe([$plan, $plan]);
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);
    Event::assertDispatched(PublicSiteChanged::class, fn (PublicSiteChanged $event): bool => $event->siteId === 1);
});

it('says what the website shows in one place: all of it while the plans decide nothing', function (): void {
    phwPlan(['module.catalog' => false] + PHW_NO_NEWS);

    expect(phwIn(fn (): bool => app(PlanWrites::class)->productsShown()))->toBeFalse();
    config(['tenancy.writes_by_plan' => false]);
    expect(phwIn(fn (): bool => app(PlanWrites::class)->productsShown()))->toBeTrue();
});

it('draws, counts and warns about hand-picked lists by what the plan shows, and offers no product without them', function (): void {
    $at = phwSite('news');
    $member = User::factory()->create();
    phwIn(fn () => grantRole($member, 'phw-picker', ['entries.view', 'catalog.view']));
    phwPlan(['module.catalog' => false] + PHW_NO_NEWS);

    phwIn(function () use ($at, $member): void {
        Auth::login($member);
        $posts = ['source' => 'picked', 'entry_keys' => [$at['first']->ulid, $at['loose']->ulid]];
        $closed = ['source' => 'picked', 'entry_keys' => [$at['first']->ulid]];
        $products = ['source' => 'picked', 'product_keys' => [$at['product']->ulid]];

        expect(array_column(app(EntryGridComponent::class)->data($posts + ['locale' => 'vi'])['items'], 'title'))->toBe(['Bài gamma không mục'])
            ->and(app(EntryGridComponent::class)->data($closed + ['locale' => 'vi'])['items'])->toBe([])
            ->and(app(ProductGridComponent::class)->data($products + ['locale' => 'vi'])['items'])->toBe([])
            ->and(app(ListCount::class)->of('entry_grid', $posts, 'vi'))->toBe(1)
            ->and(app(ListCount::class)->of('product_grid', $products, 'vi'))->toBe(0);

        $blocks = [
            ['type' => 'entry_grid', 'props' => $posts],
            ['type' => 'entry_grid', 'props' => $closed],
            ['type' => 'product_grid', 'props' => $products],
        ];
        $items = app(PublishChecklist::class)->check(['vi' => $blocks]);
        $of = static fn (string $key): array => array_column(array_filter($items, static fn (array $item): bool => str_contains($item['text'], str(__($key, ['block' => '|']))->after('|')->value())), 'index');
        expect($of('entries.pf.picked_posts_empty'))->toBe([1])
            ->and($of('entries.pf.picked_products_empty'))->toBe([2])
            ->and(app(PublishChecklist::class)->errors(['vi' => $blocks]))->toBe([]);

        $picker = app(ProductPicker::class);
        expect($picker->allowed())->toBeTrue()
            ->and($picker->shown())->toBeFalse()
            ->and($picker->results('', [], 'vi'))->toBe([]);
    });

    // the plan gives the products back: the same list is offered and drawn again
    phwPlan(PHW_ALL);
    phwIn(function () use ($at, $member): void {
        Auth::login($member);
        $picker = app(ProductPicker::class);
        $block = ['type' => 'product_grid', 'props' => ['source' => 'picked', 'product_keys' => [$at['product']->ulid]]];

        expect($picker->shown())->toBeTrue()
            ->and($picker->results('', [], 'vi'))->not->toBe([]);
    });
});
