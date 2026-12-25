<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\OwnerInvites;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\Fixtures\SoftPasskey;

/*
 * Which passkeys may replace the password: one made by a member who had just proved who they are, or that
 * passed step two since the account got its password. Another password takes that away from every passkey
 * of the member, on every host, in the transaction that stores it; each gets it back at step two. The
 * keys and signatures are real (SoftPasskey).
 */

const PST_A = 'a.test';
const PST_B = 'b.test';
const PST_CONSOLE = 'website.baoson.net';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs, email_change_reversals restart identity cascade');
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config([
        'services.turnstile.site_key' => '',
        'services.turnstile.secret_key' => '',
        'tenancy.base_domains' => ['baoson.net'],
        'tenancy.primary_base' => 'baoson.net',
        'tenancy.platform_host' => PST_CONSOLE,
    ]);
    RateLimiter::clear('admin-login-ip:'.sha1('127.0.0.1'));
    Notification::fake();
    Http::fake();
    fakePwnedVerifier();
    foreach ([PST_A, PST_B] as $host) {
        pstOn($host, fn () => app(SettingsRepository::class)->put('admin_access', 'passkey_first', ['enabled' => true]));
    }
    app(PlatformSettings::class)->put('security', 'passkey_first', ['enabled' => true]);
});

/** Runs $work as a request to $host, inside the website it serves. */
function pstOn(string $host, Closure $work): mixed
{
    URL::forceRootUrl('https://'.$host);
    app()->instance('request', Request::create('https://'.$host.'/admin/login'));

    return match ($host) {
        PST_CONSOLE => $work(),
        PST_B => app(Tenancy::class)->enter(2, $work),
        default => app(Tenancy::class)->enter(1, $work),
    };
}

/** A passkey of $user for $host, added on the account page. */
function pstKey(User $user, string $host = PST_A, bool $synced = false): SoftPasskey
{
    return pstOn($host, function () use ($user, $host, $synced): SoftPasskey {
        $key = new SoftPasskey($host, backupEligible: $synced);
        $options = app(AccountPasskeys::class)->options($user, 'password');
        expect(app(AccountPasskeys::class)->add($user, $key->create((string) $options)))->toBeInstanceOf(Passkey::class);
        Auth::logout();

        return $key;
    });
}

/** Leaves $user's passkeys as those made before the mark existed: for step two only. */
function pstStepTwoOnly(User $user): void
{
    DB::table('user_passkeys')->where('user_id', $user->id)->update(['is_first_factor' => false]);
}

/** @return list<bool> whether each of $user's passkeys may replace the password, the oldest first */
function pstMarks(User $user): array
{
    return Passkey::query()->where('user_id', $user->id)->orderBy('id')->get()->map(fn (Passkey $key): bool => $key->is_first_factor)->all();
}

/** One try to sign in with $key instead of the password: what the browser got. */
function pstAlone(SoftPasskey $key, ?string $email = null, array $answer = []): array
{
    return pstOn($key->host, function () use ($key, $email, $answer): array {
        $options = Livewire::test(Login::class)->call('passkeyFirstOptions', $email)->effects['returns'][0]['options'];
        $got = Livewire::test(Login::class)->call('passkeyFirstVerify', $key->get($options, ...$answer))->effects['returns'][0];
        Auth::logout();

        return $got;
    });
}

/** Step two with $key, after a password or the Google/Facebook sign-in $provider. */
function pstStepTwo(User $user, SoftPasskey $key, string $provider = '', array $answer = []): PasskeySignInResult
{
    return pstOn($key->host, function () use ($user, $key, $provider, $answer): PasskeySignInResult {
        PassedFirstStep::begin($user->fresh(), $provider);
        $result = app(PasskeySignIn::class)->attempt($key->get((string) app(PasskeySignIn::class)->options(), ...$answer));
        Auth::logout();

        return $result;
    });
}

/** @return list<array{label: string|null, meta: array<string, mixed>}> the failed sign-ins on record */
function pstFailed(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.login.failed')->orderBy('id')->get()
        ->map(fn (object $row): array => ['label' => $row->actor_label, 'meta' => json_decode($row->meta, true)])->all();
}

/** Gives $user another password in one of the ways there are: as a member of website 1, or as platform staff on the console. */
function pstNewPassword(string $how, User $user, string $host = PST_A): void
{
    if ($host === PST_CONSOLE) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
        app(PlatformAccess::class)->forgetMemo();
    } else {
        pstOn($host, fn () => grantRole($user, 'passkey-member', []));
    }
    if ($how === 'the email is taken back') {
        $token = DB::transaction(function () use ($user): string {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $from = $locked->email;
            $locked->forceFill(['email' => $to = 'moved-'.$from])->save();

            return (string) app(EmailChangeReversals::class)->issue($locked, $from, $to);
        });
        expect(app(EmailChangeReversals::class)->use($token))->not->toBeNull();

        return;
    }

    pstOn($host, function () use ($how, $user): void {
        if ($how === 'changed on the account page') {
            Livewire::actingAs($user)->test(Account::class)->set('tab', 'security')->set('current_password', 'password')
                ->set('password', 'mua-ca-phe-luc-7-gio')->set('password_confirmation', 'mua-ca-phe-luc-7-gio')
                ->call('changePassword')->assertHasNoErrors()->assertSet('passwordChanged', true);
            Auth::logout();

            return;
        }
        $invite = $how === 'set from an invitation link';
        $token = $invite ? app(OwnerInvites::class)->broker()->createToken($user) : Password::createToken($user);
        Livewire::withQueryParams(['token' => $token, 'email' => $user->email, ...($invite ? ['invite' => '1'] : [])])->test(ResetPassword::class)
            ->set('password', 'mua-ca-phe-luc-7-gio')->set('password_confirmation', 'mua-ca-phe-luc-7-gio')
            ->call('resetPassword')->assertHasNoErrors();
    });
}

// ── what the mark does ────────────────────────────────────────────────────────────────

it('asks for the password first from a passkey that has not passed step two yet, and keeps the try counted', function (): void {
    $user = User::factory()->create();
    $key = pstKey($user);
    pstStepTwoOnly($user);

    expect(pstAlone($key, $user->email))->toBe(['result' => 'needs_password'])
        // the proof was good, so the passkey is known to be offered with none listed, though it let nobody in
        ->and(DB::table('user_passkeys')->where('user_id', $user->id)->value('is_discoverable'))->toBeTrue()
        ->and(pstFailed())->toBe([['label' => $user->email, 'meta' => ['reason' => 'passkey_needs_password']]])
        ->and(pstMarks($user))->toBe([false])
        // whoever holds such a passkey gets no new tries at the password with it
        ->and(RateLimiter::attempts('admin-login:'.sha1(mb_strtolower($user->email).'|127.0.0.1')))->toBe(1)
        ->and(RateLimiter::attempts('admin-login-ip:'.sha1('127.0.0.1')))->toBe(1);
    $this->assertGuest();
});

it('says so only to whoever holds the passkey, and before the email is looked at', function (): void {
    $user = User::factory()->create();
    $key = pstKey($user);
    pstStepTwoOnly($user);

    expect(pstAlone($key, answer: ['origin' => 'https://b.test']))->toBe(['result' => 'refused'])
        ->and(pstAlone($key, answer: ['userVerified' => false]))->toBe(['result' => 'not_user_verified'])
        ->and(pstAlone($key, 'someone@example.test'))->toBe(['result' => 'refused']);

    User::query()->whereKey($user->id)->update(['email_verified_at' => null]);
    Notification::fake();
    expect(pstAlone($key))->toBe(['result' => 'needs_password']);
    Notification::assertNothingSent();
});

it('answers platform staff as before when their passkey needs the password first too', function (): void {
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    $onWebsite = pstKey($staff);
    $copied = pstKey($staff, PST_CONSOLE, synced: true);
    $kept = pstKey($staff, PST_CONSOLE);
    $outsider = pstKey(User::factory()->create(), PST_CONSOLE);
    DB::table('user_passkeys')->update(['is_first_factor' => false]);

    expect(pstAlone($onWebsite))->toBe(['result' => 'refused'])
        ->and(pstAlone($copied))->toBe(['result' => 'synced_key'])
        ->and(pstAlone($outsider))->toBe(['result' => 'refused'])
        ->and(pstAlone($kept))->toBe(['result' => 'needs_password']);
});

// ── how a passkey gets it ─────────────────────────────────────────────────────────────

it('lets a passkey replace the password once it passed step two, and only that one', function (string $provider): void {
    $user = User::factory()->create();
    [$used, $sameHost, $otherHost] = [pstKey($user), pstKey($user), pstKey($user, PST_B)];
    pstStepTwoOnly($user);

    expect(pstStepTwo($user, $used, $provider, ['origin' => 'https://b.test']))->toBe(PasskeySignInResult::Refused)
        ->and(pstMarks($user))->toBe([false, false, false])
        ->and(pstStepTwo($user, $used, $provider))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstMarks($user))->toBe([true, false, false])
        ->and(pstAlone($used))->toBe(['result' => 'signed_in'])
        ->and(pstAlone($sameHost))->toBe(['result' => 'needs_password'])
        ->and(pstAlone($otherHost))->toBe(['result' => 'needs_password']);
})->with(['after a password' => '', 'after Google' => 'google', 'after Facebook' => 'facebook']);

it('lets a passkey replace the password that was made after a fresh check of the member', function (bool $afterSignIn): void {
    $user = User::factory()->create();
    pstOn(PST_A, function () use ($afterSignIn, $user): void {
        $passkeys = app(AccountPasskeys::class);
        $afterSignIn && AccountPasskeys::grantAfterSignIn($user);
        $options = $afterSignIn ? $passkeys->optionsAfterSignIn($user) : $passkeys->options($user, 'password');
        $made = $passkeys->add($user, (new SoftPasskey(PST_A))->create((string) $options), afterSignIn: $afterSignIn);
        expect($made?->is_first_factor)->toBeTrue();
    });

    expect(pstMarks($user))->toBe([true]);
})->with(['the password typed again' => false, 'a code of step two just before' => true]);

it('ends an adding begun before the account got another password or address, in the same session too', function (bool $afterSignIn, ?string $how): void {
    $user = User::factory()->create();
    $key = new SoftPasskey(PST_A);
    $options = pstOn(PST_A, function () use ($afterSignIn, $user): ?string {
        if ($afterSignIn) {
            AccountPasskeys::grantAfterSignIn($user);

            return null;
        }

        return (string) app(AccountPasskeys::class)->options($user, 'password');
    });
    match ($how) {
        null => pstOn(PST_A, fn () => Livewire::actingAs($user)->test(Account::class)->set('tab', 'security')),
        'another address' => $user->fresh()->forceFill(['email' => 'moved-'.$user->email])->save(),
        default => pstNewPassword($how, $user),
    };

    $made = pstOn(PST_A, function () use ($afterSignIn, $user, $key, $options): ?Passkey {
        $passkeys = app(AccountPasskeys::class);
        $options ??= $passkeys->optionsAfterSignIn($user->fresh());

        return $options === null ? null : $passkeys->add($user->fresh(), $key->create($options), afterSignIn: $afterSignIn);
    });

    expect($made === null)->toBe($how !== null)
        ->and(pstMarks($user))->toBe($how === null ? [true] : []);
})->with(['the password typed again' => false, 'a code of step two just before' => true])
    ->with(['changed on the account page' => 'changed on the account page', 'reset by mail' => 'reset by mail', 'another address, the same password' => 'another address', 'all as it was' => null]);

it('is set by no form data', function (): void {
    expect((new Passkey)->isFillable('is_first_factor'))->toBeFalse()
        ->and((new Passkey)->isFillable('is_discoverable'))->toBeFalse();
});

// ── how all of them lose it ───────────────────────────────────────────────────────────

it('takes it from every passkey of the member, on every host, when the account gets another password', function (string $how): void {
    [$user, $other] = User::factory()->count(2)->create()->all();
    [$here, $there] = [pstKey($user), pstKey($user, PST_B)];
    pstKey($other);
    // long before the email changed, so taking it back keeps them
    DB::table('user_passkeys')->update(['created_at' => now()->subDays(30)]);
    expect(pstMarks($user))->toBe([true, true]);

    pstNewPassword($how, $user);

    expect(Hash::check('password', $user->fresh()->password))->toBeFalse()
        ->and(pstMarks($user))->toBe([false, false])
        ->and(pstMarks($other))->toBe([true])
        ->and(pstAlone($here))->toBe(['result' => 'needs_password'])
        ->and(pstAlone($there))->toBe(['result' => 'needs_password'])
        // still good at step two, which gives it back
        ->and(pstStepTwo($user, $there))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAlone($there))->toBe(['result' => 'signed_in'])
        ->and(pstAlone($here))->toBe(['result' => 'needs_password']);
})->with(['reset by mail', 'set from an invitation link', 'changed on the account page', 'the email is taken back']);

// On the console: a website's request is one transaction as a whole, which would undo it all by itself.
it('keeps the password and the passkeys as they were when that step fails', function (string $how): void {
    $user = User::factory()->create();
    pstKey($user);
    pstKey($user, PST_B);
    DB::table('user_passkeys')->update(['created_at' => now()->subDays(30)]);
    $stop = true;
    DB::listen(function (QueryExecuted $query) use (&$stop): void {
        if ($stop && str_starts_with($query->sql, 'update "user_passkeys" set "is_first_factor"')) {
            $stop = false;
            throw new RuntimeException('stopped half way');
        }
    });

    expect(fn () => pstNewPassword($how, $user, PST_CONSOLE))->toThrow(RuntimeException::class, 'stopped half way')
        ->and($stop)->toBeFalse()
        ->and(Hash::check('password', $user->fresh()->password))->toBeTrue()
        ->and(pstMarks($user))->toBe([true, true]);
})->with(['reset by mail', 'changed on the account page', 'the email is taken back']);
