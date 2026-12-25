<?php

use App\Modules\Cms\Models\Entry;
use App\Modules\Storefront\EdgeCache\EdgeCachePurges;
use App\Modules\Storefront\Http\Controllers\RecordEntryView;
use App\Modules\Storefront\Models\PageViewDaily;
use App\Modules\Storefront\Support\PageViewCounter;
use App\Modules\Storefront\Support\PageViewStart;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/*
 * A website's page views per day: every view the beacon counts is buffered in Valkey under its
 * quarter hour, page-views:flush adds the buffer to page_view_daily under the website's own calendar
 * day, keeps what it could not write for the next run and never writes a view twice, and
 * page-views:prune keeps the last 400 days of each website's own calendar.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) / 2 (b.test)
    seedHomepage(1, 'Mở đầu Ân Vĩnh');
    seedHomepage(2, 'Mở đầu Bình Định');
    Cache::flush();
    pvdForget();
});

afterEach(function (): void {
    pvdForget();
    $this->travelBack();
});

/** Empty both view buffers of the test sites (and of site 999, which does not exist) and the day counting began: both outlive a test's tables. */
function pvdForget(): void
{
    $keys = ['page_views:dirty'];
    foreach ([1, 2, 999] as $site) {
        array_push($keys, "page_views:{$site}", "page_views:flushing:{$site}", "page_views:applying:{$site}", "entry_views:{$site}");
    }
    Redis::del(...$keys);
    DB::table('platform_settings')->where('group_name', PageViewStart::GROUP)->delete();
}

/** The stored moment counting began, as the dashboard reads it. */
function pvdStart(): ?string
{
    [$sql, $bindings] = PageViewStart::expression();

    return PageViewStart::from(DB::selectOne("select ({$sql}) as at", $bindings)->at)?->toIso8601ZuluString();
}

/** The site's rows as day → views, read inside its own context. */
function pvdRows(int $site): array
{
    return app(Tenancy::class)->enter($site, function (): array {
        $rows = [];
        foreach (PageViewDaily::query()->orderBy('day')->get(['id', 'day', 'views']) as $row) {
            $rows[$row->day->toDateString()] = $row->views;
        }

        return $rows;
    });
}

/** The site's buffered views, all quarter hours together. */
function pvdBuffered(int $site): int
{
    return array_sum(array_map(intval(...), Redis::hgetall("page_views:{$site}")));
}

function pvdZone(int $site, string $zone): void
{
    app(Tenancy::class)->enter($site, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'general', 'key' => 'timezone'], ['value' => ['tz' => $zone]]));
}

function pvdHome(int $site): string
{
    return app(Tenancy::class)->enter($site, fn (): string => Entry::query()->firstOrFail()->ulid);
}

function pvdAt(string $utc): int
{
    return CarbonImmutable::parse($utc, 'UTC')->getTimestamp();
}

/** Rows of $site on these days, one view each, written past the app. @param  list<string>  $days */
function pvdSeed(int $site, array $days): void
{
    DB::connection('pgsql_admin')->table('page_view_daily')->insert(array_map(fn (string $day): array => ['site_id' => $site, 'day' => $day, 'views' => 1], $days));
}

it('counts a view of the beacon for the website’s day and for the entry, and writes no daily row itself', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-13 10:00', 'Asia/Ho_Chi_Minh'));
    $ulid = pvdHome(1);
    $daily = [];
    DB::listen(function ($query) use (&$daily): void {
        if (str_contains($query->sql, 'page_view_daily')) {
            $daily[] = $query->sql;
        }
    });

    $response = $this->post('http://a.test/_view/'.$ulid)->assertNoContent();
    $this->post('http://a.test/_view/'.$ulid)->assertNoContent();

    expect($daily)->toBe([])
        ->and($response->headers->getCookies())->toBe([])
        ->and(Redis::hgetall('page_views:1'))->toEqual([(string) intdiv(pvdAt('2026-11-13 03:00'), 900) => '2'])
        ->and(pvdBuffered(2))->toBe(0);

    $this->artisan('entries:flush-views')->assertSuccessful();
    $this->artisan('page-views:flush')->expectsOutputToContain('Flushed 1 page view row(s) on 1 site(s), 0 failed.')->assertSuccessful();

    expect(pvdRows(1))->toBe(['2026-11-13' => 2])
        ->and(pvdRows(2))->toBe([])
        ->and(app(Tenancy::class)->enter(1, fn (): int => Entry::query()->firstOrFail()->view_count))->toBe(2);
});

it('counts nothing for a crawler, a draft, an unknown entry or another website’s entry', function (): void {
    $draft = app(Tenancy::class)->enter(1, fn (): string => Entry::query()->create(['type' => 'page', 'status' => 'draft'])->ulid);

    $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])
        ->post('http://a.test/_view/'.pvdHome(1))->assertNoContent();
    $this->flushHeaders();
    $this->post('http://a.test/_view/'.$draft)->assertNoContent();
    $this->post('http://a.test/_view/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNoContent();
    $this->post('http://a.test/_view/'.pvdHome(2))->assertNoContent();

    expect(pvdBuffered(1))->toBe(0)
        ->and(pvdBuffered(2))->toBe(0)
        ->and(Redis::smembers('page_views:dirty'))->toBe([]);
});

it('counts nothing for a visitor past the limit', function (): void {
    $ulid = pvdHome(1);
    for ($i = 0; $i < RecordEntryView::MAX_ATTEMPTS; $i++) {
        $this->post('http://a.test/_view/'.$ulid)->assertNoContent();
    }
    $this->post('http://a.test/_view/'.$ulid)->assertStatus(429);

    expect(pvdBuffered(1))->toBe(RecordEntryView::MAX_ATTEMPTS);
});

it('answers the visitor as usual when the counters cannot reach Valkey', function (): void {
    $ulid = pvdHome(1);
    $config = config('database.redis');
    $down = new class(app(), Arr::pull($config, 'client', 'phpredis'), $config) extends RedisManager
    {
        /** @var list<string> */
        public array $refused = [];

        public function __call($method, $parameters)
        {
            $this->refused[] = strtolower($method);

            throw new RuntimeException('Valkey went away');
        }
    };
    $real = app('redis');
    app()->instance('redis', $down);
    Redis::clearResolvedInstance('redis');
    try {
        $this->post('http://a.test/_view/'.$ulid)->assertNoContent();
    } finally {
        app()->instance('redis', $real);
        Redis::clearResolvedInstance('redis');
    }

    expect($down->refused)->toBe(['hincrby', 'eval'])   // the entry's count, then the website's
        ->and(pvdBuffered(1))->toBe(0);
});

it('files the views on both sides of midnight under the website’s own day', function (string $zone, string $before, string $after): void {
    pvdZone(1, $zone);
    $counter = app(PageViewCounter::class);
    $counter->record(1, pvdAt($before));
    $counter->record(1, pvdAt($after));
    $counter->record(1, pvdAt($after));

    $this->artisan('page-views:flush')->assertSuccessful();

    expect(pvdRows(1))->toBe(['2026-11-13' => 1, '2026-11-14' => 2]);
})->with([
    'Vietnam, UTC+7' => ['Asia/Ho_Chi_Minh', '2026-11-13 16:59:59', '2026-11-13 17:00:00'],
    'Nepal, UTC+5:45' => ['Asia/Kathmandu', '2026-11-13 18:14:59', '2026-11-13 18:15:00'],
    'west of UTC, 3:30 behind' => ['America/St_Johns', '2026-11-14 03:29:59', '2026-11-14 03:30:00'],
]);

it('files every quarter hour of a day of 23 or 25 hours under that day', function (string $from, int $hours, array $rows): void {
    pvdZone(1, 'America/New_York');
    $counter = app(PageViewCounter::class);
    for ($i = 0; $i < ($hours + 2) * 4; $i++) {   // from an hour before the day to an hour after it
        $counter->record(1, pvdAt($from) + $i * PageViewCounter::SLOT_SECONDS);
    }

    $this->artisan('page-views:flush')->assertSuccessful();

    expect(pvdRows(1))->toBe($rows);
})->with([
    'the clock goes forward' => ['2026-03-08 04:00', 23, ['2026-03-07' => 4, '2026-03-08' => 92, '2026-03-09' => 4]],
    'the clock goes back' => ['2026-11-01 03:00', 25, ['2026-10-31' => 4, '2026-11-01' => 100, '2026-11-02' => 4]],
]);

it('stops a day’s count at the most the column holds, and still writes the other days', function (): void {
    DB::connection('pgsql_admin')->table('page_view_daily')->insert(['site_id' => 1, 'day' => '2026-11-13', 'views' => PageViewDaily::MAX_VIEWS - 1]);
    $slot = fn (string $utc): string => (string) intdiv(pvdAt($utc), PageViewCounter::SLOT_SECONDS);
    Redis::hmset('page_views:1', [
        $slot('2026-11-13 03:00') => 5,
        $slot('2026-11-14 03:00') => PageViewDaily::MAX_VIEWS + 5,   // more than the column holds in one go
        $slot('2026-11-15 03:00') => 2,
    ]);
    Redis::sadd('page_views:dirty', '1');

    $this->artisan('page-views:flush')->expectsOutputToContain('Flushed 3 page view row(s) on 1 site(s), 0 failed.')->assertSuccessful();

    expect(pvdRows(1))->toBe(['2026-11-13' => PageViewDaily::MAX_VIEWS, '2026-11-14' => PageViewDaily::MAX_VIEWS, '2026-11-15' => 2]);
});

it('files a view under the timezone the website has when the buffer is written', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-13 18:30', 'UTC'));   // already the 14th in Vietnam
    $this->post('http://a.test/_view/'.pvdHome(1))->assertNoContent();
    pvdZone(1, 'UTC');

    $this->artisan('page-views:flush')->assertSuccessful();

    expect(pvdRows(1))->toBe(['2026-11-13' => 1]);
});

it('sums the quarter hours of a day into one row, and a second run adds to it', function (): void {
    $counter = app(PageViewCounter::class);
    foreach (['01:00', '01:10', '01:20', '05:00', '16:00'] as $clock) {   // one day in Vietnam
        $counter->record(1, pvdAt("2026-11-13 {$clock}"));
    }
    $counter->record(2, pvdAt('2026-11-13 05:00'));
    expect(Redis::hlen('page_views:1'))->toBe(4);

    $this->artisan('page-views:flush')->expectsOutputToContain('Flushed 2 page view row(s) on 2 site(s), 0 failed.')->assertSuccessful();
    $counter->record(1, pvdAt('2026-11-13 16:10'));
    $this->artisan('page-views:flush')->assertSuccessful();
    $this->artisan('page-views:flush')->expectsOutputToContain('Flushed 0 page view row(s) on 0 site(s), 0 failed.')->assertSuccessful();

    expect(pvdRows(1))->toBe(['2026-11-13' => 6])
        ->and(pvdRows(2))->toBe(['2026-11-13' => 1])
        ->and(Redis::exists('page_views:1', 'page_views:2', 'page_views:flushing:1', 'page_views:applying:1'))->toBe(0);
});

it('keeps the views it could not write and writes them once later, the other websites meanwhile', function (): void {
    $counter = app(PageViewCounter::class);
    $at = pvdAt('2026-11-13 03:00');
    $counter->record(1, $at);
    $counter->record(1, $at);
    $counter->record(2, $at);

    $failing = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failing): void {
        if ($failing && str_starts_with(ltrim($sql), 'insert into page_view_daily') && ($bindings[0] ?? null) === 1) {
            throw new RuntimeException('database unavailable');
        }
    });

    $this->artisan('page-views:flush')->expectsOutputToContain('on 1 site(s), 1 failed.')->assertFailed();
    expect(pvdRows(1))->toBe([])->and(pvdRows(2))->toBe(['2026-11-13' => 1]);

    $counter->record(1, $at + 60);   // a view meanwhile
    $failing = false;
    $this->artisan('page-views:flush')->assertSuccessful();
    $this->artisan('page-views:flush')->assertSuccessful();   // the live hash the first run left waiting

    expect(pvdRows(1))->toBe(['2026-11-13' => 3])
        ->and(pvdRows(2))->toBe(['2026-11-13' => 1])
        ->and(Redis::exists('page_views:1', 'page_views:flushing:1', 'page_views:applying:1'))->toBe(0)
        ->and(Redis::smembers('page_views:dirty'))->toBe([]);
});

it('drops a field the counter never writes, and the views of a website that no longer exists', function (): void {
    Redis::hincrby('page_views:1', 'nonsense', 5);
    Redis::hincrby('page_views:1', '-7', 5);
    Redis::sadd('page_views:dirty', '1');
    app(PageViewCounter::class)->record(999, pvdAt('2026-11-13 03:00'));

    $this->artisan('page-views:flush')->expectsOutputToContain('Dropped the page views of 1 site(s) that no longer exist.')->assertSuccessful();

    expect(pvdRows(1))->toBe([])
        ->and(Redis::exists('page_views:1', 'page_views:999', 'page_views:flushing:999', 'page_views:applying:999'))->toBe(0);
});

it('holds a month of quarter hours of a website before the cap drops one', function (): void {
    $counter = app(PageViewCounter::class);
    $first = pvdAt('2026-10-01 00:00');
    $slots = [];
    for ($i = 0; $i < 31 * 24 * 4 - 1; $i++) {
        $slots[(string) (intdiv($first, 900) + $i)] = 1;
    }
    Redis::hmset('page_views:1', $slots);

    $counter->record(1, pvdAt('2026-10-31 23:59'));   // the month's last quarter hour
    $counter->record(1, pvdAt('2026-11-01 00:00'));   // one more: past the cap
    $counter->record(1, $first);                      // a quarter hour already there still counts

    expect(Redis::hlen('page_views:1'))->toBe(PageViewCounter::FIELD_CAP)
        ->and(pvdBuffered(1))->toBe(PageViewCounter::FIELD_CAP + 1);
});

it('writes a website’s waiting days with one statement and a fixed number of queries', function (): void {
    $counter = app(PageViewCounter::class);
    for ($i = 0; $i < 200; $i++) {   // 200 quarter hours over three days
        $counter->record(1, pvdAt('2026-11-10 20:00') + $i * PageViewCounter::SLOT_SECONDS);
    }
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->artisan('page-views:flush')->assertSuccessful();

    // once a run: the day counting began; per website: its context, the check of it (strict here, a
    // sample in production), the timezone, the upsert
    expect(count($queries))->toBeLessThanOrEqual(5)
        ->and(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'page_view_daily')))->toHaveCount(1)
        ->and(array_sum(pvdRows(1)))->toBe(200);
});

it('writes down when counting began on its first run, without a visitor too, and never again', function (): void {
    expect(pvdStart())->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-12-24 05:00', 'UTC'));
    $this->artisan('page-views:flush')->assertSuccessful();
    expect(pvdStart())->toBe('2026-12-24T05:00:00Z');

    $this->travelTo(CarbonImmutable::parse('2026-12-25 05:00', 'UTC'));
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    $this->artisan('page-views:flush')->assertSuccessful();

    expect($statements)->toHaveCount(1)
        ->and(pvdStart())->toBe('2026-12-24T05:00:00Z')
        ->and(DB::table('platform_settings')->where('group_name', PageViewStart::GROUP)->count())->toBe(1);
});

it('reads no start from a value that is not a moment', function (mixed $stored): void {
    expect(PageViewStart::from($stored))->toBeNull();
})->with([null, '', 'soon', 7]);

it('purges nothing from the edge cache when the views are written or removed', function (): void {
    $edge = edgeCacheRecorder();
    pvdSeed(1, ['2020-01-01']);
    app(PageViewCounter::class)->record(1, pvdAt('2026-11-13 03:00'));

    $this->artisan('page-views:flush')->assertSuccessful();
    $this->artisan('page-views:prune')->expectsOutputToContain('Removed 1 page view row(s)')->assertSuccessful();

    expect($edge->calls)->toBe([])
        ->and(EdgeCachePurges::writesPublicTable('insert into page_view_daily (site_id) values (?)'))->toBeFalse();
});

it('keeps the last 400 days, today included, and touches no newer row of any website', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'UTC'));
    $ago = fn (int $days): string => CarbonImmutable::parse('2026-12-24', 'UTC')->subDays($days)->toDateString();
    pvdSeed(1, [$ago(0), $ago(399), $ago(400), $ago(401), $ago(500), $ago(900), $ago(901)]);
    pvdSeed(2, [$ago(0), $ago(1), $ago(399)]);
    $deletes = 0;
    DB::listen(function ($query) use (&$deletes): void {
        $deletes += str_starts_with($query->sql, 'delete from "page_view_daily"') ? 1 : 0;
    });

    $this->artisan('page-views:prune', ['--batch' => 2])->expectsOutputToContain('Removed 5 page view row(s) older than 400 days on 2 site(s), 0 failed.')->assertSuccessful();

    expect(array_keys(pvdRows(1)))->toBe([$ago(399), $ago(0)])
        ->and(array_keys(pvdRows(2)))->toBe([$ago(399), $ago(1), $ago(0)])
        ->and($deletes)->toBe(4);   // 2 + 2 + 1 rows of the first website, one look at the second
});

it('counts the 400 days back from each website’s own today', function (): void {
    pvdZone(2, 'UTC');
    $this->travelTo(CarbonImmutable::parse('2026-12-23 18:30', 'UTC'));   // already the 24th in Vietnam
    $day = CarbonImmutable::parse('2026-12-23', 'UTC')->subDays(399)->toDateString();
    pvdSeed(1, [$day]);
    pvdSeed(2, [$day]);

    $this->artisan('page-views:prune')->assertSuccessful();

    expect(pvdRows(1))->toBe([])
        ->and(pvdRows(2))->toBe([$day => 1]);
});

it('goes on with the other websites when one website’s old rows cannot be removed', function (): void {
    pvdSeed(1, ['2020-01-01']);
    pvdSeed(2, ['2020-01-01']);
    DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
        if (str_starts_with($sql, 'delete from "page_view_daily"') && in_array(1, $bindings, true)) {
            throw new RuntimeException('database unavailable');
        }
    });

    $this->artisan('page-views:prune')->expectsOutputToContain('Removed 1 page view row(s) older than 400 days on 1 site(s), 1 failed.')->assertFailed();

    expect(pvdRows(1))->toBe(['2020-01-01' => 1])
        ->and(pvdRows(2))->toBe([]);
});

it('is scheduled: the flush every five minutes, the removal once a day', function (): void {
    $of = fn (string $command) => collect(app(Schedule::class)->events())->filter(fn ($e): bool => str_contains((string) $e->command, $command))->values();
    $flush = $of('page-views:flush');
    $prune = $of('page-views:prune');

    expect($flush)->toHaveCount(1)
        ->and($flush[0]->expression)->toBe('*/5 * * * *')
        ->and($flush[0]->withoutOverlapping)->toBeTrue()
        ->and($flush[0]->expiresAt)->toBe(30)
        ->and($flush[0]->runInBackground)->toBeFalse()
        ->and($prune)->toHaveCount(1)
        ->and($prune[0]->expression)->toBe('0 0 * * *')
        ->and($prune[0]->withoutOverlapping)->toBeTrue();
});
