<?php

use App\Modules\Cms\Models\Redirect;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Http\Controllers\SearchSuggestController;
use App\Modules\Storefront\Http\Middleware\ConditionalGet;
use App\Modules\Storefront\Http\Middleware\EdgeCacheHeaders;
use App\Modules\Storefront\Http\Middleware\ShowSiteStatePage;
use App\Modules\Storefront\Http\Middleware\StorefrontSession;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\ServeOnPrimaryDomain;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * «Máy vẫn xem được website khi bảo trì»: while a website is under maintenance, a request from one of
 * its listed network addresses gets the website as usual, signed in or not. What it gets is never kept
 * by a shared cache (the edge would show the closed website to everyone): `private, no-store` on every
 * status, and never a 304, which would tell the edge that the copy it holds is still good. The
 * address is the request's own, never one a visitor writes in a header; a list counts for its own
 * website only, and only while maintenance is on.
 */

const MADDR_OFFICE = '203.0.113.24';
const MADDR_OTHER = '198.51.100.9';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush(); // the limiters count across tests
    seedHomepage(1, 'Trang chủ Ánh Kim Hà');
    seedHomepage(2, 'Trang chủ Ước Mơ Sứ');
    app(Tenancy::class)->enter(1, fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/cu', 'to_path' => '/moi', 'status_code' => 301]));
});

/**
 * Maintenance of $site as stored, on unless told otherwise; null leaves the key out, as values saved before it do.
 *
 * @param  list<string>|null  $addresses
 */
function maddrSet(?array $addresses, bool $on = true, int $site = 1): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => 'storefront', 'key' => 'maintenance'],
        ['value' => ['on' => $on, 'messages' => ['vi' => 'Bảo trì'], 'reopens_at' => null, ...($addresses === null ? [] : ['addresses' => $addresses])]],
    ));
}

/** A request whose address, as the app sees it, is $ip. */
function maddrFrom(string $ip): mixed
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip]);
}

// ── what a shared cache may keep ────────────────────────────────────────────────────

it('never lets a shared cache keep what a listed address sees', function (string $path, int $status, string $method = 'GET'): void {
    maddrSet(['203.0.113.0/24']);

    $response = maddrFrom(MADDR_OFFICE)->call($method, 'http://a.test'.$path)->assertStatus($status);

    expect($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($response->headers->has('ETag'))->toBeFalse()
        ->and($response->headers->getCookies())->toBe([])
        ->and((string) $response->getContent())->not->toContain('Website đang bảo trì');
})->with([
    'the home page' => ['/', 200],
    'HEAD' => ['/', 200, 'HEAD'],
    'the search page' => ['/tim-kiem?q=may', 200],
    'a page as Markdown' => ['/?format=markdown', 200],
    'the summary for AI tools' => ['/llms.txt', 200],
    'the short spelling of it' => ['/?format=md', 301],
    'a stored redirect' => ['/cu', 301],
    'a missing page' => ['/khong-co-trang-nay', 404],
    'a missing file of a document' => ['/_file/01ARZ3NDEKTSV4RRFFQ69G5FAV/van-ban', 404],
    'the suggestions' => ['/tim-kiem/goi-y?q=may', 200],
    'the suggestions for nothing typed' => ['/tim-kiem/goi-y?q=', 200],
]);

it('answers a listed address in full, never “still good”, to a question about a public copy', function (): void {
    maddrSet(['203.0.113.0/24'], on: false);
    $etag = $this->get('http://a.test/')->assertOk()->headers->get('ETag');
    expect($etag)->toBeString();
    $this->get('http://a.test/', ['If-None-Match' => $etag])->assertStatus(304);

    maddrSet(['203.0.113.0/24']);
    foreach (['If-None-Match' => [$etag, '*'], 'If-Modified-Since' => ['Fri, 01 Jan 2100 00:00:00 GMT']] as $name => $values) {
        foreach ($values as $value) {
            $response = $this->flushHeaders()->withServerVariables(['REMOTE_ADDR' => MADDR_OFFICE])->get('http://a.test/', [$name => $value])->assertOk();

            expect($response->headers->get('Cache-Control'))->toBe('no-store, private')
                ->and((string) $response->getContent())->toContain('Trang chủ Ánh Kim Hà');
        }
    }
});

it('runs the gate outside everything that decides on caching, on every route that has it', function (): void {
    $router = app('router');
    $gated = collect($router->getRoutes()->getRoutes())
        ->map(fn (Route $route): array => $router->gatherRouteMiddleware($route))
        ->filter(fn (array $middleware): bool => in_array(ShowSiteStatePage::class, $middleware, true));

    expect($gated->count())->toBeGreaterThanOrEqual(5);
    foreach ($gated as $middleware) {
        $gate = array_search(ShowSiteStatePage::class, $middleware, true);
        // what still sees the answer after the gate: nothing here makes an answer public
        expect(array_values(array_diff(array_slice($middleware, 0, $gate), [StorefrontSession::class, ServeOnPrimaryDomain::class, SetCurrentSite::class])))
            ->each->not->toStartWith('App\\Modules\\Storefront\\')
            ->and(array_slice($middleware, $gate))->toContain(ConditionalGet::class, EdgeCacheHeaders::class);
    }
});

// ── who is let on ───────────────────────────────────────────────────────────────────

it('shows the website to a listed address, in every written form', function (array $list, string $ip): void {
    maddrSet($list);

    expect((string) maddrFrom($ip)->get('http://a.test/')->assertOk()->getContent())->toContain('Trang chủ Ánh Kim Hà');
})->with([
    'the address itself' => [['203.0.113.24'], '203.0.113.24'],
    'inside a range' => [['198.51.100.7', '203.0.113.0/24'], '203.0.113.200'],
    'an IPv4 visitor written as IPv6' => [['203.0.113.0/24'], '::ffff:203.0.113.24'],
    'IPv4 listed as IPv6' => [['::ffff:203.0.113.24'], '203.0.113.24'],
    'inside an IPv6 /64' => [['2001:db8:1234:5678::/64'], '2001:db8:1234:5678:9abc::1'],
]);

it('shows everyone else the maintenance page', function (?array $list, string $ip, array $headers = []): void {
    maddrSet($list);

    foreach (['/', '/cu', '/khong-co-trang-nay', '/tim-kiem?q=may'] as $path) {
        $response = maddrFrom($ip)->withHeaders($headers)->get('http://a.test'.$path)->assertStatus(503);
        expect((string) $response->getContent())->toContain('Website đang bảo trì')->not->toContain('Trang chủ Ánh Kim Hà')->not->toContain('203.0.113')
            ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    }
    maddrFrom($ip)->withHeaders($headers)->get('http://a.test/tim-kiem/goi-y?q=may')->assertNotFound();
})->with([
    'another address' => [['203.0.113.0/24'], MADDR_OTHER],
    'the IPv6 network next to the listed one' => [['2001:db8:1234:5678::/64'], '2001:db8:1234:5679::1'],
    'an empty list' => [[], MADDR_OFFICE],
    'a value saved before the list' => [null, MADDR_OFFICE],
    'stored ranges that hold everyone' => [['0.0.0.0/0', '::/0', '0.0.0.0/1'], MADDR_OFFICE],
    'X-Forwarded-For written by the visitor' => [['203.0.113.0/24'], MADDR_OTHER, ['X-Forwarded-For' => MADDR_OFFICE]],
    'X-Forwarded-For the proxy added the real address to' => [['203.0.113.0/24'], '10.0.0.5', ['X-Forwarded-For' => MADDR_OFFICE.', '.MADDR_OTHER]],
    'other headers that name an address' => [['203.0.113.0/24'], '10.0.0.5', ['CF-Connecting-IP' => MADDR_OFFICE, 'X-Real-IP' => MADDR_OFFICE, 'Forwarded' => 'for='.MADDR_OFFICE]],
]);

it('lets a listed address on through the proxy, as production requests arrive', function (): void {
    maddrSet(['203.0.113.0/24']);

    maddrFrom('10.0.0.5')->withHeader('X-Forwarded-For', MADDR_OFFICE)->get('http://a.test/')->assertOk();
});

it('lets on a listed visitor whose browser brings a session with no member behind it', function (): void {
    maddrSet(['203.0.113.0/24']);

    $response = maddrFrom(MADDR_OFFICE)->withCookie((string) config('session.cookie'), 'forged')->get('http://a.test/')->assertOk();

    expect($response->headers->get('Cache-Control'))->toBe('no-store, private');
});

it('lets no one on by an address of the Cloudflare in front of the customer’s own domain', function (): void {
    config(['tenancy.base_domains' => ['platform.test'], 'tenancy.primary_base' => 'platform.test', 'services.cloudflare.edge_ranges' => ['198.51.100.0/24']]);
    maddrSet(['198.51.100.0/24', MADDR_OFFICE]);

    // every visitor of that domain arrives from it, so it says nothing about who asks
    maddrFrom(MADDR_OTHER)->get('http://a.test/')->assertStatus(503);
    maddrFrom(MADDR_OTHER)->get('http://a.test/tim-kiem/goi-y?q=may')->assertNotFound();
    // a visitor who reaches the domain directly is known
    maddrFrom(MADDR_OFFICE)->get('http://a.test/')->assertOk();
    maddrFrom(MADDR_OFFICE)->get('http://a.test/tim-kiem/goi-y?q=may')->assertOk();
});

it('keeps private what a listed visitor signed in to another website sees', function (): void {
    maddrSet(['203.0.113.0/24']);

    $response = maddrFrom(MADDR_OFFICE)->actingAs(blockLibraryUser(2, 'owner'))->withCookie((string) config('session.cookie'), 'x')->get('http://a.test/')->assertOk();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')->not->toContain('public')
        ->and((string) $response->getContent())->toContain('Trang chủ Ánh Kim Hà');
});

it('counts a list for its own website only', function (): void {
    maddrSet(['203.0.113.0/24']);
    maddrSet([MADDR_OTHER], site: 2);

    maddrFrom(MADDR_OFFICE)->get('http://a.test/')->assertOk();
    maddrFrom(MADDR_OFFICE)->get('http://b.test/')->assertStatus(503);
    maddrFrom(MADDR_OTHER)->get('http://b.test/')->assertOk();
    maddrFrom(MADDR_OTHER)->get('http://a.test/')->assertStatus(503);
});

it('leaves the pages of an open website shared, the listed address’s too', function (): void {
    maddrSet(['203.0.113.0/24'], on: false);

    foreach ([MADDR_OFFICE, MADDR_OTHER] as $ip) {
        expect((string) maddrFrom($ip)->get('http://a.test/')->assertOk()->headers->get('Cache-Control'))->toContain('public')->toContain('s-maxage')
            ->and((string) maddrFrom($ip)->get('http://a.test/tim-kiem/goi-y?q=may')->assertOk()->headers->get('Cache-Control'))->toContain('public');
    }
});

it('does not open a suspended website', function (): void {
    maddrSet(['203.0.113.0/24']);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

    maddrFrom(MADDR_OFFICE)->get('http://a.test/')->assertStatus(503);
});

it('holds a listed address to the suggestions’ own limit', function (): void {
    maddrSet(['203.0.113.0/24']);
    for ($i = 0; $i < SearchSuggestController::MAX_PER_MINUTE; $i++) {
        maddrFrom(MADDR_OFFICE)->get('http://a.test/tim-kiem/goi-y?q=may')->assertOk();
    }

    expect(maddrFrom(MADDR_OFFICE)->get('http://a.test/tim-kiem/goi-y?q=may')->assertStatus(429)->headers->get('Cache-Control'))->toBe('no-store, private');
});

it('reads nothing more for a listed address than for a visitor of an open website', function (): void {
    maddrSet(['203.0.113.0/24'], on: false);
    maddrFrom(MADDR_OFFICE)->get('http://a.test/'); // warm the caches both share
    $open = countQueries(fn () => maddrFrom(MADDR_OFFICE)->get('http://a.test/')->assertOk());

    maddrSet(['203.0.113.0/24']);
    maddrFrom(MADDR_OFFICE)->get('http://a.test/');
    $listed = countQueries(fn () => maddrFrom(MADDR_OFFICE)->get('http://a.test/')->assertOk());

    expect($listed)->toBe($open);
});
