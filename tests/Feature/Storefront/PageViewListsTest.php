<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Support\EntryTags;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Http\Controllers\RecordEntryView;
use App\Modules\Storefront\Http\Controllers\RecordPageView;
use App\Modules\Storefront\Models\PageViewDaily;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * A website's page views per day also count its category pages, post and product lists, tag pages and
 * products: each names POST /_view in <meta name="sf-view">, and a post to it adds one to the day of the
 * host's website and to nothing else. A page or post keeps its own address. A missing page, a search's
 * results and a website that is being set up, suspended, paused or archived name none; during maintenance only
 * the page of a signed-in member or of the platform's super admin does; a crawler, a visitor past the limit the two
 * addresses share and a post another website sends are not counted.
 */

const PVL_HOST = 'http://mau.platform.test';
const PVL_OTHER = 'http://khac.platform.test';

beforeEach(function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $this->travelTo(CarbonImmutable::parse('2026-11-13 10:00', 'Asia/Ho_Chi_Minh'));
    pvlForget();
});

afterEach(function (): void {
    pvlForget();
    $this->travelBack();
});

/** Empty the view buffers of the test sites: Valkey outlives a test's tables. */
function pvlForget(): void
{
    $keys = ['page_views:dirty', 'entry_views:dirty'];
    foreach ([1, 2] as $site) {
        array_push($keys, "page_views:{$site}", "page_views:flushing:{$site}", "page_views:applying:{$site}", "entry_views:{$site}");
    }
    Redis::del(...$keys);
}

/** Start the next request from a clean container, as every request does in production. */
function pvlFresh(): void
{
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
}

/**
 * A website with 14 news posts (two of them tagged), a second post category, and a catalog of two products,
 * one filed under a category of its own; returns the addresses of its lists, tag and product by kind.
 *
 * @return array<string, string>
 */
function pvlSite(string $name = 'Xưởng Mẫu', string $host = 'mau.platform.test'): array
{
    return app(Tenancy::class)->enter(StorefrontCards::site($name, $host), function (): array {
        $news = StorefrontCards::news();
        $posts = [];
        foreach (range(1, 14) as $n) {
            $posts[] = StorefrontCards::post($news, "Tin số {$n}", "tin-so-{$n}", CarbonImmutable::parse('2026-09-01 08:00', 'UTC')->addDays($n));
        }
        app(EntryTags::class)->assign($posts[0], 'vi', ['CNC']);
        app(EntryTags::class)->assign($posts[1], 'vi', ['CNC']);
        StorefrontCards::post(StorefrontCards::category('Dịch vụ', 'dich-vu', listTemplate: 'grid-project'), 'Đồ gá hàn', 'do-ga-han');

        $catalog = StorefrontCards::category('Sản phẩm', 'san-pham');
        StorefrontCards::catalog($catalog);
        $jigs = StorefrontCards::category('Đồ gá', 'do-ga', $catalog);
        $product = StorefrontCards::product('Jig kiểm VF7', 'jig-vf7', $jigs);
        StorefrontCards::product('Khuôn dập', 'khuon-dap', $catalog);

        return [
            'a post list' => '/tin-tuc',
            'its second page' => '/tin-tuc?page=2',
            'the posts after one of them' => '/tin-tuc?sau='.$posts[13]->ulid,
            'a category page with cards' => '/dich-vu',
            'the product list' => '/san-pham',
            'a product category' => (string) SiteRoute::query()->where('taxonomy_id', $jigs->id)->value('path'),
            'a tag page' => '/the/cnc',
            'a product' => (string) SiteRoute::query()->where('product_id', $product->id)->value('path'),
        ];
    });
}

/** The view address a page names; null when it names none. */
function pvlAddress(string $html): ?string
{
    return preg_match('~<meta name="sf-view" content="([^"]*)">~', $html, $found) === 1 ? $found[1] : null;
}

/** The browser's post to the website's view address. @param  array<string, string>  $headers */
function pvlSend(array $headers = [], string $url = PVL_HOST.'/_view'): TestResponse
{
    pvlFresh();

    return test()->post($url, [], $headers);
}

/** The site's buffered page views, all quarter hours together. */
function pvlBuffered(int $site): int
{
    return array_sum(array_map(intval(...), Redis::hgetall("page_views:{$site}")));
}

/** The site's rows as day → views, read inside its own context. */
function pvlRows(int $site): array
{
    return app(Tenancy::class)->enter($site, fn (): array => PageViewDaily::query()->orderBy('day')->get(['id', 'day', 'views'])
        ->mapWithKeys(fn (PageViewDaily $row): array => [$row->day->toDateString() => $row->views])->all());
}

it('counts a view of every list, tag and product page for the day of its own website, and for no entry', function (): void {
    $pages = pvlSite();
    $others = pvlSite('Xưởng Khác', 'khac.platform.test');
    pvlForget();

    foreach ($pages as $kind => $path) {
        pvlFresh();
        $page = $this->get(PVL_HOST.$path)->assertOk();
        $before = pvlBuffered(1);

        expect(pvlAddress((string) $page->getContent()))->toBe('/_view', $kind)
            ->and($page->headers->get('Cache-Control'))->toContain('public');   // the edge may keep it: the view is the browser's to send
        $answer = pvlSend(url: PVL_HOST.pvlAddress((string) $page->getContent()))->assertNoContent();

        expect(pvlBuffered(1))->toBe($before + 1, $kind)
            ->and($answer->headers->has('Set-Cookie'))->toBeFalse()
            ->and($answer->headers->getCookies())->toBe([])
            ->and((string) $answer->headers->get('Cache-Control'))->not->toContain('public')->not->toContain('s-maxage');
    }
    pvlFresh();
    expect(pvlAddress((string) $this->get(PVL_OTHER.$others['a product'])->assertOk()->getContent()))->toBe('/_view');
    pvlSend(url: PVL_OTHER.'/_view')->assertNoContent();

    $entryViews = Redis::hgetall('entry_views:1') + Redis::hgetall('entry_views:2');
    $this->artisan('page-views:flush')->assertSuccessful();

    expect($entryViews)->toBe([])
        ->and(pvlRows(1))->toBe(['2026-11-13' => 8])
        ->and(pvlRows(2))->toBe(['2026-11-13' => 1])
        ->and(app(Tenancy::class)->enter(1, fn (): int => (int) Entry::query()->sum('view_count')))->toBe(0);
});

it('keeps a page and a post on an address of their own, which adds to the day and to the entry', function (): void {
    pvlSite();
    foreach (['/', '/tin-tuc/tin-so-3'] as $path) {
        pvlFresh();
        $address = pvlAddress((string) $this->get(PVL_HOST.$path)->assertOk()->getContent());

        expect($address)->toMatch('~\A/_view/[0-9A-Z]{26}\z~');
        pvlSend(url: PVL_HOST.$address)->assertNoContent();
    }

    expect(pvlBuffered(1))->toBe(2)
        ->and(array_map(intval(...), array_values(Redis::hgetall('entry_views:1'))))->toBe([1, 1]);
});

it('names no view address on a missing page or on a search’s results', function (): void {
    pvlSite();
    app(Tenancy::class)->enter(1, fn () => StorefrontCards::news()->update(['list_template' => 'grid-news']));
    $address = function (string $path, int $status): ?string {
        pvlFresh();

        return pvlAddress((string) $this->get(PVL_HOST.$path)->assertStatus($status)->getContent());
    };

    expect($address('/khong-co-trang-nay', 404))->toBeNull()
        ->and($address('/the/khong-co', 404))->toBeNull()
        ->and($address('/tim-kiem?q=tin', 200))->toBeNull()
        ->and($address('/tin-tuc?q=tin', 200))->toBeNull()           // the news list's own search box
        ->and($address('/tin-tuc', 200))->toBe('/_view');            // the same list with nothing searched
});

it('names no view address on a suspended or paused website, and counts nothing there', function (string $status): void {
    $pages = pvlSite();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);

    foreach ($pages as $kind => $path) {
        pvlFresh();
        expect(pvlAddress((string) $this->get(PVL_HOST.$path)->assertStatus(503)->getContent()))->toBeNull($kind);
    }
    pvlSend()->assertForbidden();

    expect(pvlBuffered(1))->toBe(0);
})->with(['suspended', 'paused']);

it('names the view address during maintenance only to a signed-in member, whose view counts', function (): void {
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $pages = pvlSite();
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'storefront', 'key' => 'maintenance', 'value' => ['on' => true, 'messages' => ['vi' => 'Bảo trì'], 'reopens_at' => null]]));

    foreach ($pages as $kind => $path) {
        pvlFresh();
        expect(pvlAddress((string) $this->get(PVL_HOST.$path)->assertStatus(503)->getContent()))->toBeNull($kind);
    }

    pvlFresh();
    $page = $this->actingAs(blockLibraryUser(1, 'editor'))->withCookie((string) config('session.cookie'), 'member')->get(PVL_HOST.$pages['a post list'])->assertOk();
    expect(pvlAddress((string) $page->getContent()))->toBe('/_view');
    pvlSend()->assertNoContent();

    expect(pvlBuffered(1))->toBe(1);
});

it('does not count crawlers, link previews or a request with no browser name', function (string $agent): void {
    pvlSite();

    pvlSend(['User-Agent' => $agent])->assertNoContent();

    expect(pvlBuffered(1))->toBe(0);
})->with([
    'Googlebot' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
    'a link preview' => ['facebookexternalhit/1.1'],
    'nothing' => [''],
]);

it('does not count a view another website sends, at both addresses', function (array $headers, int $counted): void {
    pvlSite();
    pvlSite('Xưởng Khác', 'khac.platform.test');
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'www.xuongmau.test', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    pvlForget();
    $home = app(Tenancy::class)->enter(1, fn (): string => Entry::query()->where('type', 'page')->where('status', 'published')->firstOrFail()->ulid);

    pvlSend($headers)->assertNoContent();
    expect(pvlBuffered(1))->toBe($counted);

    pvlSend($headers, PVL_HOST.'/_view/'.$home)->assertNoContent();
    expect(pvlBuffered(1))->toBe($counted * 2)
        ->and(array_sum(array_map(intval(...), Redis::hgetall('entry_views:1'))))->toBe($counted)
        ->and(pvlBuffered(2))->toBe(0);
})->with([
    'the page itself' => [['Sec-Fetch-Site' => 'same-origin', 'Origin' => PVL_HOST], 1],
    'a browser that sends neither header' => [[], 1],
    'an opaque Origin' => [['Origin' => 'null'], 1],
    'another domain of this website' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://www.xuongmau.test'], 1],
    'Sec-Fetch-Site cross-site' => [['Sec-Fetch-Site' => 'cross-site'], 0],
    'the Origin of a website elsewhere' => [['Origin' => 'https://trang-khac.example'], 0],
    'another website of the platform' => [['Sec-Fetch-Site' => 'same-site', 'Origin' => PVL_OTHER], 0],
    'a sibling page that names no Origin' => [['Sec-Fetch-Site' => 'same-site'], 0],
]);

it('limits one visitor by both addresses of a website together, and each website apart', function (): void {
    pvlSite();
    pvlSite('Xưởng Khác', 'khac.platform.test');
    pvlForget();
    $home = app(Tenancy::class)->enter(1, fn (): string => Entry::query()->where('type', 'page')->where('status', 'published')->firstOrFail()->ulid);

    for ($i = 0; $i < RecordEntryView::MAX_ATTEMPTS; $i++) {
        pvlSend(url: PVL_HOST.($i % 2 === 0 ? '/_view' : '/_view/'.$home))->assertNoContent();
    }
    pvlSend()->assertStatus(429);
    pvlSend(url: PVL_HOST.'/_view/'.$home)->assertStatus(429);
    pvlSend(url: PVL_OTHER.'/_view')->assertNoContent();

    expect(pvlBuffered(1))->toBe(RecordEntryView::MAX_ATTEMPTS)
        ->and(pvlBuffered(2))->toBe(1);
});

it('reads no content of the website and nothing of what is sent with the view', function (): void {
    pvlSite();
    pvlSite('Xưởng Khác', 'khac.platform.test');
    pvlForget();
    pvlFresh();
    DB::enableQueryLog();

    $this->post(PVL_HOST.'/_view?site=2&site_id=2', ['site_id' => 2, 'path' => '/tin-tuc', 'at' => 1])->assertNoContent();

    $queries = implode("\n", array_column(DB::getQueryLog(), 'query'));
    DB::disableQueryLog();
    DB::flushQueryLog();
    preg_match_all('~\b(?:from|join|into|update)\s+"?([a-z_]+)"?~i', $queries, $tables);

    // which website answers the host, and whether it is open: nothing else
    expect(array_diff($tables[1], ['domains', 'sites']))->toBe([])
        ->and(Redis::hgetall('page_views:1'))->toEqual([(string) intdiv(now()->getTimestamp(), 900) => '1'])
        ->and(pvlBuffered(2))->toBe(0);
});

it('answers a POST on a website’s host only', function (): void {
    pvlSite();

    expect(RecordPageView::PATH)->toBe('/_view');
    pvlFresh();
    $missing = $this->get(PVL_HOST.'/_view')->assertNotFound();   // an ordinary missing page
    expect(pvlAddress((string) $missing->getContent()))->toBeNull();
    pvlFresh();
    $this->put(PVL_HOST.'/_view')->assertMethodNotAllowed();
    pvlFresh();
    $this->delete(PVL_HOST.'/_view')->assertMethodNotAllowed();
    pvlSend(url: 'http://khong-co.test/_view')->assertNotFound();   // no website at this host

    expect(pvlBuffered(1))->toBe(0);
});
