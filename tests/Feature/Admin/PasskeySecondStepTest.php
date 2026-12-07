<?php

use App\Modules\Admin\Support\AccountPasskeys;
use App\Modules\Admin\Support\PasskeySignIn;
use App\Modules\Admin\Support\PasskeySignInResult;
use App\Modules\Admin\Support\SecondFactorGuesses;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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
    $added = app(AccountPasskeys::class)->add($user, $key->create(app(AccountPasskeys::class)->options($user)), 'Điện thoại');
    expect($added)->toBeInstanceOf(Passkey::class);

    return [$user, $key];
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
    expect($accounts->add($user, $key->create($accounts->options($user), $origin)))->toBeNull();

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

    expect($signIn->attempt($key->get((string) $signIn->options())))->toBe(PasskeySignInResult::NotStaged)
        ->and(session()->has('2fa.user_id'))->toBeFalse();
    $this->assertGuest();
});

it('keeps at most ten passkeys per member and host, and one authenticator once', function (): void {
    [$user, $key] = pkEnrolled();
    $accounts = app(AccountPasskeys::class);

    expect($accounts->add($user, $key->create($accounts->options($user))))->toBeNull();

    foreach (range(2, PasskeyService::MAX_PER_HOST) as $ignored) {
        expect($accounts->add($user, (new SoftPasskey('site-a.test'))->create($accounts->options($user))))->not->toBeNull();
    }
    expect($accounts->add($user, (new SoftPasskey('site-a.test'))->create($accounts->options($user))))->toBeNull()
        ->and(Passkey::query()->where('user_id', $user->id)->count())->toBe(PasskeyService::MAX_PER_HOST);

    pkOnHost('site-b.test');
    expect($accounts->add($user, (new SoftPasskey('site-b.test'))->create($accounts->options($user))))->not->toBeNull();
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
