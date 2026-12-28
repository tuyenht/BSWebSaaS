<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Redirects\RedirectBook;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * No page of any website, of the admin or of the console opens a second time behind the name of the PHP file the
 * server runs. The requests carry SCRIPT_NAME as a server sets it: without it the framework sees no such file.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    $this->artisan('rbac:sync')->assertSuccessful();
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 2, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    seedHomepage(1, 'Trang A');
    seedHomepage(1, 'Giới thiệu A', '/gioi-thieu');
    seedHomepage(2, 'Trang B');
});

function opaOpen(string $address, string $script = 'index.php', string $method = 'GET'): TestResponse
{
    return test()->call($method, $address, server: ['SCRIPT_NAME' => "/{$script}", 'SCRIPT_FILENAME' => "/app/public/{$script}"]);
}

it('sends every reading behind the file to the page’s own address, on every kind of host', function (string $script): void {
    $console = (string) config('tenancy.platform_host');

    foreach ([
        "http://a.test/{$script}" => '/',
        "http://a.test/{$script}/gioi-thieu?utm_source=zalo&gclid=a%20b" => '/gioi-thieu?utm_source=zalo&gclid=a%20b',
        "http://b.test/{$script}/en/about" => '/en/about',
        "http://b.test/{$script}/sitemap.xml" => '/sitemap.xml',
        "http://a.test/{$script}/khong-co-trang" => '/khong-co-trang',
        "http://a.test/{$script}/admin" => '/admin',
        "http://{$console}/{$script}/login" => '/login',
    ] as $address => $to) {
        $answer = opaOpen($address, $script);
        expect($answer->getStatusCode())->toBe(301, $address)
            ->and($answer->headers->get('Location'))->toBe($to);
        // the baseline headers are on it, and no session was started for it
        $answer->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('Set-Cookie');
    }
})->with(['index.php', 'frankenphp-worker.php']);

it('serves the page’s own address as before, with itself as the canonical link', function (): void {
    opaOpen('http://a.test/gioi-thieu')->assertOk()->assertSee('<link rel="canonical" href="http://a.test/gioi-thieu">', false);
    opaOpen('http://b.test/')->assertOk()->assertSee('<link rel="canonical" href="http://b.test">', false);
});

it('takes the path first and the host next, so another name of the website needs two steps', function (): void {
    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 1, 'hostname' => 'www.a.test', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    opaOpen('http://www.a.test/index.php/gioi-thieu')->assertStatus(301)->assertHeader('Location', '/gioi-thieu');
    opaOpen('http://www.a.test/gioi-thieu')->assertStatus(301)->assertHeader('Location', 'http://a.test/gioi-thieu');
});

it('leads an old website’s address behind the file to the page that replaced it', function (string $typed, string $stored, string $opened): void {
    app(Tenancy::class)->enter(1, function () use ($typed, $stored): void {
        $book = app(RedirectBook::class);
        expect($book->oldPath($typed, 'vi', ['a.test']))->toBe($stored);
        Redirect::query()->create(['locale' => 'vi', 'from_path' => $stored, 'to_path' => '/gioi-thieu', 'status_code' => 301, 'source' => 'manual']);
    });

    $first = opaOpen('http://a.test'.$opened)->assertStatus(301);
    opaOpen('http://a.test'.$first->headers->get('Location'))->assertStatus(301)->assertHeader('Location', 'http://a.test/gioi-thieu');
})->with([
    'a path' => ['/index.php/bai-cu', '/bai-cu', '/index.php/bai-cu'],
    'the whole address' => ['https://www.a.test/index.php/tin/bai-cu.html?Itemid=5', '/tin/bai-cu.html', '/index.php/tin/bai-cu.html?Itemid=5'],
    'the language’s code behind the file' => ['/index.php/vi/bai-cu', '/bai-cu', '/index.php/bai-cu'],
    'in capitals, encoded' => ['/INDEX%2ephp/bai-cu', '/bai-cu', '/index%2Ephp/bai-cu'],
]);

it('reads the file’s name off both addresses of a redirect, and nothing else', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $book = app(RedirectBook::class);

        expect($book->newPath('/index.php/Ve-chung-toi?a=1', 'vi', []))->toBe('/Ve-chung-toi?a=1')
            ->and($book->oldPath('/index.php/index.php/a', 'vi', []))->toBe('/a')
            ->and($book->oldPath('/index.php//evil.example/x', 'vi', []))->toBe('/evil.example/x')
            ->and($book->oldPath('/index.php', 'vi', []))->toBe('/index.php')
            ->and($book->oldPath('/index.php/?option=x', 'vi', []))->toBe('/index.php')
            ->and($book->oldPath('/index.phpx/a', 'vi', []))->toBe('/index.phpx/a')
            ->and($book->oldPath('/tin/index.php/a', 'vi', []))->toBe('/tin/index.php/a')
            // what would send a visitor round in a circle is seen as such
            ->and($book->problems(null, 'vi', '/bai-cu', '/index.php/bai-cu', []))->toBe(['to' => __('admin.rd.err_same')])
            ->and($book->problems(null, 'vi', '/index.php/admin/x', '/gioi-thieu', []))->toBe(['from' => __('admin.rd.err_from_system')]);
    });
});
