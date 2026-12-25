<?php

use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Signup\Support\SignupHandoff;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\TenantProbe;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\FaultAfterController;

use function Livewire\on;

/*
 * A sign-in ends with the transaction it was made in: when the request rolls back, the browser is not
 * left signed in by a request that has no trace (the recovery code valid again, no sign-in on record).
 * The session lives outside the database, so the undo has to happen before it is saved. A person who was
 * already signed in, or came back through the remember-me cookie, stays signed in when a page fails.
 */

const SU_UA = 'Mozilla/5.0 (X11; Linux x86_64) SignInUndone';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    forgetMonitoringKeys('signed_in_device');
    Notification::fake();
});

afterEach(fn () => forgetMonitoringKeys('signed_in_device'));

function suMember(string $role = 'editor'): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, ['entries.view']));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function suGuard(): SessionGuard
{
    $guard = Auth::guard('web');
    assert($guard instanceof SessionGuard);

    return $guard;
}

/** Who the saved session signs in: read from the session itself, not from the guard's memory. */
function suSessionUser(): mixed
{
    return session()->get(suGuard()->getName());
}

/** @return list<string> */
function suAudits(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->orderBy('id')->pluck('action')->all();
}

/** The next request of the same browser: a new guard, the session as it was saved. */
function suNextRequest(): void
{
    Auth::forgetGuards();
    test()->flushHeaders();
}

/**
 * A member with the authenticator app on waits at the second step on site 1 and types a recovery code,
 * through the real page and the real Livewire endpoint; $after runs once the sign-in is done.
 *
 * @return array{0: User, 1: string, 2: TestResponse, 3: list<int|string|null>} the last: who was signed in when $after ran
 */
function suRecoverySignIn(?Closure $after): array
{
    $user = suMember();
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));
    $code = $user->refresh()->recoveryCodes()[0];

    stageSecondStep($user, 'a.test');
    $page = (string) test()->get('http://a.test/admin/two-factor/challenge')->assertOk()->getContent();
    expect(preg_match('/wire:snapshot="([^"]*two-factor-challenge[^"]*)"/', $page, $m))->toBe(1);

    $update = fn (string $snapshot, array $updates, array $call): TestResponse => test()->withHeader('X-Livewire', '1')
        ->postJson('http://a.test/livewire/update', ['components' => [[
            'snapshot' => $snapshot, 'updates' => $updates, 'calls' => [[...$call, 'metadata' => []]],
        ]]]);
    $chosen = $update(html_entity_decode($m[1]), ['pkSupported' => false], ['method' => 'useMethod', 'params' => ['recovery']])->assertOk();
    $signedIn = [];
    if ($after !== null) {
        on('dehydrate', function () use ($after, &$signedIn): void {
            $signedIn[] = Auth::id();
            $after();
        });
    }
    $response = $update($chosen->json('components.0.snapshot'), ['code' => $code], ['method' => 'verify', 'params' => []]);

    return [$user, $code, $response, $signedIn];
}

it('signs in with a recovery code, uses it up and indexes the device when nothing fails', function (): void {
    [$user, $code, $response] = suRecoverySignIn(null);

    $response->assertOk();
    expect(suSessionUser())->toBe($user->id)
        ->and($user->refresh()->recoveryCodes())->not->toContain($code)
        ->and(suAudits())->toContain('auth.login.succeeded')
        ->and(Redis::zcard("signed_in_devices:{$user->id}"))->toBe(1);
});

it('leaves nobody signed in, the code unused and no device when the request fails after the sign-in', function (Closure $fault, int $status): void {
    [$user, $code, $response, $signedIn] = suRecoverySignIn($fault);

    $response->assertStatus($status);
    expect($signedIn[0] ?? null)->toBe($user->id) // the sign-in was done when the fault came
        ->and(suSessionUser())->toBeNull()
        ->and($user->refresh()->recoveryCodes())->toContain($code)
        ->and(suAudits())->not->toContain('auth.login.succeeded')
        ->and(Redis::zcard("signed_in_devices:{$user->id}"))->toBe(0);

    suNextRequest();
    $this->get('http://a.test/admin')->assertRedirectContains('/admin/login');
})->with([
    'a fault in the code' => [fn () => throw new RuntimeException('broken after the sign-in'), 500],
    'a failed statement the code swallowed' => [function (): void {
        try {
            DB::select('select 1/0');
        } catch (QueryException) {
            // swallowed on purpose: the transaction is aborted, the answer looks fine
        }
    }, 200],
]);

it('keeps a person who came back through the remember-me cookie signed in when their page fails', function (): void {
    $user = suMember();
    $user->forceFill(['remember_token' => Str::random(60)])->save();
    Route::middleware(['web', SetCurrentSite::class])->get('/_signin/remembered', function (): never {
        TenantProbe::create(['value' => 'by '.Auth::id()]);

        throw new RuntimeException('broken');
    });
    $cookie = $user->id.'|'.$user->getRememberToken().'|'.suGuard()->hashPasswordForCookie($user->getAuthPassword());

    $response = $this->withCookie(suGuard()->getRecallerName(), $cookie)->get('http://a.test/_signin/remembered')->assertStatus(500);

    expect(suSessionUser())->toBe($user->id)
        ->and($response->getCookie(suGuard()->getRecallerName()))->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('tenant_probes')->count())->toBe(0)
        ->and($user->refresh()->getRememberToken())->not->toBeEmpty();
});

it('undoes a sign-in made after a return through the remember-me cookie in the same request', function (): void {
    [$remembered, $member] = [suMember(), suMember('viewer')];
    $remembered->forceFill(['remember_token' => Str::random(60)])->save();
    $signedIn = [];
    Route::middleware(['web', SetCurrentSite::class])->get('/_signin/switched', function () use ($member, &$signedIn): never {
        $signedIn[] = Auth::id();
        Auth::login($member);
        $signedIn[] = Auth::id();

        throw new RuntimeException('broken');
    });
    $cookie = $remembered->id.'|'.$remembered->getRememberToken().'|'.suGuard()->hashPasswordForCookie($remembered->getAuthPassword());

    $this->withCookie(suGuard()->getRecallerName(), $cookie)->get('http://a.test/_signin/switched')->assertStatus(500);

    expect($signedIn)->toBe([$remembered->id, $member->id])->and(suSessionUser())->toBeNull();
});

it('undoes a sign-in made inside a savepoint that rolls back alone', function (): void {
    $member = suMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        try {
            DB::transaction(function () use ($member): never {
                Auth::login($member);

                throw new RuntimeException('only this part');
            });
        } catch (RuntimeException) {
            // the request goes on and commits
        }
        expect(Auth::check())->toBeFalse();
        TenantProbe::create(['value' => 'kept']);
    });

    expect(suSessionUser())->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('tenant_probes')->count())->toBe(1);
});

it('keeps a sign-in made before a savepoint that rolls back alone', function (): void {
    $member = suMember();

    app(Tenancy::class)->enter(1, function () use ($member): void {
        Auth::login($member);
        try {
            DB::transaction(fn (): never => throw new RuntimeException('only this part'));
        } catch (RuntimeException) {
            // the request goes on and commits
        }
    });

    expect(suSessionUser())->toBe($member->id)->and(Auth::id())->toBe($member->id);
});

it('undoes a sign-in made inside a finished savepoint when the request itself rolls back', function (): void {
    $member = suMember();

    expect(fn () => app(Tenancy::class)->enter(1, function () use ($member): never {
        DB::transaction(fn () => Auth::login($member));

        throw new RuntimeException('the whole request');
    }))->toThrow(RuntimeException::class, 'the whole request');

    expect(suSessionUser())->toBeNull();
});

it('never ends a sign-in that committed when a later request of the same worker fails', function (): void {
    $member = suMember();
    app()->instance('request', Request::create('http://a.test/')); // a session belongs to the host it was signed in on
    app(Tenancy::class)->enter(1, fn () => Auth::login($member));
    Route::middleware(['web', SetCurrentSite::class])->get('/_signin/later', fn () => throw new RuntimeException('broken'));

    $this->get('http://a.test/_signin/later')->assertStatus(500);

    expect(suSessionUser())->toBe($member->id);
});

it('keeps a sign-in made with no open transaction, whatever rolls back later', function (): void {
    $member = suMember();
    Auth::login($member);

    try {
        DB::transaction(fn (): never => throw new RuntimeException('later'));
    } catch (RuntimeException) {
    }

    expect(suSessionUser())->toBe($member->id);
});

it('still answers the error page and drops the session when the sign-out itself fails', function (): void {
    Exceptions::fake();
    $member = suMember();
    Route::middleware(['web', SetCurrentSite::class])->get('/_signin/stubborn', function () use ($member): never {
        Auth::login($member);

        throw new RuntimeException('the fault');
    });
    Event::listen(CurrentDeviceLogout::class, fn () => throw new LogicException('the sign-out failed'));

    $this->get('http://a.test/_signin/stubborn')->assertStatus(500);

    expect(suSessionUser())->toBeNull()->and(DB::transactionLevel())->toBe(0);
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'the fault');
    Exceptions::assertReported(fn (LogicException $e): bool => $e->getMessage() === 'the sign-out failed');
    Exceptions::assertReportedCount(2);
});

it('opens no support session, and ends no other one, when the request fails after the link was redeemed', function (): void {
    $member = suMember('owner');
    $staff = User::factory()->create(['name' => 'Staff support']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $token = fn (): string => app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $member, 'Khách nhờ sửa', 30, SU_UA);
    $enter = fn (): TestResponse => $this->withHeader('User-Agent', SU_UA)->get('http://a.test/admin/support/enter?token='.$token());
    $enter()->assertStatus(303);
    $this->flushSession();
    suNextRequest();
    FaultAfterController::on('admin.support.enter');

    $enter()->assertStatus(500);

    expect(suSessionUser())->toBeNull()
        ->and(session()->all())->not->toHaveKey('support_session')
        ->and(array_count_values(suAudits())['support.session.entered'] ?? 0)->toBe(1)
        ->and(suAudits())->not->toContain('support.session.ended');
});

it('signs no new customer in when the hand-off from sign-up fails, and does when it works', function (bool $fails): void {
    $member = suMember('owner');
    if ($fails) {
        FaultAfterController::on('admin.signup.enter');
    }
    $token = app(SignupHandoff::class)->issue($member, 1, SU_UA);

    $this->withHeader('User-Agent', SU_UA)->get('http://a.test/admin/signup/enter?token='.$token)->assertStatus($fails ? 500 : 303);

    expect(suSessionUser())->toBe($fails ? null : $member->id)
        ->and(in_array('auth.login.succeeded', suAudits(), true))->toBe(! $fails);
})->with(['fails' => [true], 'works' => [false]]);
