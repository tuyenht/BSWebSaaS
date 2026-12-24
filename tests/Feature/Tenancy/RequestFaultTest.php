<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\TenantProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Livewire\Exceptions\LivewireReleaseTokenMismatchException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Fixtures\FaultProbe;
use Tests\Fixtures\MarkAfterCommitJob;

/*
 * Gate #1 — a request that ends in a fault keeps nothing it wrote. Laravel's router turns the exception
 * into an error page before Tenancy::enter sees it, so enter() must tell that page from an answer: the
 * writes go, after-commit work never runs, after-rollback cleanups do, and the visitor still gets the
 * page. A refusal (validation, 403, 404…) and a 5xx the code answers itself keep what they wrote.
 */

beforeEach(fn () => seedTenancy());

afterEach(fn () => app(CurrentSite::class)->clear());

/** The probe rows actually stored, read past RLS. @return list<string> */
function faultStored(): array
{
    return DB::connection('pgsql_admin')->table('tenant_probes')->orderBy('id')->pluck('value')->all();
}

/** Calls the probe screen's write method through the real Livewire endpoint of site 1. */
function faultUpdate(string $end): TestResponse
{
    return faultCalls([['method' => 'write', 'params' => [$end], 'metadata' => []]]);
}

/** Sends one update of the probe screen with these calls, in order. @param list<array<string, mixed>> $calls */
function faultCalls(array $calls): TestResponse
{
    Livewire::component('fault-probe', FaultProbe::class);
    Route::middleware(['web', SetCurrentSite::class])->get('/_fault/screen', fn (): string => Livewire::mount('fault-probe'));
    $page = (string) test()->get('http://a.test/_fault/screen')->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]*)"/', $page, $m))->toBe(1);

    return test()->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', ['components' => [[
        'snapshot' => html_entity_decode($m[1]), 'updates' => [],
        'calls' => $calls,
    ]]]);
}

/** A page of site 1 that writes, then ends as $end says. */
function faultPage(string $mark, Closure $end): TestResponse
{
    Route::middleware(['web', SetCurrentSite::class])->get('/_fault/'.$mark, function () use ($mark, $end): mixed {
        TenantProbe::create(['value' => $mark]);
        MarkAfterCommitJob::dispatch($mark);
        DB::afterRollBack(static fn () => Cache::put('rollback-cleanup:'.$mark, true));

        return $end();
    });

    return test()->get('http://a.test/_fault/'.$mark);
}

function faultExpectKept(string $mark): void
{
    expect(faultStored())->toBe([$mark])
        ->and(Cache::has('after-commit-job:'.$mark))->toBeTrue()
        ->and(Cache::has('rollback-cleanup:'.$mark))->toBeFalse();
}

function faultExpectUndone(string $mark): void
{
    expect(faultStored())->toBe([])
        ->and(Cache::has('after-commit-job:'.$mark))->toBeFalse()
        ->and(Cache::has('rollback-cleanup:'.$mark))->toBeTrue()
        ->and(DB::transactionLevel())->toBe(0)
        ->and(app(CurrentSite::class)->hasId())->toBeFalse();
}

/** An answer of $class the way the router leaves it: with the exception it was made for, or none. */
function faultAnswer(string $class, int $status, bool $withException): Response|JsonResponse|RedirectResponse
{
    $answer = $class === RedirectResponse::class ? new RedirectResponse('/x') : new $class('x', $status);

    return $withException ? $answer->withException(new RuntimeException('x')) : $answer;
}

it('undoes a Livewire update whose screen cannot be drawn, and serves the error page', function (): void {
    Exceptions::fake();
    Log::spy();

    faultUpdate('fault')->assertStatus(500);

    faultExpectUndone('fault');
    Exceptions::assertReportedCount(1);
    Log::shouldHaveReceived('info')->once()
        ->withArgs(fn (string $message, array $context): bool => $context === ['site_id' => 1, 'fault' => RuntimeException::class]);
    // never the aborted-transaction line as well (the admin's error page logs a warning of its own)
    Log::shouldNotHaveReceived('warning', fn (string $message, array $context = []): bool => array_key_exists('sqlstate', $context));
});

it('undoes a Livewire update that ends in a TypeError, which Livewire answers as a 419', function (): void {
    config(['app.debug' => false]); // in debug mode Livewire throws it on instead
    Exceptions::fake();

    faultUpdate('type')->assertStatus(419);

    faultExpectUndone('type');
    Exceptions::assertReported(TypeError::class);
});

it('keeps the record of a refused try when a later call of the same update faults', function (): void {
    Exceptions::fake();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');

    faultCalls([
        ['method' => 'refuse', 'params' => [], 'metadata' => []],
        ['method' => 'write', 'params' => ['fault'], 'metadata' => []],
    ])->assertStatus(500);

    // the row about something done goes with the request, and so does its after-commit work
    $row = AuditLog::sole();
    expect([$row->action, $row->site_id, $row->meta])->toBe(['auth.login.failed', 1, ['reason' => 'invalid_credentials']])
        ->and(Cache::has('after-commit-job:refuse'))->toBeFalse();
    faultExpectUndone('fault');
});

it('keeps what a Livewire update wrote when it ends as usual or with a refusal', function (string $end, int $status): void {
    faultUpdate($end)->assertStatus($status);

    faultExpectKept($end);
})->with([
    'as usual' => ['done', 200],
    'a form error' => ['validation', 200],
    'no right' => ['forbidden', 403],
    'not found' => ['missing', 404],
]);

it('undoes a page that throws, and reports the fault once', function (): void {
    Exceptions::fake();
    Log::spy();

    faultPage('throws', fn () => throw new RuntimeException('broken'))->assertStatus(500);

    faultExpectUndone('throws');
    Exceptions::assertReportedCount(1);
    Log::shouldHaveReceived('info')->once();
    Log::shouldNotHaveReceived('warning');
});

it('keeps what a page wrote before it refused the request', function (Closure $end, int $status): void {
    faultPage('refused', $end)->assertStatus($status);

    faultExpectKept('refused');
})->with([
    'back to the form' => [fn () => throw ValidationException::withMessages(['name' => 'refused']), 302],
    'no right' => [fn () => abort(403), 403],
    'not found' => [fn () => abort(404), 404],
    'page expired' => [fn () => throw new TokenMismatchException, 419],
    'too many tries' => [fn () => abort(429), 429],
]);

it('keeps what a page wrote before it answered a 5xx of its own', function (): void {
    faultPage('busy', fn () => response('busy', 503))->assertStatus(503);

    faultExpectKept('busy');
});

it('tells a fault from an answer by the exception and the status together', function (string $class, int $status, bool $withException, bool $kept): void {
    $answer = faultAnswer($class, $status, $withException);

    $result = app(Tenancy::class)->enter(1, function () use ($answer): mixed {
        TenantProbe::create(['value' => 'row']);

        return $answer;
    });

    expect($result)->toBe($answer)
        ->and(faultStored())->toBe($kept ? ['row'] : []);
})->with([
    'page, 500, exception' => [Response::class, 500, true, false],
    'json, 503, exception' => [JsonResponse::class, 503, true, false],
    'page, 499, exception' => [Response::class, 499, true, true],
    'page, 419, exception of its own' => [Response::class, 419, true, true],
    'json, 422, exception' => [JsonResponse::class, 422, true, true],
    'redirect, exception' => [RedirectResponse::class, 302, true, true],
    'page, 500, no exception' => [Response::class, 500, false, true],
]);

it('tells a bare 419 from one with an exception of its own', function (HttpException $refusal, bool $kept): void {
    app(Tenancy::class)->enter(1, function () use ($refusal): Response {
        TenantProbe::create(['value' => 'row']);

        return (new Response('x', 419))->withException($refusal);
    });

    expect(faultStored())->toBe($kept ? ['row'] : []);
})->with([
    'abort(419)' => [fn () => new HttpException(419), false],
    'a page from before a release' => [fn () => new LivewireReleaseTokenMismatchException, true],
]);

it('undoes only its own savepoint when enter is nested in an open transaction', function (): void {
    $tenancy = app(Tenancy::class);
    $undone = false;

    DB::transaction(function () use ($tenancy, &$undone): void {
        $tenancy->enter(1, fn () => TenantProbe::create(['value' => 'kept']));
        $tenancy->enter(2, function () use (&$undone): Response {
            TenantProbe::create(['value' => 'lost']);
            DB::afterRollBack(function () use (&$undone): void {
                $undone = true;
            });

            return faultAnswer(Response::class, 500, true);
        });
        expect(DB::transactionLevel())->toBe(1)->and($undone)->toBeTrue();
        $tenancy->enter(1, fn () => TenantProbe::create(['value' => 'kept too']));
    });

    expect(faultStored())->toBe(['kept', 'kept too']);
});

it('logs an aborted transaction as such, not a second time as a fault', function (): void {
    Log::spy();

    faultPage('aborted', fn () => DB::select('select 1/0'))->assertStatus(500);

    faultExpectUndone('aborted');
    Log::shouldHaveReceived('warning')->once();
    Log::shouldNotHaveReceived('info');
});

it('sends no extra statement for a fault, nor for a healthy answer', function (int $status): void {
    DB::flushQueryLog();
    DB::enableQueryLog();

    app(Tenancy::class)->enter(1, fn () => faultAnswer(Response::class, $status, $status >= 500));

    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect($queries)->toBe(['select set_config(?, ?, true)', "select current_setting('app.current_site_id', true)"]);
})->with([200, 500]);

it('still throws when the closing COMMIT fails', function (): void {
    expect(fn () => app(Tenancy::class)->enter(1, function (): Response {
        TenantProbe::create(['value' => 'lost']);
        // the server goes away between the last statement and the COMMIT
        $pid = DB::scalar('select pg_backend_pid()');
        DB::connection('pgsql_admin')->select('select pg_terminate_backend(?, 5000)', [$pid]);

        return new Response('fine');
    }))->toThrow(PDOException::class);

    expect(faultStored())->toBe([])->and(DB::transactionLevel())->toBe(0);
});
