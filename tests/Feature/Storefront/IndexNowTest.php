<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Storefront\IndexNow\AnnounceSitePages;
use App\Modules\Storefront\IndexNow\IndexNowKey;
use App\Modules\Tenancy\Actions\ChooseRunningSpelling;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * Telling search engines (IndexNow) about a website's public pages: every page when one of the
 * customer's own domains becomes the primary, the changed ones after a change. Only a running
 * website on its own domain with HTTPS on, open to search engines, is ever announced, and each
 * website only with its own key, host and pages.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    Cache::flush();
    Http::preventStrayRequests();
    Http::fake(['api.indexnow.org/*' => Http::response('', 200)]);
    Bus::fake([AnnounceSitePages::class]);
    config(['services.indexnow.enabled' => true, 'tenancy.base_domains' => ['test']]);
    $this->freezeSecond();
    inOwnDomain(1, 'congty-an.vn');
    inOwnDomain(2, 'congty-binh.vn');
});

/** The site goes by its own domain, live with HTTPS on. */
function inOwnDomain(int $site, string $host, array $with = []): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('site_id', $site)->update(['is_primary' => false]);
    $admin->table('domains')->insert([
        'site_id' => $site, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => true, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now(), ...$with,
    ]);
}

/** A published page at /{slug}, last changed $minutesAgo. */
function inPage(int $site, string $slug, int $minutesAgo = 0, array $entry = [], array $translation = []): int
{
    return app(Tenancy::class)->enter($site, function () use ($slug, $minutesAgo, $entry, $translation): int {
        $at = now()->subMinutes($minutesAgo);
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => $at, ...$entry]);
        $page->translations()->create(['locale' => 'vi', 'title' => $slug, 'slug' => $slug, 'status' => 'published', 'content_changed_at' => $at, 'body' => ['blocks' => []], ...$translation]);
        $route = SiteRoute::query()->create(['locale' => 'vi', 'path' => '/'.$slug, 'entry_id' => $page->id]);
        DB::table('routes')->where('id', $route->id)->update(['updated_at' => $at]);

        return $page->id;
    });
}

/** Runs the job as a worker would: a fresh scope, a queue whose release is only recorded. */
function inRun(AnnounceSitePages $job, int $attempt = 1): AnnounceSitePages
{
    app()->forgetScopedInstances();
    $job->withFakeQueueInteractions();
    $job->job->attempts = $attempt;
    app()->call([$job, 'handle']);

    return $job;
}

/** @return list<array<string, mixed>> the body of every call made */
function inCalls(): array
{
    return Http::recorded()->map(fn (array $pair): array => $pair[0]->data())->values()->all();
}

/** @return list<string> every address announced, sorted */
function inUrls(): array
{
    $urls = array_merge([], ...array_column(inCalls(), 'urlList'));
    sort($urls);

    return $urls;
}

/** @return list<array{0: int, 1: bool}> each queued job: the site, whether every page goes */
function inQueued(): array
{
    return Bus::dispatched(AnnounceSitePages::class)->map(fn (AnnounceSitePages $job): array => [$job->siteId, $job->all])->values()->all();
}

// ── The key file ────────────────────────────────────────────────────────────────────────────────

it('serves each website its own key as plain text, and another website\'s name as not found', function (): void {
    $a = IndexNowKey::of(1);
    $b = IndexNowKey::of(2);

    expect($a)->toMatch('/\A[0-9a-f]{32}\z/')->and($b)->toMatch('/\A[0-9a-f]{32}\z/')->and($a)->not->toBe($b);

    $response = $this->get('http://congty-an.vn/'.$a.'.txt')->assertOk();
    expect($response->getContent())->toBe($a)
        ->and($response->headers->get('Content-Type'))->toBe('text/plain; charset=utf-8')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->getCookies())->toBe([]);

    $this->get('http://congty-binh.vn/'.$b.'.txt')->assertOk()->assertContent($b);
    $this->get('http://congty-binh.vn/'.$a.'.txt')->assertNotFound();
    $this->get('http://congty-an.vn/'.$b.'.txt')->assertNotFound();
    $this->get('http://congty-an.vn/'.str_repeat('0', 32).'.txt')->assertNotFound();
});

it('makes another key under another app key, and never shows the website id', function (): void {
    $before = IndexNowKey::of(1);
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);

    expect(IndexNowKey::of(1))->not->toBe($before)->not->toBe(md5('1'));
});

it('leaves a stored redirect and a page with a name like a key as they were', function (): void {
    $name = str_repeat('ab', 16);
    inPage(1, $name);
    app(Tenancy::class)->enter(1, fn () => Redirect::query()->create(['locale' => 'vi', 'from_path' => '/'.$name.'.txt', 'to_path' => '/'.$name, 'status_code' => 301]));

    $this->get('http://congty-an.vn/'.$name)->assertOk();
    $this->get('http://congty-an.vn/'.$name.'.txt')->assertStatus(301)->assertRedirect('http://congty-an.vn/'.$name);
});

// ── When ────────────────────────────────────────────────────────────────────────────────────────

it('queues one waiting job for many changes, ten minutes later, whatever the edge cache driver', function (): void {
    $id = inPage(1, 'gioi-thieu');   // a first transaction that writes public tables
    foreach (range(1, 3) as $n) {
        app(Tenancy::class)->enter(1, function () use ($id, $n): void {
            EntryTranslation::query()->where('entry_id', $id)->update(['title' => 'Giới thiệu '.$n]);
            SiteRoute::query()->where('entry_id', $id)->update(['path' => '/gioi-thieu-'.$n]);
        });
    }
    inPage(2, 'lien-he');

    expect(inQueued())->toBe([[1, false], [2, false]]);
    Bus::assertDispatched(AnnounceSitePages::class, fn (AnnounceSitePages $job): bool => $job->delay === 600);
});

it('queues the next job once the waiting one has started', function (): void {
    inPage(1, 'mot');
    app(UniqueLock::class)->release(Bus::dispatched(AnnounceSitePages::class)->first()); // what a worker does as it starts
    inPage(1, 'hai');

    expect(inQueued())->toBe([[1, false], [1, false]]);
});

it('queues only after the commit, and nothing for a change that rolls back or shows nowhere', function (): void {
    app(Tenancy::class)->enter(1, function (): void {
        try {
            DB::transaction(function (): void {
                Product::query()->create(['status' => 'published', 'published_at' => now()]);
                throw new RuntimeException('Hủy giữa chừng');
            });
        } catch (RuntimeException) {
        }
    });
    app(Tenancy::class)->enter(1, fn () => app(EdgeCachePause::class)->during(fn () => Product::query()->create(['status' => 'draft'])));
    expect(inQueued())->toBe([]);

    app(Tenancy::class)->enter(1, function (): void {
        Product::query()->create(['status' => 'published', 'published_at' => now()]);
        expect(inQueued())->toBe([]);   // still inside the transaction
    });
    expect(inQueued())->toBe([[1, false]]);
});

it('queues every page once an own domain becomes the primary, chosen by the platform or by hand', function (Closure $choose): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('hostname', 'congty-an.vn')->update(['is_primary' => false]);
    $admin->table('domains')->where('hostname', 'a.test')->update(['is_primary' => true]);

    app(Tenancy::class)->enter(1, function () use ($choose): void {
        $choose();
        expect(inQueued())->toBe([]);
    });

    expect(inQueued())->toBe([[1, true]]);
})->with([
    'by the platform, as HTTPS came on' => [fn () => app(SetPrimaryDomain::class)->overPlatformSubdomain('congty-an.vn')],
    'by hand' => [fn () => app(SetPrimaryDomain::class)->handle('congty-an.vn')],
]);

it('queues every page when the primary moves to the other spelling, and only then', function (bool $primary): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->insert(['site_id' => 1, 'hostname' => 'www.congty-an.vn', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => true, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    if (! $primary) {
        $admin->table('domains')->where('hostname', 'congty-an.vn')->update(['is_primary' => false]);
        $admin->table('domains')->where('hostname', 'a.test')->update(['is_primary' => true]);
    }

    app(Tenancy::class)->enter(1, fn () => app(ChooseRunningSpelling::class)->handle('www.congty-an.vn'));

    expect(inQueued())->toBe([[1, $primary]]);
})->with(['the primary' => true, 'a domain that is not the primary' => false]);

it('queues the changes of a website that opens again or whose domain is back, and no other notice', function (): void {
    event(new DomainNeedsAttention(1, 'failing', ['congty-an.vn']));
    event(new DomainNeedsAttention(1, 'secured', ['congty-an.vn']));
    expect(inQueued())->toBe([]);

    event(new PublicSiteChanged(1));
    event(new DomainNeedsAttention(2, 'recovered', ['congty-binh.vn']));
    expect(inQueued())->toBe([[1, false], [2, false]]);
});

it('queues nothing from a request of a website that still goes by its platform subdomain', function (): void {
    request()->attributes->set(ResolvedHost::class, new ResolvedHost(1, true, true, 'a.test'));
    inPage(1, 'mot');
    expect(inQueued())->toBe([]);

    inPage(2, 'hai');    // another website than the request's: not judged by it
    request()->attributes->set(ResolvedHost::class, new ResolvedHost(1, true, true, 'congty-an.vn'));
    app()->forgetScopedInstances();
    inPage(1, 'ba');
    expect(inQueued())->toBe([[2, false], [1, false]]);
});

it('queues and sends nothing while switched off', function (): void {
    config(['services.indexnow.enabled' => false]);
    inPage(1, 'mot');
    event(new PublicSiteChanged(1, primaryMoved: true));
    event(new DomainNeedsAttention(1, 'recovered', ['congty-an.vn']));
    inRun(new AnnounceSitePages(1, all: true));   // queued before the switch went off

    expect(inQueued())->toBe([]);
    Http::assertNothingSent();
});

it('is off outside production unless told otherwise', function (): void {
    $read = static fn (): mixed => (require base_path('config/services.php'))['indexnow']['enabled'];

    expect($read())->toBeFalse();
});

it('adds no query to a request that changes a page', function (): void {
    $id = inPage(1, 'mot');
    $count = static function () use ($id): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(Tenancy::class)->enter(1, fn () => EntryTranslation::query()->where('entry_id', $id)->update(['title' => 'Mới']));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $on = $count();
    config(['services.indexnow.enabled' => false]);

    expect($on)->toBe($count());
});

it('never lets a queue that is down reach the person who saved', function (): void {
    Exceptions::fake();
    $id = inPage(1, 'mot');
    app(UniqueLock::class)->release(Bus::dispatched(AnnounceSitePages::class)->first());
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('Hàng đợi không trả lời'));

    app(Tenancy::class)->enter(1, fn () => EntryTranslation::query()->where('entry_id', $id)->update(['title' => 'Vẫn lưu']));

    expect(app(Tenancy::class)->enter(1, fn () => EntryTranslation::query()->where('entry_id', $id)->value('title')))->toBe('Vẫn lưu');
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Hàng đợi không trả lời');
});

// ── Who ─────────────────────────────────────────────────────────────────────────────────────────

it('announces nothing for a website that is not to be found at its own domain', function (Closure $change): void {
    inPage(1, 'gioi-thieu');
    $change(DB::connection('pgsql_admin'));

    inRun(new AnnounceSitePages(1, all: true));

    Http::assertNothingSent();
})->with([
    'its primary is the platform subdomain' => [function ($admin): void {
        $admin->table('domains')->where('hostname', 'congty-an.vn')->update(['is_primary' => false]);
        $admin->table('domains')->where('hostname', 'a.test')->update(['is_primary' => true]);
    }],
    'its own domain sits under a platform domain' => [fn ($admin) => config(['tenancy.base_domains' => ['test', 'Congty-An.vn']])],
    'HTTPS is not on yet' => [fn ($admin) => $admin->table('domains')->where('hostname', 'congty-an.vn')->update(['ssl_status' => 'pending'])],
    'HTTPS was never asked for' => [fn ($admin) => $admin->table('domains')->where('hostname', 'congty-an.vn')->update(['ssl_status' => null])],
    'its domain stopped pointing here' => [fn ($admin) => $admin->table('domains')->where('hostname', 'congty-an.vn')->update(['failing_since' => now()])],
    'it is suspended' => [fn ($admin) => $admin->table('sites')->where('id', 1)->update(['status' => 'suspended'])],
    'it is in the trash' => [fn ($admin) => $admin->table('sites')->where('id', 1)->update(['deleted_at' => now()])],
    'it is hidden from search engines' => [fn ($admin) => $admin->table('site_settings')->insert(['site_id' => 1, 'group_name' => 'seo', 'key' => 'config', 'value' => json_encode(['indexable' => false]), 'created_at' => now(), 'updated_at' => now()])],
]);

it('announces each website with its own host, key and pages only', function (): void {
    inPage(1, 'cua-an');
    inPage(2, 'cua-binh');

    inRun(new AnnounceSitePages(1, all: true));
    inRun(new AnnounceSitePages(2, all: true));

    expect(inCalls())->toBe([
        ['host' => 'congty-an.vn', 'key' => IndexNowKey::of(1), 'keyLocation' => 'https://congty-an.vn/'.IndexNowKey::of(1).'.txt', 'urlList' => ['https://congty-an.vn/cua-an']],
        ['host' => 'congty-binh.vn', 'key' => IndexNowKey::of(2), 'keyLocation' => 'https://congty-binh.vn/'.IndexNowKey::of(2).'.txt', 'urlList' => ['https://congty-binh.vn/cua-binh']],
    ]);
    Http::assertSent(fn (HttpRequest $request): bool => $request->method() === 'POST' && $request->url() === 'https://api.indexnow.org/indexnow' && $request->isJson());
});

it('holds no database transaction while it waits for the answer', function (): void {
    inPage(1, 'mot');
    $level = null;
    Http::swap(new Factory);
    Http::fake(function () use (&$level) {
        $level = DB::transactionLevel();

        return Http::response('', 202);
    });

    inRun(new AnnounceSitePages(1, all: true));

    expect($level)->toBe(0);
});

// ── Which pages ─────────────────────────────────────────────────────────────────────────────────

it('sends only what changed since the last successful send', function (): void {
    inPage(1, 'cu', 60);
    inPage(1, 'moi', 5);
    inRun(new AnnounceSitePages(1));
    expect(inUrls())->toBe(['https://congty-an.vn/cu', 'https://congty-an.vn/moi']); // no send known: the last day

    $this->travel(30)->minutes();
    inPage(1, 'vua-dang');
    inRun(new AnnounceSitePages(1));

    expect(inCalls()[1]['urlList'])->toBe(['https://congty-an.vn/vua-dang']);
});

it('looks back one day, not at everything, when no send is known', function (): void {
    inPage(1, 'hom-qua', 23 * 60);
    inPage(1, 'tuan-truoc', 7 * 24 * 60);

    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/hom-qua']);
});

it('calls nobody when no page changed, and keeps the moment of the last send', function (): void {
    inPage(1, 'cu', 3 * 24 * 60);
    inRun(new AnnounceSitePages(1));

    Http::assertNothingSent();
    expect(Cache::get(AnnounceSitePages::sentKey(1)))->toBeNull();
});

it('leaves out what a visitor cannot open', function (): void {
    inPage(1, 'cong-khai');
    inPage(1, 'ban-nhap', entry: ['status' => 'draft', 'published_at' => null]);
    inPage(1, 'chua-dich', translation: ['status' => 'draft']);

    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/cong-khai']);
});

it('also sends the old address of a page that moved and the address of a live page put in the trash', function (): void {
    $moved = inPage(1, 'ten-cu', 600);
    $gone = inPage(1, 'bo-di', 600);
    $draft = inPage(1, 'nhap-bo-di', 600, entry: ['status' => 'draft', 'published_at' => null]);
    Cache::put(AnnounceSitePages::sentKey(1), now()->subMinutes(30)->getTimestamp());
    app(Tenancy::class)->enter(1, function () use ($moved, $gone, $draft): void {
        app(RouteSync::class)->sync(Entry::query()->findOrFail($moved), 'vi', 'ten-moi');
        Entry::query()->findOrFail($gone)->delete();
        Entry::query()->findOrFail($draft)->delete();
    });

    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/bo-di', 'https://congty-an.vn/ten-cu', 'https://congty-an.vn/ten-moi']);
});

// ── Sending ─────────────────────────────────────────────────────────────────────────────────────

it('sends a large website in calls of the allowed size, one job a call, each address once', function (): void {
    config(['services.indexnow.urls_per_call' => 2]);
    foreach (['a1', 'a2', 'a3', 'a4', 'a5'] as $slug) {
        inPage(1, $slug, 3 * 24 * 60);
    }
    Bus::fake([AnnounceSitePages::class]);

    $job = new AnnounceSitePages(1, all: true);
    for ($runs = 0; $job !== null && $runs < 10; $runs++) {
        $before = Bus::dispatched(AnnounceSitePages::class)->count();
        inRun($job);
        $job = Bus::dispatched(AnnounceSitePages::class)->slice($before)->first();
    }

    expect($runs)->toBe(3)
        ->and(array_map(fn (array $call): int => count($call['urlList']), inCalls()))->toBe([2, 2, 1])
        ->and(inUrls())->toBe(array_map(fn (string $slug): string => 'https://congty-an.vn/'.$slug, ['a1', 'a2', 'a3', 'a4', 'a5']))
        ->and(Cache::get(AnnounceSitePages::sentKey(1)))->toBe(now()->subSeconds(120)->getTimestamp());
});

it('remembers a send only once its last call was taken', function (): void {
    config(['services.indexnow.urls_per_call' => 1]);
    inPage(1, 'a1');
    inPage(1, 'a2');

    inRun(new AnnounceSitePages(1, all: true));

    expect(inCalls())->toHaveCount(1)->and(Cache::get(AnnounceSitePages::sentKey(1)))->toBeNull();
});

it('never asks for more than the protocol allows in one call', function (): void {
    config(['services.indexnow.urls_per_call' => 50000]);
    expect(AnnounceSitePages::perCall())->toBe(10000);
    config(['services.indexnow.urls_per_call' => 0]);
    expect(AnnounceSitePages::perCall())->toBe(1);
});

it('tries again later when the service is busy or cannot be reached, then gives up with one warning', function (?int $status, array $headers, int $wait): void {
    Log::spy();
    inPage(1, 'mot');
    Http::swap(new Factory);
    Http::fake(fn () => $status === null ? throw new ConnectionException('Hết giờ chờ') : Http::response('', $status, $headers));

    inRun(new AnnounceSitePages(1))->assertReleased($wait);
    Log::shouldNotHaveReceived('warning');

    inRun(new AnnounceSitePages(1), attempt: 5)->assertNotReleased()->assertNotFailed();
    Log::shouldHaveReceived('warning')->once();
    expect(Cache::get(AnnounceSitePages::sentKey(1)))->toBeNull();
})->with([
    'too many requests' => [429, [], 300],
    'too many requests, with the wait it asks for' => [429, ['Retry-After' => '1800'], 1800],
    'too many requests, with a wait beyond reason' => [429, ['Retry-After' => '999999'], 21600],
    'a fault of theirs' => [503, [], 300],
    'no connection' => [null, [], 300],
]);

it('stops with one warning when the key or the addresses are refused', function (int $status): void {
    Log::spy();
    inPage(1, 'mot');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('', $status)]);

    inRun(new AnnounceSitePages(1))->assertNotReleased()->assertNotFailed();

    Log::shouldHaveReceived('warning')->once();
    expect(Cache::get(AnnounceSitePages::sentKey(1)))->toBeNull();
})->with([400, 403, 422]);
