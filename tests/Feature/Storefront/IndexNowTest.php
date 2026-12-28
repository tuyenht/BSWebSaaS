<?php

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\RouteSync;
use App\Modules\Forms\Models\Form;
use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Storefront\EdgeCache\CloudflareEdgeCache;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Storefront\IndexNow\AnnounceSitePages;
use App\Modules\Storefront\IndexNow\IndexNowKey;
use App\Modules\Tenancy\Actions\ChangeDefaultSiteLocale;
use App\Modules\Tenancy\Actions\ChooseRunningSpelling;
use App\Modules\Tenancy\Actions\ConfigureSiteLocale;
use App\Modules\Tenancy\Actions\RememberModuleState;
use App\Modules\Tenancy\Actions\SetPrimaryDomain;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\SiteSetting;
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
 * Telling search engines (IndexNow) about a website's public pages: every page until one complete run
 * was taken for where the website stands now (its domain, its languages), the changed ones after that.
 * Only a running website on its own domain with HTTPS on, open to search engines, is ever announced,
 * and each website only with its own key, host and pages.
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

/** A published page at /{slug}, last changed (and its rows last saved) $minutesAgo. */
function inPage(int $site, string $slug, int $minutesAgo = 0, array $entry = [], array $translation = []): int
{
    return app(Tenancy::class)->enter($site, function () use ($slug, $minutesAgo, $entry, $translation): int {
        $at = now()->subMinutes($minutesAgo);
        $page = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => $at, ...$entry]);
        $page->translations()->create(['locale' => 'vi', 'title' => $slug, 'slug' => $slug, 'status' => 'published', 'content_changed_at' => $at, 'body' => ['blocks' => []], ...$translation]);
        $route = SiteRoute::query()->create(['locale' => 'vi', 'path' => '/'.$slug, 'entry_id' => $page->id]);
        DB::table('routes')->where('id', $route->id)->update(['updated_at' => $at]);
        DB::table('entries')->where('id', $page->id)->update(['updated_at' => $at]);
        DB::table('entry_translations')->where('entry_id', $page->id)->update(['updated_at' => $at]);

        return $page->id;
    });
}

/** Runs the job as a worker would: its place free again, a fresh scope, a queue whose release is only recorded. */
function inRun(AnnounceSitePages $job, int $attempt = 1): AnnounceSitePages
{
    app(UniqueLock::class)->release($job);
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

/** Nothing is queued any more: the jobs the set-up queued are gone, and their place is free. */
function inEmptyQueue(): void
{
    Bus::dispatched(AnnounceSitePages::class)->each(fn (AnnounceSitePages $job) => app(UniqueLock::class)->release($job));
    Bus::fake([AnnounceSitePages::class, PurgeEdgeLine::class]);
    forgetEdgePurgeLine();
}

/** @return list<int> the site of each queued job */
function inQueued(): array
{
    return Bus::dispatched(AnnounceSitePages::class)->map(fn (AnnounceSitePages $job): int => $job->siteId)->values()->all();
}

/** A complete run was taken earlier for the site as it stands now: from here on only changes go. */
function inAnnounced(int $site, string $host, string $default = 'vi', array $public = ['vi']): void
{
    DB::connection('pgsql_admin')->table('site_settings')->insert([
        'site_id' => $site, 'group_name' => 'indexnow', 'key' => 'announced', 'created_at' => now(), 'updated_at' => now(),
        'value' => json_encode(['host' => $host, 'default' => $default, 'public' => $public]),
    ]);
}

/** @return array<string, mixed>|null what the last complete run covered */
function inCovered(int $site): ?array
{
    return app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->where('group_name', 'indexnow')->where('key', 'announced')->first()?->value);
}

/** The service answers every call with this status from now on; the calls made so far are forgotten. */
function inAnswers(int $status, array $headers = []): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake(['api.indexnow.org/*' => Http::response('', $status, $headers)]);
}

/** The site's own choice on being found by search engines, as the settings screen saves it. */
function inIndexable(int $site, bool $open): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'seo', 'key' => 'config'], ['value' => ['indexable' => $open]]));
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

    expect(inQueued())->toBe([1, 2]);
    Bus::assertDispatched(AnnounceSitePages::class, fn (AnnounceSitePages $job): bool => $job->delay === 600);
});

it('queues the next job once the waiting one has started', function (): void {
    inPage(1, 'mot');
    app(UniqueLock::class)->release(Bus::dispatched(AnnounceSitePages::class)->first()); // what a worker does as it starts
    inPage(1, 'hai');

    expect(inQueued())->toBe([1, 1]);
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
    expect(inQueued())->toBe([1]);
});

it('announces every page once an own domain becomes the primary, chosen by the platform or by hand', function (Closure $choose): void {
    inPage(1, 'nam-ngoai', 300 * 24 * 60);
    inEmptyQueue();
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('hostname', 'congty-an.vn')->update(['is_primary' => false]);
    $admin->table('domains')->where('hostname', 'a.test')->update(['is_primary' => true]);

    app(Tenancy::class)->enter(1, function () use ($choose): void {
        $choose();
        expect(inQueued())->toBe([]);
    });

    expect(inQueued())->toBe([1]);
    inRun(Bus::dispatched(AnnounceSitePages::class)->first());
    expect(inUrls())->toBe(['https://congty-an.vn/nam-ngoai']);
})->with([
    'by the platform, as HTTPS came on' => [fn () => app(SetPrimaryDomain::class)->overPlatformSubdomain('congty-an.vn')],
    'by hand' => [fn () => app(SetPrimaryDomain::class)->handle('congty-an.vn')],
]);

it('announces every page again when the primary moves to the other spelling', function (): void {
    inPage(1, 'nam-ngoai', 300 * 24 * 60);
    inAnnounced(1, 'congty-an.vn');
    inEmptyQueue();
    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 1, 'hostname' => 'www.congty-an.vn', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => true, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    app(Tenancy::class)->enter(1, fn () => app(ChooseRunningSpelling::class)->handle('www.congty-an.vn'));
    expect(inQueued())->toBe([1]);
    inRun(Bus::dispatched(AnnounceSitePages::class)->first());

    expect(inUrls())->toBe(['https://www.congty-an.vn/nam-ngoai'])
        ->and(inCovered(1)['host'])->toBe('www.congty-an.vn');
});

it('announces every page again when a website comes back to its own domain from its platform subdomain', function (): void {
    inPage(1, 'nam-ngoai', 300 * 24 * 60);
    inAnnounced(1, 'congty-an.vn');
    foreach (['a.test', 'congty-an.vn'] as $primary) {
        app(Tenancy::class)->enter(1, fn () => app(SetPrimaryDomain::class)->handle($primary));
        inRun(new AnnounceSitePages(1));
    }

    expect(inCalls())->toHaveCount(1)->and(inUrls())->toBe(['https://congty-an.vn/nam-ngoai']);
});

it('queues an announcement when the website opens to search engines or its languages change', function (Closure $change): void {
    DB::connection('pgsql_admin')->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => false, 'created_at' => now(), 'updated_at' => now()]);

    app(Tenancy::class)->enter(1, $change);

    expect(inQueued())->toBe([1]);
})->with([
    'opened to search engines' => [fn () => SiteSetting::query()->create(['group_name' => 'seo', 'key' => 'config', 'value' => ['indexable' => true]])],
    'a language made public' => [fn () => app(ConfigureSiteLocale::class)->handle('en', true, true)],
    'another default language' => [fn () => app(ChangeDefaultSiteLocale::class)->handle('en')],
]);

it('queues the changes of a website that opens again or whose domain is back, and no other notice', function (): void {
    event(new DomainNeedsAttention(1, 'failing', ['congty-an.vn']));
    event(new DomainNeedsAttention(1, 'secured', ['congty-an.vn']));
    expect(inQueued())->toBe([]);

    event(new PublicSiteChanged(1));
    event(new DomainNeedsAttention(2, 'recovered', ['congty-binh.vn']));
    expect(inQueued())->toBe([1, 2]);
});

it('queues nothing from a request of a website that still goes by its platform subdomain', function (): void {
    request()->attributes->set(ResolvedHost::class, new ResolvedHost(1, true, true, 'a.test'));
    inPage(1, 'mot');
    expect(inQueued())->toBe([]);

    inPage(2, 'hai');    // another website than the request's: not judged by it
    request()->attributes->set(ResolvedHost::class, new ResolvedHost(1, true, true, 'congty-an.vn'));
    app()->forgetScopedInstances();
    inPage(1, 'ba');
    expect(inQueued())->toBe([2, 1]);
});

it('queues and sends nothing while switched off', function (): void {
    config(['services.indexnow.enabled' => false]);
    inPage(1, 'mot');
    event(new PublicSiteChanged(1));
    event(new DomainNeedsAttention(1, 'recovered', ['congty-an.vn']));
    inRun(new AnnounceSitePages(1));   // queued before the switch went off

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

    inRun(new AnnounceSitePages(1));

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

    inRun(new AnnounceSitePages(1));
    inRun(new AnnounceSitePages(2));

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

    inRun(new AnnounceSitePages(1));

    expect($level)->toBe(0);
});

// ── Which pages ─────────────────────────────────────────────────────────────────────────────────

it('sends every page until one complete run was taken, then only the changes', function (): void {
    inPage(1, 'nam-ngoai', 300 * 24 * 60);
    inPage(1, 'cu', 60);
    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/cu', 'https://congty-an.vn/nam-ngoai'])
        ->and(inCovered(1))->toEqual(['host' => 'congty-an.vn', 'default' => 'vi', 'public' => ['vi']])
        ->and(inCovered(2))->toBeNull();

    $this->travel(30)->minutes();
    inPage(1, 'vua-dang');
    inRun(new AnnounceSitePages(1));

    expect(inCalls()[1]['urlList'])->toBe(['https://congty-an.vn/vua-dang']);
});

it('remembers what it covered without another announcement or a purge of the pages', function (): void {
    inPage(1, 'mot');
    inEmptyQueue();
    app()->instance(EdgeCache::class, new CloudflareEdgeCache('zone', 'token'));

    inRun(new AnnounceSitePages(1));
    DB::connection('pgsql_admin')->table('site_settings')->insert(['site_id' => 1, 'group_name' => 'seo', 'key' => 'config', 'value' => json_encode(['indexable' => false]), 'created_at' => now(), 'updated_at' => now()]);
    inRun(new AnnounceSitePages(1));

    expect(inCovered(1))->toBeNull()->and(inCalls())->toHaveCount(1)->and(inQueued())->toBe([]);
    Bus::assertNotDispatched(PurgeEdgeLine::class);
    expect(edgeLineSites())->toBe([]);
});

it('sends every page of a website that was hidden from search engines and opens', function (bool $announcedBefore): void {
    inPage(1, 'nam-ngoai', 300 * 24 * 60);
    if ($announcedBefore) {
        inAnnounced(1, 'congty-an.vn');
    }
    inIndexable(1, false);
    inRun(new AnnounceSitePages(1));
    Http::assertNothingSent();
    expect(inCovered(1))->toBeNull();

    inIndexable(1, true);
    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/nam-ngoai']);
})->with(['hidden as its domain came on' => false, 'announced, then hidden' => true]);

it('sends every page again once a website that was out of service runs again', function (): void {
    inPage(1, 'cu', 300 * 24 * 60);
    inAnnounced(1, 'congty-an.vn');
    $site = static fn (string $status) => DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);

    $site('suspended');
    inRun(new AnnounceSitePages(1));
    Http::assertNothingSent();
    expect(inCovered(1))->toBeNull();

    $site('active');
    inRun(new AnnounceSitePages(1));
    expect(inUrls())->toBe(['https://congty-an.vn/cu']);
});

it('sends every page again once its languages change', function (Closure $change, array $urls): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('site_locales')->insert(['site_id' => 1, 'locale' => 'en', 'is_default' => false, 'enabled' => true, 'is_public' => false, 'created_at' => now(), 'updated_at' => now()]);
    $id = inPage(1, 'lien-he', 300 * 24 * 60);
    app(Tenancy::class)->enter(1, function () use ($id): void {
        $at = now()->subDays(300);
        Entry::query()->findOrFail($id)->translations()->create(['locale' => 'en', 'title' => 'Contact', 'slug' => 'contact', 'status' => 'published', 'content_changed_at' => $at, 'body' => ['blocks' => []]]);
        $route = SiteRoute::query()->create(['locale' => 'en', 'path' => '/contact', 'entry_id' => $id]);
        DB::table('routes')->where('id', $route->id)->update(['updated_at' => $at]);
        DB::table('entry_translations')->where('entry_id', $id)->update(['updated_at' => $at]);
    });
    inAnnounced(1, 'congty-an.vn');

    app(Tenancy::class)->enter(1, $change);
    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe($urls);
})->with([
    'a language made public' => [fn () => app(ConfigureSiteLocale::class)->handle('en', true, true), ['https://congty-an.vn/en/contact', 'https://congty-an.vn/lien-he']],
    'another default language' => [fn () => app(ChangeDefaultSiteLocale::class)->handle('en'), ['https://congty-an.vn/contact', 'https://congty-an.vn/vi/lien-he']],
]);

it('sends only what changed since the last successful send', function (): void {
    inAnnounced(1, 'congty-an.vn');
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
    inAnnounced(1, 'congty-an.vn');
    inPage(1, 'hom-qua', 23 * 60);
    inPage(1, 'tuan-truoc', 7 * 24 * 60);

    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/hom-qua']);
});

it('calls nobody when no page changed, and keeps the moment of the last send', function (): void {
    inAnnounced(1, 'congty-an.vn');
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
    inAnnounced(1, 'congty-an.vn');
    $moved = inPage(1, 'ten-cu', 600);
    $gone = inPage(1, 'bo-di', 600);
    $draft = inPage(1, 'nhap-bo-di', 600, entry: ['status' => 'draft', 'published_at' => null]);
    $product = app(Tenancy::class)->enter(1, function (): Product {
        $product = Product::query()->create(['status' => 'published', 'published_at' => now()->subDay()]);
        $product->translations()->create(['locale' => 'vi', 'name' => 'Máy tiện', 'slug' => 'may-tien']);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/may-tien', 'product_id' => $product->id]);

        return $product;
    });
    Cache::put(AnnounceSitePages::sentKey(1), now()->subMinutes(30)->getTimestamp());
    app(Tenancy::class)->enter(1, function () use ($moved, $gone, $draft, $product): void {
        app(RouteSync::class)->sync(Entry::query()->findOrFail($moved), 'vi', 'ten-moi');
        Entry::query()->findOrFail($gone)->delete();
        Entry::query()->findOrFail($draft)->delete();
        Product::query()->findOrFail($product->id)->delete();
    });

    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/bo-di', 'https://congty-an.vn/may-tien', 'https://congty-an.vn/ten-cu', 'https://congty-an.vn/ten-moi']);
});

it('never sends the address of a trashed thank-you page, nor of a trashed product with no text in that language', function (): void {
    inAnnounced(1, 'congty-an.vn');
    $thanks = inPage(1, 'cam-on', 600);
    Cache::put(AnnounceSitePages::sentKey(1), now()->subMinutes(30)->getTimestamp());
    app(Tenancy::class)->enter(1, function () use ($thanks): void {
        $page = Entry::query()->findOrFail($thanks);
        Form::query()->create(['key' => 'lien-he', 'status' => 'active', 'settings' => ['redirect_entry' => $page->ulid]]);
        $product = Product::query()->create(['status' => 'published', 'published_at' => now()->subDay()]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/san-pham/chua-co-chu', 'product_id' => $product->id]);
        $product->delete();
        $page->delete();
    });

    inRun(new AnnounceSitePages(1));

    Http::assertNothingSent();
});

it('never sends an address a page had only while it was a draft', function (): void {
    inAnnounced(1, 'congty-an.vn');
    $page = inPage(1, 'ten-nhap', 600, entry: ['status' => 'draft', 'published_at' => null]);
    Cache::put(AnnounceSitePages::sentKey(1), now()->subMinutes(60)->getTimestamp());
    $sync = fn (string $slug) => app(Tenancy::class)->enter(1, fn () => app(RouteSync::class)->sync(Entry::query()->findOrFail($page), 'vi', $slug));

    $this->travel(-40)->minutes();
    $sync('ten-that');
    $this->travel(20)->minutes();
    app(Tenancy::class)->enter(1, fn () => Entry::query()->findOrFail($page)->update(['status' => 'published', 'published_at' => now()]));
    $this->travel(20)->minutes();
    $sync('ten-moi');

    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/ten-moi', 'https://congty-an.vn/ten-that']);
});

it('announces a page that was taken down and published again with its old date', function (): void {
    inAnnounced(1, 'congty-an.vn');
    $page = inPage(1, 'tro-lai', 600);
    inPage(1, 'dung-yen', 600);
    Cache::put(AnnounceSitePages::sentKey(1), now()->subMinutes(30)->getTimestamp());
    foreach (['archived', 'published'] as $status) {
        app(Tenancy::class)->enter(1, fn () => Entry::query()->findOrFail($page)->update(['status' => $status]));
    }

    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/tro-lai']);
});

// ── Sending ─────────────────────────────────────────────────────────────────────────────────────

it('sends a large website in calls of the allowed size, one job a call, each address once', function (): void {
    config(['services.indexnow.urls_per_call' => 2]);
    foreach (['a1', 'a2', 'a3', 'a4', 'a5'] as $slug) {
        inPage(1, $slug, 3 * 24 * 60);
    }
    Bus::fake([AnnounceSitePages::class]);

    $job = new AnnounceSitePages(1);
    for ($runs = 0; $job !== null && $runs < 10; $runs++) {
        $before = Bus::dispatched(AnnounceSitePages::class)->count();
        inRun($job);
        $job = Bus::dispatched(AnnounceSitePages::class)->slice($before)->first();
    }

    expect($runs)->toBe(3)
        ->and(array_map(fn (array $call): int => count($call['urlList']), inCalls()))->toBe([2, 2, 1])
        ->and(inUrls())->toBe(array_map(fn (string $slug): string => 'https://congty-an.vn/'.$slug, ['a1', 'a2', 'a3', 'a4', 'a5']))
        ->and(Cache::get(AnnounceSitePages::sentKey(1)))->toBe(now()->subSeconds(120)->getTimestamp())
        ->and(inCovered(1)['host'])->toBe('congty-an.vn');
});

it('starts a whole-website run over when the website moved between two of its calls', function (): void {
    config(['services.indexnow.urls_per_call' => 1]);
    inPage(1, 'a1', 3 * 24 * 60);
    inPage(1, 'a2', 3 * 24 * 60);
    Bus::fake([AnnounceSitePages::class]);

    inRun(new AnnounceSitePages(1));
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'congty-an.vn')->update(['hostname' => 'congty-an.com']);
    inRun($next = Bus::dispatched(AnnounceSitePages::class)->last());
    inRun(Bus::dispatched(AnnounceSitePages::class)->last());

    expect($next->after)->not->toBeNull()
        ->and(array_column(inCalls(), 'urlList'))->toBe([['https://congty-an.vn/a1'], ['https://congty-an.com/a1'], ['https://congty-an.com/a2']])
        ->and(inCovered(1)['host'])->toBe('congty-an.com');
});

it('remembers a send only once its last call was taken', function (): void {
    config(['services.indexnow.urls_per_call' => 1]);
    inPage(1, 'a1');
    inPage(1, 'a2');

    inRun(new AnnounceSitePages(1));

    expect(inCalls())->toHaveCount(1)->and(Cache::get(AnnounceSitePages::sentKey(1)))->toBeNull()->and(inCovered(1))->toBeNull();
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

    $this->travel($wait)->seconds();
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

it('stops with one warning when the key is refused, and tries the same pages again at the next change', function (int $status): void {
    Log::spy();
    inPage(1, 'nam-ngoai', 300 * 24 * 60);
    inAnswers($status);

    inRun(new AnnounceSitePages(1))->assertNotReleased()->assertNotFailed();

    Log::shouldHaveReceived('warning')->once();
    expect(Cache::get(AnnounceSitePages::sentKey(1)))->toBeNull()->and(inCovered(1))->toBeNull();

    inAnswers(200);
    $this->travel(3)->days();
    inPage(1, 'moi');
    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/moi', 'https://congty-an.vn/nam-ngoai']);
})->with([400, 403]);

it('moves on after the addresses are refused, so one bad address never blocks the website', function (bool $announcedBefore): void {
    Log::spy();
    if ($announcedBefore) {
        inAnnounced(1, 'congty-an.vn');
    }
    inPage(1, 'dia-chi-hong', 10);
    inAnswers(422);

    inRun(new AnnounceSitePages(1))->assertNotReleased()->assertNotFailed();

    Log::shouldHaveReceived('warning')->once();
    expect(Cache::get(AnnounceSitePages::sentKey(1)))->toBe(now()->subSeconds(120)->getTimestamp())
        ->and(inCovered(1)['host'])->toBe('congty-an.vn');

    inAnswers(200);
    $this->travel(30)->minutes();
    inPage(1, 'moi');
    inRun(new AnnounceSitePages(1));

    expect(inUrls())->toBe(['https://congty-an.vn/moi']);
})->with(['its first whole run' => false, 'a run of changes' => true]);

it('works on the queue kept apart for slow receivers, within its supervisor\'s time', function (): void {
    $job = new AnnounceSitePages(1);

    expect($job->queue)->toBe('tracking')
        ->and(config('horizon.defaults.supervisor-tracking.queue'))->toBe(['tracking'])
        ->and($job->timeout)->toBeLessThan(config('horizon.defaults.supervisor-tracking.timeout'));
});

it('holds every website back while the service is busy or down, without using up their tries', function (?int $status, ?string $asked, int $seconds): void {
    inPage(1, 'mot');
    inPage(2, 'hai');
    inEmptyQueue();
    Http::swap(new Factory);
    Http::fake(fn () => $status === null ? throw new ConnectionException('Hết giờ chờ') : Http::response('', $status, $asked === null ? [] : ['Retry-After' => $asked]));
    inRun(new AnnounceSitePages(1));

    inAnswers(200);
    inRun(new AnnounceSitePages(2, tried: 1), attempt: 3)->assertNotReleased()->assertNotFailed();

    Http::assertNothingSent();
    $held = Bus::dispatched(AnnounceSitePages::class)->sole();
    // each website at its own second, so they do not all start at once
    expect([$held->siteId, $held->delay, $held->tried])->toBe([2, $seconds + 2, 3]);

    $this->travel($seconds)->seconds();
    inRun($held);
    expect(inUrls())->toBe(['https://congty-binh.vn/hai']);
})->with([
    'no time given' => [429, null, 300],
    'a shorter time' => [429, '45', 45],
    'a longer time' => [429, '900', 900],
    'a time beyond reason' => [429, '999999', 1800],
    'a fault of theirs' => [503, null, 300],
    'no connection' => [null, null, 300],
]);

it('counts the tries made before it was held back', function (): void {
    Log::spy();
    inPage(1, 'mot');
    inAnswers(503);

    inRun(new AnnounceSitePages(1, tried: 3), attempt: 1)->assertReleased(10800);
    $this->travel(10800)->seconds();
    inRun(new AnnounceSitePages(1, tried: 3), attempt: 2)->assertNotReleased();

    Log::shouldHaveReceived('warning')->once();
});

it('keeps only the state of modules allowed to', function (): void {
    app(Tenancy::class)->enter(1, fn () => app(RememberModuleState::class)->handle('email', 'config', ['host' => 'x']));
})->throws(LogicException::class);
