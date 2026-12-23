<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Undoing an email change under real races. The member's row is locked first, as a change of email
 * does, and the request is read again under that lock: two uses at once run one after the other, and
 * a use at the same moment as another change of email waits for it, then undoes that one too. A new
 * password whose check passed before the undo is not stored after it.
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

/** A member of website 1 with the password «old-password-123», whose email was just changed; and the token that undoes it. */
function erraMoved(): array
{
    seedTenancy();
    fakePwnedVerifier();
    $user = User::factory()->create(['email' => 'erra-'.Str::lower(Str::random(12)).'@example.test', 'password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'reversal-member', []));
    RateLimiter::clear('account-reauth:'.$user->id);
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
