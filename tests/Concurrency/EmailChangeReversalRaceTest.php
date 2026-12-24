<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Admin\Support\SupportSessions;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * Undoing an email change under real races. The member's row is locked first, as a change of email
 * does, and the request is read again under that lock: two uses at once run one after the other, and
 * a use at the same moment as another change of email waits for it, then undoes that one too. A new
 * password, or a change of the second step, whose check passed before the undo is not stored after it.
 *
 * PHP runs one statement at a time, so a race is staged on two real connections: the first piece of
 * work runs on pgsql_admin in a transaction left open, the second on the app connection with a short
 * lock_timeout, where it waits on the member's row and times out; the statement it waited in says
 * which lock came first.
 */

beforeEach(function (): void {
    Notification::fake();
    DB::connection('pgsql_admin')->statement('truncate email_change_reversals restart identity');
});

/** Moves $user to a new address; the plain token that undoes it. */
function erraChange(User $user): string
{
    return DB::transaction(function () use ($user): string {
        $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
        $from = $locked->email;
        $to = 'erra-'.Str::lower(Str::random(12)).'@example.test';
        $locked->forceFill(['email' => $to])->save();

        return app(EmailChangeReversals::class)->issue($locked, $from, $to);
    });
}

/** A use on the app connection that gives up on a lock quickly: the outcome, 'nothing' or what it waited for. */
function erraUseOnApp(string $token): string
{
    try {
        return DB::connection('pgsql')->transaction(function () use ($token): string {
            DB::connection('pgsql')->statement("set local lock_timeout = '300ms'");

            return app(EmailChangeReversals::class)->use($token)->outcome->value ?? 'nothing';
        });
    } catch (QueryException $e) {
        $first = preg_match('/^select \* from "users" where .* for update$/', $e->getSql()) === 1 ? 'the member' : $e->getSql();

        return $e->getCode() === '55P03' ? 'waits for '.$first : $e->getMessage();
    }
}

/**
 * Runs $first on a second connection (the services' default one meanwhile), then $meanwhile on the
 * app connection while the first is still open, then commits the first.
 *
 * @return array{0: mixed, 1: mixed}
 */
function erraWhileOpen(Closure $first, Closure $meanwhile): array
{
    $default = DB::getDefaultConnection();
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    try {
        DB::setDefaultConnection('pgsql_admin');
        $done = $first();
        DB::setDefaultConnection($default);
        $seen = $meanwhile();
        $admin->commit();
    } catch (Throwable $e) {
        $admin->rollBack();
        throw $e;
    } finally {
        DB::setDefaultConnection($default);
    }

    return [$done, $seen];
}

it('lets only one of two uses at the same time through', function (): void {
    $user = User::factory()->create(['email' => 'erra-'.Str::lower(Str::random(12)).'@example.test', 'password' => Hash::make('old-password-123')]);
    $email = $user->email;
    $token = erraChange($user);

    [$first, $second] = erraWhileOpen(
        fn () => app(EmailChangeReversals::class)->use($token)?->outcome,
        fn () => erraUseOnApp($token),
    );
    $password = $user->fresh()->password;

    expect($first)->toBe(EmailReversalOutcome::Restored)
        ->and($second)->toBe('waits for the member')
        ->and(erraUseOnApp($token))->toBe('nothing')
        ->and($user->fresh()->email)->toBe($email)
        ->and($user->fresh()->password)->toBe($password);
});

it('waits for a change of email made at the same moment, then undoes that one too', function (): void {
    $user = User::factory()->create(['email' => 'erra-'.Str::lower(Str::random(12)).'@example.test']);
    $email = $user->email;
    $token = erraChange($user);

    [$laterToken, $use] = erraWhileOpen(fn (): string => erraChange($user), fn (): string => erraUseOnApp($token));

    expect($use)->toBe('waits for the member')
        ->and(erraUseOnApp($token))->toBe('restored')
        ->and($user->fresh()->email)->toBe($email)
        ->and(erraUseOnApp($laterToken))->toBe('nothing')
        ->and($user->fresh()->email)->toBe($email);
});

it('does nothing when the request was used between finding it and getting the member\'s lock', function (): void {
    $user = User::factory()->create(['email' => 'erra-'.Str::lower(Str::random(12)).'@example.test', 'password' => Hash::make('old-password-123')]);
    $token = erraChange($user);
    $moved = $user->fresh()->email;
    $used = false;
    DB::connection('pgsql')->beforeExecuting(function (string $sql) use ($user, &$used): void {
        if (! $used && str_contains($sql, 'from "users"') && str_ends_with($sql, 'for update')) {
            $used = true;
            DB::connection('pgsql_admin')->table('email_change_reversals')->where('user_id', $user->id)->update(['used_at' => now()]);
        }
    });

    $result = app(EmailChangeReversals::class)->use($token);

    expect($used)->toBeTrue()
        ->and($result)->toBeNull()
        ->and($user->fresh()->email)->toBe($moved)
        ->and(Hash::check('old-password-123', $user->fresh()->password))->toBeTrue();
});

// ── a new password already past its check when the account is taken back ─────

/**
 * A member of website 1 with the password «old-password-123» (and, with $secret, the authenticator app
 * of that secret for 100 days), whose email was just changed; and the token that undoes it.
 */
function erraMoved(?string $secret = null): array
{
    seedTenancy();
    fakePwnedVerifier();
    $user = User::factory()->create(['email' => 'erra-'.Str::lower(Str::random(12)).'@example.test', 'password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'reversal-member', []));
    RateLimiter::clear('account-reauth:'.$user->id);
    if ($secret !== null) {
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()->subDays(100)])->save();
    }
    $token = erraChange($user);

    return [$user->fresh(), $token];
}

function erraAudits(string $action, User $user): int
{
    return AuditLog::query()->where('action', $action)->where('actor_id', $user->id)->count();
}

it('stores no password changed on the account page when the account was taken back after the current one was checked', function (): void {
    [$user, $token] = erraMoved();
    $taken = null;
    $came = justBeforeMemberLock(function () use ($token, $user, &$taken): void {
        app(EmailChangeReversals::class)->use($token);
        $taken = User::query()->whereKey($user->id)->value('password');
    });

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(Account::class)->set('tab', 'security')
        ->set('current_password', 'old-password-123')
        ->set('password', 'mua-ca-phe-luc-7-gio')->set('password_confirmation', 'mua-ca-phe-luc-7-gio')
        ->call('changePassword')
        ->assertHasErrors(['current_password' => __('admin.account.pw_current_wrong')])
        ->assertSet('passwordChanged', false));

    expect($came())->toBeTrue()
        ->and($taken)->toBeString()
        ->and($user->fresh()->password)->toBe($taken)
        ->and(erraAudits('auth.password.changed', $user))->toBe(0)
        ->and(erraAudits('identity.email.reversed', $user))->toBe(1);
});

it('moves the account nowhere when it was taken back while a change to a third address was at its last step', function (): void {
    [$user, $token] = erraMoved();
    // moved back by hand meanwhile: the address the waiting change began from is the one the undo leaves
    $home = (string) DB::table('email_change_reversals')->where('user_id', $user->id)->value('old_email');
    $user->forceFill(['email' => $home])->save();
    $third = 'erra-'.Str::lower(Str::random(12)).'@example.test';
    $change = app(EmailChange::class);
    $change->begin($user, 'their-browser', $third);
    $key = 'email-change:'.$user->id;
    Cache::put($key, [...Cache::get($key), 'passed' => true, 'hash' => hash('sha256', '123456'), 'sent_at' => now()->getTimestamp()], 600);
    RateLimiter::clear('email-change-verify:'.$user->id);
    $signedInWith = $user->getAuthPassword();
    $outcome = null;
    $came = justBeforeMemberLock(function () use ($token, &$outcome): void {
        $outcome = app(EmailChangeReversals::class)->use($token)?->outcome;
    });

    $answer = app(Tenancy::class)->enter(1, fn (): string => $change->confirm($user, 'their-browser', '123456'));

    expect($came())->toBeTrue()
        ->and($outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($answer)->toBe(EmailChange::GONE)
        // the session keeps comparing with the password it signed in with, so it ends
        ->and($user->getAuthPassword())->toBe($signedInWith)
        ->and($user->fresh()->getAuthPassword())->not->toBe($signedInWith)
        ->and($user->fresh()->email)->toBe($home)
        ->and(User::query()->where('email', $third)->exists())->toBeFalse()
        ->and(erraAudits('identity.email.changed', $user))->toBe(0);
});

it('stores no password of a reset link when the account was taken back after the link was checked', function (): void {
    [$user, $token] = erraMoved();
    $link = Password::createToken($user);
    $taken = null;
    app(Tenancy::class)->enter(1, function () use ($user, $link, $token, &$taken): void {
        $page = Livewire::withQueryParams(['token' => $link, 'email' => $user->email])->test(ResetPassword::class)->assertSet('linkValid', true)
            ->set('password', 'mua-ca-phe-luc-7-gio')->set('password_confirmation', 'mua-ca-phe-luc-7-gio');
        $came = justBeforeMemberLock(function () use ($token, $user, &$taken): void {
            app(EmailChangeReversals::class)->use($token);
            $taken = User::query()->whereKey($user->id)->value('password');
        });

        $page->call('resetPassword')->assertHasErrors(['email' => __('auth.reset_failed')])->assertSet('linkValid', false)->assertNoRedirect();
        expect($came())->toBeTrue();
    });

    expect($taken)->toBeString()
        ->and($user->fresh()->password)->toBe($taken)
        ->and(erraAudits('auth.password.reset', $user))->toBe(0);
});

it('takes a reset link once when it is sent twice side by side, and leaves a newer link alone', function (): void {
    [$user] = erraMoved();
    $link = Password::createToken($user);
    $newer = null;
    app(Tenancy::class)->enter(1, function () use ($user, $link, &$newer): void {
        $page = Livewire::withQueryParams(['token' => $link, 'email' => $user->email])->test(ResetPassword::class)
            ->set('password', 'mua-ca-phe-luc-7-gio')->set('password_confirmation', 'mua-ca-phe-luc-7-gio');
        // the other request with this link stores its password first, and a new link is asked for
        $came = justBeforeMemberLock(function () use ($user, &$newer): void {
            User::query()->whereKey($user->id)->update(['password' => Hash::make('the-first-one-789')]);
            DB::table('password_reset_tokens')->where('email', $user->email)->update(['token' => $newer = Hash::make('newer')]);
        });
        $page->call('resetPassword')->assertHasErrors('email');
        expect($came())->toBeTrue();
    });

    expect(Hash::check('the-first-one-789', $user->fresh()->password))->toBeTrue()
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->value('token'))->toBe($newer);
});

// ── a change of the second step already past its password check ──────────────

/**
 * The member's page for $step, one press before it is stored, its fields filled in and right.
 *
 * @return array{0: mixed, 1: string, 2: list<mixed>, 3: string} the page, the press, what it sends, the password field
 */
function erraSecondStep(string $step, User $user, string $secret): array
{
    $page = Livewire::actingAs($user)->test(Account::class)->set('tab', 'security');
    if ($step === 'on') {
        $page->call('openDialog', 'enable')->set('confirmPassword', 'old-password-123')->call('startTwoFactor')->call('twoFactorNext')
            ->set('tfaCode', totpCode((string) session('account.tfa_secret')))->assertHasNoErrors()->assertSet('tfaStep', 2);

        return [$page, 'confirmTwoFactor', [], 'confirmPassword'];
    }
    if ($step === 'move') {
        $page->call('openMove')->set('mvPassword', 'old-password-123')->set('mvOld', totpCode($secret))->call('checkMove')
            ->assertHasNoErrors()->call('moveNext')
            ->set('mvNew', totpCode((string) session('account.tfa_move')['secret']))->assertSet('mvStep', 3);

        return [$page, 'confirmMove', [], 'mvPassword'];
    }
    if ($step === 'passkey') {
        $page->call('openPasskeyAdd')->set('confirmPassword', 'old-password-123')->call('passkeyOptions')
            ->assertHasNoErrors()->assertSet('pkStep', 'wait');

        return [$page, 'passkeyCreated', [(new SoftPasskey('a.test'))->create($page->get('pkOptions'))], 'confirmPassword'];
    }
    $page->call('openDialog', $step === 'off' ? 'disable' : 'regen')->set('confirmPassword', 'old-password-123');

    return [$page, $step === 'off' ? 'disableTwoFactor' : 'regenerateRecoveryCodes', [], 'confirmPassword'];
}

it('changes nothing of the second step when the account was taken back after the password was checked', function (string $step, string $action, array $after): void {
    $secret = 'JBSWY3DPEHPK3PXP';
    [$user, $token] = erraMoved($step === 'on' ? null : $secret);
    RateLimiter::clear('confirm-identity:'.$user->id);
    app()->instance('request', Request::create('https://a.test/admin/account'));
    $stored = fn (): array => (array) DB::connection('pgsql_admin')->table('users')->where('id', $user->id)
        ->first(['email', 'password', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'two_factor_secret_set_at']);

    app(Tenancy::class)->enter(1, function () use ($step, $user, $secret, $token, $stored, $after): void {
        [$page, $press, $sends, $field] = erraSecondStep($step, $user, $secret);
        $taken = null;
        $came = justBeforeMemberLock(function () use ($token, $stored, &$taken): void {
            app(EmailChangeReversals::class)->use($token);
            $taken = $stored();
        });

        $page->call($press, ...$sends)->assertHasErrors([$field => __('admin.account.dlg_pw_wrong')]);
        foreach ($after as $property => $value) {
            $page->assertSet($property, $value);
        }

        expect($came())->toBeTrue()
            ->and($taken)->toBeArray()
            ->and($stored())->toBe($taken);
    });

    expect(Passkey::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and(erraAudits($action, $user))->toBe(0)
        ->and(erraAudits('identity.email.reversed', $user))->toBe(1);
    Notification::assertNothingSent();
})->with([
    'turning the app on' => ['on', 'auth.2fa.enabled', ['dialog' => 'enable', 'dialogOpen' => true, 'tfaStep' => 0]],
    'turning the app off' => ['off', 'auth.2fa.disabled', ['dialog' => 'disable']],
    'moving the app' => ['move', 'auth.2fa.moved', ['mvStep' => 1]],
    'new recovery codes' => ['codes', 'auth.2fa.recovery_regenerated', ['dialog' => 'regen', 'recoveryCodes' => []]],
    'adding a passkey' => ['passkey', 'auth.passkey.added', ['dialog' => 'pkAdd', 'pkStep' => 'ask', 'pkWaiting' => false]],
]);

it('stores the same steps when nothing replaced the password meanwhile', function (string $step, string $action): void {
    $secret = 'JBSWY3DPEHPK3PXP';
    [$user] = erraMoved($step === 'on' ? null : $secret);
    RateLimiter::clear('confirm-identity:'.$user->id);
    app()->instance('request', Request::create('https://a.test/admin/account'));

    app(Tenancy::class)->enter(1, function () use ($step, $user, $secret): void {
        [$page, $press, $sends] = erraSecondStep($step, $user, $secret);
        $page->call($press, ...$sends)->assertHasNoErrors();
    });

    expect(erraAudits($action, $user))->toBe(1);
})->with([
    'turning the app on' => ['on', 'auth.2fa.enabled'],
    'turning the app off' => ['off', 'auth.2fa.disabled'],
    'moving the app' => ['move', 'auth.2fa.moved'],
    'new recovery codes' => ['codes', 'auth.2fa.recovery_regenerated'],
    'adding a passkey' => ['passkey', 'auth.passkey.added'],
]);

it('waits for a support session the account is starting at the same moment, then ends that one too', function (): void {
    [$staff, $token] = erraMoved();
    $member = User::factory()->create();
    $code = (string) Str::ulid();

    [$found, $use] = erraWhileOpen(function () use ($staff, $member, $code): ?User {
        $found = app(SupportSignIn::class)->staffOf($staff->id, $staff->signInFingerprint());
        AuditLog::query()->create([
            'action' => SupportSessions::ENTERED, 'actor_id' => $member->id, 'impersonator_id' => $staff->id, 'site_id' => 1,
            'support_session_ulid' => $code, 'meta' => ['reason' => 'Nhờ xem giúp', 'minutes' => 30], 'created_at' => now(),
        ]);

        return $found;
    }, fn (): string => erraUseOnApp($token));

    expect($found?->id)->toBe($staff->id)
        ->and($use)->toBe('waits for the member')
        ->and(erraUseOnApp($token))->toBe('restored')
        ->and(AuditLog::query()->where('action', SupportSessions::ENDED)->where('support_session_ulid', $code)->sole()->meta)->toBe(['why' => 'staff_taken_back']);
});
