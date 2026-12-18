<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Actions\ConfirmIdentity;
use App\Modules\Identity\Actions\IdentityCheck;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * A stored set of recovery codes that can no longer be read (the app key changed without the old one
 * kept, or the value is damaged) is an empty set: no code is ever taken from it, every place that
 * takes a recovery code answers with its ordinary wrong-code line, try count and audit, the account
 * page still opens, and a new set replaces it. An authenticator secret that can no longer be read
 * refuses every app code the same way.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
    Notification::fake();
    app()->setLocale('vi');
});
afterEach(fn () => User::encryptUsing(null));

/** A member of site 1 with the app on; returns the member (fresh), their secret and their recovery codes. */
function unreadableMember(): array
{
    $user = User::factory()->create(['password' => Hash::make('old-password-123')]);
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']));
    foreach (['account-reauth:'.$user->id, 'account-2fa:'.$user->id, 'confirm-identity:'.$user->id, SecondFactorGuesses::key($user)] as $key) {
        RateLimiter::clear($key);
    }
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));
    $user = $user->fresh();

    return [$user, $secret, $user->two_factor_recovery_codes];
}

/** What another app key made of $plain. */
function underAnotherKey(string $plain): string
{
    return (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString($plain);
}

/** Put $value in the member's column as it is, past the model's cast; returns the member read again. */
function storeRaw(User $user, string $column, string $value): User
{
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update([$column => $value]);

    return $user->fresh();
}

function rawCodes(User $user): mixed
{
    return DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->value('two_factor_recovery_codes');
}

/** Sign-in step two, the recovery way, as a fresh visitor with the password already right. */
function recoverySignIn(User $user, string $code): mixed
{
    Auth::logout();
    session(['2fa.user_id' => $user->getAuthIdentifier()]);

    return Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)
        ->call('useMethod', 'recovery')->set('code', $code)->call('verify');
}

/** A stored value of no use, made from $codes in the way $kind names. */
function unusableSet(string $kind, array $codes): string
{
    return match ($kind) {
        'another app key' => underAnotherKey((string) json_encode($codes)),
        'not a ciphertext' => 'not-an-encrypted-value',
        'one code instead of a list' => Crypt::encryptString((string) json_encode($codes[0])),
        'not JSON' => Crypt::encryptString($codes[0]),
    };
}

dataset('unusable sets', ['another app key', 'not a ciphertext', 'one code instead of a list', 'not JSON']);

it('opens the account page on an unusable set, with no codes left and the button that makes new ones', function (string $kind): void {
    [$user, , $codes] = unreadableMember();
    $user = storeRaw($user, 'two_factor_recovery_codes', unusableSet($kind, $codes));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(Account::class)->set('tab', 'security')
        ->assertOk()
        ->assertSee(__('admin.account.tfa_codes_left', ['count' => 0]))
        ->assertSeeHtml("openDialog('regen')"));
    $this->actingAs($user)->get('http://a.test/admin/account?tab=security')->assertOk();
})->with('unusable sets');

it('refuses every code of an unusable set at sign-in as a wrong code, and leaves what is stored alone', function (string $kind): void {
    [$user, , $codes] = unreadableMember();
    $value = unusableSet($kind, $codes);
    $user = storeRaw($user, 'two_factor_recovery_codes', $value);

    recoverySignIn($user, $codes[0])->assertOk()
        ->assertHasErrors('code')->assertSee(__('auth.two_factor_invalid'))->assertNoRedirect();

    expect(Auth::check())->toBeFalse()
        ->and(session('2fa.user_id'))->toBe($user->id)
        ->and(rawCodes($user))->toBe($value);
})->with('unusable sets');

it('counts tries against an unreadable set like any other, then locks on record', function (): void {
    [$user, , $codes] = unreadableMember();
    $user = storeRaw($user, 'two_factor_recovery_codes', underAnotherKey((string) json_encode($codes)));
    $locks = fn (): int => DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.2fa.locked')->where('actor_id', $user->id)->count();

    foreach (range(1, SecondFactorGuesses::ATTEMPTS) as $try) {
        recoverySignIn($user, $codes[$try])->assertSee(__('auth.two_factor_invalid'));
        expect(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe($try);
    }
    expect($locks())->toBe(0);

    recoverySignIn($user, $codes[0])->assertHasErrors('code')->assertDontSee(__('auth.two_factor_invalid'));
    expect($locks())->toBe(1)->and(Auth::check())->toBeFalse();
});

it('refuses a code of an unusable set when moving the app to a new phone', function (string $kind): void {
    [$user, , $codes] = unreadableMember();
    $user = storeRaw($user, 'two_factor_recovery_codes', unusableSet($kind, $codes));

    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user)->test(Account::class)->set('tab', 'security')
        ->call('openMove')->set('mvPassword', 'old-password-123')->set('mvOld', $codes[0])->call('checkMove')
        ->assertHasErrors('mvOld')->assertSee(__('admin.account.mv_rc_wrong'))->assertSet('mvStep', 1));
    expect(session('account.tfa_move'))->toBeNull()
        ->and(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(1);
})->with('unusable sets');

it('refuses a code of an unusable set on the email change', function (string $kind): void {
    [$user, , $codes] = unreadableMember();
    $user = storeRaw($user, 'two_factor_recovery_codes', unusableSet($kind, $codes));

    app(Tenancy::class)->enter(1, function () use ($user, $codes): void {
        $page = Livewire::actingAs($user)->test(Account::class)
            ->call('openEmailChange')->set('newEmail', 'moi-'.Str::lower(Str::random(8)).'@example.test')
            ->set('emailPassword', 'old-password-123')->call('startEmailChange')->assertSet('emailFactor', 'app')
            ->set('emailUseRecovery', true)->set('emailFactorCode', $codes[0])->call('verifyEmailFactor')
            ->assertHasErrors('emailFactorCode')->assertSet('emailStep', 2);
        // the form is not drawn on the page: the line is read where the component keeps it
        expect($page->errors()->first('emailFactorCode'))->toBe(__('admin.account.em_recovery_wrong'));
    });
})->with('unusable sets');

it('stops a move whose recovery code became unreadable before the last step, writing nothing', function (): void {
    [$user, $secret, $codes] = unreadableMember();
    $service = app(TwoFactorService::class);
    $value = underAnotherKey((string) json_encode($codes));
    storeRaw($user, 'two_factor_recovery_codes', $value);
    $new = $service->generateSecret();

    // $user still holds the set as it was when the page loaded
    expect($service->moveTo($user, $service->fingerprint($user), $new, totpCode($new), TwoFactorService::recoveryDigest($codes[0])))
        ->toBe(TwoFactorService::MOVE_RECOVERY_GONE)
        ->and($user->fresh()->two_factor_secret)->toBe($secret)
        ->and(rawCodes($user))->toBe($value);
});

it('moves the app with a code of the old one while the recovery codes are unreadable, leaving them as stored', function (): void {
    [$user, $secret, $codes] = unreadableMember();
    $service = app(TwoFactorService::class);
    $value = underAnotherKey((string) json_encode($codes));
    $user = storeRaw($user, 'two_factor_recovery_codes', $value);
    $new = $service->generateSecret();

    expect($service->moveTo($user, $service->fingerprint($user), $new, totpCode($new), null))->toBe(TwoFactorService::MOVED)
        ->and($user->fresh()->two_factor_secret)->toBe($new)
        ->and(rawCodes($user))->toBe($value);
});

it('replaces an unusable set with new codes, each of which signs in once', function (string $kind): void {
    [$user, , $codes] = unreadableMember();
    $user = storeRaw($user, 'two_factor_recovery_codes', unusableSet($kind, $codes));

    $fresh = app(Tenancy::class)->enter(1, fn (): array => Livewire::actingAs($user)->test(Account::class)->set('tab', 'security')
        ->call('openDialog', 'regen')->set('confirmPassword', 'old-password-123')->call('regenerateRecoveryCodes')
        ->assertHasNoErrors()->assertSet('dialog', 'codes')
        ->get('recoveryCodes'));

    expect($fresh)->toHaveCount(8)
        ->and($user->fresh()->two_factor_recovery_codes)->toBe($fresh);

    recoverySignIn($user, $codes[0])->assertSee(__('auth.two_factor_invalid')); // a code of the lost set stays lost
    expect(Auth::check())->toBeFalse();

    recoverySignIn($user, $fresh[0])->assertHasNoErrors()->assertRedirect();
    expect(Auth::id())->toBe($user->id)
        ->and($user->fresh()->two_factor_recovery_codes)->toBe(array_slice($fresh, 1));

    recoverySignIn($user, $fresh[0])->assertSee(__('auth.two_factor_invalid'));
    expect(Auth::check())->toBeFalse();
})->with('unusable sets');

it('reads a set that decrypts as before: what is left is counted and a code passes once', function (): void {
    [$user, , $codes] = unreadableMember();

    expect($user->recoveryCodes())->toBe($codes)
        ->and((new User)->recoveryCodes())->toBe([]);
    recoverySignIn($user, $codes[0])->assertHasNoErrors()->assertRedirect();
    expect($user->fresh()->recoveryCodes())->toBe(array_slice($codes, 1));
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($user->fresh())->test(Account::class)->set('tab', 'security')
        ->assertSee(__('admin.account.tfa_codes_left', ['count' => 7])));
});

it('treats only a failed decryption as empty: any other fault is still thrown', function (): void {
    [$user] = unreadableMember();
    User::encryptUsing(new class(random_bytes(32), 'aes-256-cbc') extends Encrypter
    {
        public function decrypt($payload, $unserialize = true)
        {
            throw new LogicException('broken encrypter');
        }
    });

    try {
        expect(fn () => $user->recoveryCodes())->toThrow(LogicException::class)
            ->and(fn () => $user->authenticatorSecret())->toThrow(LogicException::class);
    } finally {
        User::encryptUsing(null);
    }
});

it('refuses an app code as a wrong one when the authenticator secret is unreadable', function (): void {
    [$user, $secret] = unreadableMember();
    $user = storeRaw($user, 'two_factor_secret', underAnotherKey($secret));
    expect(fn () => $user->two_factor_secret)->toThrow(DecryptException::class);

    Auth::logout();
    session(['2fa.user_id' => $user->id]);
    Livewire::test(TwoFactorChallenge::class)->set('pkSupported', false)->set('code', totpCode($secret))->call('verify')
        ->assertOk()->assertHasErrors('code')->assertSee(__('auth.step2_err_app'))->assertNoRedirect();

    expect(Auth::check())->toBeFalse()
        ->and(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(1)
        ->and(app(ConfirmIdentity::class)->code($user, totpCode($secret)))->toBe(IdentityCheck::Wrong)
        ->and(RateLimiter::attempts('confirm-identity:'.$user->id))->toBe(1);
});

it('moves the app with a recovery code while the old secret is unreadable, and refuses once that secret changes', function (): void {
    [$user, , $codes] = unreadableMember();
    $start = function (string $code) use ($user): mixed {
        $this->actingAs($user->fresh());

        return Livewire::test(Account::class)->call('openMove')
            ->set('mvPassword', 'old-password-123')->set('mvOld', $code)->call('checkMove');
    };
    $user = storeRaw($user, 'two_factor_secret', underAnotherKey('JBSWY3DPEHPK3PXP'));

    $start($codes[0].'x')->assertHasErrors(['mvOld'])->assertSet('mvStep', 1);

    // the stored secret is replaced while the move is open: the move no longer counts
    $page = $start($codes[0])->assertHasNoErrors()->assertSet('mvStep', 2)->call('moveNext');
    $user = storeRaw($user, 'two_factor_secret', $other = underAnotherKey('JBSWY3DPEHPK3PXP'));
    $page->set('mvNew', totpCode(session('account.tfa_move')['secret']))->call('confirmMove')->assertNotSet('mvStep', 4);
    expect($user->fresh()->getRawOriginal('two_factor_secret'))->toBe($other)
        ->and($user->fresh()->recoveryCodes())->toHaveCount(count($codes));

    $page = $start($codes[0])->assertSet('mvStep', 2)->call('moveNext');
    $new = session('account.tfa_move')['secret'];
    $page->set('mvNew', totpCode($new))->call('confirmMove')->assertHasNoErrors()->assertSet('mvStep', 4);
    expect($user->fresh()->authenticatorSecret())->toBe($new)
        ->and($user->fresh()->recoveryCodes())->toBe(array_slice($codes, 1));
});

/** A member whose secret and recovery codes were both stored under another app key. */
function bothUnreadable(): array
{
    [$user, $secret, $codes] = unreadableMember();
    storeRaw($user, 'two_factor_secret', underAnotherKey($secret));

    return [storeRaw($user, 'two_factor_recovery_codes', underAnotherKey((string) json_encode($codes))), $secret, $codes];
}

function storedUser(User $user): object
{
    return DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->first();
}

it('leaves unreadable columns as they are when something else is saved', function (bool $previous): void {
    [$user] = bothUnreadable();
    $before = storedUser($user);
    if ($previous) {
        User::encryptUsing((new Encrypter(random_bytes(32), 'aes-256-cbc'))->previousKeys([random_bytes(32)]));
    }
    $user->forceFill(['job_title' => 'X', 'email_verified_at' => now()->addDay()]);
    expect(array_keys($user->getDirty()))->toEqualCanonicalizing(['job_title', 'email_verified_at']);
    $user->save();
    $after = storedUser($user);
    expect($after->two_factor_secret)->toBe($before->two_factor_secret)
        ->and($after->two_factor_recovery_codes)->toBe($before->two_factor_recovery_codes)
        ->and($after->job_title)->toBe('X');
    $user->toArray();
    $user->refresh()->touch();
    expect(storedUser($user)->two_factor_secret)->toBe($before->two_factor_secret);
})->with(['no previous key' => false, 'previous keys kept' => true]);

it('asks for the second step when neither column can be read', function (): void {
    [$user] = bothUnreadable();
    Auth::logout();
    Livewire::test(Login::class)->set('email', $user->email)->set('password', 'old-password-123')->call('login');
    expect(Auth::check())->toBeFalse()->and(session('2fa.user_id'))->toBe($user->id);
});

it('refuses a move when the secret turned readable or unreadable between its steps', function (): void {
    [$user, $secret] = unreadableMember();
    $s = app(TwoFactorService::class);
    $good = storedUser($user)->two_factor_secret;
    $fromReadable = $s->fingerprint($user);
    $bad = storeRaw($user, 'two_factor_secret', underAnotherKey($secret));
    $fromBad = $s->fingerprint($bad);
    $n1 = $s->generateSecret();
    expect($s->moveTo($user, $fromReadable, $n1, totpCode($n1), null))->toBe(TwoFactorService::MOVE_CHANGED);
    $again = storeRaw($user, 'two_factor_secret', $good);
    $n2 = $s->generateSecret();
    expect($s->moveTo($bad, $fromBad, $n2, totpCode($n2), null))->toBe(TwoFactorService::MOVE_CHANGED);
    // same plaintext stored again under the same key: still the same secret
    storeRaw($user, 'two_factor_secret', Crypt::encryptString($secret));
    $n3 = $s->generateSecret();
    expect($s->moveTo($again, $fromReadable, $n3, totpCode($n3), null))->toBe(TwoFactorService::MOVED);
});

it('turns the app off with the password when neither column can be read', function (): void {
    [$user] = bothUnreadable();
    app(Tenancy::class)->enter(1, function () use ($user): void {
        Livewire::actingAs($user)->test(Account::class)->set('tab', 'security')
            ->call('openDialog', 'disable')->set('confirmPassword', 'nope')->call('disableTwoFactor')->assertHasErrors('confirmPassword');
        expect(storedUser($user)->two_factor_confirmed_at)->not->toBeNull();
        Livewire::actingAs($user->fresh())->test(Account::class)->set('tab', 'security')
            ->call('openDialog', 'enable')->assertSet('dialogOpen', false)
            ->call('openDialog', 'disable')->set('confirmPassword', 'old-password-123')->call('disableTwoFactor')->assertHasNoErrors();
    });
    $r = storedUser($user);
    expect([$r->two_factor_secret, $r->two_factor_recovery_codes, $r->two_factor_confirmed_at])->toBe([null, null, null]);
});

it('reads a value stored under a previous app key and replaces one it cannot read', function (): void {
    [$user, $secret, $codes] = unreadableMember();
    $old = random_bytes(32);
    storeRaw($user, 'two_factor_secret', (new Encrypter($old, 'aes-256-cbc'))->encryptString($secret));
    $user = storeRaw($user, 'two_factor_recovery_codes', underAnotherKey((string) json_encode($codes)));
    User::encryptUsing((new Encrypter(random_bytes(32), 'aes-256-cbc'))->previousKeys([$old]));
    $user = $user->fresh();
    expect($user->authenticatorSecret())->toBe($secret)->and($user->recoveryCodes())->toBe([]);
    $user->forceFill(['two_factor_recovery_codes' => ['AAAA-BBBB']])->save();
    expect($user->fresh()->recoveryCodes())->toBe(['AAAA-BBBB']);
});

it('warns the operator once an hour per column, without any value', function (): void {
    [$user, $secret] = bothUnreadable();
    Cache::forget('users.unreadable:two_factor_secret');
    Cache::forget('users.unreadable:two_factor_recovery_codes');
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$lines): void {
        $lines[] = $log->level.': '.$log->message.json_encode($log->context);
    });
    foreach ([1, 2] as $ignored) {
        $user->recoveryCodes();
        $user->authenticatorSecret();
    }
    expect($lines)->toHaveCount(2)
        ->and($lines[0])->toStartWith('warning: A stored two_factor_recovery_codes could not be decrypted')
        ->and($lines[1])->toStartWith('warning: A stored two_factor_secret could not be decrypted')
        ->and(implode('', $lines))->not->toContain($secret)->not->toContain($user->email);
    $this->travel(61)->minutes();
    $user->recoveryCodes();
    expect($lines)->toHaveCount(3);
});
