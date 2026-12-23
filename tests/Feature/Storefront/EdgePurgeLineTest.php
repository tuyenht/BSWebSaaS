<?php

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Storefront\EdgeCache\CloudflareEdgeCache;
use App\Modules\Storefront\EdgeCache\EdgeCachePurges;
use App\Modules\Storefront\EdgeCache\EdgePurgeLine;
use App\Modules\Storefront\EdgeCache\EdgePurgePace;
use App\Modules\Storefront\EdgeCache\PurgeEdgeHosts;
use App\Modules\Storefront\EdgeCache\PurgeEdgeLine;
use App\Modules\Storefront\EdgeCache\PurgeSiteEdgeCache;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

/*
 * Every website's purge waits in one line (EdgePurgeLine) and leaves it only when Cloudflare took the
 * call that purged it: many websites to a call, at one shared pace, a write made while a purge runs
 * purged again, a refusal or a killed worker losing nothing.
 */

beforeEach(function (): void {
    seedTenancy(); // sites 1 (a.test) and 2 (b.test)
    Cache::flush();
    forgetEdgePurgeLine();
    config(['tenancy.base_domains' => ['test']]);
    app()->instance(EdgeCache::class, new CloudflareEdgeCache('zone', 'token'));
    app()->forgetInstance(EdgeCachePurges::class);
    Bus::fake([PurgeEdgeLine::class, PurgeEdgeHosts::class]);
});

/** Cloudflare answering every call with success, or refusing the calls by host while $refuse says so. */
function edgeAnswers(?Closure $onHosts = null): void
{
    Http::fake(function (Request $request) use ($onHosts) {
        $ok = isset($request['hosts']) && $onHosts !== null ? $onHosts($request['hosts']) !== false : true;

        return $ok ? Http::response(['success' => true]) : Http::response(['success' => false], 429);
    });
}

/** @return list<list<string>> the names of each call of one kind, in order */
function edgeCalls(string $kind = 'hosts'): array
{
    return Http::recorded()->map(fn (array $pair): ?array => $pair[0]->data()[$kind] ?? null)->filter()->values()->all();
}

/** $count more websites, ids from 101, each with one host in the zone. */
function manyWebsites(int $count): array
{
    $admin = DB::connection('pgsql_admin');
    $sites = $domains = [];
    foreach (range(101, 100 + $count) as $id) {
        $sites[] = ['id' => $id, 'ulid' => sprintf('MANY%022d', $id), 'tenant_id' => 1, 'name' => "W{$id}", 'status' => 'active', 'created_at' => now(), 'updated_at' => now()];
        $domains[] = ['site_id' => $id, 'hostname' => "w{$id}.test", 'kind' => 'subdomain', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()];
    }
    foreach ($sites as $site) {
        $admin->statement('insert into sites (id, ulid, tenant_id, name, status, created_at, updated_at) overriding system value values (?, ?, ?, ?, ?, ?, ?)', array_values($site));
    }
    $admin->table('domains')->insert($domains);

    return array_column($sites, 'id');
}

/** The hosts of one website. */
function moreHosts(int $siteId, int $count, string $prefix): void
{
    DB::connection('pgsql_admin')->table('domains')->insert(array_map(fn (int $n): array => [
        'site_id' => $siteId, 'hostname' => "{$prefix}-{$n}.test", 'kind' => 'subdomain', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ], range(1, $count)));
}

/** Runs of the job until the line is empty (at most $most). */
function drainEdgeLine(int $most = 20): void
{
    for ($run = 0; $run < $most && app(EdgePurgeLine::class)->waiting(); $run++) {
        runEdgeLine();
    }
}

it('purges 250 websites in three calls, every host once', function (): void {
    edgeAnswers();
    $line = app(EdgePurgeLine::class);
    foreach (manyWebsites(250) as $id) {
        $line->queue($id);
    }
    Bus::assertDispatchedTimes(PurgeEdgeLine::class, 1);

    drainEdgeLine();

    expect(array_map(count(...), edgeCalls()))->toBe([100, 100, 50])
        ->and(array_unique(array_merge(...edgeCalls())))->toHaveCount(250)
        ->and(edgeLineMembers())->toBe([]);
});

it('purges a website written twenty times in one call', function (): void {
    edgeAnswers();
    foreach (range(1, 20) as $ignored) {
        app(EdgePurgeLine::class)->queue(1);
    }

    drainEdgeLine();

    expect(edgeCalls())->toBe([['a.test']]);
});

it('purges again a website written while its purge ran', function (): void {
    $line = app(EdgePurgeLine::class);
    $written = false;
    edgeAnswers(function () use ($line, &$written): void {
        if (! $written) {
            $written = true;
            $line->queue(1); // the same millisecond or not, it is a newer write
        }
    });
    $this->freezeTime();
    $line->queue(1);
    $line->queue(2);

    runEdgeLine();

    expect(edgeLineSites())->toBe([1]); // site 2 is done; site 1 was written after it was taken

    runEdgeLine();
    expect(edgeCalls())->toBe([['a.test', 'b.test'], ['a.test']])->and(edgeLineMembers())->toBe([]);
});

it('keeps everything on a refusal, purges the home pages once, and empties the line at the next success', function (): void {
    $refuse = true;
    edgeAnswers(function () use (&$refuse): bool {
        return ! $refuse;
    });
    $line = app(EdgePurgeLine::class);
    $line->queue(1);
    $line->queue(2);

    $waits = [];
    foreach (range(1, 7) as $try) {
        Bus::fake([PurgeEdgeLine::class]);
        runEdgeLine();
        $waits[] = Bus::dispatched(PurgeEdgeLine::class)->sole()->delay;
        $this->travel(end($waits))->seconds();
    }

    expect($waits)->toBe([60, 120, 180, 240, 300, 300, 300])
        ->and(edgeCalls('files'))->toBe([['https://a.test/', 'https://b.test/']])
        ->and(edgeLineSites())->toBe([1, 2]);

    $refuse = false;
    runEdgeLine();
    expect(edgeLineMembers())->toBe([]);

    // the wait starts again from the shortest
    $refuse = true;
    $line->queue(1);
    Bus::fake([PurgeEdgeLine::class]);
    runEdgeLine();
    expect(Bus::dispatched(PurgeEdgeLine::class)->sole()->delay)->toBe(60)
        ->and(edgeCalls('files'))->toHaveCount(2);
});

it('waits out a refusal before it calls again, whoever queued the job', function (): void {
    edgeAnswers(fn (): bool => false);
    app(EdgePurgeLine::class)->queue(1);
    runEdgeLine();
    app(EdgePurgeLine::class)->queue(2);
    Bus::fake([PurgeEdgeLine::class]);
    runEdgeLine();

    expect(edgeCalls())->toHaveCount(1)->and(Bus::dispatched(PurgeEdgeLine::class)->sole()->delay)->toBe(60);
});

it('lets a burst through, then one call per pace, and queues itself for the next token without spending it', function (): void {
    config(['storefront.edge_cache.purge_burst' => 3, 'storefront.edge_cache.purge_pace_seconds' => 15]);
    edgeAnswers();
    $this->freezeTime();
    $line = app(EdgePurgeLine::class);
    foreach (range(1, 3) as $ignored) {
        $line->queue(1);
        runEdgeLine();
    }
    expect(edgeCalls())->toHaveCount(3);

    $line->queue(1);
    Bus::fake([PurgeEdgeLine::class]);
    runEdgeLine();
    expect(edgeCalls())->toHaveCount(3)
        ->and(Bus::dispatched(PurgeEdgeLine::class)->sole()->delay)->toBe(15)
        ->and(edgeLineSites())->toBe([1]);

    $this->travel(15)->seconds();
    runEdgeLine();
    expect(edgeCalls())->toHaveCount(4)->and(edgeLineMembers())->toBe([]);
});

it('keeps tokens for the line from a sweep, which queues itself again without using up a try', function (): void {
    config(['storefront.edge_cache.purge_burst' => 7]);
    edgeAnswers();
    $this->freezeTime();
    $pace = app(EdgePurgePace::class);
    $edge = app(EdgeCache::class);

    (new PurgeEdgeHosts(['a.test']))->handle($edge, $pace);
    (new PurgeEdgeHosts(['a.test']))->handle($edge, $pace);
    Bus::assertNotDispatched(PurgeEdgeHosts::class);

    $job = (new PurgeEdgeHosts(['b.test']))->withFakeQueueInteractions();
    $job->job->attempts = 3;
    $job->handle($edge, $pace);
    $job->assertNotReleased();
    Bus::assertDispatched(PurgeEdgeHosts::class, fn (PurgeEdgeHosts $again): bool => $again->hosts === ['b.test'] && $again->delay === 15 && $again->earlierTries === 2);

    // five tokens are left, all for the sites' own edits
    foreach (range(1, 5) as $ignored) {
        app(EdgePurgeLine::class)->queue(1);
        runEdgeLine();
    }
    expect(edgeCalls())->toHaveCount(7);
});

it('purges a host a website no longer has, never one outside the zone, and finishes a website with none', function (): void {
    edgeAnswers();
    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 1, 'hostname' => 'congty-an.vn', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $line = app(EdgePurgeLine::class);
    $line->queue(1, ['CU.a.test.', 'congty-cu.vn']);
    $line->queue(999); // a website that is gone

    drainEdgeLine();

    expect(edgeCalls())->toHaveCount(1)
        ->and(edgeCalls()[0])->toEqualCanonicalizing(['a.test', 'cu.a.test'])
        ->and(edgeLineMembers())->toBe([]);
});

it('calls nothing when nothing waiting has a host in the zone', function (): void {
    edgeAnswers();
    app(EdgePurgeLine::class)->queue(999, ['congty-cu.vn']);

    runEdgeLine();

    Http::assertNothingSent();
    expect(edgeLineMembers())->toBe([]);
});

it('gives a website with more than 100 hosts calls of its own, done only when all of them went', function (): void {
    moreHosts(2, 150, 'ten');
    $calls = 0;
    edgeAnswers(function () use (&$calls): bool {
        return ++$calls !== 3; // the second of the big website's two calls is refused
    });
    $line = app(EdgePurgeLine::class);
    $line->queue(1);
    $this->travel(1)->seconds();
    $line->queue(2);

    runEdgeLine(); // site 1 alone: 151 more hosts do not fit
    runEdgeLine();
    expect(array_map(count(...), edgeCalls()))->toBe([1, 100, 51])->and(edgeLineSites())->toBe([2]);

    $this->travel(60)->seconds();
    drainEdgeLine();
    expect(array_map(count(...), edgeCalls()))->toBe([1, 100, 51, 100, 51])->and(edgeLineMembers())->toBe([]);
});

it('still purges for a per-website job queued before the line', function (): void {
    edgeAnswers();

    app()->call([new PurgeSiteEdgeCache(1, ['cu.a.test']), 'handle']);
    Bus::assertDispatched(PurgeEdgeLine::class);
    drainEdgeLine();

    expect(edgeCalls()[0])->toEqualCanonicalizing(['a.test', 'cu.a.test']);
});

it('purges what a killed worker had taken, once the scheduled run queues a job', function (): void {
    edgeAnswers();
    $line = app(EdgePurgeLine::class);
    $line->queue(1);
    expect($line->take(100))->toHaveKey('s:1'); // taken, then the worker died: nothing is done()

    releaseEdgeLineLock(); // the job that died had started, so its lock is gone
    Bus::fake([PurgeEdgeLine::class]);
    $this->artisan('storefront:purge-edge-waiting')->assertSuccessful();
    Bus::assertDispatched(PurgeEdgeLine::class);

    drainEdgeLine();
    expect(edgeCalls())->toBe([['a.test']])->and(edgeLineMembers())->toBe([]);

    releaseEdgeLineLock();
    Bus::fake([PurgeEdgeLine::class]);
    $this->artisan('storefront:purge-edge-waiting')->assertSuccessful();
    Bus::assertNothingDispatched();
});

it('asks for a job again when the one it asked for never started', function (): void {
    $line = app(EdgePurgeLine::class);

    expect($line->add(1))->toBeTrue()->and($line->add(2))->toBeFalse();
    $line->started();
    expect($line->add(2))->toBeTrue();
});

it('takes the member waiting longest first, however often a later one is written', function (): void {
    $line = app(EdgePurgeLine::class);
    $line->add(1);
    $this->travel(1)->seconds();
    $line->add(2);
    $this->travel(1)->seconds();
    $line->add(1);

    expect(array_keys($line->take(1)))->toBe(['s:1']);
});

it('raises the alarm once for what waits more than ten minutes, again half an hour later', function (): void {
    Exceptions::fake();
    app(EdgePurgeLine::class)->add(1);
    $this->travel(11)->minutes();

    $this->artisan('storefront:purge-edge-waiting');
    $this->artisan('storefront:purge-edge-waiting');
    Exceptions::assertReportedCount(1);

    $this->travel(31)->minutes();
    $this->artisan('storefront:purge-edge-waiting');
    Exceptions::assertReportedCount(2);
});

it('never fails the write when Valkey refuses the line: it reports and queues the website\'s own job', function (): void {
    Exceptions::fake();
    Bus::fake([PurgeSiteEdgeCache::class]);
    Redis::set('edge_purge:line', 'not a sorted set');

    app(EdgePurgeLine::class)->queue(1, ['cu.a.test']);

    Bus::assertDispatched(PurgeSiteEdgeCache::class, fn (PurgeSiteEdgeCache $job): bool => $job->siteId === 1 && $job->alsoHosts === ['cu.a.test']);
    Exceptions::assertReportedCount(1);
});

it('does not queue a delayed run on a synchronous queue, which could not hold it back', function (): void {
    edgeAnswers(fn (): bool => false);
    app(EdgePurgeLine::class)->queue(1);
    Bus::fake([PurgeEdgeLine::class]);
    releaseEdgeLineLock();

    $job = new PurgeEdgeLine;
    $queued = Mockery::mock(Job::class);
    $queued->shouldReceive('getConnectionName')->andReturn('sync');
    $job->setJob($queued);
    app()->call([$job, 'handle']);

    Bus::assertNotDispatched(PurgeEdgeLine::class);
    expect(edgeLineSites())->toBe([1]);
});
