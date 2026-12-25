<?php

use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\EmailChangeReversal;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/*
 * account:give-address: support gives a sign-in address again to an account that has none, on record,
 * with nobody signed in to the console.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate email_change_reversals, audit_logs, password_reset_tokens restart identity cascade');
    DB::table('users')->where('email', 'like', '%@account.invalid')->delete();
    DB::table('users')->where('email', 'like', '%@give.example.com')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Notification::fake();
});

/** An account left without an address after a change from $had was taken back; staff with $role. */
function gaaLocked(string $had = 'before@give.example.com', ?string $role = null): User
{
    $user = User::factory()->create(['email' => $had, 'password' => Hash::make('old-password-123')]);
    if ($role !== null) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
        app(PlatformAccess::class)->forgetMemo();
    }
    DB::transaction(function () use ($user, $had): void {
        $user->forceFill(['email' => User::unreachableEmail(), 'email_verified_at' => null])->save();
        app(EmailChangeReversals::class)->issue($user, $had, 'moved-'.$had);
    });

    return $user->fresh();
}

/** @param  array<string, mixed>  $with */
function gaaRun(string $account, string $email, array $with = []): mixed
{
    return test()->artisan('account:give-address', [
        'account' => $account, 'email' => $email, '--by' => 'Support desk', '--reason' => 'checked on the phone', '--yes' => true, ...$with,
    ]);
}

it('gives the address to the only super admin with nobody else on the platform, on record', function (): void {
    $user = gaaLocked(role: 'super_admin');

    gaaRun('before@give.example.com', ' New@give.example.com ')->assertSuccessful();

    $after = $user->fresh();
    $row = AuditLog::query()->where('action', 'identity.email.given_back')->sole();
    expect($after->email)->toBe('new@give.example.com')
        ->and($after->hasVerifiedEmail())->toBeTrue()
        ->and($row->actor_id)->toBeNull()
        ->and($row->actor_label)->toBe('Support desk')
        ->and($row->auditable_id)->toEqual($user->id)
        ->and($row->meta)->toMatchArray(['email' => 'new@give.example.com', 'reason' => 'checked on the phone']);
});

it('ends what is open or waiting on the account', function (): void {
    $user = gaaLocked();
    $remember = $user->getRememberToken();
    Password::broker()->createToken($user);
    app(EmailChange::class)->begin($user, 'some-session', 'x@give.example.com');
    $passkey = Passkey::query()->forceCreate([
        'user_id' => $user->id, 'rp_id' => 'www.example.test', 'credential_id' => Str::random(40), 'credential' => [],
        'name' => 'Phone', 'is_first_factor' => true,
    ]);

    gaaRun($user->ulid, 'new@give.example.com')->assertSuccessful();

    $after = $user->fresh();
    expect($after->password)->not->toBe($user->password)
        ->and($after->getRememberToken())->not->toBe($remember)
        ->and(DB::table('password_reset_tokens')->count())->toBe(0)
        ->and(EmailChangeReversal::query()->whereNull('used_at')->count())->toBe(0)
        ->and(app(EmailChange::class)->newAddress($user, 'some-session'))->toBeNull()
        ->and($passkey->fresh()?->is_first_factor)->toBeFalse();
});

it('names a staff account that runs it as the one who did', function (): void {
    $staff = User::factory()->create(['email' => 'staff@give.example.com']);
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    $user = gaaLocked();

    gaaRun($user->ulid, 'new@give.example.com', ['--by' => 'staff@give.example.com'])->assertSuccessful();

    expect(AuditLog::query()->where('action', 'identity.email.given_back')->sole()->actor_id)->toEqual($staff->id);
});

it('changes nothing when it is refused', function (Closure $args, string $says): void {
    $user = gaaLocked();
    User::factory()->create(['email' => 'taken@give.example.com']);

    [$account, $email, $with] = $args($user);
    gaaRun($account, $email, $with)->expectsOutputToContain($says)->assertFailed();

    expect($user->fresh()->only(['email', 'password']))->toBe($user->only(['email', 'password']))
        ->and(EmailChangeReversal::query()->whereNull('used_at')->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'identity.email.given_back')->count())->toBe(0);
})->with([
    'an address in use, whatever its case' => [fn (User $u): array => [$u->ulid, 'Taken@give.example.com', []], 'Another account signs in'],
    'no reason' => [fn (User $u): array => [$u->ulid, 'new@give.example.com', ['--reason' => ' ']], '--reason'],
    'nobody named' => [fn (User $u): array => [$u->ulid, 'new@give.example.com', ['--by' => null]], '--by'],
    'no address at all' => [fn (User $u): array => [$u->ulid, 'nonsense', []], 'is not an address'],
    'an address no mail can reach' => [fn (User $u): array => [$u->ulid, 'locked-1@account.invalid', []], 'is not an address'],
    'an account that has an address' => [fn (User $u): array => ['taken@give.example.com', 'new@give.example.com', []], 'No account without an address'],
]);

it('lists the accounts without an address when the one named is not found', function (): void {
    $user = gaaLocked();

    gaaRun('unknown@give.example.com', 'new@give.example.com')->expectsOutputToContain($user->ulid)->assertFailed();
});

it('asks first, and changes nothing on a no', function (): void {
    $user = gaaLocked();

    gaaRun($user->ulid, 'new@give.example.com', ['--yes' => false])
        ->expectsConfirmation('Give this account the address new@give.example.com?', 'no')
        ->assertFailed();

    expect($user->fresh()->email)->toBe($user->email);
});

it('gives nothing to an account another run already helped, nor an address taken while it asked', function (): void {
    $user = gaaLocked();
    $stale = $user->fresh();
    User::factory()->create(['email' => 'taken@give.example.com']);
    $reversals = app(EmailChangeReversals::class);

    expect($reversals->giveAddress($user, 'taken@give.example.com', []))->toBe(EmailChangeReversals::IN_USE)
        ->and($user->fresh()->email)->toBe($user->email)
        ->and($reversals->giveAddress($user, 'new@give.example.com', []))->toBe(EmailChangeReversals::GIVEN)
        ->and($reversals->giveAddress($stale, 'third@give.example.com', []))->toBe(EmailChangeReversals::HAS_ADDRESS)
        ->and($user->fresh()->email)->toBe('new@give.example.com');
});
