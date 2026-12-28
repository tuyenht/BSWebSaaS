<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Redirects\RedirectBook;
use App\Modules\Cms\Redirects\RedirectLookup;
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
    // what the old address asked goes along (RawQuery::carriedTo)
    opaOpen('http://a.test'.$first->headers->get('Location'))->assertStatus(301)->assertHeader('Location', 'http://a.test/gioi-thieu'.strstr($opened, '?'));
})->with([
    'a path' => ['/index.php/bai-cu', '/bai-cu', '/index.php/bai-cu'],
    'the whole address' => ['https://www.a.test/index.php/tin/bai-cu.html?Itemid=5', '/tin/bai-cu.html', '/index.php/tin/bai-cu.html?Itemid=5'],
    'the language’s code behind the file' => ['/index.php/vi/bai-cu', '/bai-cu', '/index.php/bai-cu'],
    'encoded' => ['/%69ndex%2ephp/bai-cu', '/bai-cu', '/%69ndex%2ephp/bai-cu'],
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

it('stores what the storefront looks up when the name is not the server’s file, in another letter case', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $book = app(RedirectBook::class);
        expect($book->problems(null, 'vi', '/Index.php/bai-cu', '/gioi-thieu', []))->toBe([])
            ->and($book->save(null, 'vi', '/Index.php/bai-cu', '/gioi-thieu', 301, [])?->from_path)->toBe('/index.php/bai-cu');
    });

    opaOpen('http://a.test/Index.php/bai-cu')->assertStatus(301)->assertHeader('Location', 'http://a.test/gioi-thieu');
});

it('sees a circle through the server’s file and the language’s code, in any order', function (string $to): void {
    app(Tenancy::class)->enter(1, function () use ($to): void {
        $book = app(RedirectBook::class);
        expect($book->problems(null, 'vi', '/bai-cu', $to, []))->toBe(['to' => __('admin.rd.err_same')]);

        // the same through a second redirect, read one by one and in batches
        Redirect::query()->create(['locale' => 'vi', 'from_path' => '/bai-cu', 'to_path' => '/tam', 'status_code' => 301, 'source' => 'manual']);
        $lookup = new RedirectLookup;
        $book->preload($lookup, [['vi', '/tam', $to]], []);
        expect($book->problems(null, 'vi', '/tam', $to, []))->toHaveKey('to')
            ->and($book->problems(null, 'vi', '/tam', $to, [], false, $lookup))->toHaveKey('to');

        // a row stored before this was checked is not followed
        Redirect::query()->where('from_path', '/bai-cu')->update(['to_path' => $book->newPath($to, 'vi', [])]);
    });

    opaOpen('http://a.test/bai-cu')->assertNotFound();
})->with(['/index.php/bai-cu', '/vi/index.php/bai-cu', '/index.php/vi/index.php/bai-cu', '/vi/vi/index%2Ephp/vi/bai-cu', '/frankenphp-worker.php/bai-cu', '/index.php/frankenphp-worker%2Ephp/vi/bai-cu']);

it('refuses the server’s file alone as an old address, which no visitor would ever meet', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        foreach (['/index.php', '/index.php/', '/index.php?option=x', '/index.php/index.php', 'https://www.a.test/index.php', '/frankenphp-worker.php'] as $from) {
            expect(app(RedirectBook::class)->problems(null, 'vi', $from, '/gioi-thieu', ['www.a.test']))->toBe(['from' => __('admin.rd.err_from_system')]);
        }
    });
});

it('takes the same name as an old address of another language, where a visitor meets it behind the code', function (): void {
    app(Tenancy::class)->enter(2, function (): void {
        $book = app(RedirectBook::class);
        expect($book->problems(null, 'en', '/en/index.php', '/about', []))->toBe([])
            ->and($book->problems(null, 'en', '/index.php', '/about', []))->toBe([])
            ->and($book->save(null, 'en', '/en/index.php', '/about', 301, [])?->from_path)->toBe('/index.php');
    });

    opaOpen('http://b.test/en/index.php')->assertStatus(301)->assertHeader('Location', 'http://b.test/en/about');
});

it('runs a redirect from a name like the server’s file that the server does not take for its own', function (string $typed): void {
    app(Tenancy::class)->enter(1, function () use ($typed): void {
        $book = app(RedirectBook::class);
        expect($book->problems(null, 'vi', $typed, '/gioi-thieu', []))->toBe([]);
        $row = $book->save(null, 'vi', $typed, '/gioi-thieu', 301, []);
        expect($row?->from_path)->toBe('/index.php')
            ->and($book->problems($row?->ulid, 'vi', '/index.php', '/lien-he', []))->toBe([])
            ->and($book->oldPathOf($row?->ulid, 'vi', '/index.php', []))->toBe('/index.php');
    });

    opaOpen('http://a.test'.$typed)->assertStatus(301)->assertHeader('Location', 'http://a.test/gioi-thieu');
})->with(['/Index.php', '/vi/index.php']);

it('sees a circle behind the file and the codes left on an old address', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        $book = app(RedirectBook::class);
        expect($book->oldPath('/vi/index.php/x', 'vi', []))->toBe('/index.php/x')
            ->and($book->problems(null, 'vi', '/vi/index.php/x', '/vi/index.php/vi/index.php/x', []))->toBe(['to' => __('admin.rd.err_same')])
            // the file alone is the home page
            ->and($book->problems(null, 'vi', '/', '/index.php', [])['to'] ?? null)->toBe(__('admin.rd.err_same'));
    });
});

it('keeps a stored address as it is when another field of the redirect is changed', function (): void {
    app(Tenancy::class)->enter(2, function (): void {
        $book = app(RedirectBook::class);
        foreach (['/en/index.php/old' => '/index.php/old', '/en/en/old' => '/en/old'] as $typed => $stored) {
            $row = $book->save(null, 'en', $typed, '/about', 301, []);
            expect($row?->from_path)->toBe($stored)
                ->and($book->oldPathOf($row?->ulid, 'en', $stored, []))->toBe($stored)->not->toBe($book->oldPath($stored, 'en', []))
                ->and($book->problems($row?->ulid, 'en', $stored, '/about', []))->toBe([])
                ->and($book->save($row?->ulid, 'en', $stored, '/about', 302, [])?->only(['from_path', 'status_code']))->toBe(['from_path' => $stored, 'status_code' => 302]);
        }
    });

    opaOpen('http://b.test/en/index.php/old')->assertStatus(302)->assertHeader('Location', 'http://b.test/en/about');
});
