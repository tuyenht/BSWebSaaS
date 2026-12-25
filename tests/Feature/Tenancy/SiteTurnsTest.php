<?php

use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Support\SiteTurns;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * A nightly walk over every website may have to end in time: the next run goes on after the last
 * website handed out, so each one gets its turn. Without a time budget the walk covers them all and
 * leaves the stored position alone.
 */

const TURN_JOB = 'test:turns';

const TURN_COMMANDS = ['forms:placements', 'cms:reconcile-category-counts', 'cms:reconcile-category-public-counts', 'counters:reconcile'];

beforeEach(function (): void {
    seedTenancy();
    foreach ([TURN_JOB, ...TURN_COMMANDS, 'cms:reconcile-category-public-counts:fill'] as $job) {
        Cache::forget(SiteTurns::cursorKey($job));
    }
});

/** Websites 3, 4 and 5 beside the two seeded ones. */
function turnSites(): void
{
    foreach (['c', 'd', 'e'] as $letter) {
        DB::connection('pgsql_admin')->table('sites')->insert([
            'ulid' => 'SITE'.strtoupper($letter).'000000000000000000001', 'tenant_id' => 1, 'code' => str_repeat($letter, 6),
            'name' => $letter, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

/**
 * One run of the walk in which every website takes $seconds.
 *
 * @return array{0: list<int>, 1: SiteTurns}
 */
function turnRun(?int $minutes, int $seconds = 0, ?Closure $work = null): array
{
    $turns = new SiteTurns(app(Tenancy::class), TURN_JOB, $minutes);
    $seen = [];
    foreach ($turns->walk() as $siteId) {
        $seen[] = $siteId;
        if ($work !== null) {
            $work($siteId);
        }
        test()->travel($seconds)->seconds();
    }

    return [$seen, $turns];
}

function turnCursor(string $job = TURN_JOB): mixed
{
    return Cache::get(SiteTurns::cursorKey($job));
}

it('walks every website without a time budget and leaves the stored position alone', function (): void {
    turnSites();
    Cache::forever(SiteTurns::cursorKey(TURN_JOB), 3);

    [$seen, $turns] = turnRun(null, 3600);

    expect($seen)->toBe([1, 2, 3, 4, 5])
        ->and($turns->stoppedEarly())->toBeFalse()
        ->and(turnCursor())->toEqual(3);
});

it('stops on time and goes on after the last website it took, round to the start', function (): void {
    turnSites();
    Log::spy();

    // 40 s a website in a budget of 1 minute: two a run
    [$first, $turns] = turnRun(1, 40);
    expect($first)->toBe([1, 2])->and($turns->stoppedEarly())->toBeTrue()->and(turnCursor())->toEqual(2);
    Log::shouldHaveReceived('info')->with('Stopped on time; the other websites are left for the next run', ['job' => TURN_JOB, 'sites' => 2])->once();

    expect(turnRun(1, 40)[0])->toBe([3, 4])
        ->and(turnRun(1, 40)[0])->toBe([5, 1])
        ->and(turnCursor())->toEqual(1);
});

it('always hands out one website, however long it takes', function (): void {
    [$seen, $turns] = turnRun(1, 600);

    expect($seen)->toBe([1])->and($turns->stoppedEarly())->toBeTrue()->and(turnCursor())->toEqual(1);
});

it('removes the position once every website was visited, each only once', function (): void {
    turnSites();
    Cache::forever(SiteTurns::cursorKey(TURN_JOB), 3);

    [$seen, $turns] = turnRun(60);

    expect($seen)->toBe([4, 5, 1, 2, 3])
        ->and($turns->stoppedEarly())->toBeFalse()
        ->and($turns->note())->toBe('')
        ->and(turnCursor())->toBeNull();
});

it('gives the turn on past a website whose work failed, and past one that ended the whole run', function (): void {
    turnSites();
    $failing = function (int $siteId): void {
        try {
            throw new RuntimeException("website {$siteId} is broken");
        } catch (RuntimeException) {
        }
    };
    turnRun(1, 60, $failing);
    expect(turnCursor())->toEqual(1);

    expect(fn () => turnRun(10, 0, fn (int $siteId) => $siteId === 4 ? throw new RuntimeException('killed') : null))
        ->toThrow(RuntimeException::class, 'killed')
        ->and(turnCursor())->toEqual(4);

    // the next run starts after it and comes to it last
    expect(turnRun(60)[0])->toBe([5, 1, 2, 3, 4]);
});

it('starts from the first website when the stored position is past the last one', function (): void {
    Cache::forever(SiteTurns::cursorKey(TURN_JOB), 999);

    expect(turnRun(60)[0])->toBe([1, 2]);
});

it('goes on after a website that was deleted', function (): void {
    turnSites();
    Cache::forever(SiteTurns::cursorKey(TURN_JOB), 3);
    DB::connection('pgsql_admin')->table('sites')->where('id', 3)->delete();

    expect(turnRun(60)[0])->toBe([4, 5, 1, 2]);
});

it('refuses a time budget that is not a whole number of minutes', function (string $command, string $minutes): void {
    $this->artisan($command, ['--minutes' => $minutes])
        ->expectsOutput('--minutes must be a whole number of minutes, 1 or more.')
        ->assertExitCode(Command::INVALID);
})->with(TURN_COMMANDS)->with(['0', '-5', 'ten', '1.5', '']);

it('covers every website without a time budget, whatever position is stored', function (string $command): void {
    Cache::forever(SiteTurns::cursorKey($command), 1);

    $this->artisan($command)->expectsOutputToContain('on 2 site(s)')->assertSuccessful();

    expect(turnCursor($command))->toEqual(1);
})->with(TURN_COMMANDS);

it('stops on time and goes on with the next website the next run', function (string $command): void {
    // the clock moves two minutes each time a website's context is entered
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'set_config')) {
            $this->travel(2)->minutes();
        }
    });

    $this->artisan($command, ['--minutes' => 1])->expectsOutputToContain('on 1 site(s)')->assertSuccessful();
    expect(turnCursor($command))->toEqual(1);

    $this->artisan($command, ['--minutes' => '1'])->expectsOutputToContain('Time was up')->assertSuccessful();
    expect(turnCursor($command))->toEqual(2);
})->with(TURN_COMMANDS);

it('fills the public category totals within a time budget too', function (): void {
    $this->artisan('cms:reconcile-category-public-counts', ['--fill' => true, '--minutes' => 5])
        ->expectsOutputToContain('on 2 site(s)')->assertSuccessful();

    expect(turnCursor('cms:reconcile-category-public-counts:fill'))->toBeNull();
});

it('keeps the turn of a fill apart from the nightly pass', function (): void {
    Cache::forever(SiteTurns::cursorKey('cms:reconcile-category-public-counts:fill'), 1);

    $this->artisan('cms:reconcile-category-public-counts', ['--minutes' => 5])->assertSuccessful();
    expect(turnCursor('cms:reconcile-category-public-counts:fill'))->toEqual(1);

    Cache::forever(SiteTurns::cursorKey('cms:reconcile-category-public-counts'), 1);
    $this->artisan('cms:reconcile-category-public-counts', ['--fill' => true, '--minutes' => 5])->assertSuccessful();
    expect(turnCursor('cms:reconcile-category-public-counts'))->toEqual(1)
        ->and(turnCursor('cms:reconcile-category-public-counts:fill'))->toBeNull();
});

it('gives each recount of every website an hour a night', function (string $command, string $options): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, " {$command} "));

    expect($events)->toHaveCount(1)
        ->and((string) $events->first()->command)->toEndWith("{$command} {$options}");
})->with([
    ['forms:placements', '--rolling=10000 --minutes=60'],
    ['cms:reconcile-category-counts', '--minutes=60'],
    ['cms:reconcile-category-public-counts', '--minutes=60'],
    ['counters:reconcile', '--minutes=60'],
]);
