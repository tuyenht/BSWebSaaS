<?php

use App\Modules\Tenancy\Actions\RemoveDomain;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainHealth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\FakeDns;

/*
 * One website, one address (design.md §28): a site's public pages are read on its primary domain;
 * every other verified host of the site answers 301 to the same path there. The admin stays where
 * the member signed in. A customer's domain commits to HTTPS for 30 days and for itself only; and
 * only a platform subdomain can be kept out of search engines.
 */

beforeEach(function (): void {
    seedTenancy();
    seedHomepage(1);
    seedHomepage(2);
    Cache::flush();
    config(['tenancy.base_domains' => ['platform.test']]);
});

/** Site 1 gets its own domain as primary (HTTPS on) plus the `www` twin; a.test stays attached. */
function giveSiteOneItsOwnDomain(): void
{
    $db = DB::connection('pgsql_admin');
    $db->table('domains')->where('site_id', 1)->update(['is_primary' => false]);

    foreach (['shop.example' => true, 'www.shop.example' => false] as $host => $primary) {
        $db->table('domains')->insert([
            'site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => $primary,
            'verified_at' => now(), 'ssl_status' => 'active', 'pointing_method' => 'alias',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    Cache::flush();
}

it('sends every other host of the site to the same page on the primary domain', function (string $from): void {
    giveSiteOneItsOwnDomain();

    $response = $this->get("http://{$from}/gioi-thieu?utm=x");

    $response->assertStatus(301)->assertHeader('Location', 'http://shop.example/gioi-thieu?utm=x');
    expect($response->headers->get('Cache-Control'))->toContain('max-age=3600')->toContain('private')->not->toContain('public');
})->with(['a.test', 'www.shop.example']);

it('lets only the visitor\'s browser remember the redirect of a spelling that only redirects', function (): void {
    // The response leaves with the session and XSRF cookies: a shared cache must not store it.
    giveSiteOneItsOwnDomain();
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'www.shop.example')->update(['is_redirect' => true]);
    Cache::flush();

    $response = $this->get('http://www.shop.example/admin/login?next=x');

    $response->assertStatus(301)->assertHeader('Location', 'http://shop.example/admin/login?next=x');
    expect($response->headers->get('Cache-Control'))->toContain('max-age=3600')->toContain('private')->not->toContain('public');
});

it('serves the site on its primary domain, which the canonical link, sitemap and robots.txt name', function (): void {
    giveSiteOneItsOwnDomain();

    $this->get('http://shop.example/')->assertOk()->assertSee('<link rel="canonical" href="http://shop.example"', false);
    expect($this->get('http://shop.example/sitemap.xml')->assertOk()->getContent())->toContain('<loc>http://shop.example')->not->toContain('a.test');
    $this->get('http://shop.example/robots.txt')->assertOk()->assertSee('Sitemap: http://shop.example/sitemap.xml');
});

it('keeps the old addresses\' own list readable after a move, and each address on it answers 301', function (): void {
    giveSiteOneItsOwnDomain();

    $this->get('http://a.test/robots.txt')->assertOk()->assertSee('Sitemap: http://a.test/sitemap.xml');

    $xml = $this->get('http://a.test/sitemap.xml')->assertOk()->getContent();
    preg_match_all('~<loc>(http://[^<]+)</loc>~', $xml, $found);
    expect($found[1])->not->toBe([])
        ->and($xml)->not->toContain('<loc>http://shop.example')
        // another website's address never enters the list
        ->and($xml)->not->toContain('b.test');

    foreach ($found[1] as $old) {
        expect($old)->toStartWith('http://a.test');
        $this->get($old)->assertStatus(301)->assertHeader('Location', str_replace('http://a.test', 'http://shop.example', $old));
    }
});

it('keeps the numbered files of a long list readable on the old address too', function (): void {
    config(['cms.sitemap.max_urls' => 1]);
    seedHomepage(1, 'Giới thiệu', '/gioi-thieu');
    giveSiteOneItsOwnDomain();

    $this->get('http://a.test/sitemap.xml')->assertOk()->assertSee('<loc>http://a.test/sitemap-2.xml</loc>', false);
    $this->get('http://a.test/sitemap-2.xml')->assertOk()->assertSee('<loc>http://a.test', false)->assertDontSee('shop.example');
});

it('keeps the list of an own domain the site moved away from', function (): void {
    giveSiteOneItsOwnDomain();
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'old-shop.example', 'kind' => 'custom', 'is_primary' => false,
        'verified_at' => now(), 'ssl_status' => 'active', 'pointing_method' => 'alias',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->get('http://old-shop.example/sitemap.xml')->assertOk()->assertSee('<loc>http://old-shop.example', false)->assertDontSee('//shop.example');
    $this->get('http://old-shop.example/robots.txt')->assertOk()->assertSee('Sitemap: http://old-shop.example/sitemap.xml');
    $this->get('http://old-shop.example/gioi-thieu')->assertStatus(301)->assertHeader('Location', 'http://shop.example/gioi-thieu');
});

it('redirects the sitemap and robots.txt of the primary\'s www spelling, which is no move', function (string $path): void {
    giveSiteOneItsOwnDomain();

    $this->get('http://www.shop.example'.$path)->assertStatus(301)->assertHeader('Location', 'http://shop.example'.$path);
})->with(['/sitemap.xml', '/robots.txt']);

it('redirects any other file of an address the site has moved away from', function (string $path): void {
    giveSiteOneItsOwnDomain();

    $this->get('http://a.test'.$path)->assertStatus(301)->assertHeader('Location', 'http://shop.example'.$path);
})->with(['/llms.txt', '/sitemap-0.xml', '/sitemap-x.xml', '/tin-tuc/sitemap.xml']);

it('leaves a site alone while its platform subdomain is its primary', function (): void {
    giveSiteOneItsOwnDomain();

    $this->get('http://b.test/')->assertOk();
});

it('never redirects the admin or a form post: cookies and submissions stay on the host they were made for', function (): void {
    giveSiteOneItsOwnDomain();

    $this->get('http://a.test/admin/login')->assertOk();
    expect($this->post('http://a.test/forms/contact', [])->getStatusCode())->not->toBe(301);
    expect($this->post('http://a.test/any-page', [])->getStatusCode())->not->toBe(301);
});

it('still answers 404 for a host nobody verified', function (): void {
    $this->get('http://nobody.example/')->assertNotFound();
});

it('follows a change of primary at once, on every host of the site', function (): void {
    giveSiteOneItsOwnDomain();
    $this->get('http://a.test/')->assertStatus(301);   // every host now remembers the primary

    app(Tenancy::class)->enter(1, fn () => app(SetPrimaryDomain::class)->handle('a.test'));

    $this->get('http://a.test/')->assertOk();
    $this->get('http://shop.example/')->assertStatus(301)->assertHeader('Location', 'http://a.test/');
});

it('falls back to the platform subdomain at once when the primary domain is removed', function (): void {
    giveSiteOneItsOwnDomain();
    $this->get('http://a.test/')->assertStatus(301);

    app(Tenancy::class)->enter(1, fn () => app(RemoveDomain::class)->handle('shop.example'));

    $this->get('http://a.test/')->assertOk();
    expect(app(SiteResolver::class)->resolve('a.test')?->primaryHost)->toBe('a.test');
    $this->get('http://shop.example/')->assertNotFound();
});

it('stops sending visitors to a primary domain that no longer points here, and resumes when it does', function (): void {
    giveSiteOneItsOwnDomain();
    config(['tenancy.custom_domains.target' => 'target.platform.test']);
    $dns = FakeDns::install();
    $dns->pointHere('www.shop.example');   // the primary, shop.example, resolves to nothing
    $this->get('http://a.test/')->assertStatus(301);

    app(DomainHealth::class)->sweep();

    $this->get('http://a.test/')->assertOk();
    $this->get('http://www.shop.example/')->assertOk();

    $dns->pointHere('shop.example');
    app(DomainHealth::class)->sweep();

    $this->get('http://a.test/')->assertStatus(301)->assertHeader('Location', 'http://shop.example/');
});

it('commits a customer\'s domain to HTTPS for 30 days and for itself only', function (): void {
    giveSiteOneItsOwnDomain();

    foreach (['http://shop.example/', 'http://shop.example/admin/login'] as $url) {
        expect($this->get($url)->headers->get('Strict-Transport-Security'))->toBe('max-age=2592000');
    }

    foreach (['http://b.test/', 'http://b.test/admin/login', 'http://sub.platform.test/'] as $url) {
        expect($this->get($url)->headers->get('Strict-Transport-Security'))->toBe('max-age=31536000; includeSubDomains');
    }
});

it('never sends the platform\'s year-long, subdomain-wide HTTPS commitment from a customer\'s domain', function (string $method, string $url): void {
    giveSiteOneItsOwnDomain();

    // A redirect, a Livewire update, a sign-in post, a page that does not exist: none of them runs
    // the whole tenancy stack, and one strong header would bind the customer's other subdomains.
    $response = $this->call($method, $url);

    expect($response->headers->get('Strict-Transport-Security'))->toBe('max-age=2592000');
})->with([
    'redirect to the primary' => ['GET', 'http://www.shop.example/gioi-thieu'],
    'Livewire update' => ['POST', 'http://shop.example/livewire/update'],
    'missing page' => ['GET', 'http://shop.example/khong-co-trang-nay'],
    'a host nobody verified' => ['GET', 'http://nobody.example/'],
]);

it('keeps a platform subdomain out of search engines only while the platform switch is on', function (): void {
    giveSiteOneItsOwnDomain();

    expect($this->get('http://b.test/')->headers->has('X-Robots-Tag'))->toBeFalse();

    config(['tenancy.noindex_platform_subdomains' => true]);

    expect($this->get('http://b.test/')->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($this->get('http://shop.example/')->headers->has('X-Robots-Tag'))->toBeFalse();
});

it('resolves a host once per request', function (): void {
    giveSiteOneItsOwnDomain();
    $this->get('http://shop.example/')->assertOk();   // warm

    $lookups = 0;
    DB::listen(function ($query) use (&$lookups): void {
        if (str_contains($query->sql, '"domains"')) {
            $lookups++;
        }
    });

    $this->get('http://shop.example/')->assertOk();

    expect($lookups)->toBe(0);
});
