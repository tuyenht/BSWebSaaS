<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Storefront\Http\Controllers\RecordConsent;
use App\Modules\Storefront\Http\Controllers\RecordEntryView;
use App\Modules\Storefront\Http\Controllers\SearchController;
use App\Modules\Storefront\Support\VisitorLimit;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\StorefrontCards;

/*
 * The public addresses of a website count their requests a minute per visitor: an IPv6 line by its /64, and the
 * visitors of a customer's domain behind the customer's own Cloudflare (their addresses are unknown) together,
 * with room for many. A website stores a bounded number of consent choices an hour, a news list's search is
 * counted with the search page's, and a sitemap has one address, kept a few minutes when it is long.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    Cache::flush();
    $this->freezeSecond();
    config(['tenancy.base_domains' => ['platform.test'], 'tenancy.primary_base' => 'platform.test', 'services.cloudflare.edge_ranges' => ['198.51.100.0/24']]);
});

function limitedRequest(string $ip, string $host = 'a.test'): Request
{
    return Request::create('http://'.$host.'/', server: ['REMOTE_ADDR' => $ip]);
}

function limitedConsent(array $overrides = [], string $ip = '203.0.113.7'): TestResponse
{
    $body = json_encode(['visitor_key' => 'khach-hang-so-mot-0123456', 'locale' => 'vi', 'version' => 'v1', 'source' => 'banner', 'gpc' => false, 'choices' => ['analytics' => true, 'ads' => false, 'functional' => true], ...$overrides], JSON_THROW_ON_ERROR);

    return test()->call('POST', 'http://a.test'.RecordConsent::PATH, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'REMOTE_ADDR' => $ip, 'HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_LENGTH' => (string) strlen($body)], $body);
}

it('counts an IPv6 line by its /64 and every other address alone', function (): void {
    expect(VisitorLimit::wait(limitedRequest('2001:db8:1:2::1'), 'k:', 2))->toBe(0)
        ->and(VisitorLimit::wait(limitedRequest('2001:db8:1:2:ffff::9'), 'k:', 2))->toBe(0)
        ->and(VisitorLimit::wait(limitedRequest('2001:db8:1:2:aaaa::3'), 'k:', 2))->toBe(60)
        ->and(VisitorLimit::wait(limitedRequest('2001:db8:1:3::1'), 'k:', 2))->toBe(0)
        ->and(VisitorLimit::wait(limitedRequest('203.0.113.7'), 'k:', 2))->toBe(0);
});

it('gives visitors whose address is unknown one count with room for many, and none across websites', function (): void {
    foreach (range(1, 2 * VisitorLimit::UNKNOWN_SHARE) as $i) {
        expect(VisitorLimit::wait(limitedRequest('198.51.100.'.($i % 9)), 'k:', 2))->toBe(0);
    }
    expect(VisitorLimit::wait(limitedRequest('198.51.100.200'), 'k:', 2))->toBe(60)
        ->and(VisitorLimit::waitEverywhere(limitedRequest('198.51.100.200'), 'all:', 0))->toBe(0)
        ->and(VisitorLimit::waitEverywhere(limitedRequest('203.0.113.7'), 'all:', 0))->toBe(60);

    // through the platform's own Cloudflare the visitor's address is passed on, so such a peer is an ordinary address
    expect(VisitorLimit::address(limitedRequest('198.51.100.1', 'shop.platform.test')))->toBe('198.51.100.1');
});

it('counts page views per website', function (): void {
    seedHomepage(1, 'Trang A');
    seedHomepage(2, 'Trang B');
    $ulid = fn (int $site): string => app(Tenancy::class)->enter($site, fn (): string => Entry::query()->firstOrFail()->ulid);
    foreach (range(1, RecordEntryView::MAX_ATTEMPTS) as $i) {
        $this->post('http://a.test/_view/'.$ulid(1))->assertNoContent();
    }
    $this->post('http://a.test/_view/'.$ulid(1))->assertStatus(429);
    $this->post('http://b.test/_view/'.$ulid(2))->assertNoContent();
});

it('stores a bounded number of consent choices an hour for a website, and always what takes a consent back', function (): void {
    enableTrackingIntegrations(1);
    $notice = fn (string $version): int => DB::connection('pgsql_admin')->table('consent_notices')->insertGetId(['site_id' => 1, 'locale' => 'vi', 'version' => $version, 'text' => '{"title":"Một"}', 'created_at' => now()]);
    $first = $notice('v1');
    config(['storefront.consent_rows_per_site_per_hour' => 2]);
    Log::spy();
    $rows = fn (): int => DB::connection('pgsql_admin')->table('consent_records')->count();
    $none = ['choices' => ['analytics' => false, 'ads' => false, 'functional' => false]];

    limitedConsent()->assertNoContent();
    limitedConsent()->assertNoContent();   // the same choice again: nothing stored, nothing counted
    limitedConsent(['visitor_key' => 'khach-hang-so-hai-0123456'], '203.0.113.8')->assertNoContent();
    limitedConsent(['visitor_key' => 'khach-hang-so-ba-01234567'], '203.0.113.9')->assertStatus(429);
    limitedConsent(['visitor_key' => 'khach-hang-so-ba-01234567'] + $none, '203.0.113.9')->assertStatus(429);
    expect($rows())->toBe(2);

    // a part taken back, then the rest: one row each. What a choice adds is refused, what it takes back is kept
    // under the notice the consent was given for, as a withdrawal, also when the page shows a newer notice by now
    $notice('v2');
    $mixed = ['version' => 'v2', 'choices' => ['analytics' => true, 'ads' => true, 'functional' => false]];
    limitedConsent($mixed)->assertStatus(429);
    $part = DB::connection('pgsql_admin')->table('consent_records')->orderByDesc('id')->first();
    expect(json_decode((string) $part->choices, true))->toEqual(['analytics' => true, 'ads' => false, 'functional' => false])
        ->and($part->notice_id)->toBe($first)
        ->and($part->source)->toBe('withdraw');
    limitedConsent($mixed)->assertStatus(429);
    expect($rows())->toBe(3)
        ->and((int) DB::connection('pgsql_admin')->table('consent_choice_daily')->where('site_id', 1)->sum('withdrawn'))->toBe(1);
    limitedConsent($none)->assertNoContent();
    limitedConsent($none)->assertNoContent();
    expect($rows())->toBe(4);
    // nothing is left to take back: no more rows for this visitor, whatever else differs
    limitedConsent(['gpc' => true] + $none)->assertStatus(429);
    limitedConsent(['version' => 'v2'])->assertStatus(429);
    DB::connection('pgsql_admin')->table('consent_records')->update(['created_at' => DB::raw("created_at - interval '11 minutes'")]);
    limitedConsent($none)->assertStatus(429);
    expect($rows())->toBe(4);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['site_id' => 1, 'ceiling' => 2]);

    $this->travel(61)->minutes();
    limitedConsent(['version' => 'v2'])->assertNoContent();
    expect($rows())->toBe(5);
});

it('counts a news list\'s search with the search page\'s, and asks a visitor past it to wait', function (): void {
    StorefrontCards::reset();
    StorefrontCards::pinMediaConfig();
    $site = StorefrontCards::site();
    app(Tenancy::class)->enter($site, function (): void {
        $news = StorefrontCards::news();
        $news->update(['list_template' => 'grid-news']);
        StorefrontCards::post($news, 'Nhà máy mới', 'nha-may-moi');
    });
    foreach (range(1, SearchController::MAX_PER_MINUTE) as $i) {
        VisitorLimit::wait(limitedRequest('127.0.0.1', 'mau.platform.test'), 'site-search:'.$site.'|', SearchController::MAX_PER_MINUTE);
    }

    $busy = $this->get('http://mau.platform.test/tin-tuc?q=nha%20may')->assertStatus(429);
    expect($busy->headers->get('Retry-After'))->toBe('60')
        ->and($busy->headers->get('Cache-Control'))->toContain('no-store')
        ->and($busy->getContent())->toContain('Bạn tìm hơi nhanh')->toContain('href="/tin-tuc"');
    // the list itself is no search
    $this->get('http://mau.platform.test/tin-tuc')->assertOk();
    $this->get('http://mau.platform.test/tin-tuc?q=')->assertOk();

    $this->travel(61)->seconds();
    $this->get('http://mau.platform.test/tin-tuc?q=nha%20may')->assertOk();
});

it('sends a sitemap address with a query string to the plain one', function (): void {
    seedHomepage(1, 'Trang A');
    foreach (['x=1', '=1', '&&'] as $query) {
        $this->get('http://a.test/sitemap.xml?'.$query)->assertStatus(301)->assertRedirect('http://a.test/sitemap.xml');
    }
    $this->get('http://a.test/sitemap-1.xml?x=1')->assertStatus(301)->assertRedirect('http://a.test/sitemap-1.xml');
    $this->get('http://a.test/sitemap.xml')->assertOk();
});

it('keeps a long sitemap a few minutes for its own website, and builds a short one each time', function (): void {
    seedHomepage(1, 'Trang A');
    seedHomepage(2, 'Trang B');
    $ask = function (string $host, string $path = '/sitemap.xml'): array {
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            $reads += str_contains($query->sql, 'greatest(') ? 1 : 0;
        });
        $xml = test()->get('http://'.$host.$path)->assertOk()->assertHeader('Content-Type', 'application/xml')->getContent();

        return [$xml, $reads];
    };

    [$short] = $ask('a.test');
    expect($ask('a.test'))->toBe([$short, 1]);

    config(['cms.sitemap.keep_from' => 1]);
    expect($ask('a.test'))->toBe([$short, 1])
        ->and($ask('a.test'))->toBe([$short, 0])
        ->and($ask('a.test:8443'))->toBe([$short, 0])   // one file, however its address is written
        ->and($ask('a.test', '/%73itemap.xml'))->toBe([$short, 0])
        ->and($ask('b.test')[0])->toContain('<loc>http://b.test/')->not->toContain('a.test');

    // the edge takes a freshly built file only
    expect(test()->get('http://a.test/sitemap.xml')->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    $this->travel(301)->seconds();
    expect(test()->get('http://a.test/sitemap.xml')->headers->get('Cache-Control'))->toContain('s-maxage=');
});

it('keeps each numbered sitemap file apart', function (): void {
    seedHomepage(1, 'Trang A');
    app(Tenancy::class)->enter(1, function (): void {
        $entry = Entry::query()->firstOrFail();
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/trang-hai', 'entry_id' => $entry->id]);
    });
    config(['cms.sitemap.max_urls' => 1, 'cms.sitemap.keep_from' => 1]);
    $file = fn (int $n): string => (string) $this->get('http://a.test/sitemap-'.$n.'.xml')->assertOk()->getContent();
    [$one, $two] = [$file(1), $file(2)];

    expect($one)->not->toBe($two)
        ->and($file(1))->toBe($one)
        ->and($file(2))->toBe($two)
        ->and($this->get('http://a.test/sitemap.xml')->assertOk()->getContent())->toContain('<sitemapindex')->toContain('/sitemap-2.xml');
});
