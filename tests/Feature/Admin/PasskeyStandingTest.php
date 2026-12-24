<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\NotificationLink;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\OwnerInvites;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Channels\SiteDatabaseChannel;
use App\Modules\Notifications\Models\SiteNotification;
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
 * of the member, on every host, in the transaction that stores it; each gets it back at step two. One made
 * while the device asked for no fingerprint, face or PIN passes step two with such a check first, and the
 * member hears of it then. The keys and signatures are real (SoftPasskey).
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

/** A passkey of $user for $host, added on the account page; $asked: its device checked who was using it. */
function pstKey(User $user, string $host = PST_A, bool $synced = false, bool $asked = true): SoftPasskey
{
    return pstOn($host, function () use ($user, $host, $synced, $asked): SoftPasskey {
        $key = new SoftPasskey($host, backupEligible: $synced);
        $options = app(AccountPasskeys::class)->options($user, 'password');
        expect(app(AccountPasskeys::class)->add($user, $key->create((string) $options, userVerified: $asked)))->toBeInstanceOf(Passkey::class);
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

// ── a passkey made with no fingerprint, face or PIN ───────────────────────────────────

/** What is stored of whether $user's only passkey has had its device check the person; 'missing' when nothing is. */
function pstAsked(User $user): bool|string
{
    return Passkey::query()->where('user_id', $user->id)->sole()->credential['uvInitialized'] ?? 'missing';
}

/** @return list<TwoFactorDisabledNotification> the notices to $user that a passkey they had signs in alone now */
function pstToldAlone(User $user): array
{
    return Notification::sent($user, TwoFactorDisabledNotification::class,
        fn (TwoFactorDisabledNotification $notice): bool => ($notice->toSiteDatabase($user)['data']['sentence'] ?? null) === 'passkey_alone')->values()->all();
}

function pstStaff(): User
{
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    return $staff;
}

it('asks for step two first from a passkey made without a check of the person, however often it is tried alone with one', function (string $host): void {
    $user = $host === PST_CONSOLE ? pstStaff() : User::factory()->create();
    $key = pstKey($user, $host, asked: false);
    expect(pstAsked($user))->toBeFalse()->and(pstMarks($user))->toBe([true]);

    foreach ([1, 2, 3] as $try) {
        expect(pstAlone($key, $user->email))->toBe(['result' => 'needs_password'])
            ->and(pstAsked($user))->toBeFalse()
            // the answer itself was good: its counter and the time are kept
            ->and(Passkey::query()->where('user_id', $user->id)->sole())->last_used_at->not->toBeNull()->credential->toMatchArray(['counter' => $try]);
    }
    // the same refusal, on record alike, as a passkey from before a new password
    expect(array_unique(pstFailed(), SORT_REGULAR))->toBe([['label' => $user->email, 'meta' => ['reason' => 'passkey_needs_password']]])
        ->and(pstToldAlone($user))->toBe([]);
    $this->assertGuest();
})->with(['a website' => PST_A, 'the console' => PST_CONSOLE]);

it('passes step two without a check of the person, and gives the passkey nothing for it', function (): void {
    $user = User::factory()->create();
    $key = pstKey($user, asked: false);

    expect(pstStepTwo($user, $key, answer: ['userVerified' => false]))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAsked($user))->toBeFalse()
        ->and(pstAlone($key))->toBe(['result' => 'needs_password'])
        ->and(pstToldAlone($user))->toBe([]);
});

it('lets it sign in alone once it passed step two with a check of the person, and tells the member once', function (string $host, string $locale, string $subject, string $ends): void {
    app()->setLocale($locale);
    $user = $host === PST_CONSOLE ? pstStaff() : User::factory()->create();
    $key = pstKey($user, $host, asked: false);

    expect(pstStepTwo($user, $key))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAsked($user))->toBeTrue()
        ->and(pstAlone($key))->toBe(['result' => 'signed_in'])
        ->and(pstStepTwo($user, $key))->toBe(PasskeySignInResult::SignedIn);

    $told = pstToldAlone($user);
    expect($told)->toHaveCount(1);
    app()->setLocale($locale); // the worker writes in the notice's own language
    $notice = unserialize(serialize($told[0])); // as the worker reads it, on no host
    $mail = $notice->toMail($user);
    $row = $notice->toSiteDatabase($user);
    expect($mail->subject)->toBe($subject)
        ->and($mail->introLines[0])->toEndWith($ends)->toContain($host)
        ->and($mail->introLines[1])->toBe(__('notifications.mail.two_factor_passkey_added_action'))
        ->and($notice->via($user))->toBe([SiteDatabaseChannel::class, 'mail'])
        ->and($notice->locale)->toBe($locale)
        ->and($notice->tenantSiteId)->toBe($host === PST_CONSOLE ? null : 1)
        ->and($row['kind'])->toBe('security.two_factor_disabled')
        ->and($row['data']['host'])->toBe($host)
        ->and(__('notifications.security.two_factor_disabled.passkey_alone', $row['data']))->toContain($host, $row['data']['at'])
        ->and(pstOn($host, fn () => NotificationLink::for((new SiteNotification)->forceFill($row)))['url'] ?? null)
        ->toBe(route($host === PST_CONSOLE ? 'platform.account' : 'admin.account', ['tab' => 'security'], false));
})->with([
    'a website, Vietnamese' => [PST_A, 'vi', 'Khóa truy cập nay đăng nhập thẳng được', 'Từ nay khóa này đăng nhập thẳng trên '.PST_A.', không cần mật khẩu.'],
    'a website, English' => [PST_A, 'en', 'Your passkey can now sign in directly', 'It can now sign in directly on '.PST_A.', with no password.'],
    'the console, Vietnamese' => [PST_CONSOLE, 'vi', 'Khóa truy cập nay đăng nhập thẳng được', 'Từ nay khóa này đăng nhập thẳng bảng điều khiển, không cần mật khẩu.'],
    'the console, English' => [PST_CONSOLE, 'en', 'Your passkey can now sign in directly', 'It can now sign in directly to the console, with no password.'],
]);

it('lets it sign in alone after a step two that followed Google or Facebook, and tells the member too', function (string $provider): void {
    $user = User::factory()->create();
    $key = pstKey($user, asked: false);

    expect(pstStepTwo($user, $key, $provider))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAsked($user))->toBeTrue()
        ->and(pstAlone($key))->toBe(['result' => 'signed_in'])
        ->and(pstToldAlone($user))->toHaveCount(1);
})->with(['google', 'facebook']);

it('tells the member in the language picked on the sign-in page, else the one saved on their account', function (?string $picked, string $told): void {
    app()->setLocale('vi');
    $user = User::factory()->create(['preferences' => ['locale' => 'en']]);
    $key = pstKey($user, asked: false);
    app()->setLocale('vi');
    $picked === null || session(['locale' => $picked]);

    expect(pstStepTwo($user, $key))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstToldAlone($user))->toHaveCount(1)
        ->and(pstToldAlone($user)[0]->locale)->toBe($told);
})->with(['none picked' => [null, 'en'], 'another one picked' => ['ja', 'ja']]);

it('says nothing more of a passkey made with a check of the person', function (): void {
    $user = User::factory()->create();
    $key = pstKey($user);

    expect(pstAsked($user))->toBeTrue()
        ->and(pstAlone($key))->toBe(['result' => 'signed_in'])
        // passing step two without a check takes nothing away either
        ->and(pstStepTwo($user, $key, answer: ['userVerified' => false]))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstStepTwo($user, $key))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAsked($user))->toBeTrue()
        ->and(pstAlone($key))->toBe(['result' => 'signed_in'])
        ->and(pstToldAlone($user))->toBe([]);
});

it('gets it back after a new password only at a step two with a check of the person, and that is no news', function (): void {
    $user = User::factory()->create();
    $key = pstKey($user);
    pstNewPassword('reset by mail', $user);

    expect(pstAlone($key))->toBe(['result' => 'needs_password'])
        ->and(pstStepTwo($user, $key, answer: ['userVerified' => false]))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstMarks($user))->toBe([false])
        ->and(pstAlone($key))->toBe(['result' => 'needs_password'])
        ->and(pstStepTwo($user, $key))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstMarks($user))->toBe([true])
        ->and(pstAlone($key))->toBe(['result' => 'signed_in'])
        ->and(pstToldAlone($user))->toBe([]);
});

it('tells of a passkey made without a check that first passes with one after a new password', function (): void {
    $user = User::factory()->create();
    $key = pstKey($user, asked: false);
    pstNewPassword('reset by mail', $user);

    expect(pstStepTwo($user, $key))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstMarks($user))->toBe([true])
        ->and(pstAlone($key))->toBe(['result' => 'signed_in'])
        ->and(pstToldAlone($user))->toHaveCount(1);
});

it('tells nothing where the passkey still signs nobody in alone', function (string $host, bool $synced, bool $on, string $alone): void {
    $user = $host === PST_CONSOLE ? pstStaff() : User::factory()->create();
    $key = pstKey($user, $host, $synced, asked: false);
    $on || ($host === PST_CONSOLE
        ? app(PlatformSettings::class)->put('security', 'passkey_first', ['enabled' => false])
        : pstOn($host, fn () => app(SettingsRepository::class)->put('admin_access', 'passkey_first', ['enabled' => false])));

    expect(pstStepTwo($user, $key))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAsked($user))->toBeTrue()
        ->and(pstToldAlone($user))->toBe([]);
    $got = pstOn($host, fn (): array => Livewire::test(Login::class)->call('passkeyFirstOptions', null)->effects['returns'][0]);
    expect($on ? pstAlone($key)['result'] : $got['result'])->toBe($alone);
})->with([
    'a synced one on the console' => [PST_CONSOLE, true, true, 'synced_key'],
    'the switch of the console is off' => [PST_CONSOLE, false, false, 'switched_off'],
    'the switch of the website is off' => [PST_A, false, false, 'switched_off'],
]);

it('takes a passkey stored with nothing about a check as one made without it', function (): void {
    $user = User::factory()->create();
    $key = pstKey($user);
    $stored = Passkey::query()->where('user_id', $user->id)->sole();
    $stored->forceFill(['credential' => array_diff_key($stored->credential, ['uvInitialized' => true])])->save();

    expect(pstAlone($key))->toBe(['result' => 'needs_password'])
        ->and(pstAsked($user))->toBe('missing')
        ->and(pstStepTwo($user, $key, answer: ['userVerified' => false]))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAsked($user))->toBe('missing')
        ->and(pstStepTwo($user, $key))->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAsked($user))->toBeTrue()
        ->and(pstAlone($key))->toBe(['result' => 'signed_in'])
        ->and(pstToldAlone($user))->toHaveCount(1);
});

it('keeps guarding the counter, and changes nothing for an answer that proves nothing', function (): void {
    $user = User::factory()->create();
    $key = pstKey($user, asked: false);
    expect(pstStepTwo($user, $key, answer: ['counter' => 7, 'userVerified' => false]))->toBe(PasskeySignInResult::SignedIn);
    $row = fn (): array => (array) DB::table('user_passkeys')->where('user_id', $user->id)->sole();
    $before = $row();
    expect(json_decode($before['credential'], true)['counter'])->toBe(7);

    foreach ([['counter' => 7], ['origin' => 'https://b.test', 'counter' => 8]] as $answer) {
        expect(pstStepTwo($user, $key, answer: $answer))->toBe(PasskeySignInResult::Refused)
            ->and(pstAlone($key, answer: $answer))->toBe(['result' => 'refused']);
    }
    expect($row())->toBe($before)->and(pstToldAlone($user))->toBe([]);
});

it('gives a passkey nothing in a support session, and lets it pass step two', function (): void {
    [$user, $helped] = User::factory()->count(2)->create()->all();
    $key = pstKey($user, asked: false);
    // neither mark is there to begin with
    pstNewPassword('reset by mail', $user);
    expect(pstMarks($user))->toBe([false]);

    $result = pstOn(PST_A, function () use ($user, $helped, $key): PasskeySignInResult {
        request()->setLaravelSession(app('session')->driver());
        Auth::login($helped);
        app(SupportSession::class)->start(User::factory()->create(), $helped, 1, 'Kiểm tra', now()->addMinutes(30));
        expect(app(SupportSession::class)->active())->toBeTrue();
        PassedFirstStep::begin($user->fresh());
        $result = app(PasskeySignIn::class)->attempt($key->get((string) app(PasskeySignIn::class)->options()));
        app(SupportSession::class)->end();
        Auth::logout();

        return $result;
    });

    expect($result)->toBe(PasskeySignInResult::SignedIn)
        ->and(pstAsked($user))->toBeFalse()
        ->and(pstMarks($user))->toBe([false])
        ->and(pstAlone($key))->toBe(['result' => 'needs_password'])
        ->and(pstToldAlone($user))->toBe([]);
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
