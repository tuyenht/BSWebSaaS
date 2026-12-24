<?php

use App\Modules\Media\Models\Media;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Tenancy\Console\ReconcileCounters;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Services\SiteCounters;
use App\Modules\Tenancy\Support\SiteTurns;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
 * counters:reconcile recounts every website's running totals from the rows they count and corrects
 * the ones that drifted, logging each correction; a second run finds nothing. Each website is
 * counted inside its own tenant context, so one website's files never reach another's totals.
 */

beforeEach(function (): void {
    seedTenancy();
});

/** Files made straight on the model: no action counts them, as a write path that missed its counter. */
function rcFile(int $site, string $name, int $size, bool $trashed = false): Media
{
    return app(Tenancy::class)->enter($site, function () use ($site, $name, $size, $trashed): Media {
        $media = Media::query()->create([
            'collection' => 'library', 'slug' => $name, 'hash' => hash('sha256', $site.$name),
            'storage_key' => "s{$site}/library/{$name}.png", 'mime' => 'image/png', 'size' => $size,
        ]);
        if ($trashed) {
            $media->delete();
        }

        return $media;
    });
}

/** @return array<string, int> */
function rcTotals(int $site): array
{
    return app(Tenancy::class)->enter($site, fn (): array => app(SiteCounters::class)->read([MediaStorage::BYTES, MediaStorage::TRASH])['values']);
}

it('fills and corrects drifted totals per website, logs each drift, and finds nothing the second time', function (): void {
    rcFile(1, 'a', 1000);
    rcFile(1, 'b', 250, trashed: true);
    rcFile(1, 'c', 5);
    rcFile(2, 'z', 77);
    // site 2 counted too much (a missed purge); site 1 was never counted
    app(Tenancy::class)->enter(2, fn () => app(SiteCounters::class)->add(MediaStorage::BYTES, 9000));

    Log::spy();
    $this->artisan('counters:reconcile', ['--chunk' => 2])->assertSuccessful(); // chunks of 2: three files take two steps

    expect(rcTotals(1))->toBe([MediaStorage::BYTES => 1255, MediaStorage::TRASH => 250])
        ->and(rcTotals(2))->toBe([MediaStorage::BYTES => 77, MediaStorage::TRASH => 0]);
    Log::shouldHaveReceived('warning')->with('Site counter drifted', ['site_id' => 1, 'metric' => MediaStorage::BYTES, 'from' => 0, 'to' => 1255])->once();
    Log::shouldHaveReceived('warning')->with('Site counter drifted', ['site_id' => 2, 'metric' => MediaStorage::BYTES, 'from' => 9000, 'to' => 77])->once();

    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();
});

it('leaves totals that already match untouched', function (): void {
    rcFile(1, 'a', 400);
    app(Tenancy::class)->enter(1, fn () => app(SiteCounters::class)->add(MediaStorage::BYTES, 400));

    Log::spy();
    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();

    Log::shouldNotHaveReceived('warning');
    expect(rcTotals(1))->toBe([MediaStorage::BYTES => 400, MediaStorage::TRASH => 0]);
});

it('holds the lock of the website it corrects from before the recount to the end of the correction, and of no other', function (): void {
    rcFile(1, 'a', 1000);

    // what another run, on a connection of its own, would get when it asks for the lock at that moment
    $free = fn (int $site): bool => (bool) DB::connection('pgsql_admin')
        ->scalar('select pg_try_advisory_xact_lock(hashtextextended(?, 0))', [ReconcileCounters::LOCK.$site]);
    $seen = [];
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$seen, $free): void {
        $step = match (true) {
            str_contains($query, 'r.m0 AS t0') && in_array(MediaStorage::BYTES, $bindings, true) => 'recount',
            str_starts_with($query, 'INSERT INTO site_counters') => 'correction',
            default => null,
        };
        if ($step !== null) {
            $seen[] = [$step, 'site 1' => $free(1), 'site 2' => $free(2)];
        }
    });

    $this->artisan('counters:reconcile')->assertSuccessful();

    expect($seen)->toBe([
        ['recount', 'site 1' => false, 'site 2' => true],
        ['correction', 'site 1' => false, 'site 2' => true],
    ])
        ->and($free(1))->toBeTrue()
        ->and(rcTotals(1))->toBe([MediaStorage::BYTES => 1000, MediaStorage::TRASH => 0]);
});

it('adds nothing when the run it waited for has already corrected the website', function (): void {
    rcFile(1, 'a', 1000);

    // the other run commits its correction while this one waits for the lock
    $waited = 0;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$waited): void {
        if (str_contains($query, 'pg_advisory_xact_lock') && $bindings === [ReconcileCounters::LOCK.'1']) {
            $waited++;
            DB::connection('pgsql_admin')->table('site_counters')
                ->upsert(['site_id' => 1, 'metric' => MediaStorage::BYTES, 'subject_id' => 0, 'value' => 1000, 'updated_at' => now()], ['site_id', 'metric', 'subject_id'], ['value']);
        }
    });

    $this->artisan('counters:reconcile')->expectsOutputToContain('corrected 0')->assertSuccessful();

    expect($waited)->toBe(1)
        ->and(rcTotals(1))->toBe([MediaStorage::BYTES => 1000, MediaStorage::TRASH => 0]);
});

it('writes several corrections of one website in metric order, whatever order its module names them in', function (): void {
    app()->instance('test.unsorted-reconciler', new class implements CounterReconciler
    {
        public function metrics(): array
        {
            return ['test.total', 'test.public'];
        }

        public function count(int $chunk, int $subject = 0): array
        {
            return ['test.total' => 5, 'test.public' => 3];
        }

        public function recount(int $subject = 0): array
        {
            return ['SELECT 5 AS m0, 3 AS m1', []];
        }
    });
    app()->tag(['test.unsorted-reconciler'], CounterReconciler::TAG);
    $written = [];
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$written): void {
        if (str_starts_with($query, 'INSERT INTO site_counters') && $bindings[0] === 1) {
            $written[] = $bindings[1];
        }
    });

    $this->artisan('counters:reconcile')->assertSuccessful();

    expect($written)->toBe(['test.public', 'test.total'])
        ->and(app(Tenancy::class)->enter(1, fn (): array => app(SiteCounters::class)->read(['test.total', 'test.public'])['values']))
        ->toBe(['test.total' => 5, 'test.public' => 3]);
});

it('reports a website whose recount fails and still reconciles the others', function (): void {
    rcFile(1, 'a', 10);
    rcFile(2, 'z', 77);
    // a second counter group that breaks on site 1 only
    app()->instance('test.breaking-reconciler', new class implements CounterReconciler
    {
        public function metrics(): array
        {
            return ['test.things'];
        }

        public function count(int $chunk, int $subject = 0): array
        {
            if (app(CurrentSite::class)->id() === 1) {
                throw new RuntimeException('recount broke');
            }

            return ['test.things' => 0];
        }

        public function recount(int $subject = 0): array
        {
            return ['SELECT 0 AS m0', []];
        }
    });
    app()->tag(['test.breaking-reconciler'], CounterReconciler::TAG);

    Log::spy();
    $this->artisan('counters:reconcile')->expectsOutputToContain('Failed on 1 site(s)')->assertFailed();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $context['site_id'] === 1)->once();
    expect(rcTotals(2))->toBe([MediaStorage::BYTES => 77, MediaStorage::TRASH => 0]);
});

it('runs the recount every night', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'counters:reconcile'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('20 20 * * *')
        ->and($event->timezone)->toBe('UTC')
        ->and($event->withoutOverlapping)->toBeTrue();
});

it('corrects the websites in turn when it has a time budget', function (): void {
    Cache::forget(SiteTurns::cursorKey('counters:reconcile'));
    rcFile(1, 'a', 10);
    rcFile(2, 'z', 77);
    // the clock moves two minutes each time a website's context is entered
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'set_config')) {
            $this->travel(2)->minutes();
        }
    });

    $this->artisan('counters:reconcile', ['--minutes' => 1])->expectsOutputToContain('Time was up')->assertSuccessful();
    DB::getEventDispatcher()->forget(QueryExecuted::class);
    expect(rcTotals(1)[MediaStorage::BYTES])->toBe(10)->and(rcTotals(2)[MediaStorage::BYTES])->toBe(0);

    $this->artisan('counters:reconcile', ['--minutes' => 60])->assertSuccessful();
    expect(rcTotals(2)[MediaStorage::BYTES])->toBe(77);
});
