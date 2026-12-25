<?php

use App\Modules\Admin\Livewire\Account;
use App\Modules\Admin\Livewire\EmailOtpChallenge;
use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\TwoFactorChallenge;
use App\Modules\Admin\Support\EmailChange;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\EmailOtp;
use App\Modules\Admin\Support\EmailReversalOutcome;
use App\Modules\Admin\Support\EmailReversalResult;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\SupportSessions;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\EmailChangeReversal;
use App\Modules\Identity\Models\Passkey;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DeadlockException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Hashing\HashManager;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * Undoing a sign-in email change that was not the member's: for 72 hours the token made with the
 * change takes the account back to its earlier address, once. Everything whoever changed it could
 * still sign in with stops working at that moment (password, sessions, sign-in codes, reset links,
 * recovery codes, an authenticator app that is not the one of the change, passkeys and Google or
 * Facebook links added since), and so does what was added in the 72 hours before the change. When the earlier address cannot be given back because another account
 * holds it now, the account is left with an address no mail can reach. The token is stored as a hash
 * only, and a token that opens nothing never says why.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate email_change_reversals, audit_logs restart identity');
    seedTenancy();
    forgetMonitoringKeys('signed_in_device');
    Notification::fake();
    $this->freezeSecond();
});

afterEach(function (): void {
    forgetMonitoringKeys('signed_in_device');
});

function erReversals(): EmailChangeReversals
{
    return app(EmailChangeReversals::class);
}

function erAddress(): string
{
    return 'er-'.Str::lower(Str::random(12)).'@example.test';
}

/** A member with the password «old-password-123». */
function erMember(array $attributes = []): User
{
    $user = User::factory()->create(['email' => erAddress(), 'password' => Hash::make('old-password-123'), ...$attributes]);
    RateLimiter::clear('email-otp-send:'.$user->id);

    return $user->refresh();
}

/** Moves $user to $to as a confirmed change does; the plain token of its reversal request. */
function erChange(User $user, string $to): string
{
    return erMove($user, $to) ?? throw new LogicException('This change gave no right to undo it.');
}

/** erChange(), or null when the change gives no right to undo it. */
function erMove(User $user, string $to): ?string
{
    return DB::transaction(function () use ($user, $to): ?string {
        $from = $user->email;
        $user->forceFill(['email' => $to])->save();

        return erReversals()->issue($user, $from, $to);
    });
}

function erPasskey(User $user, CarbonImmutable $at, string $host = 'www.example.test'): Passkey
{
    return Passkey::query()->forceCreate([
        'user_id' => $user->id, 'rp_id' => $host, 'credential_id' => Str::random(40), 'credential' => [], 'name' => 'Máy của tôi',
        'created_at' => $at, 'updated_at' => $at,
    ]);
}

function erLink(User $user, string $provider, CarbonImmutable $at): SocialIdentity
{
    return SocialIdentity::query()->forceCreate([
        'user_id' => $user->id, 'provider' => $provider, 'sub' => Str::random(20), 'created_at' => $at, 'updated_at' => $at,
    ]);
}

/** Turns the authenticator app on for $user, $secondsAgo before now; its secret. */
function erEnableApp(User $user, int $secondsAgo = 0): string
{
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    erAgo($secondsAgo, fn () => expect($service->enable($user, $secret, totpCode($secret, -1)))->toBeTrue());

    return $secret;
}

/** Moves $user's app to another phone, $secondsAgo before now; the new secret. */
function erMoveApp(User $user, int $secondsAgo = 0): string
{
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    erAgo($secondsAgo, fn () => expect($service->moveTo($user, $service->fingerprint($user), $secret, totpCode($secret, -1), null))->toBe(TwoFactorService::MOVED));

    return $secret;
}

function erAgo(int $seconds, Closure $work): void
{
    $now = CarbonImmutable::now();
    test()->travelTo($now->subSeconds($seconds));
    $work();
    test()->travelTo($now);
}

/** Seconds before the change that are before the line (kept), on it and after it (doubtful). */
const ER_OLD = 73 * 3600;
const ER_LINE = 72 * 3600;
const ER_RECENT = 3600;

/**
 * Another browser of $user: its session is in the store and in the device index.
 *
 * @param  array{site_id: int, session_ulid: string|null}|null  $support
 */
function erDevice(User $user, ?array $support = null): string
{
    $sid = Str::random(40);
    app('session.store')->getHandler()->write($sid, 'a:0:{}');
    app(SignedInDevices::class)->record($user, $sid, 'Mozilla/5.0 (Windows NT 10.0) Chrome/131.0', 1, $support);

    return $sid;
}

function erSessionLives(string $sid): bool
{
    return app('session.store')->getHandler()->read($sid) !== '';
}

function erResetBroker(): PasswordBroker
{
    $broker = Password::broker();
    assert($broker instanceof PasswordBroker);

    return $broker;
}

/** @return list<object> */
function erAuditRows(User $user): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'identity.email.reversed')->where('actor_id', $user->id)->get()->all();
}

/** @return array<string, mixed> what the member's one audit row says */
function erAuditMeta(User $user): array
{
    return (array) json_decode((string) erAuditRows($user)[0]->meta, true);
}

/** The member's row as stored, column by column. */
function erStored(User $user): array
{
    return (array) DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->first();
}

// ── the request ──────────────────────────────────────────────────────────────

it('stores the token as a hash only, for 72 hours from the change', function (): void {
    $user = erMember();
    $old = $user->email;
    $new = erAddress();
    $token = erChange($user, $new);

    $row = (array) DB::connection('pgsql_admin')->table('email_change_reversals')->where('user_id', $user->id)->sole();

    expect($token)->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($row['token_hash'])->toBe(hash('sha256', $token))
        ->and(json_encode($row))->not->toContain($token)
        ->and($row['old_email'])->toBe($old)
        ->and($row['new_email'])->toBe($new)
        ->and($row['used_at'])->toBeNull()
        ->and(CarbonImmutable::parse($row['changed_at'])->equalTo(now()))->toBeTrue()
        ->and(CarbonImmutable::parse($row['expires_at'])->equalTo(now()->addHours(72)))->toBeTrue()
        ->and(erReversals()->find($token)?->toArray())->not->toHaveKeys(['token_hash', 'old_email', 'new_email']);
});

it('makes no request outside the transaction that changes the email', function (): void {
    $user = erMember();

    expect(fn () => erReversals()->issue($user, $user->email, erAddress()))->toThrow(LogicException::class)
        ->and(EmailChangeReversal::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('gives the same null for a token that is wrong, used, expired or of a deleted account', function (string $case): void {
    $user = erMember();
    $token = erChange($user, erAddress());
    expect(erReversals()->find($token)?->user_id)->toBe($user->id);

    $asked = match ($case) {
        'wrong' => str_repeat('0', 64),
        'the stored hash' => hash('sha256', $token),
        'empty' => '',
        'broken bytes' => "\xFF\x00'",
        default => $token,
    };
    match ($case) {
        'used' => erReversals()->use($token),
        'expired' => $this->travel(72)->hours(),
        'deleted account' => DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->delete(),
        default => null,
    };
    $before = DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->first();

    expect(erReversals()->find($asked))->toBeNull()
        ->and(erReversals()->use($asked))->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->first())->toEqual($before);
})->with(['wrong', 'the stored hash', 'empty', 'broken bytes', 'used', 'expired', 'deleted account']);

it('holds until the last second of the 72 hours, and reading it does not use it', function (): void {
    $user = erMember();
    $token = erChange($user, erAddress());
    $this->travel(72 * 3600 - 1)->seconds();

    expect(erReversals()->find($token))->not->toBeNull()
        ->and(erReversals()->find($token))->not->toBeNull()
        ->and(erReversals()->use($token)?->outcome)->toBe(EmailReversalOutcome::Restored);
});

// ── taking the account back ──────────────────────────────────────────────────

it('gives the earlier address back and ends the password, with a reset token for that address', function (): void {
    $user = erMember();
    $old = $user->email;
    $new = erAddress();
    $token = erChange($user, $new);
    $user->forceFill(['password' => Hash::make('someone-elses-123')])->save();
    $user->setRememberToken('remembered');
    $user->save();
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['email_verified_at' => null]);

    $result = erReversals()->use($token);

    $fresh = $user->fresh();
    expect($result)->toBeInstanceOf(EmailReversalResult::class)
        ->and($result->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($result->user->id)->toBe($user->id)
        ->and($result->previousEmail)->toBe($new)
        ->and($fresh->email)->toBe($old)
        ->and($fresh->email_verified_at)->not->toBeNull()
        ->and(Hash::check('someone-elses-123', $fresh->password))->toBeFalse()
        ->and(Hash::check('old-password-123', $fresh->password))->toBeFalse()
        ->and(Hash::check('', $fresh->password))->toBeFalse()
        // a real peppered Argon2id hash: the member can still be asked for a password, and set a new one
        ->and($fresh->password)->toMatch('/\A[0-9a-f]{8}:\$argon2id\$/')
        ->and($fresh->remember_token)->not->toBe('remembered')->not->toBeEmpty();

    // the token opens the ordinary reset step, for the earlier address
    expect(erResetBroker()->tokenExists($fresh, (string) $result->resetToken))->toBeTrue();
    $status = erResetBroker()->reset(
        ['email' => $old, 'password' => 'brand-new-456', 'token' => $result->resetToken],
        fn (User $member, string $password) => $member->forceFill(['password' => $password])->save(),
    );
    expect($status)->toBe(Password::PASSWORD_RESET)
        ->and(Hash::check('brand-new-456', $user->fresh()->password))->toBeTrue();
    // telling the other address is the page's step: nothing is mailed or queued here
    Notification::assertNothingSent();
});

it('makes the new password from random characters, other ones every time', function (): void {
    $tokens = [erChange(erMember(), erAddress()), erChange(erMember(), erAddress())];
    $hasher = new class(app('hash'))
    {
        /** @var list<string> */
        public array $made = [];

        public function __construct(private readonly HashManager $real) {}

        public function make(string $value): string
        {
            $this->made[] = $value;

            return $this->real->make($value);
        }

        public function __call(string $method, array $arguments): mixed
        {
            return $this->real->{$method}(...$arguments);
        }
    };
    erResetBroker(); // made now, with the real hasher: only the passwords go through the one below
    Hash::swap($hasher);
    array_map(fn (string $token) => erReversals()->use($token), $tokens);

    expect($hasher->made)->toHaveCount(2)
        ->and($hasher->made[0])->toMatch('/\A[A-Za-z0-9]{64}\z/')
        ->and($hasher->made[1])->not->toBe($hasher->made[0]);
});

it('removes the passkeys added since 72 hours before the change, on every host, and keeps the older ones', function (): void {
    $user = erMember();
    $other = erMember();
    $now = CarbonImmutable::now();
    $older = erPasskey($user, $now->subSeconds(ER_OLD));
    $justOlder = erPasskey($user, $now->subSeconds(ER_LINE + 1));
    $onTheLine = erPasskey($user, $now->subSeconds(ER_LINE));
    $shortlyBefore = erPasskey($user, $now->subSeconds(ER_RECENT), 'shop.example.test');
    $token = erChange($user, erAddress());
    $sameSecond = erPasskey($user, $now);
    $newer = erPasskey($user, $now->addMinute());
    $elsewhere = erPasskey($user, $now->addMinute(), 'shop.example.test');
    $others = erPasskey($other, $now->addMinute());
    $this->travel(5)->minutes();

    erReversals()->use($token);

    expect(Passkey::query()->whereKey([$older->id, $justOlder->id, $onTheLine->id, $shortlyBefore->id, $sameSecond->id, $newer->id, $elsewhere->id, $others->id])->orderBy('id')->pluck('id')->all())
        ->toBe([$older->id, $justOlder->id, $others->id])
        ->and(erAuditMeta($user)['passkeys_removed'])->toBe(5);
});

it('keeps the authenticator app the account had at the change, without its recovery codes', function (): void {
    $user = erMember();
    $secret = erEnableApp($user, ER_OLD);
    $codes = $user->recoveryCodes();
    ['two_factor_confirmed_at' => $confirmed, 'two_factor_secret_set_at' => $setAt] = erStored($user);
    $token = erChange($user, erAddress());
    $row = DB::connection('pgsql_admin')->table('email_change_reversals')->where('user_id', $user->id)->sole();
    expect($row->authenticator_hash)->toBe(hash('sha256', 'email-change-authenticator|'.$secret))
        ->and(json_encode($row))->not->toContain($secret)
        ->and(erReversals()->find($token)?->toArray())->not->toHaveKey('authenticator_hash');
    $this->travel(5)->minutes();

    erReversals()->use($token);

    $fresh = $user->fresh();
    expect($fresh->two_factor_secret)->toBe($secret)
        ->and(erStored($user)['two_factor_confirmed_at'])->toBe($confirmed)
        ->and(erStored($user)['two_factor_secret_set_at'])->toBe($setAt)->not->toBeNull()
        ->and(erStored($user)['two_factor_recovery_codes'])->toBeNull()
        ->and($fresh->recoveryCodes())->toBe([])
        ->and(erAuditMeta($user)['authenticator_removed'])->toBeFalse();

    app(Tenancy::class)->enter(1, function () use ($user, $secret, $codes): void {
        grantRole($user, 'reversal-member', []);
        // a recovery code of before opens nothing
        stageSecondStep($user->fresh());
        Livewire::test(TwoFactorChallenge::class)->call('useMethod', 'recovery')->set('code', $codes[0])->call('verify')->assertHasErrors('code');
        expect(Auth::check())->toBeFalse();
        // the app alone does, and the mailed code never stands in for it
        Livewire::test(EmailOtpChallenge::class)->assertRedirect(route('admin.two-factor.challenge'));
        Livewire::test(TwoFactorChallenge::class)->set('code', totpCode($secret))->call('verify')->assertHasNoErrors();
        expect(Auth::id())->toBe($user->id);

        // and the member makes new recovery codes, once they have set a password
        $user->fresh()->forceFill(['password' => Hash::make('brand-new-456')])->save();
        $made = Livewire::actingAs($user->fresh())->test(Account::class)->set('tab', 'security')
            ->call('openDialog', 'regen')->set('confirmPassword', 'brand-new-456')->call('regenerateRecoveryCodes')
            ->assertHasNoErrors()->get('recoveryCodes');
        expect($made)->toHaveCount(8)->and($user->fresh()->recoveryCodes())->toBe($made);
    });
});

it('removes an authenticator app that is not the one of the change, and its recovery codes', function (string $case): void {
    $user = erMember();
    $case === 'added since' || erEnableApp($user, ER_OLD);
    $token = erChange($user, erAddress());
    match ($case) {
        'added since' => erEnableApp($user),
        'moved to another phone since' => erMoveApp($user),
        'switched off and set up again since' => (function () use ($user): void {
            $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->save();
            erEnableApp($user);
        })(),
        'unreadable now' => DB::connection('pgsql_admin')->table('users')->where('id', $user->id)
            ->update(['two_factor_secret' => (new Encrypter(random_bytes(32), 'aes-256-cbc'))->encryptString('AAAA')]),
    };
    expect(erStored($user)['two_factor_confirmed_at'])->not->toBeNull()
        ->and(erStored($user)['two_factor_recovery_codes'])->not->toBeNull();

    erReversals()->use($token);

    $row = erStored($user);
    expect($row['two_factor_secret'])->toBeNull()
        ->and($row['two_factor_recovery_codes'])->toBeNull()
        ->and($row['two_factor_confirmed_at'])->toBeNull()
        ->and($row['two_factor_secret_set_at'])->toBeNull()
        ->and(erAuditMeta($user)['authenticator_removed'])->toBeTrue();
})->with(['added since', 'moved to another phone since', 'switched off and set up again since', 'unreadable now']);

it('keeps the app only when it was put in place more than 72 hours before the change', function (?int $moved, int $enabled, bool $known, bool $stays): void {
    $user = erMember();
    $secret = erEnableApp($user, $enabled);
    if ($moved !== null) {
        $secret = erMoveApp($user, $moved);
    }
    if (! $known) {
        // an app from before the time its secret was put in place was kept
        DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['two_factor_secret_set_at' => null]);
        $user->refresh();
    }
    $confirmed = erStored($user)['two_factor_confirmed_at'];
    expect(CarbonImmutable::parse($confirmed)->equalTo(now()->subSeconds($enabled)))->toBeTrue();

    erReversals()->use(erChange($user, erAddress()));

    expect($user->fresh()->two_factor_secret)->toBe($stays ? $secret : null)
        ->and(erStored($user)['two_factor_confirmed_at'])->toBe($stays ? $confirmed : null)
        ->and(erStored($user)['two_factor_recovery_codes'])->toBeNull()
        ->and(erAuditMeta($user)['authenticator_removed'])->toBe(! $stays);
})->with([
    'turned on an hour before' => [null, ER_RECENT, true, false],
    'turned on 73 hours before' => [null, ER_OLD, true, true],
    'turned on exactly 72 hours before' => [null, ER_LINE, true, false],
    'turned on a second earlier than that' => [null, ER_LINE + 1, true, true],
    'moved to another phone an hour before' => [ER_RECENT, 100 * 86400, true, false],
    'moved to another phone 73 hours before' => [ER_OLD, 100 * 86400, true, true],
    'time not known, turned on an hour before' => [null, ER_RECENT, false, false],
    'time not known, turned on 73 hours before' => [null, ER_OLD, false, true],
]);

it('keeps no hash of an app that is not confirmed or cannot be read', function (array $columns): void {
    $user = erMember();
    erEnableApp($user, ER_OLD);
    DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update($columns);
    erChange($user->refresh(), erAddress());

    expect(DB::connection('pgsql_admin')->table('email_change_reversals')->where('user_id', $user->id)->sole()->authenticator_hash)->toBeNull();
})->with([
    'not confirmed' => [['two_factor_confirmed_at' => null]],
    'no secret' => [['two_factor_secret' => null]],
    'unreadable' => [['two_factor_secret' => 'not-encrypted']],
]);

it('removes the Google and Facebook links made since 72 hours before the change, and keeps the older ones', function (): void {
    $user = erMember();
    $other = erMember();
    $now = CarbonImmutable::now();
    $older = erLink($user, 'google', $now->subSeconds(ER_OLD));
    $onTheLine = erLink($user, 'on-the-line', $now->subSeconds(ER_LINE));
    $shortlyBefore = erLink($user, 'shortly-before', $now->subSeconds(ER_RECENT));
    // made long before the change, then pointed at another profile: linking again rewrites the same row
    $repointed = erLink($user, 'facebook', $now->subDays(100));
    $repointedBefore = erLink($user, 'repointed-before', $now->subDays(100));
    erAgo(ER_RECENT, fn () => SocialIdentity::query()->updateOrCreate(['user_id' => $user->id, 'provider' => 'repointed-before'], ['sub' => Str::random(20)]));
    $token = erChange($user, erAddress());
    $sameSecond = erLink($user, 'microsoft', $now);
    $newer = erLink($user, 'yahoo', $now->addMinute());
    $others = erLink($other, 'google', $now->addMinute());
    $this->travel(5)->minutes();
    SocialIdentity::query()->updateOrCreate(['user_id' => $user->id, 'provider' => 'facebook'], ['sub' => Str::random(20)]);

    erReversals()->use($token);

    expect(SocialIdentity::query()->whereIn('user_id', [$user->id, $other->id])->orderBy('id')->pluck('id')->all())
        ->toBe([$older->id, $others->id])
        ->and(erAuditMeta($user)['social_links_removed'])->toBe(6);
});

it('ends every session of the account, the asking browser\'s and a support session included', function (): void {
    $user = erMember();
    $other = erMember();
    $token = erChange($user, erAddress());
    $staff = User::factory()->create();
    $code = (string) Str::ulid();
    AuditLog::query()->create([
        'action' => SupportSessions::ENTERED, 'actor_id' => $user->id, 'actor_label' => $user->email,
        'impersonator_id' => $staff->id, 'impersonator_label' => SupportSession::staffLabel($staff), 'site_id' => 1,
        'support_session_ulid' => $code, 'meta' => ['reason' => 'Nhờ xem giúp', 'minutes' => 30], 'created_at' => now()->subMinute(),
    ]);
    session()->setId(Str::random(40));
    app('session.store')->getHandler()->write(session()->getId(), 'a:0:{}');
    app(SignedInDevices::class)->record($user, session()->getId(), 'Chrome/131.0', 1);
    $sessions = [session()->getId(), erDevice($user), erDevice($user), erDevice($user, ['site_id' => 1, 'session_ulid' => $code])];
    $others = erDevice($other);

    erReversals()->use($token);

    expect(array_map(erSessionLives(...), $sessions))->toBe([false, false, false, false])
        ->and(erSessionLives($others))->toBeTrue()
        // a request in flight that writes its session back is still signed out at the next one
        ->and(array_map(fn (string $sid): bool => app(SignedInDevices::class)->ended($user->id, SignedInDevices::keyOf($sid)), $sessions))->toBe([true, true, true, true])
        ->and(AuditLog::query()->where('action', SupportSessions::ENDED)->where('support_session_ulid', $code)->count())->toBe(1)
        ->and(json_decode((string) erAuditRows($user)[0]->meta, true)['devices_signed_out'])->toBe(3);
});

it('takes the account back even when the device index cannot be read', function (): void {
    Exceptions::fake();
    $user = erMember();
    $old = $user->email;
    $token = erChange($user, erAddress());
    $config = config('database.redis');
    $flaky = new class(app(), Arr::pull($config, 'client', 'phpredis'), $config) extends RedisManager
    {
        public function __call($method, $parameters)
        {
            if (strtolower($method) === 'zremrangebyscore') {
                throw new RuntimeException('Valkey went away');
            }

            return parent::__call($method, $parameters);
        }
    };
    $real = app('redis');
    app()->instance('redis', $flaky);
    Redis::clearResolvedInstance('redis');
    try {
        $result = erReversals()->use($token);
    } finally {
        app()->instance('redis', $real);
        Redis::clearResolvedInstance('redis');
    }

    expect($result?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($user->fresh()->email)->toBe($old)
        ->and(Hash::check('old-password-123', $user->fresh()->password))->toBeFalse()
        ->and(json_decode((string) erAuditRows($user)[0]->meta, true)['devices_signed_out'])->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Valkey went away');
});

it('takes the account back when ending its sessions meets a lock conflict', function (?int $site): void {
    Exceptions::fake();
    $user = erMember();
    $old = $user->email;
    $token = erChange($user, erAddress());
    $code = (string) Str::ulid();
    AuditLog::query()->create([
        'action' => SupportSessions::ENTERED, 'actor_id' => $user->id, 'actor_label' => $user->email,
        'impersonator_id' => User::factory()->create()->id, 'impersonator_label' => 'Support desk', 'site_id' => 1,
        'support_session_ulid' => $code, 'meta' => ['reason' => 'Nhờ xem giúp', 'minutes' => 30], 'created_at' => now()->subMinute(),
    ]);
    erDevice($user, ['site_id' => 1, 'session_ulid' => $code]);
    $met = lockConflictOnce('insert into "audit_logs"', [SupportSessions::ENDED, $code]);

    $use = fn (): ?EmailReversalResult => erReversals()->use($token);
    $result = $site === null ? $use() : app(Tenancy::class)->enter($site, $use);

    // the conflict undid its own savepoint alone; the new password signs those devices out by itself
    expect($met())->toBeTrue()
        ->and($result?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($user->fresh()->email)->toBe($old)
        ->and(Hash::check('old-password-123', $user->fresh()->password))->toBeFalse()
        ->and(erAuditMeta($user))->toHaveKey('devices_signed_out', null)
        ->and(AuditLog::query()->where('action', SupportSessions::ENDED)->exists())->toBeFalse();
    Exceptions::assertReported(DeadlockException::class);
})->with(['on the console' => [null], 'on a website' => [1]]);

it('takes nothing back when the connection is lost on the way', function (string $lostAt): void {
    $user = erMember();
    $token = erChange($user, erAddress());
    foreach (range(1, 2) as $minutes) {
        $code = (string) Str::ulid();
        AuditLog::query()->create([
            'action' => SupportSessions::ENTERED, 'actor_id' => $user->id, 'actor_label' => $user->email,
            'impersonator_id' => User::factory()->create()->id, 'impersonator_label' => 'Nhân viên Hà', 'site_id' => 1,
            'support_session_ulid' => $code, 'meta' => ['reason' => 'Nhờ xem giúp', 'minutes' => 30], 'created_at' => now()->subMinutes($minutes),
        ]);
        erDevice($user, ['site_id' => 1, 'session_ulid' => $code]);
    }
    $before = $user->fresh()->only(['email', 'password']);
    $met = connectionLostOnce('insert into "audit_logs"', [$lostAt]);

    expect(fn () => erReversals()->use($token))->toThrow(PDOException::class)
        ->and($met())->toBeTrue()
        ->and($user->fresh()->only(['email', 'password']))->toBe($before)
        // nor is the end of the other support session on record
        ->and(AuditLog::query()->whereIn('action', ['identity.email.reversed', SupportSessions::ENDED])->exists())->toBeFalse();
})->with([
    'while a support session is ended' => [SupportSessions::ENDED],
    'while its line in the log is written' => ['identity.email.reversed'],
]);

it('drops the sign-in code, the reset links and the email change still waiting', function (): void {
    $user = erMember();
    $new = erAddress();
    $token = erChange($user, $new);
    $oldLink = erResetBroker()->createToken($user);
    expect(app(EmailOtp::class)->send($user))->toBeTrue()
        ->and(Cache::has('email-otp:'.$user->id))->toBeTrue();
    app(EmailChange::class)->begin($user, 'a-session', erAddress());
    expect(app(EmailChange::class)->newAddress($user, 'a-session'))->not->toBeNull();

    $result = erReversals()->use($token);

    expect(Cache::has('email-otp:'.$user->id))->toBeFalse()
        ->and(Cache::has('email-change:'.$user->id))->toBeFalse()
        ->and(erResetBroker()->tokenExists($user->fresh(), $oldLink))->toBeFalse()
        ->and(DB::table('password_reset_tokens')->where('email', $new)->exists())->toBeFalse()
        ->and($result?->resetToken)->not->toBe($oldLink);
});

it('drops a code made while the use was not committed yet', function (): void {
    $user = erMember();
    $token = erChange($user, erAddress());
    DB::transaction(function () use ($user, $token): void {
        erReversals()->use($token);
        Cache::put('email-otp:'.$user->id, ['hash' => 'x', 'sent_at' => time()], 600);
        Cache::put('email-change:'.$user->id, ['sid' => 'x'], 600);
    });

    expect(Cache::has('email-otp:'.$user->id))->toBeFalse()
        ->and(Cache::has('email-change:'.$user->id))->toBeFalse();
});

it('undoes everything and keeps the token when a step fails', function (): void {
    $user = erMember();
    $token = erChange($user, erAddress());
    $newer = erPasskey($user, CarbonImmutable::now()->addMinute());
    $stored = erStored($user);
    User::updating(function (User $member): void {
        if ($member->isDirty('email')) {
            throw new RuntimeException('stopped half way');
        }
    });

    expect(fn () => erReversals()->use($token))->toThrow(RuntimeException::class, 'stopped half way')
        ->and(erStored($user))->toBe($stored)
        ->and(Passkey::query()->whereKey($newer->id)->exists())->toBeTrue()
        ->and(erReversals()->find($token))->not->toBeNull()
        ->and(erAuditRows($user))->toBe([]);
});

// ── the earlier address belongs to another account now ───────────────────────

it('leaves the account no address mail can reach when another account holds the earlier one', function (): void {
    $user = erMember();
    $old = $user->email;
    $new = erAddress();
    $token = erChange($user, $new);
    $newer = erPasskey($user, CarbonImmutable::now()->addMinute());
    $device = erDevice($user);
    $ownLink = erResetBroker()->createToken($user);
    app(EmailOtp::class)->send($user);
    $holder = erMember(['email' => $old]);
    $holderLink = erResetBroker()->createToken($holder);
    $holderStored = erStored($holder);

    $result = erReversals()->use($token);

    $fresh = $user->fresh();
    $rows = erAuditRows($user);
    expect($result?->outcome)->toBe(EmailReversalOutcome::AddressTaken)
        ->and($result->resetToken)->toBeNull()
        ->and($result->previousEmail)->toBe($new)
        ->and($fresh->email)->toMatch('/\Alocked-[0-9a-hjkmnp-tv-z]{26}@account\.invalid\z/')
        ->and($result->user->email)->toBe($fresh->email)
        ->and($fresh->email_verified_at)->toBeNull()
        ->and(validator(['email' => $fresh->email], ['email' => 'required|email'])->passes())->toBeTrue()
        ->and(Hash::check('old-password-123', $fresh->password))->toBeFalse()
        ->and(Passkey::query()->whereKey($newer->id)->exists())->toBeFalse()
        ->and(erSessionLives($device))->toBeFalse()
        ->and(Cache::has('email-otp:'.$user->id))->toBeFalse()
        ->and(erResetBroker()->tokenExists($fresh, $ownLink))->toBeFalse()
        ->and(DB::table('password_reset_tokens')->whereIn('email', [$new, $fresh->email])->exists())->toBeFalse()
        ->and(erReversals()->find($token))->toBeNull()
        // support finds the account by the address it had
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->actor_label)->toBe($new)
        ->and(erAuditMeta($user)['outcome'])->toBe('address_taken')
        // the account that holds the address is not touched, its own reset link included
        ->and(erStored($holder))->toBe($holderStored)
        ->and(erResetBroker()->tokenExists($holder->fresh(), $holderLink))->toBeTrue();
});

it('sends no reset link and no sign-in code to anyone for an account left without an address', function (): void {
    $user = erMember();
    $old = $user->email;
    $new = erAddress();
    $token = erChange($user, $new);
    $holder = erMember(['email' => $old]);
    app(Tenancy::class)->enter(1, function () use ($user, $holder): void {
        grantRole($user, 'reversal-member', []);
        grantRole($holder, 'reversal-member', []);
    });
    erReversals()->use($token);
    $locked = $user->fresh()->email;

    // for real from here on: what leaves for which mailbox
    Notification::swap(new ChannelManager(app()));
    $mailed = [];
    Event::listen(MessageSending::class, function (MessageSending $event) use (&$mailed): void {
        foreach ($event->message->getTo() as $to) {
            $mailed[] = $to->getAddress();
        }
    });
    // a reset link leaves once its request commits (a sign-in code at once): each request ends before its mails are counted
    app(Tenancy::class)->enter(1, function () use ($user, $new, $locked): void {
        foreach ([$new, $locked] as $address) {
            ForgotPassword::sendLink($address);
        }
        expect(app(EmailOtp::class)->send($user->fresh()))->toBeTrue();
    });
    expect($mailed)->toBe([]);

    // the earlier address reaches the account that holds it, and a code of that one its mailbox
    app(Tenancy::class)->enter(1, function () use ($holder, $old): void {
        ForgotPassword::sendLink($old);
        app(EmailOtp::class)->send($holder->fresh());
    });
    expect($mailed)->toBe([$old, $old]);
    app(Tenancy::class)->enter(1, function () use ($user, $new): void {
        expect(DB::table('password_reset_tokens')->where('email', $new)->exists())->toBeFalse()
            ->and(erResetBroker()->tokenExists($user->fresh(), 'anything'))->toBeFalse();
    });
});

it('gives each account it leaves without an address one of its own, and an earlier change still brings such an account back', function (): void {
    $lock = function (User $user): string {
        $old = $user->email;
        $token = erChange($user, erAddress());
        erMember(['email' => $old]);
        expect(erReversals()->use($token)?->outcome)->toBe(EmailReversalOutcome::AddressTaken);

        return $user->fresh()->email;
    };
    $first = erMember();
    $home = $first->email;
    $toHome = erChange($first, erAddress());
    $other = erMember();
    $bystander = erMember();
    $stored = erStored($bystander);

    expect($lock($first))->not->toBe($lock($other))
        ->and(erStored($bystander))->toBe($stored)
        ->and(erReversals()->use($toHome)?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($first->fresh()->email)->toBe($home);
});

// ── once, and across several changes ─────────────────────────────────────────

it('works once: a second use changes nothing', function (): void {
    $user = erMember();
    $token = erChange($user, erAddress());
    erReversals()->use($token);
    $stored = erStored($user);
    $links = DB::table('password_reset_tokens')->where('email', $user->fresh()->email)->get()->all();

    expect(erReversals()->use($token))->toBeNull()
        ->and(erStored($user))->toBe($stored)
        ->and(DB::table('password_reset_tokens')->where('email', $user->fresh()->email)->get()->all())->toEqual($links)
        ->and(erAuditRows($user))->toHaveCount(1);
});

it('ends the requests of later changes, which would take the account back to where it was moved', function (): void {
    $user = erMember();
    $first = $user->email;
    $toFirst = erChange($user, erAddress());
    $toSecond = erChange($user, erAddress()); // its «old» address is the one the first change moved to
    $other = erMember();
    $others = erChange($other, erAddress());

    expect(erReversals()->use($toFirst)?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and(erReversals()->use($toSecond))->toBeNull()
        ->and($user->fresh()->email)->toBe($first)
        ->and(erReversals()->find($others))->not->toBeNull();
});

it('keeps the request of an earlier change, which still gives back its own address', function (): void {
    $user = erMember();
    $first = $user->email;
    $second = erAddress();
    $toFirst = erChange($user, $second);
    $toSecond = erChange($user, erAddress());

    expect(erReversals()->use($toSecond)?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($user->fresh()->email)->toBe($second)
        ->and(erReversals()->use($toFirst)?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($user->fresh()->email)->toBe($first);
});

it('gives the address left behind no right when the member moves the account back by hand', function (bool $capitals): void {
    $user = erMember();
    $first = $user->email;
    $toFirst = erChange($user, erAddress());

    expect(erMove($user, $capitals ? Str::upper($first) : $first))->toBeNull()
        ->and(EmailChangeReversal::query()->where('user_id', $user->id)->sole()->old_email)->toBe($first);

    // the member's own right still does the rest of its work
    $passkey = erPasskey($user, CarbonImmutable::now());
    $result = erReversals()->use($toFirst);
    expect($result?->outcome)->toBe(EmailReversalOutcome::Restored)
        ->and($result->resetToken)->toBeString()
        ->and($user->fresh()->email)->toBe($first)
        ->and(Passkey::query()->whereKey($passkey->id)->exists())->toBeFalse();
})->with(['as it was' => [false], 'in capitals' => [true]]);

it('ends the rights of the addresses in between when the account is moved back past them', function (): void {
    $user = erMember();
    $first = $user->email;
    $toFirst = erChange($user, erAddress());
    $toSecond = erChange($user, erAddress());
    $others = erChange(erMember(), erAddress());

    expect(erMove($user, $first))->toBeNull()
        ->and(erReversals()->use($toSecond))->toBeNull()
        ->and($user->fresh()->email)->toBe($first)
        ->and(erReversals()->find($toFirst))->not->toBeNull()
        ->and(erReversals()->find($others))->not->toBeNull();
});

it('keeps the rights given before the one of the address the account is moved back to', function (): void {
    $user = erMember();
    $second = erAddress();
    $toFirst = erChange($user, $second);
    $toSecond = erChange($user, erAddress());

    expect(erMove($user, $second))->toBeNull()
        ->and(erReversals()->find($toFirst))->not->toBeNull()
        ->and(erReversals()->find($toSecond))->not->toBeNull();
});

it('gives a right for a change to a new address after the account was moved back, and keeps every right of that address', function (): void {
    $user = erMember();
    $first = $user->email;
    $toFirst = erChange($user, erAddress());
    erMove($user, $first);

    $again = erChange($user, erAddress());
    // and back once more: both rights are the first address's own
    expect(erMove($user, $first))->toBeNull()
        ->and(erReversals()->find($toFirst))->not->toBeNull()
        ->and(erReversals()->find($again)?->old_email)->toBe($first);
});

it('lets an expired request neither withhold a right nor end one', function (): void {
    $user = erMember();
    $first = $user->email;
    erChange($user, erAddress());
    $this->travel(40)->hours();
    $toSecond = erChange($user, erAddress());
    $this->travel(33)->hours(); // the first request is over, the second is not

    $left = $user->email;
    $token = erMove($user, $first);
    expect($token)->toBeString()
        ->and(erReversals()->find((string) $token)?->old_email)->toBe($left)
        ->and(erReversals()->find($toSecond))->not->toBeNull();
});

it('counts only the requests of this account that were not used', function (): void {
    $user = erMember();
    $first = $user->email;
    $second = erAddress();
    erChange($user, $second);
    erReversals()->use(erChange($user, erAddress())); // back at the second address, its request used
    $user->refresh();
    expect(erMove($user, $first))->toBeNull()
        ->and(erMove($user, $second))->toBeString();

    // an address another account left is a new one here
    $other = erMember();
    $free = $other->email;
    erChange($other, erAddress());
    expect(erMove($user, $free))->toBeString();
});

it('leaves every other account as it was', function (): void {
    $user = erMember();
    $other = erMember();
    app(EmailOtp::class)->send($other);
    $link = erResetBroker()->createToken($other);
    $stored = erStored($other);

    erReversals()->use(erChange($user, erAddress()));

    expect(erStored($other))->toBe($stored)
        ->and(Cache::has('email-otp:'.$other->id))->toBeTrue()
        ->and(erResetBroker()->tokenExists($other->fresh(), $link))->toBeTrue();
});

// ── the record ───────────────────────────────────────────────────────────────

it('leaves one audit row, with no token, hash or new password in it', function (): void {
    $user = erMember();
    $old = $user->email;
    $new = erAddress();
    $token = erChange($user, $new);
    erPasskey($user, CarbonImmutable::now()->addMinute());
    erDevice($user);
    Queue::fake();

    $result = erReversals()->use($token);

    $rows = erAuditRows($user);
    $text = (string) json_encode($rows);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->actor_label)->toBe($old)
        ->and(json_decode((string) $rows[0]->meta, true))->toMatchArray([
            'outcome' => 'restored', 'passkeys_removed' => 1, 'social_links_removed' => 0, 'authenticator_removed' => false, 'devices_signed_out' => 1,
            'staff_invitations_accepted' => 0, 'website_invitations_accepted' => 0, 'websites_created' => 0,
        ])
        ->and($text)->not->toContain($token)->not->toContain(hash('sha256', $token))
        ->and($text)->not->toContain((string) $result?->resetToken)->not->toContain($new);
    Queue::assertNothingPushed();
});

it('records how many websites the account made since the doubtful moment, and no one else\'s', function (): void {
    $user = erMember();
    $token = erChange($user, erAddress());
    $line = EmailChangeReversals::doubtfulSince(EmailChangeReversal::query()->where('user_id', $user->id)->sole()->changed_at);
    $row = fn (User $by, string $action, CarbonInterface $at, int $site = 1): bool => DB::connection('pgsql_admin')->table('audit_logs')
        ->insert(['ulid' => (string) Str::ulid(), 'actor_id' => $by->id, 'site_id' => $site, 'action' => $action, 'created_at' => $at]);
    $row($user, 'provisioning.site.provisioned', $line);
    $row($user, 'provisioning.site.provisioned', now(), 2);
    $row($user, 'provisioning.site.provisioned', now(), 2);   // its making run again
    $row($user, 'provisioning.site.provisioned', $line->subSecond(), 3);   // before it
    $row($user, 'provisioning.site.limit_overridden', now(), 4);
    $row(erMember(), 'provisioning.site.provisioned', now(), 5);

    expect(erReversals()->use($token))->not->toBeNull();

    expect(erAuditMeta($user)['websites_created'])->toBe(2);
});

it('sends the same number of statements however many passkeys, links, devices and requests there are', function (bool $taken, int $statements): void {
    $count = function (int $size) use ($taken): int {
        $user = erMember();
        $old = $user->email;
        $token = erChange($user, erAddress());
        foreach (range(1, $size) as $i) {
            erChange($user, erAddress());
            erPasskey($user, CarbonImmutable::now()->addMinutes($i));
            erLink($user, 'provider-'.$i, CarbonImmutable::now()->addMinutes($i));
            erDevice($user);
        }
        $taken && erMember(['email' => $old]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(erReversals()->use($token))->not->toBeNull();
        $statements = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $statements;
    };

    expect([$count(1), $count(6)])->toBe([$statements, $statements]);
    // four of them for the record: the staff's accepted invitations, the account's websites, the return
    // to the page's own website, and the websites it made. Each website it is on, up to a fixed number, adds its own (SentInvitationsPageTest)
})->with(['the address goes back' => [false, 22], 'another account holds it' => [true, 21]]);

// ── the purge ────────────────────────────────────────────────────────────────

it('removes a request seven days after it expired, used or not, every day', function (): void {
    $keep = erChange(erMember(), erAddress());
    $gone = erMember();
    erChange($gone, erAddress());
    $used = erMember();
    erReversals()->use(erChange($used, erAddress()));
    $edge = EmailChangeReversal::query()->where('token_hash', hash('sha256', $keep))->sole();
    DB::connection('pgsql_admin')->table('email_change_reversals')->where('id', $edge->id)->update(['expires_at' => $edge->expires_at->addSecond()]);
    $this->travelTo(now()->addHours(72)->addDays(7)->addSecond());

    $this->artisan('email-reversals:prune')->expectsOutputToContain('Removed 2 expired')->assertSuccessful();
    expect(EmailChangeReversal::query()->pluck('id')->all())->toBe([$edge->id]);
    $this->artisan('email-reversals:prune')->expectsOutputToContain('Removed 0 expired')->assertSuccessful();

    $events = array_filter(app(Schedule::class)->events(), fn ($event): bool => str_contains((string) $event->command, 'email-reversals:prune'));
    expect($events)->toHaveCount(1)
        ->and(array_values($events)[0]->expression)->toBe('50 3 * * *')
        ->and(array_values($events)[0]->withoutOverlapping)->toBeTrue();
});
