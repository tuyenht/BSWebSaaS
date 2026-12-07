<?php

use App\Modules\Admin\Notifications\TwoFactorDisabledNotification;
use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Actions\ConfirmIdentity;
use App\Modules\Identity\Actions\IdentityCheck;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use App\Modules\Notifications\Channels\SiteDatabaseChannel;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Tests\Fixtures\SoftPasskey;

/*
 * A passkey is one more way through the second step of sign-in, bound to the exact host it was made
 * on. The authenticator below signs with a real key; the server checks it with the WebAuthn library.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->table('user_passkeys')->delete();
    pkOnHost('site-a.test');
});

function pkOnHost(string $host): void
{
    app()->instance('request', Request::create('https://'.$host.'/admin/two-factor-challenge'));
}

function pkAuditCount(string $action, User $user, ?string $factor = null): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')
        ->where('action', $action)->where('actor_id', $user->id)
        ->when($factor !== null, fn ($q) => $q->whereRaw("meta->>'factor' = ?", [$factor]))
        ->count();
}

/** A member with one passkey on the current host, made through the account side. */
function pkEnrolled(?User $user = null, string $host = 'site-a.test'): array
{
    pkOnHost($host);
    $user ??= User::factory()->create();
    $key = new SoftPasskey($host);
    $added = app(AccountPasskeys::class)->add($user, $key->create(pkAddOptions($user)), 'Điện thoại');
    expect($added)->toBeInstanceOf(Passkey::class);

    return [$user, $key];
}

/** The options for adding a passkey, after the member's password (the factory's is «password»). */
function pkAddOptions(User $user): string
{
    $options = app(AccountPasskeys::class)->options($user, 'password');
    expect($options)->toBeString();

    return $options;
}

/** The member waits at step two, as Login leaves them. */
function pkStage(User $user): void
{
    Auth::logout();
    session()->forget(['passkey.assert', 'passkey.register']);
    session(['2fa.user_id' => $user->id]);
}

it('adds a passkey on this host and signs in with it at the second step', function (): void {
    [$user, $key] = pkEnrolled();
    $row = Passkey::query()->where('user_id', $user->id)->sole();
    expect($row->rp_id)->toBe('site-a.test')
        ->and($row->credential_id)->toBe($key->id())
        ->and($row->name)->toBe('Điện thoại')
        ->and(pkAuditCount('auth.passkey.added', $user))->toBe(1);

    pkStage($user);
    $options = app(PasskeySignIn::class)->options();
    expect($options)->not->toBeNull();

    expect(app(PasskeySignIn::class)->attempt($key->get($options)))->toBe(PasskeySignInResult::SignedIn)
        ->and(Auth::id())->toBe($user->id)
        ->and(session()->has('2fa.user_id'))->toBeFalse()
        ->and($row->fresh()->last_used_at)->not->toBeNull()
        ->and(pkAuditCount('auth.login.succeeded', $user, 'passkey'))->toBe(1);
});

it('tells the authenticator the member by ulid, never by row id', function (): void {
    $user = User::factory()->create();
    $options = json_decode(app(PasskeyService::class)->registrationOptions($user, 'site-a.test'), true);

    expect(Base64UrlSafe::decodeNoPadding(rtrim($options['user']['id'], '=')))->toBe($user->ulid)
        ->and($options['rp']['id'])->toBe('site-a.test')
        ->and($options['attestation'] ?? 'none')->toBe('none');
});

it('refuses a passkey answer from any origin but https on this exact host', function (string $origin): void {
    $user = User::factory()->create();
    $accounts = app(AccountPasskeys::class);

    $key = new SoftPasskey('site-a.test');
    expect($accounts->add($user, $key->create(pkAddOptions($user), $origin)))->toBeNull();

    [$user, $key] = pkEnrolled($user);
    pkStage($user);
    $signIn = app(PasskeySignIn::class);
    expect($signIn->attempt($key->get((string) $signIn->options(), $origin)))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
})->with([
    'another site' => 'https://site-b.test',
    'plain http' => 'http://site-a.test',
    'a subdomain' => 'https://evil.site-a.test',
    'another port' => 'https://site-a.test:8443',
]);

it('neither offers nor accepts a passkey on a host other than the one it was made on', function (): void {
    [$user, $key] = pkEnrolled(host: 'site-a.test');

    pkOnHost('site-b.test');
    pkStage($user);
    expect(app(PasskeySignIn::class)->options())->toBeNull();

    // the browser on site-b answering with the site-a passkey, against a challenge site-a gave
    pkOnHost('site-a.test');
    $options = (string) app(PasskeySignIn::class)->options();
    pkOnHost('site-b.test');
    expect(app(PasskeySignIn::class)->attempt($key->get($options, 'https://site-b.test')))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
});

it('uses a challenge once, and not after it ran out', function (): void {
    [$user, $key] = pkEnrolled();
    pkStage($user);
    $signIn = app(PasskeySignIn::class);

    $answer = $key->get((string) $signIn->options());
    expect($signIn->attempt('{"broken":'))->toBe(PasskeySignInResult::Refused)
        // the failed try above already took the challenge: the right answer to it no longer passes
        ->and($signIn->attempt($answer))->toBe(PasskeySignInResult::Refused);

    $late = $key->get((string) $signIn->options());
    $this->travel(PasskeyService::TTL + 1)->seconds();
    expect($signIn->attempt($late))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
});

it('never signs a member in with another member’s passkey', function (): void {
    [$owner, $ownerKey] = pkEnrolled();
    [$other, $otherKey] = pkEnrolled();

    pkStage($other);
    $signIn = app(PasskeySignIn::class);
    expect($signIn->attempt($ownerKey->get((string) $signIn->options())))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();

    pkStage($other);
    expect($signIn->attempt($otherKey->get((string) $signIn->options())))->toBe(PasskeySignInResult::SignedIn)
        ->and(Auth::id())->toBe($other->id);
});

it('refuses a passkey whose sign counter went backwards, as a copied key would', function (): void {
    [$user, $key] = pkEnrolled();
    $signIn = app(PasskeySignIn::class);

    pkStage($user);
    expect($signIn->attempt($key->get((string) $signIn->options(), counter: 7)))->toBe(PasskeySignInResult::SignedIn);

    pkStage($user);
    expect($signIn->attempt($key->get((string) $signIn->options(), counter: 3)))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
});

it('counts passkey tries in the one second-step budget and puts a lock on record', function (): void {
    [$user, $key] = pkEnrolled();
    pkStage($user);
    RateLimiter::clear(SecondFactorGuesses::key($user));
    $signIn = app(PasskeySignIn::class);

    foreach (range(1, SecondFactorGuesses::ATTEMPTS) as $ignored) {
        expect($signIn->attempt('{}'))->toBe(PasskeySignInResult::Refused);
    }

    // even the right passkey waits now, as a right app code would
    expect($signIn->attempt($key->get((string) $signIn->options())))->toBe(PasskeySignInResult::Locked)
        ->and(pkAuditCount('auth.2fa.locked', $user, 'passkey'))->toBe(1)
        ->and(SecondFactorGuesses::take($user))->toBeFalse();
    $this->assertGuest();

    RateLimiter::clear(SecondFactorGuesses::key($user));
});

it('sends back to sign-in when nobody waits at step two', function (): void {
    [$user, $key] = pkEnrolled();
    Auth::logout();
    session()->forget('2fa.user_id');

    expect(app(PasskeySignIn::class)->options())->toBeNull()
        ->and(app(PasskeySignIn::class)->attempt('{}'))->toBe(PasskeySignInResult::NotStaged);
    $this->assertGuest();
});

it('never signs a member who is not platform staff in on the console', function (): void {
    $console = (string) config('tenancy.platform_host');
    [$user, $key] = pkEnrolled(host: $console);
    pkStage($user);
    $signIn = app(PasskeySignIn::class);
    // the screen hands out no options here; an answer built on options made another way still fails
    $options = (string) app(PasskeyService::class)->assertionOptions($user, $console);

    expect($signIn->options())->toBeNull()
        ->and($signIn->attempt($key->get($options)))->toBe(PasskeySignInResult::NotStaged)
        ->and(session()->has('2fa.user_id'))->toBeFalse();
    $this->assertGuest();
});

it('keeps at most ten passkeys per member and host, and one authenticator once', function (): void {
    [$user, $key] = pkEnrolled();
    $accounts = app(AccountPasskeys::class);

    expect($accounts->add($user, $key->create(pkAddOptions($user))))->toBeNull();

    foreach (range(2, PasskeyService::MAX_PER_HOST) as $ignored) {
        expect($accounts->add($user, (new SoftPasskey('site-a.test'))->create(pkAddOptions($user))))->not->toBeNull();
    }
    expect($accounts->add($user, (new SoftPasskey('site-a.test'))->create(pkAddOptions($user))))->toBeNull()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(PasskeyService::MAX_PER_HOST);

    pkOnHost('site-b.test');
    expect($accounts->add($user, (new SoftPasskey('site-b.test'))->create(pkAddOptions($user))))->not->toBeNull();
});

it('removes only the member’s own passkey, on record', function (): void {
    [$owner] = pkEnrolled();
    [$other] = pkEnrolled();
    $ulid = Passkey::query()->where('user_id', $owner->id)->value('ulid');
    $accounts = app(AccountPasskeys::class);

    expect($accounts->remove($other, $ulid))->toBeFalse()
        ->and(Passkey::query()->where('ulid', $ulid)->exists())->toBeTrue()
        ->and($accounts->remove($owner, $ulid))->toBeTrue()
        ->and(Passkey::query()->where('ulid', $ulid)->exists())->toBeFalse()
        ->and(pkAuditCount('auth.passkey.removed', $owner))->toBe(1)
        ->and(pkAuditCount('auth.passkey.removed', $other))->toBe(0);
});

it('drops a member’s passkeys with the member', function (): void {
    [$user] = pkEnrolled();
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->delete();

    expect(DB::connection('pgsql_admin')->table('user_passkeys')->where('user_id', $user->id)->count())->toBe(0);
});

it('refuses a successful passkey answer sent a second time', function (): void {
    [$user, $key] = pkEnrolled();
    pkStage($user);
    $signIn = app(PasskeySignIn::class);
    $answer = $key->get((string) $signIn->options());
    expect($signIn->attempt($answer))->toBe(PasskeySignInResult::SignedIn);

    pkStage($user);
    $signIn->options();
    expect($signIn->attempt($answer))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
});

it('refuses an answer signed for another relying party id', function (): void {
    [$user, $key] = pkEnrolled();
    pkStage($user);
    $signIn = app(PasskeySignIn::class);

    expect($signIn->attempt($key->get((string) $signIn->options(), rpId: 'site-b.test')))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
});

it('keeps adding a passkey and signing in with one apart', function (): void {
    [$user, $key] = pkEnrolled();
    $accounts = app(AccountPasskeys::class);

    // sign-in answers to the options for adding one
    pkStage($user);
    $register = pkAddOptions($user);
    expect(app(PasskeySignIn::class)->attempt($key->get($register, rpId: 'site-a.test')))->toBe(PasskeySignInResult::Refused);

    // an add answering the options for signing in
    pkStage($user);
    $assert = (string) app(PasskeySignIn::class)->options();
    $fresh = new SoftPasskey('site-a.test');
    $asRegistration = json_encode([...json_decode($assert, true), 'rp' => ['id' => 'site-a.test'], 'user' => ['id' => rtrim(strtr(base64_encode($user->ulid), '+/', '-_'), '=')]]);
    expect($accounts->add($user, $fresh->create($asRegistration)))->toBeNull()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('refuses an add answering a challenge made for another member, or one that ran out', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $accounts = app(AccountPasskeys::class);

    $forOwner = pkAddOptions($owner);
    expect($accounts->add($other, (new SoftPasskey('site-a.test'))->create($forOwner)))->toBeNull();

    $late = (new SoftPasskey('site-a.test'))->create(pkAddOptions($owner));
    $this->travel(PasskeyService::TTL + 1)->seconds();
    expect($accounts->add($owner, $late))->toBeNull()
        ->and(Passkey::query()->whereIn('user_id', [$owner->id, $other->id])->count())->toBe(0);
});

it('refuses a sign-in challenge made while another member waited at step two', function (): void {
    [$first, $firstKey] = pkEnrolled();
    [$second] = pkEnrolled();
    pkStage($first);
    $options = (string) app(PasskeySignIn::class)->options();

    session(['2fa.user_id' => $second->id]);
    expect(app(PasskeySignIn::class)->attempt($firstKey->get($options)))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
});

it('signs platform staff in on the console with a console passkey', function (): void {
    truncateRbac();
    $this->artisan('rbac:sync')->assertSuccessful();
    $console = (string) config('tenancy.platform_host');
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    [$staff, $key] = pkEnrolled($staff, $console);
    pkStage($staff);
    $signIn = app(PasskeySignIn::class);

    expect($signIn->attempt($key->get((string) $signIn->options())))->toBe(PasskeySignInResult::SignedIn)
        ->and(Auth::id())->toBe($staff->id);
});

it('names the provider of step one in the sign-in record', function (): void {
    [$user, $key] = pkEnrolled();
    pkStage($user);
    session(['2fa.via' => 'google']);
    $signIn = app(PasskeySignIn::class);

    expect($signIn->attempt($key->get((string) $signIn->options())))->toBe(PasskeySignInResult::SignedIn)
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.login.succeeded')
            ->where('actor_id', $user->id)->whereRaw("meta->>'factor' = 'passkey'")->whereRaw("meta->>'provider' = 'google'")->count())->toBe(1)
        ->and(session()->has('2fa.via'))->toBeFalse();
});

it('asks for the member’s password before a passkey can be added', function (): void {
    $user = User::factory()->create();
    $accounts = app(AccountPasskeys::class);

    expect($accounts->options($user, 'wrong-password'))->toBe(IdentityCheck::Wrong)
        ->and($accounts->options($user, ''))->toBe(IdentityCheck::Missing)
        ->and(session()->has('passkey.register'))->toBeFalse();

    // with no challenge made, an answer built on options seen elsewhere is refused
    $seen = app(PasskeyService::class)->registrationOptions($user, 'site-a.test');
    session()->forget('passkey.register');
    expect($accounts->add($user, (new SoftPasskey('site-a.test'))->create($seen)))->toBeNull();

    // a challenge made after the right password is dropped by a wrong one, and too many tries lock it
    expect($accounts->options($user, 'password'))->toBeString()
        ->and($accounts->options($user, 'wrong-password'))->toBe(IdentityCheck::Wrong)
        ->and(session()->has(PasskeyService::REGISTER))->toBeFalse();
    foreach (range(1, ConfirmIdentity::ATTEMPTS) as $ignored) {
        $accounts->options($user, 'wrong-password');
    }
    expect($accounts->options($user, 'password'))->toBe(IdentityCheck::Throttled)
        ->and(session()->has(PasskeyService::REGISTER))->toBeFalse();

    $social = User::factory()->create();
    DB::connection('pgsql_admin')->table('users')->where('id', $social->id)->update(['password' => '']);
    $social = $social->fresh();
    expect($accounts->options($social, 'anything'))->toBe(IdentityCheck::NoPassword)
        ->and(Passkey::query()->whereIn('user_id', [$user->id, $social->id])->count())->toBe(0);
});

it('renews the session id and clears the guess count when a passkey signs in', function (): void {
    [$user, $key] = pkEnrolled();
    pkStage($user);
    RateLimiter::clear(SecondFactorGuesses::key($user));
    $signIn = app(PasskeySignIn::class);
    expect($signIn->attempt('{}'))->toBe(PasskeySignInResult::Refused)
        ->and(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(1);

    $before = session()->getId();
    $token = session()->token();
    expect($signIn->attempt($key->get((string) $signIn->options())))->toBe(PasskeySignInResult::SignedIn)
        ->and(session()->getId())->not->toBe($before)
        ->and(session()->token())->not->toBe($token)
        ->and(RateLimiter::attempts(SecondFactorGuesses::key($user)))->toBe(0);
});

it('does not even check a passkey once the budget is spent', function (): void {
    [$user, $key] = pkEnrolled();
    pkStage($user);
    $signIn = app(PasskeySignIn::class);
    foreach (range(1, SecondFactorGuesses::ATTEMPTS) as $ignored) {
        RateLimiter::hit(SecondFactorGuesses::key($user), SecondFactorGuesses::DECAY);
    }

    expect($signIn->attempt($key->get((string) $signIn->options())))->toBe(PasskeySignInResult::Locked)
        ->and(Passkey::query()->where('user_id', $user->id)->value('last_used_at'))->toBeNull();

    RateLimiter::clear(SecondFactorGuesses::key($user));
});

it('refuses an add answered on another host than the one that made the options', function (): void {
    $user = User::factory()->create();
    $options = pkAddOptions($user);

    pkOnHost('site-b.test');
    // the browser on site-b, its own origin, answering options site-a made
    expect(app(AccountPasskeys::class)->add($user, (new SoftPasskey('site-b.test'))->create($options)))->toBeNull()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('refuses one authenticator added for two members at the same moment, without an error', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $key = new SoftPasskey('site-a.test');
    $answer = $key->create(pkAddOptions($user));

    // the other member's add of the same credential lands between the duplicate check and the insert
    $fired = false;
    DB::listen(function (QueryExecuted $query) use (&$fired, $other, $key): void {
        if ($fired || $query->connectionName === 'pgsql_admin' || ! str_contains($query->sql, 'user_passkeys') || ! str_contains($query->sql, 'exists')) {
            return;
        }
        $fired = true;
        DB::connection('pgsql_admin')->table('user_passkeys')->insert([
            'ulid' => (string) Str::ulid(), 'user_id' => $other->id, 'rp_id' => 'site-a.test',
            'credential_id' => $key->id(), 'credential' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    expect(app(AccountPasskeys::class)->add($user, $answer))->toBeNull()
        ->and($fired)->toBeTrue()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('refuses answers a page in a frame, an attestation it does not take, or an oversized body would give', function (): void {
    $user = User::factory()->create();
    $accounts = app(AccountPasskeys::class);
    expect($accounts->add($user, (new SoftPasskey('site-a.test'))->create(pkAddOptions($user), format: 'packed')))->toBeNull()
        ->and($accounts->add($user, (new SoftPasskey('site-a.test'))->create(pkAddOptions($user), clientExtra: ['crossOrigin' => true, 'topOrigin' => 'https://evil.test'])))->toBeNull();

    [$user, $key] = pkEnrolled($user);
    pkStage($user);
    $signIn = app(PasskeySignIn::class);
    expect($signIn->attempt($key->get((string) $signIn->options(), clientExtra: ['crossOrigin' => true, 'topOrigin' => 'https://evil.test'])))->toBe(PasskeySignInResult::Refused);

    // a right answer padded past 64 KB is turned away before it is read
    pkStage($user);
    $padded = $key->get((string) $signIn->options()).str_repeat(' ', 70_000);
    expect($signIn->attempt($padded))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
});

it('no longer signs in with a passkey that was removed, and removes only on its own host', function (): void {
    [$user, $key] = pkEnrolled();
    $ulid = Passkey::query()->where('user_id', $user->id)->value('ulid');

    pkOnHost('site-b.test');
    expect(app(AccountPasskeys::class)->remove($user, $ulid))->toBeFalse();

    pkOnHost('site-a.test');
    pkStage($user);
    $options = (string) app(PasskeySignIn::class)->options();
    expect(app(AccountPasskeys::class)->remove($user, $ulid))->toBeTrue()
        ->and(app(PasskeySignIn::class)->attempt($key->get($options)))->toBe(PasskeySignInResult::Refused);
    $this->assertGuest();
});

it('tells the member in the bell and by mail when a passkey is added or removed', function (): void {
    Notification::fake();
    app()->setLocale('vi');
    [$user] = pkEnrolled();
    $ulid = Passkey::query()->where('user_id', $user->id)->value('ulid');
    expect(app(AccountPasskeys::class)->remove($user, $ulid))->toBeTrue();

    foreach (['passkey_added' => 'Đã thêm khoá truy cập', 'passkey_removed' => 'Đã xoá khoá truy cập'] as $sentence => $subject) {
        Notification::assertSentTo($user, TwoFactorDisabledNotification::class, function (TwoFactorDisabledNotification $notice) use ($user, $sentence, $subject): bool {
            $row = $notice->toSiteDatabase($user);
            $mail = $notice->toMail($user);

            return $row['kind'] === 'security.two_factor_disabled' && ($row['data']['sentence'] ?? null) === $sentence
                && ($row['data']['host'] ?? null) === 'site-a.test'
                && $mail->subject === $subject && str_contains((string) $mail->introLines[0], 'site-a.test')
                && $notice->via($user) === [SiteDatabaseChannel::class, 'mail'];
        });
    }

    // nothing is told when nothing changed
    Notification::fake();
    expect(app(AccountPasskeys::class)->remove($user, $ulid))->toBeFalse()
        ->and(app(AccountPasskeys::class)->add($user, '{}'))->toBeNull();
    Notification::assertNothingSent();
});
