<?php

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Storefront\EdgeCache\CloudflareEdgeCache;
use App\Modules\Storefront\EdgeCache\EdgeCachePurges;
use App\Modules\Storefront\EdgeCache\EdgePurgeLine;
use App\Modules\Storefront\EdgeCache\EdgePurgePace;
use App\Modules\Storefront\EdgeCache\EdgePurgeRefused;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/*
 * Every website's purge waits in one line (EdgePurgeLine) and leaves it only when Cloudflare took the
 * call that purged it: many websites to a call, at one shared pace, a write made while a purge runs
 * purged again, a refusal or a killed worker losing nothing, and one name or website that cannot be
 * purged never holding up the others.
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

/** Cloudflare answering every call with success, or a call by host as $onHosts says: false for a rate limit, or another status. */
function edgeAnswers(?Closure $onHosts = null): void
{
    Http::fake(function (Request $request) use ($onHosts) {
        $answer = isset($request['hosts']) && $onHosts !== null ? $onHosts($request['hosts']) : true;
        $status = is_int($answer) ? $answer : ($answer === false ? 429 : 200);

        return Http::response(['success' => $status === 200], $status);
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

/** $seconds pass, 15 at a time, with a run of the job for as long as one more makes a call. $each runs first each time. */
function passEdgeLine(int $seconds, ?Closure $each = null): void
{
    for ($tick = 0; $tick < intdiv($seconds, 15); $tick++) {
        $each?->__invoke();
        do {
            $calls = count(edgeCalls());
            runEdgeLine();
        } while (count(edgeCalls()) > $calls);
        test()->travel(15)->seconds();
    }
}

/** The tokens left in the pace's bucket at its last use. */
function edgeTokens(): float
{
    return (float) Redis::hget(EdgePurgePace::KEY, 'tokens');
}

/** Take every token there is now. */
function emptyEdgePace(): void
{
    while (app(EdgePurgePace::class)->take() === 0) {
    }
}

/** The latest PurgeEdgeHosts job queued, as a worker would hold it. */
function latestSweep(): PurgeEdgeHosts
{
    return Bus::dispatched(PurgeEdgeHosts::class)->last()->withFakeQueueInteractions();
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
    $line = app(EdgePurgeLine::class);

    (new PurgeEdgeHosts(['a.test']))->handle($edge, $pace, $line);
    (new PurgeEdgeHosts(['a.test']))->handle($edge, $pace, $line);
    Bus::assertNotDispatched(PurgeEdgeHosts::class);

    $job = (new PurgeEdgeHosts(['b.test']))->withFakeQueueInteractions();
    $job->job->attempts = 3;
    $job->handle($edge, $pace, $line);
    $job->assertNotReleased();
    Bus::assertDispatched(PurgeEdgeHosts::class, fn (PurgeEdgeHosts $again): bool => $again->hosts === ['b.test'] && $again->delay >= 15 && $again->delay <= 45 && $again->earlierTries === 2);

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

it('gives a website with more than 100 hosts calls of its own, a token each, done only when all of them went', function (): void {
    $this->freezeTime();
    moreHosts(2, 150, 'ten');
    $calls = 0;
    edgeAnswers(function () use (&$calls): bool {
        return ++$calls !== 3; // the second of the big website's two calls cannot be taken
    });
    $line = app(EdgePurgeLine::class);
    $line->queue(1);
    $this->travel(1)->seconds();
    $line->queue(2);

    runEdgeLine(); // site 1 alone: 151 more hosts do not fit
    expect(edgeTokens())->toBe(19.0);
    runEdgeLine();
    runEdgeLine();
    expect(array_map(count(...), edgeCalls()))->toBe([1, 100, 51])
        ->and(edgeTokens())->toBe(17.0)
        ->and(edgeLineSites())->toBe([2]);

    $this->travel(60)->seconds();
    runEdgeLine(); // goes on with the part that is missing
    expect(array_map(count(...), edgeCalls()))->toBe([1, 100, 51, 51])
        ->and(array_unique(array_merge(...edgeCalls())))->toHaveCount(152)
        ->and(edgeLineMembers())->toBe([]);
});

it('purges a website that needs more calls than the bucket holds, a call at a time, without holding up an edit of another', function (): void {
    config(['storefront.edge_cache.purge_burst' => 2]);
    $this->freezeTime();
    moreHosts(2, 350, 'ten');
    edgeAnswers();
    $line = app(EdgePurgeLine::class);
    $line->queue(2);

    runEdgeLine();
    $line->queue(1);
    runEdgeLine();
    expect(array_map(count(...), edgeCalls()))->toBe([100, 1]);

    passEdgeLine(120);

    expect(array_map(count(...), edgeCalls()))->toEqualCanonicalizing([100, 1, 100, 100, 51])
        ->and(array_unique(array_merge(...edgeCalls())))->toHaveCount(352)
        ->and(edgeLineMembers())->toBe([]);
});

it('purges all of a big website again when it is written between its calls', function (): void {
    moreHosts(2, 150, 'ten');
    $line = app(EdgePurgeLine::class);
    $calls = 0;
    edgeAnswers(function () use ($line, &$calls): void {
        if (++$calls === 2) {
            $line->queue(2);
        }
    });
    $line->queue(2);

    drainEdgeLine();

    expect(array_map(count(...), edgeCalls()))->toBe([100, 51, 100, 51])->and(edgeLineMembers())->toBe([]);
});

it('lets one name the edge refuses hold up none of 250 good websites, nor a later edit', function (): void {
    $this->freezeTime();
    edgeAnswers(fn (array $hosts): int => in_array('a.test', $hosts, true) ? 400 : 200);
    $line = app(EdgePurgeLine::class);
    $line->queue(1); // a.test, the refused one, waits longest
    foreach (manyWebsites(250) as $id) {
        $line->queue($id);
    }

    passEdgeLine(240);

    $good = array_filter(edgeCalls(), fn (array $hosts): bool => ! in_array('a.test', $hosts, true));
    expect(edgeLineSites())->toBe([1])
        ->and(array_unique(array_merge(...$good)))->toHaveCount(250)
        // refused with 99 others, with nine, then alone: not again before its wait is over
        ->and(array_map(count(...), array_values(array_filter(edgeCalls(), fn (array $hosts): bool => in_array('a.test', $hosts, true)))))->toBe([100, 10, 1])
        ->and(count(edgeCalls()))->toBeLessThanOrEqual(20 + 16) // the burst, and four a minute
        ->and(edgeCalls('files'))->toBe([]);

    $line->queue(101);
    Bus::fake([PurgeEdgeLine::class]);
    runEdgeLine();
    expect(array_last(edgeCalls()))->toBe(['w101.test'])->and(edgeLineSites())->toBe([1]);
    // nothing is put off: the one run queued looks at what is left, at once
    expect(Bus::dispatched(PurgeEdgeLine::class)->sole()->delay)->toBeNull();
});

it('calls for a refused website no more often than its wait allows, however often it is edited', function (): void {
    $this->freezeTime();
    $minute = 0;
    $at = [];
    $refuse = true;
    edgeAnswers(function () use (&$minute, &$at, &$refuse): int {
        $at[] = $minute;

        return $refuse ? 422 : 200;
    });
    for (; $minute < 200; $minute++) {
        app(EdgePurgeLine::class)->queue(1);
        runEdgeLine();
        $this->travel(1)->minutes();
    }
    expect($at)->toBe([0, 5, 15, 35, 75, 135, 195]);

    // once it goes through, it is a website like any other again
    $refuse = false;
    $this->travel(1)->hours();
    runEdgeLine();
    expect(edgeLineMembers())->toBe([]);
    app(EdgePurgeLine::class)->queue(1);
    app(EdgePurgeLine::class)->queue(2);
    runEdgeLine();
    expect(array_last(edgeCalls()))->toBe(['a.test', 'b.test']);
});

it('purges the good names of a website whose other name is refused', function (): void {
    $this->freezeTime();
    moreHosts(1, 1, 'xau'); // xau-1.test
    edgeAnswers(fn (array $hosts): int => in_array('xau-1.test', $hosts, true) ? 400 : 200);
    app(EdgePurgeLine::class)->queue(1);

    passEdgeLine(30);

    expect(edgeCalls())->toBe([['a.test', 'xau-1.test'], ['a.test', 'xau-1.test'], ['a.test'], ['xau-1.test']])
        ->and(edgeLineMembers())->toBe(['h:xau-1.test', 's:1']);
});

it('clears a thousand waiting websites in full calls after the edge was away for half an hour', function (): void {
    $this->freezeTime();
    $away = true;
    edgeAnswers(function () use (&$away): int {
        return $away ? 503 : 200;
    });
    foreach (manyWebsites(1000) as $id) {
        app(EdgePurgeLine::class)->add($id);
    }
    passEdgeLine(1800);
    $before = count(edgeCalls());
    expect($before)->toBeLessThanOrEqual(9); // after 1, 2, 3, 4, then every 5 minutes

    $away = false;
    passEdgeLine(360);

    expect(array_map(count(...), array_slice(edgeCalls(), $before)))->toBe(array_fill(0, 10, 100))
        ->and(edgeLineMembers())->toBe([]);
});

it('gives what goes apart a turn when edits use every token for ten minutes, and the edits all the others', function (): void {
    config(['storefront.edge_cache.purge_burst' => 6]);
    $this->freezeTime();
    manyWebsites(1);
    edgeAnswers(fn (array $hosts): int => in_array('a.test', $hosts, true) ? 400 : 200);
    $line = app(EdgePurgeLine::class);
    $line->queue(1);
    $line->queue(2);
    runEdgeLine(); // refused: a.test and b.test go apart
    emptyEdgePace();
    $this->travel(15)->seconds();
    $edit = fn () => $line->queue(101);

    passEdgeLine(570, $edit);
    expect(array_merge(...array_slice(edgeCalls(), 1)))->toBe(array_fill(0, 38, 'w101.test'));

    passEdgeLine(180, $edit);
    expect(edgeLineSites())->not->toContain(2)
        ->and(count(array_filter(array_slice(edgeCalls(), 39), fn (array $hosts): bool => $hosts === ['w101.test'])))->toBeGreaterThanOrEqual(9);
});

it('lets one run at a time call: a second one makes no call, takes no token, counts nothing, and comes back', function (): void {
    $this->freezeTime();
    $during = null;
    edgeAnswers(function () use (&$during): bool {
        if ($during === null) {
            app(EdgePurgeLine::class)->queue(2);
            $state = fn (): array => [edgeTokens(), Redis::get('edge_purge:failures'), Redis::get('edge_purge:kick'), edgeLineMembers()];
            $before = $state();
            Bus::fake([PurgeEdgeLine::class]);
            $during = true;
            runEdgeLine();
            expect($state())->toBe($before)
                ->and(Bus::dispatched(PurgeEdgeLine::class)->sole()->delay)->toBe(2);
            Bus::fake([PurgeEdgeLine::class]);
        }

        return false;
    });
    app(EdgePurgeLine::class)->queue(1);

    releaseEdgeLineLock();
    runEdgeLine();

    expect(edgeCalls())->toHaveCount(1)
        ->and((int) Redis::get('edge_purge:failures'))->toBe(1)
        ->and(edgeTokens())->toBe(19.0)
        ->and(Redis::exists('edge_purge:lease'))->toBe(0);
});

it('gives the line back only to the run that holds it, also after a run that broke', function (): void {
    $line = app(EdgePurgeLine::class);
    $owner = $line->lease();
    expect($owner)->toBeString()->and($line->lease())->toBeNull();
    $line->release('another');
    expect($line->lease())->toBeNull();
    $line->release($owner);

    edgeAnswers();
    $line->queue(1);
    $broken = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$broken): void {
        if ($broken && str_contains($sql, '"domains"')) {
            throw new RuntimeException('No database');
        }
    });
    expect(fn () => runEdgeLine())->toThrow(RuntimeException::class);
    $broken = false;
    runEdgeLine();
    expect(edgeCalls())->toBe([['a.test']]);
});

it('never holds the line longer than the longest wait when the clock was ahead', function (): void {
    $line = app(EdgePurgeLine::class);
    $this->freezeTime();
    $this->travel(50)->minutes();
    $line->postponed(['s:1' => '1']);
    $line->add(1);
    $line->refused(['s:1']);
    $this->travelBack();
    $this->freezeTime();

    expect($line->holdMs())->toBe(300_000)
        ->and($line->take()['members'])->toBe([]); // within its longest wait
    $this->travel(-2)->hours();
    expect($line->take()['members'])->toHaveKey('s:1');
});

it('purges a member left in one of the two sets only', function (string $key, bool $whole): void {
    edgeAnswers();
    $line = app(EdgePurgeLine::class);
    $line->queue(1);
    $line->queue(2);
    $whole ? Redis::del($key) : Redis::zrem($key, 's:1');

    expect($line->waiting())->toBeTrue();
    drainEdgeLine();

    expect(collect(edgeCalls())->flatten()->sort()->values()->all())->toBe(['a.test', 'b.test'])
        ->and($line->waiting())->toBeFalse();
})->with([
    'no waiting time' => ['edge_purge:since', false],
    'no version' => ['edge_purge:line', false],
    'every waiting time gone' => ['edge_purge:since', true],
    'every version gone' => ['edge_purge:line', true],
]);

it('does not call while Valkey refuses the pace, and calls when it is back', function (): void {
    Exceptions::fake();
    edgeAnswers();
    Redis::set(EdgePurgePace::KEY, 'not a bucket');
    app(EdgePurgeLine::class)->queue(1);
    Bus::fake([PurgeEdgeLine::class]);
    runEdgeLine();

    Http::assertNothingSent();
    Exceptions::assertReportedCount(1);
    expect(Bus::dispatched(PurgeEdgeLine::class)->sole()->delay)->toBe(30);

    Redis::del(EdgePurgePace::KEY);
    runEdgeLine();
    expect(edgeCalls())->toBe([['a.test']])->and(edgeLineMembers())->toBe([]);
});

it('lets a sweep that waited ten minutes use the last token, and keeps when it began to wait', function (): void {
    config(['storefront.edge_cache.purge_burst' => 6]);
    $this->freezeTime();
    edgeAnswers();
    $edge = app(EdgeCache::class);
    $pace = app(EdgePurgePace::class);
    $line = app(EdgePurgeLine::class);
    $start = now()->getTimestamp();
    $oneToken = function (): void {
        emptyEdgePace();
        test()->travel(15)->seconds();
    };

    $oneToken();
    (new PurgeEdgeHosts(['b.test']))->withFakeQueueInteractions()->handle($edge, $pace, $line);
    expect(latestSweep()->waitingSince)->toBe($start + 15);

    $this->travel(500)->seconds();
    $oneToken();
    latestSweep()->handle($edge, $pace, $line);
    expect(edgeCalls())->toBe([])->and(latestSweep()->waitingSince)->toBe($start + 15);

    $this->travel(100)->seconds();
    $oneToken();
    latestSweep()->handle($edge, $pace, $line);
    expect(edgeCalls())->toBe([['b.test']])->and(Bus::dispatched(PurgeEdgeHosts::class))->toHaveCount(2);
});

it('says once that a sweep has waited an hour, and goes on waiting', function (): void {
    Exceptions::fake();
    Log::spy();
    $this->freezeTime();
    edgeAnswers();
    $run = function (PurgeEdgeHosts $job): void {
        emptyEdgePace();
        $job->handle(app(EdgeCache::class), app(EdgePurgePace::class), app(EdgePurgeLine::class));
    };

    $run((new PurgeEdgeHosts(['b.test']))->withFakeQueueInteractions());
    $this->travel(59)->minutes();
    $run(latestSweep());
    Exceptions::assertReportedCount(0);

    foreach ([1, 1, 60] as $minutes) {
        $this->travel($minutes)->minutes();
        $run(latestSweep());
    }
    Exceptions::assertReportedCount(1);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['hosts'] === ['b.test']);

    $this->travel(1)->minutes();
    latestSweep()->handle(app(EdgeCache::class), app(EdgePurgePace::class), app(EdgePurgeLine::class));
    expect(edgeCalls())->toBe([['b.test']]);
});

it('hands a sweep\'s call the edge refused to the line, which purges the good names', function (): void {
    $this->freezeTime();
    edgeAnswers(fn (array $hosts): int => in_array('xau.test', $hosts, true) ? 400 : 200);
    $job = (new PurgeEdgeHosts(['a.test', 'xau.test', 'b.test']))->withFakeQueueInteractions();
    $job->handle(app(EdgeCache::class), app(EdgePurgePace::class), app(EdgePurgeLine::class));
    $job->assertNotReleased();
    Bus::assertDispatched(PurgeEdgeLine::class);

    passEdgeLine(30);

    expect(array_slice(edgeCalls(), 2))->toEqualCanonicalizing([['a.test'], ['b.test'], ['xau.test']])
        ->and(edgeLineMembers())->toBe(['h:xau.test']);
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
    expect($line->take()['members'])->toHaveKey('s:1'); // taken, then the worker died: nothing is done()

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

    expect(array_keys($line->take()['members']))->toBe(['s:1', 's:2']);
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

it('names the refused hosts in the alarm, timed from when they began to wait', function (): void {
    Log::spy();
    Exceptions::fake();
    $this->freezeTime();
    edgeAnswers(fn (array $hosts): int => in_array('a.test', $hosts, true) ? 400 : 200);
    app(EdgePurgeLine::class)->queue(1);
    runEdgeLine();
    $this->travel(6)->minutes();
    runEdgeLine(); // refused again: it waits anew, but not from now
    $this->travel(5)->minutes();
    app(EdgePurgeLine::class)->queue(1);

    $this->artisan('storefront:purge-edge-waiting');

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context === ['hosts' => ['a.test'], 'refused' => ['a.test']]);
});

it('raises the alarm with the members when their hosts cannot be read, and counts it raised only once logged', function (): void {
    Exceptions::fake();
    $broken = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$broken): void {
        if ($broken && str_contains($sql, '"domains"')) {
            throw new RuntimeException('No database');
        }
    });
    $logged = [];
    Log::shouldReceive('error')->twice()->andReturnUsing(function (string $message, array $context) use (&$logged): void {
        $logged[] = $context['hosts'];
        if (count($logged) === 1) {
            throw new RuntimeException('The log is full');
        }
    });
    app(EdgePurgeLine::class)->add(1);
    $this->travel(11)->minutes();

    expect(fn () => $this->artisan('storefront:purge-edge-waiting')->run())->toThrow(RuntimeException::class);
    $this->artisan('storefront:purge-edge-waiting')->run();
    $this->artisan('storefront:purge-edge-waiting')->run();

    expect($logged)->toBe([['s:1'], ['s:1']]);
    Bus::assertDispatched(PurgeEdgeLine::class);
    Exceptions::assertReported(EdgePurgeRefused::class);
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
