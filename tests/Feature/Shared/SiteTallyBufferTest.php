<?php

use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Shared\Support\SiteTallyBuffer;
use App\Modules\Shared\Support\SiteTallyFlush;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * The buffer every per-website tally shares: each key prefix is its own tally, the field cap stops
 * only new capped fields, and a flush run writes a website's counts once — a failed write is kept
 * for the next run, a claimed buffer left behind is dropped.
 */

beforeEach(function (): void {
    forgetSiteTallies();
});

afterEach(function (): void {
    forgetSiteTallies();
});

/** Delete the test tallies' keys: Valkey is shared by every test and outlives it. */
function forgetSiteTallies(): void
{
    $keys = [];
    foreach (['visits:', 'visits:x:', 'visits[1]:', 'visits1:'] as $prefix) {
        array_push($keys, "{$prefix}dirty", "{$prefix}1", "{$prefix}2", "{$prefix}flushing:1", "{$prefix}flushing:2", "{$prefix}applying:1", "{$prefix}applying:2");
    }
    Redis::del(...$keys);
}

/**
 * One flush run of `buffer`; `write` stands in for the tally's database write.
 *
 * @return array{rows: int, sites: int, failed: int, gone: int}
 */
function runSiteTallyFlush(SiteTallyBuffer $buffer, Closure $write): array
{
    $console = new class extends Command
    {
        protected $name = 'tally:test';
    };
    $console->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));

    return app(SiteTallyFlush::class)->run($buffer, 500, $console, 'test tally', $write);
}

it('keeps two tallies apart, even when one prefix begins with the other', function (): void {
    $short = new SiteTallyBuffer('visits:', 10);
    $long = new SiteTallyBuffer('visits:x:', 10);
    $short->record(1, 'a', false);
    $long->record(2, 'b', false);

    expect($short->dirtyCount())->toBe(1)
        ->and($long->dirtyCount())->toBe(1)
        ->and($short->leftovers())->toBe(['live' => [1], 'taken' => [], 'applying' => []])
        ->and($long->leftovers())->toBe(['live' => [2], 'taken' => [], 'applying' => []])
        ->and($short->popDirty(10))->toBe([1])
        ->and($short->take(2))->toBe(['counts' => [], 'more' => false])
        ->and($long->take(1))->toBe(['counts' => [], 'more' => false])
        ->and($long->popDirty(10))->toBe([2])
        ->and($short->take(1))->toBe(['counts' => ['a' => 1], 'more' => false])
        ->and($long->take(2))->toBe(['counts' => ['b' => 1], 'more' => false])
        ->and($short->leftovers())->toBe(['live' => [], 'taken' => [1], 'applying' => []])
        ->and($long->leftovers())->toBe(['live' => [], 'taken' => [2], 'applying' => []]);
});

it('reads a prefix as literal text when it looks for leftovers', function (): void {
    $bracketed = new SiteTallyBuffer('visits[1]:', 10);
    $bracketed->record(1, 'a', false);
    (new SiteTallyBuffer('visits1:', 10))->record(2, 'a', false);

    expect($bracketed->leftovers())->toBe(['live' => [1], 'taken' => [], 'applying' => []]);
});

it('stops only new capped fields at the cap', function (): void {
    $buffer = new SiteTallyBuffer('visits:', 2);
    $buffer->record(1, 'a', true);
    $buffer->record(1, 'b', true);
    $buffer->record(1, 'c', true);   // new and capped: not counted
    $buffer->record(1, 'a', true);   // there already: counted
    $buffer->record(1, 'd', false);  // not capped: counted

    expect($buffer->take(1)['counts'])->toEqual(['a' => 2, 'b' => 1, 'd' => 1]);
});

it('drops a claimed buffer a run left behind instead of writing it again', function (): void {
    $buffer = new SiteTallyBuffer('visits:', 10);
    $buffer->record(1, 'a', false);
    $buffer->take(1);
    $buffer->claim(1);   // the run stopped during its write
    $written = [];

    $result = runSiteTallyFlush($buffer, function (int $siteId) use (&$written): int {
        $written[] = $siteId;

        return 1;
    });

    expect($written)->toBe([])
        ->and($result)->toBe(['rows' => 0, 'sites' => 0, 'failed' => 0, 'gone' => 0])
        ->and(Redis::exists('visits:1', 'visits:flushing:1', 'visits:applying:1'))->toBe(0);
});

it('writes while the edge cache purges are paused, and only then', function (): void {
    $buffer = new SiteTallyBuffer('visits:', 10);
    $buffer->record(1, 'a', false);
    $paused = [];

    runSiteTallyFlush($buffer, function () use (&$paused): int {
        $paused[] = app(EdgeCachePause::class)->active();

        return 1;
    });

    expect($paused)->toBe([true])->and(app(EdgeCachePause::class)->active())->toBeFalse();
});

it('keeps a failed write and writes it once on the next run', function (): void {
    $buffer = new SiteTallyBuffer('visits:', 10);
    $buffer->record(1, 'a', false);
    $buffer->record(2, 'a', false);
    $failing = true;
    $written = [];
    $write = function (int $siteId, array $counts) use (&$failing, &$written): int {
        if ($siteId === 1 && $failing) {
            throw new RuntimeException('the database went away');
        }
        $written[] = [$siteId, $counts];

        return count($counts);
    };

    expect(runSiteTallyFlush($buffer, $write))->toBe(['rows' => 1, 'sites' => 1, 'failed' => 1, 'gone' => 0])
        ->and($written)->toBe([[2, ['a' => 1]]]);

    $failing = false;
    runSiteTallyFlush($buffer, $write);
    runSiteTallyFlush($buffer, $write);

    expect($written)->toBe([[2, ['a' => 1]], [1, ['a' => 1]]])
        ->and(Redis::exists('visits:1', 'visits:flushing:1', 'visits:applying:1'))->toBe(0)
        ->and($buffer->dirtyCount())->toBe(0);
});
