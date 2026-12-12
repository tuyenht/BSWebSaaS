<?php

use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Support\PendingSignup;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupRefusal;
use Illuminate\Cache\RateLimiter;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/*
 * A sign-up waiting for its email code lives only in the cache: found by an opaque token, its
 * password encrypted (never hashed before the email is proved), its code kept as an HMAC for 10
 * minutes. The board's limits hold per person (the folded email), not per sign-up: a new code every
 * 60 s at most, 5 codes a day, 5 wrong codes lock it for 15 minutes; and a network address may start
 * only so many sign-ups an hour.
 */

beforeEach(function (): void {
    Cache::flush();
    Notification::fake();
    config(['signup.per_ip_per_hour' => 10, 'signup.store' => null]);
});

function signupStart(string $email = 'An.Nguyen+shop@Gmail.com', string $ip = '203.0.113.7', ?string $phone = '0901 234 567'): string
{
    $token = app(PendingSignups::class)->start(
        name: 'Nguyễn Văn An',
        email: $email,
        phone: $phone,
        password: 'mot cau de nho 2026',
        plan: 'web-san-pham',
        cycle: 'year',
        termsVersion: '2026-12',
        marketingOptIn: true,
        ip: $ip,
    );
    expect($token)->toBeString();

    return (string) $token;
}

/** The code in the newest mail sent for this sign-up. */
function signupLastCode(): string
{
    $code = null;
    Notification::assertSentOnDemand(SignupCodeNotification::class, function (SignupCodeNotification $mail) use (&$code): bool {
        $code = (fn (): string => $this->code)->call($mail);

        return true;
    });

    return (string) $code;
}

/** A six-digit code that is not $code. */
function signupOtherCode(string $code): string
{
    return str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
}

it('starts a sign-up behind an opaque token, with the email and phone normalised', function (): void {
    $token = signupStart();
    $pending = app(PendingSignups::class)->find($token);

    expect($token)->toMatch('/\A[0-9a-f]{40}\z/')
        ->and($token)->not->toContain('an')
        ->and($pending)->toBeInstanceOf(PendingSignup::class)
        ->and($pending->email)->toBe('an.nguyen+shop@gmail.com')
        ->and($pending->emailIdentity)->toBe('annguyen@gmail.com')
        ->and($pending->phone)->toBe('+84901234567')
        ->and($pending->plan)->toBe('web-san-pham')
        ->and($pending->cycle)->toBe('year')
        ->and($pending->termsVersion)->toBe('2026-12')
        ->and($pending->marketingOptIn)->toBeTrue()
        ->and($pending->password())->toBe('mot cau de nho 2026');
});

it('keeps the password encrypted and neither the password nor the email in any cache key or value in the clear', function (): void {
    $token = signupStart('an.nguyen@cokhitanphat.vn');
    app(PendingSignups::class)->sendCode($token);
    $code = signupLastCode();

    $store = Cache::store()->getStore();
    $dump = serialize((fn (): array => $this->storage)->call($store));

    expect($dump)->not->toContain('mot cau de nho 2026')
        ->and($dump)->not->toContain($token)
        ->and($dump)->not->toContain('"'.$code.'"');
    foreach (array_keys((fn (): array => $this->storage)->call($store)) as $key) {
        expect($key)->not->toContain('cokhitanphat');
    }
});

it('refuses an invalid email or phone', function (): void {
    $signups = app(PendingSignups::class);
    $start = fn (string $email, ?string $phone) => $signups->start('An', $email, $phone, 'pw-pw-pw-pw', null, null, 'v1', false, '203.0.113.7');

    expect($start('not-an-email', null))->toBe(SignupRefusal::InvalidEmail)
        ->and($start('an@example.vn', '0901 234 56'))->toBe(SignupRefusal::InvalidPhone)
        ->and($start('an@example.vn', null))->toBeString()
        ->and($start('an@example.vn', '  '))->toBeString();
});

it('lets one network address start only the configured number of sign-ups an hour', function (): void {
    config(['signup.per_ip_per_hour' => 3]);
    foreach (range(1, 3) as $n) {
        signupStart("an{$n}@example.vn");
    }
    $signups = app(PendingSignups::class);

    expect($signups->start('An', 'an4@example.vn', null, 'pw-pw-pw-pw', null, null, 'v1', false, '203.0.113.7'))->toBe(SignupRefusal::IpLimit)
        ->and($signups->start('An', 'an4@example.vn', null, 'pw-pw-pw-pw', null, null, 'v1', false, '198.51.100.9'))->toBeString();

    $this->travel(61)->minutes();

    expect($signups->start('An', 'an4@example.vn', null, 'pw-pw-pw-pw', null, null, 'v1', false, '203.0.113.7'))->toBeString();
});

it('mails a six-digit code to the address and keeps only its HMAC', function (): void {
    $token = signupStart();

    expect(app(PendingSignups::class)->sendCode($token))->toBeNull();

    $code = signupLastCode();
    Notification::assertSentOnDemand(SignupCodeNotification::class, fn ($mail, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'an.nguyen+shop@gmail.com');
    $stored = collect((fn (): array => $this->storage)->call(Cache::store()->getStore()))
        ->map(fn (array $entry): mixed => $entry['value'])
        ->first(fn (mixed $value): bool => is_array($value) && array_key_exists('code_hmac', $value));

    expect($code)->toMatch('/\A\d{6}\z/')
        ->and($stored['code_hmac'])->toMatch('/\A[0-9a-f]{64}\z/')
        ->and($stored['code_hmac'])->not->toBe(hash('sha256', $code))
        ->and($stored['code_hmac'])->not->toBe(hash_hmac('sha256', $code, (string) app('encrypter')->getKey()));
});

it('verifies the right code once, spaces allowed, and returns the sign-up', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token);
    $code = signupLastCode();

    $done = $signups->verify($token, substr($code, 0, 3).' '.substr($code, 3));

    expect($done)->toBeInstanceOf(PendingSignup::class)
        ->and($done->email)->toBe('an.nguyen+shop@gmail.com')
        ->and($signups->verify($token, $code))->toBe(SignupRefusal::Expired);
});

it('binds a code to its own sign-up: another sign-up\'s code does not pass', function (): void {
    $signups = app(PendingSignups::class);
    $mine = signupStart('an@example.vn');
    $theirs = signupStart('binh@example.vn');
    $signups->sendCode($theirs);
    $theirCode = signupLastCode();
    Notification::fake();
    $signups->sendCode($mine);
    $myCode = signupLastCode();

    if ($theirCode === $myCode) {
        $this->markTestSkipped('both codes came out the same (one in a million)');
    }

    expect($signups->verify($mine, $theirCode))->toBe(SignupRefusal::WrongCode)
        ->and($signups->verify($mine, $myCode))->toBeInstanceOf(PendingSignup::class);
});

it('ties the stored HMAC to its sign-up: one code gives a different HMAC under another sign-up', function (): void {
    $signups = app(PendingSignups::class);
    $hmac = fn (string $token, string $code): string => (fn (): string => $this->codeHmac($token, $code))->call($signups);
    $mine = signupStart('an@example.vn');
    $theirs = signupStart('binh@example.vn');
    $signups->sendCode($mine);
    $code = signupLastCode();
    $stored = collect((fn (): array => $this->storage)->call(Cache::store()->getStore()))
        ->map(fn (array $entry): mixed => $entry['value'])
        ->first(fn (mixed $value): bool => is_array($value) && is_string($value['code_hmac'] ?? null));

    expect($stored['code_hmac'])->toBe($hmac($mine, $code))
        ->and($hmac($theirs, $code))->not->toBe($hmac($mine, $code));
});

it('lets a code expire after 10 minutes', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token);
    $code = signupLastCode();

    $this->travel(10)->minutes();
    $this->travel(1)->seconds();

    expect($signups->verify($token, $code))->toBe(SignupRefusal::Expired);
});

it('accepts a code just inside its 10 minutes', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token);
    $code = signupLastCode();

    $this->travel(9)->minutes();
    $this->travel(59)->seconds();

    expect($signups->verify($token, $code))->toBeInstanceOf(PendingSignup::class);
});

it('sends a new code only after 60 seconds, and the old code then stops working', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token);
    $first = signupLastCode();

    expect($signups->sendCode($token))->toBe(SignupRefusal::ResendTooSoon)
        ->and($signups->resendIn($token))->toBeGreaterThan(55)->toBeLessThanOrEqual(60);

    $this->travel(61)->seconds();
    Notification::fake();

    expect($signups->sendCode($token))->toBeNull();
    $second = signupLastCode();
    if ($second !== $first) {
        expect($signups->verify($token, $first))->toBe(SignupRefusal::WrongCode);
    }
    expect($signups->verify($token, $second))->toBeInstanceOf(PendingSignup::class);
});

it('mails at most 5 codes per email a day, across sign-ups and +tags', function (): void {
    $signups = app(PendingSignups::class);
    foreach (range(1, 5) as $n) {
        expect($signups->sendCode(signupStart("an.nguyen+{$n}@gmail.com")))->toBeNull();
        $this->travel(61)->seconds();
    }

    expect($signups->sendCode(signupStart('AnNguyen@googlemail.com')))->toBe(SignupRefusal::DailyMailCap)
        ->and($signups->sendCode(signupStart('binh@gmail.com')))->toBeNull();

    $this->travel(1)->days();

    expect($signups->sendCode(signupStart('annguyen@gmail.com')))->toBeNull();
});

it('locks the email for 15 minutes after 5 wrong codes, drops the code and sends none meanwhile', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token);
    $code = signupLastCode();
    $wrong = signupOtherCode($code);

    foreach (range(1, 4) as $ignored) {
        expect($signups->verify($token, $wrong))->toBe(SignupRefusal::WrongCode);
    }
    expect($signups->verify($token, $wrong))->toBe(SignupRefusal::Locked)
        ->and($signups->verify($token, $code))->toBe(SignupRefusal::Locked)
        ->and($signups->lockedFor($token))->toBeGreaterThan(14 * 60);

    // a new sign-up for the same person is locked too
    $again = signupStart('an.nguyen+again@gmail.com');
    $this->travel(61)->seconds();
    expect($signups->sendCode($again))->toBe(SignupRefusal::Locked)
        ->and($signups->sendCode($token))->toBe(SignupRefusal::Locked);

    $this->travel(15)->minutes();
    expect($signups->lockedFor($token))->toBe(0)
        ->and($signups->verify($token, $code))->toBe(SignupRefusal::Expired);

    Notification::fake();
    expect($signups->sendCode($token))->toBeNull()
        ->and($signups->verify($token, signupLastCode()))->toBeInstanceOf(PendingSignup::class);
});

it('counts a guess before comparing it, so a sixth guess in the window never reaches the code', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token);
    $code = signupLastCode();

    // five guesses already counted for this person (as parallel requests would leave them)
    $person = (fn (string $identity): string => $this->person($identity))->call($signups, 'annguyen@gmail.com');
    foreach (range(1, 5) as $ignored) {
        app(RateLimiter::class)->hit('signup:attempts:'.$person, 900);
    }

    expect($signups->verify($token, $code))->toBe(SignupRefusal::Locked);
});

it('forgets a sign-up, and an unknown or malformed token is simply unknown', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->forget($token);

    expect($signups->find($token))->toBeNull()
        ->and($signups->sendCode($token))->toBe(SignupRefusal::Unknown)
        ->and($signups->verify($token, '123456'))->toBe(SignupRefusal::Unknown)
        ->and($signups->find('an@example.vn'))->toBeNull();
});

it('lets a waiting sign-up lapse after an hour', function (): void {
    $token = signupStart();
    $this->travel(61)->minutes();

    expect(app(PendingSignups::class)->find($token))->toBeNull();
});
