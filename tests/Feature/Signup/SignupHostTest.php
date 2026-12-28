<?php

use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Support\SignupHost;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/*
 * The customer sign-up host (SIGNUP_HOST = signup.test in phpunit.xml): no tenant context, closed
 * while sign-up is switched off (but for the page that reports a website), sign-up routes only, and __Host- session and XSRF cookies that no
 * other host of the brand domain can set or overwrite. Every other host keeps its own cookies.
 */

beforeEach(function (): void {
    config(['signup.enabled' => false]);
});

/** @return array<string, Cookie> */
function signupCookies(Response $response): array
{
    $out = [];
    foreach ($response->headers->getCookies() as $cookie) {
        $out[$cookie->getName()] = $cookie;
    }

    return $out;
}

it('answers not found with no cookie at all while sign-up is switched off', function (string $path): void {
    $response = $this->get('https://signup.test'.$path);

    $response->assertNotFound();
    expect(signupCookies($response->baseResponse))->toBe([]);
})->with(['the sign-up page' => ['/dang-ky'], 'the home page' => ['/'], 'a tenant admin page' => ['/admin/login']]);

it('serves only the page that reports a website while sign-up is switched off, and no other sign-up route', function (): void {
    $served = [];
    $names = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();
        if (! str_starts_with($name, 'signup.')) {
            continue;
        }
        $names++;
        $response = $this->call($route->methods()[0], 'https://signup.test/'.$route->uri());
        if ($name === 'signup.report' || $name === 'signup.report.send') {
            // not found too, for want of a website, but answered by the page: its cookies are there
            $served[] = $name;
            expect(signupCookies($response->baseResponse))->toHaveKey(SignupHost::SESSION_COOKIE);

            continue;
        }
        $response->assertNotFound();
        expect(signupCookies($response->baseResponse))->toBe([]);
    }

    expect($served)->toEqualCanonicalizing(['signup.report', 'signup.report.send'])->and($names)->toBeGreaterThan(8);
});

it('answers not found with no cookie on the page that reports a website while its bot check has no keys', function (bool $open): void {
    config(['signup.enabled' => $open, 'services.turnstile.site_key' => '', 'services.turnstile.secret_key' => '']);
    app()->detectEnvironment(fn (): string => 'production');
    try {
        $page = $this->get('https://signup.test/bao-lam-dung?website=a.test');
        $post = $this->post('https://signup.test/bao-lam-dung?website=a.test');
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }

    foreach ([$page, $post] as $response) {
        $response->assertNotFound();
        expect(signupCookies($response->baseResponse))->toBe([]);
    }
})->with(['sign-up open' => [true], 'sign-up closed' => [false]]);

it('serves the sign-up page once sign-up is switched on', function (): void {
    config(['signup.enabled' => true]);

    $this->get('https://signup.test/dang-ky')->assertOk()->assertSee(__('signup.page.account.title'));
});

it('serves nothing but the sign-up routes on its host, even when open', function (string $path): void {
    config(['signup.enabled' => true]);

    $this->get('https://signup.test'.$path)->assertNotFound();
})->with(['the home page' => ['/'], 'a tenant admin page' => ['/admin/login'], 'a storefront path' => ['/tin-tuc']]);

it('serves no Livewire endpoint on its host: the sign-up pages are plain forms', function (): void {
    config(['signup.enabled' => true]);
    $update = app('router')->getRoutes()->getByName('livewire.update');

    expect($update)->not->toBeNull();
    $this->post('https://signup.test/'.ltrim((string) $update?->uri(), '/'), ['components' => []])->assertNotFound();
});

it('reads no table of its own on the sign-up host (no tenant context)', function (): void {
    config(['signup.enabled' => true]);
    warmPlatformBrand(); // in production a request of the last minute has filled the shared copy of the platform's name
    // whether Google may be offered is asked once a minute, for every visitor
    $this->get('https://signup.test/dang-ky')->assertOk();

    $queries = countQueries(fn () => $this->get('https://signup.test/dang-ky')->assertOk());

    expect($queries)->toBe(0);
});

it('gives the sign-up host __Host- session and XSRF cookies: Secure, path "/", no Domain', function (): void {
    config(['signup.enabled' => true, 'session.secure' => false, 'session.domain' => '.signup.test', 'session.path' => '/x']);

    $cookies = signupCookies($this->get('https://signup.test/dang-ky')->baseResponse);

    expect(array_keys($cookies))->toEqualCanonicalizing([SignupHost::SESSION_COOKIE, SignupHost::XSRF_COOKIE]);
    foreach ($cookies as $cookie) {
        expect($cookie->isSecure())->toBeTrue()
            ->and($cookie->getPath())->toBe('/')
            ->and($cookie->getDomain())->toBeNull();
    }
    expect($cookies[SignupHost::SESSION_COOKIE]->isHttpOnly())->toBeTrue();
});

it('reads the session back from its __Host- cookie on the next request', function (): void {
    config(['signup.enabled' => true]);

    $id = $this->get('https://signup.test/dang-ky')->getCookie(SignupHost::SESSION_COOKIE)?->getValue();
    $again = $this->withCookie(SignupHost::SESSION_COOKIE, (string) $id)->get('https://signup.test/dang-ky');

    expect($id)->toBeString()->not->toBe('')
        ->and($again->getCookie(SignupHost::SESSION_COOKIE)?->getValue())->toBe($id);
});

it('puts the ordinary cookie names back for the next request on another host (one worker serves both)', function (): void {
    config(['signup.enabled' => true]);
    $sessionCookie = (string) config('session.cookie');
    $this->get('https://signup.test/dang-ky')->assertOk();

    expect(app('session')->driver()->getName())->toBe($sessionCookie)
        ->and(config('session.secure'))->not->toBeTrue();

    $cookies = signupCookies($this->get('http://'.config('tenancy.platform_host').'/login')->baseResponse);

    expect($cookies)->toHaveKeys([$sessionCookie, 'XSRF-TOKEN'])
        ->and($cookies)->not->toHaveKey(SignupHost::SESSION_COOKIE)
        ->and($cookies)->not->toHaveKey(SignupHost::XSRF_COOKIE);
});

it('lets Caddy fetch a certificate for the sign-up host, and for no host once none is set', function (): void {
    seedTenancy();
    Cache::flush();

    $this->get('http://a.test/caddy/ask?domain=signup.test')->assertOk();

    config(['tenancy.signup_host' => null]);
    Cache::flush();
    $this->get('http://a.test/caddy/ask?domain=signup.test')->assertNotFound();
});

it('never resolves a website on the sign-up host, even one whose domain matches it', function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'signup.test', 'kind' => 'custom', 'is_primary' => false,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    Cache::flush();
    config(['signup.enabled' => true]);

    $this->get('https://signup.test/')->assertNotFound();
});

it('reserves the sign-up host: no website may claim it as its domain or its subdomain', function (): void {
    expect(DomainName::isReserved('signup.test'))->toBeTrue()
        ->and(DomainName::isReserved('www.signup.test'))->toBeTrue();

    config(['tenancy.signup_host' => null]);

    expect(DomainName::isReserved('signup.test'))->toBeFalse();
});

it('sends the platform\'s year-long HTTPS commitment from the sign-up host', function (): void {
    config(['signup.enabled' => true]);

    $this->get('https://signup.test/dang-ky')
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
});

it('sends its "not found" with the same security headers as every page: closed, or a path not for sign-up', function (bool $open, string $path): void {
    config(['signup.enabled' => $open]);

    $response = $this->get('https://signup.test'.$path);

    $response->assertNotFound()
        ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Content-Security-Policy');
    expect($response->headers->get('Content-Security-Policy'))->toContain("default-src 'self'")
        ->and(signupCookies($response->baseResponse))->toBe([]);
})->with([
    'closed, the sign-up page' => [false, '/dang-ky'],
    'closed, the home page' => [false, '/'],
    'open, the home page' => [true, '/'],
    'open, a storefront path' => [true, '/tin-tuc'],
]);
