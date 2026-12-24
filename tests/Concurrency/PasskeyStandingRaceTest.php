<?php

use App\Modules\Admin\Http\Middleware\TrackSignedInDevice;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\PasskeyFirstResult;
use App\Modules\Admin\Support\PasskeyFirstSignIn;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\SignInCeilings;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyCheck;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Fixtures\SoftPasskey;

/*
 * A new password at the same moment as a sign-in with a passkey. Whichever comes first, nothing proved
 * under the old password outlives it: a passkey at step two does not get back what the new password took
 * from it, and a session begun with a passkey alone is over at its next request.
 *
 * PHP runs one statement at a time, so a race is staged on two real connections, one of them left open.
 */

/** the console's host when its routes were bound (config/tenancy.php) */
const PSR_HOST = 'platform.bswebsaas.test';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    expect(config('tenancy.platform_host'))->toBe(PSR_HOST);
    app()->instance('request', Request::create('https://'.PSR_HOST.'/login'));
    Notification::fake();
    forgetMonitoringKeys('signed_in_device');
});

afterEach(function (): void {
    forgetMonitoringKeys('signed_in_device');
});

/**
 * @param  bool  $asked  whether the device checked the person when the passkey was made
 * @return array{0: User, 1: SoftPasskey} platform staff with a passkey of the console that may replace the password if $asked
 */
function psrStaff(bool $asked = true): array
{
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $key = new SoftPasskey(PSR_HOST);
    $options = app(AccountPasskeys::class)->options($user, 'password');
    expect(app(AccountPasskeys::class)->add($user, $key->create((string) $options, userVerified: $asked))?->is_first_factor)->toBeTrue();
    Auth::logout();

    return [$user, $key];
}

/** What every change of a password does, on the default connection: the member's row, the password, the passkeys. */
function psrNewPassword(User $user): void
{
    DB::transaction(function () use ($user): void {
        $member = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $member->forceFill(['password' => Hash::make('another-password-456')])->save();
        app(PasskeyService::class)->requirePasswordFirst($member);
    });
}

/** psrNewPassword() on the second connection. */
function psrNewPasswordElsewhere(User $user): void
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        psrNewPassword($user);
    } finally {
        DB::setDefaultConnection($default);
    }
}

function psrMark(User $user): bool
{
    return Passkey::query()->where('user_id', $user->id)->sole()->is_first_factor;
}

/** Runs $work, which gives up on a lock quickly; the statement it waited in, or 'done'. */
function psrWaitsIn(Closure $work): string
{
    try {
        DB::connection('pgsql')->transaction(function () use ($work): void {
            DB::connection('pgsql')->statement("set local lock_timeout = '300ms'");
            $work();
        });
    } catch (QueryException $e) {
        return $e->getCode() === '55P03' ? $e->getSql() : $e->getMessage();
    }

    return 'done';
}

it('refuses step two when the password was replaced after the member was read, and gives the passkey nothing', function (): void {
    [$user, $key] = psrStaff();
    stageSecondStep($user);
    $signIn = app(PasskeySignIn::class);
    $answer = $key->get((string) $signIn->options());
    $came = justBeforeMemberLock(fn () => psrNewPassword($user));

    expect($signIn->attempt($answer))->toBe(PasskeySignInResult::Refused)
        ->and($came())->toBeTrue()
        ->and(psrMark($user))->toBeFalse()
        // the step itself is over
        ->and($signIn->attempt($answer))->toBe(PasskeySignInResult::NotStaged);
    $this->assertGuest();
});

it('makes a new password wait for a step two already past its check, then takes the mark back', function (): void {
    [$user, $key] = psrStaff();
    $passkeys = app(PasskeyService::class);
    $answer = $key->get((string) $passkeys->assertionOptions($user, PSR_HOST));
    $default = DB::getDefaultConnection();
    $elsewhere = DB::connection('pgsql_admin');
    $elsewhere->beginTransaction();
    try {
        DB::setDefaultConnection('pgsql_admin');
        // read here, not with fresh(): that keeps the connection the member was made on, and so its lock
        $step = $passkeys->verify(User::query()->findOrFail($user->id), PSR_HOST, $answer);
        DB::setDefaultConnection($default);
        $waits = psrWaitsIn(fn () => psrNewPassword($user));
        $elsewhere->commit();
    } finally {
        DB::setDefaultConnection($default);
        $elsewhere->transactionLevel() > 0 && $elsewhere->rollBack();
    }

    expect($step->check)->toBe(PasskeyCheck::Passed)
        ->and($waits)->toMatch('/^select \* from "users" where .* for update$/')
        ->and(psrMark($user))->toBeTrue();
    psrNewPassword($user);
    expect(psrMark($user))->toBeFalse();
});

it('names a passkey made without a check of the person as raised for one of two steps two only', function (): void {
    [$user, $key] = psrStaff(asked: false);
    $passkeys = app(PasskeyService::class);
    $answer = fn (): string => $key->get((string) $passkeys->assertionOptions($user, PSR_HOST));
    $default = DB::getDefaultConnection();
    $elsewhere = DB::connection('pgsql_admin');
    $first = $answer();
    $elsewhere->beginTransaction();
    try {
        DB::setDefaultConnection('pgsql_admin');
        $one = $passkeys->verify(User::query()->findOrFail($user->id), PSR_HOST, $first);
        DB::setDefaultConnection($default);
        $second = $answer();
        // it cannot read the passkey as it was before the first
        $waits = psrWaitsIn(fn () => $passkeys->verify($user, PSR_HOST, $second));
        $elsewhere->commit();
    } finally {
        DB::setDefaultConnection($default);
        $elsewhere->transactionLevel() > 0 && $elsewhere->rollBack();
    }
    $other = $passkeys->verify($user, PSR_HOST, $answer());

    expect($one->check)->toBe(PasskeyCheck::Passed)->and($one->raised)->not->toBeNull()
        ->and($waits)->toMatch('/^select \* from "users" where .* for update$/')
        ->and($other->check)->toBe(PasskeyCheck::Passed)->and($other->raised)->toBeNull();
});

it('reads the mark under a lock that a new password needs too', function (): void {
    [$user, $key] = psrStaff();
    $passkeys = app(PasskeyService::class);
    $default = DB::getDefaultConnection();
    $elsewhere = DB::connection('pgsql_admin');

    // the sign-in first: the new password waits, and the member it returns has the old one
    $answer = $key->get($passkeys->primaryOptions(PSR_HOST));
    $challenge = $passkeys->takePrimaryChallenge(PSR_HOST);
    $elsewhere->beginTransaction();
    try {
        DB::setDefaultConnection('pgsql_admin');
        $proof = $passkeys->verifyPrimary(PSR_HOST, $challenge, $answer);
        DB::setDefaultConnection($default);
        $waits = psrWaitsIn(fn () => psrNewPassword($user));
        $elsewhere->commit();
    } finally {
        DB::setDefaultConnection($default);
        $elsewhere->transactionLevel() > 0 && $elsewhere->rollBack();
    }
    expect($proof->firstFactor)->toBeTrue()
        ->and($proof->user?->getAuthPassword())->toBe($user->getAuthPassword())
        ->and($waits)->toStartWith('update "user_passkeys" set "is_first_factor"');

    // the new password first: the sign-in waits, then reads what it left
    $answer = $key->get($passkeys->primaryOptions(PSR_HOST));
    $challenge = $passkeys->takePrimaryChallenge(PSR_HOST);
    $elsewhere->beginTransaction();
    try {
        psrNewPasswordElsewhere($user);
        $waits = psrWaitsIn(fn () => $passkeys->verifyPrimary(PSR_HOST, $challenge, $answer));
        $elsewhere->commit();
    } finally {
        $elsewhere->transactionLevel() > 0 && $elsewhere->rollBack();
    }
    $proof = $passkeys->verifyPrimary(PSR_HOST, $challenge, $answer);
    expect($waits)->toMatch('/^select \* from "user_passkeys" where .* for update$/')
        ->and($proof->check)->toBe(PasskeyCheck::Passed)
        ->and($proof->firstFactor)->toBeFalse();
});

it('ends a session begun with a passkey alone while the password was being replaced', function (bool $replaced): void {
    [$user, $key] = psrStaff();
    $store = app('session.store');
    $store->flush();
    $store->setId(Str::random(40));
    $store->start();
    $request = Request::create('https://'.PSR_HOST.'/livewire/update', 'POST');
    $request->setLaravelSession($store);
    app()->instance('request', $request);
    $signIn = app(PasskeyFirstSignIn::class);
    $answer = $key->get($signIn->options(null));
    // committed after the mark was read as true and before the sign-in is over
    $came = false;
    Event::listen(Login::class, function () use ($replaced, $user, &$came): void {
        $came = true;
        $replaced && psrNewPasswordElsewhere($user);
    });

    $result = null;
    app(TrackSignedInDevice::class)->handle($request, function () use ($answer, $signIn, &$result): Response {
        $result = $signIn->attempt($signIn->takeChallenge(), $answer, null, new SignInCeilings(null))->result;

        return new Response;
    });
    $store->save();
    $sid = $store->getId();
    expect($came)->toBeTrue()->and($result)->toBe(PasskeyFirstResult::SignedIn);

    // the browser's next request starts from its cookie alone
    $store->flush();
    Auth::forgetGuards();
    app()->forgetScopedInstances();
    $next = $this->withCookie((string) config('session.cookie'), $sid)->post('https://'.PSR_HOST.'/session/ping');

    if ($replaced) {
        $next->assertRedirect('https://'.PSR_HOST.'/login');
        $this->assertGuest();
    } else {
        $next->assertNoContent();
        $this->assertAuthenticatedAs($user);
    }
})->with(['the password was replaced' => true, 'it was not' => false]);
