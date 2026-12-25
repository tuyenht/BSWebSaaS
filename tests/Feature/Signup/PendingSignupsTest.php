<?php

use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Support\PendingSignup;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupMailSurge;
use App\Modules\Signup\Support\SignupRefusal;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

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

/**
 * The cache store, with a hook that runs once when a key with a given prefix is incremented, before
 * or after the increment, or dropped ('drop', just before): what another worker does at that very moment.
 */
final class SignupRaceStore extends ArrayStore
{
    /** @var list<array{string, string, Closure(): void}> */
    public array $hooks = [];

    public function on(string $when, string $prefix, Closure $then): void
    {
        $this->hooks[] = [$when, $prefix, $then];
    }

    public function increment($key, $value = 1)
    {
        $this->fire('before', $key);
        $result = parent::increment($key, $value);
        $this->fire('after', $key);

        return $result;
    }

    public function forget($key)
    {
        $this->fire('drop', $key);

        return parent::forget($key);
    }

    private function fire(string $when, string $key): void
    {
        foreach ($this->hooks as $i => [$at, $prefix, $then]) {
            if ($at === $when && str_starts_with($key, $prefix)) {
                unset($this->hooks[$i]);
                $then();
            }
        }
    }
}

function signupRaceStore(): SignupRaceStore
{
    $store = new SignupRaceStore;
    Cache::extend('signup-race', fn () => Cache::repository($store));
    config(['cache.stores.signup-race' => ['driver' => 'signup-race'], 'signup.store' => 'signup-race']);
    Cache::forgetDriver('signup-race');

    return $store;
}

function signupPerson(string $identity = 'annguyen@gmail.com'): string
{
    $signups = app(PendingSignups::class);

    return (fn (string $identity): string => $this->person($identity))->call($signups, $identity);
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

it('keeps the password, the token and the code out of every cache key and value, and the email out of every cache key', function (): void {
    $token = signupStart('an.nguyen@cokhitanphat.vn');
    app(PendingSignups::class)->sendCode($token, '203.0.113.7');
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

    expect(app(PendingSignups::class)->sendCode($token, '203.0.113.7'))->toBeNull();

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
    $signups->sendCode($token, '203.0.113.7');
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
    $signups->sendCode($theirs, '203.0.113.7');
    $theirCode = signupLastCode();
    Notification::fake();
    $signups->sendCode($mine, '203.0.113.7');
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
    $signups->sendCode($mine, '203.0.113.7');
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
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();

    $this->travel(10)->minutes();
    $this->travel(1)->seconds();

    expect($signups->verify($token, $code))->toBe(SignupRefusal::Expired);
});

it('accepts a code just inside its 10 minutes', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();

    $this->travel(9)->minutes();
    $this->travel(59)->seconds();

    expect($signups->verify($token, $code))->toBeInstanceOf(PendingSignup::class);
});

it('sends a new code only after 60 seconds, and the old code then stops working', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $first = signupLastCode();

    expect($signups->sendCode($token, '203.0.113.7'))->toBe(SignupRefusal::ResendTooSoon)
        ->and($signups->resendIn($token))->toBeGreaterThan(55)->toBeLessThanOrEqual(60);

    $this->travel(61)->seconds();
    Notification::fake();

    expect($signups->sendCode($token, '203.0.113.7'))->toBeNull();
    $second = signupLastCode();
    if ($second !== $first) {
        expect($signups->verify($token, $first))->toBe(SignupRefusal::WrongCode);
    }
    expect($signups->verify($token, $second))->toBeInstanceOf(PendingSignup::class);
});

it('mails at most 5 codes per email a day, across sign-ups and +tags', function (): void {
    $signups = app(PendingSignups::class);
    foreach (range(1, 5) as $n) {
        expect($signups->sendCode(signupStart("an.nguyen+{$n}@gmail.com"), '203.0.113.7'))->toBeNull();
        $this->travel(61)->seconds();
    }

    expect($signups->sendCode(signupStart('AnNguyen@googlemail.com'), '203.0.113.7'))->toBe(SignupRefusal::DailyMailCap)
        ->and($signups->sendCode(signupStart('binh@gmail.com'), '203.0.113.7'))->toBeNull();

    $this->travel(1)->days();

    expect($signups->sendCode(signupStart('annguyen@gmail.com'), '203.0.113.7'))->toBeNull();
});

it('locks the email for 15 minutes after 5 wrong codes, drops the code and sends none meanwhile', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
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
    expect($signups->sendCode($again, '203.0.113.7'))->toBe(SignupRefusal::Locked)
        ->and($signups->sendCode($token, '203.0.113.7'))->toBe(SignupRefusal::Locked);

    $this->travel(15)->minutes();
    expect($signups->lockedFor($token))->toBe(0)
        ->and($signups->verify($token, $code))->toBe(SignupRefusal::Expired);

    Notification::fake();
    expect($signups->sendCode($token, '203.0.113.7'))->toBeNull()
        ->and($signups->verify($token, signupLastCode()))->toBeInstanceOf(PendingSignup::class);
});

it('counts a guess before comparing it, so a sixth guess in the window never reaches the code', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();

    // five guesses already counted for this person (as parallel requests would leave them)
    $person = signupPerson();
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
        ->and($signups->sendCode($token, '203.0.113.7'))->toBe(SignupRefusal::Unknown)
        ->and($signups->verify($token, '123456'))->toBe(SignupRefusal::Unknown)
        ->and($signups->find('an@example.vn'))->toBeNull();
});

it('lets a waiting sign-up lapse after an hour', function (): void {
    $token = signupStart();
    $this->travel(61)->minutes();

    expect(app(PendingSignups::class)->find($token))->toBeNull();
});

it('leaves the wrong-code count standing when it locks, to lapse on its own', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $wrong = signupOtherCode(signupLastCode());

    foreach (range(1, 5) as $ignored) {
        $signups->verify($token, $wrong);
    }

    expect($signups->lockedFor($token))->toBeGreaterThan(0)
        ->and(app(RateLimiter::class)->attempts('signup:attempts:'.signupPerson()))->toBe(5);
});

it('refuses a check already past the lock check once a parallel burst has used up the five guesses', function (): void {
    $store = signupRaceStore();
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();
    $wrong = signupOtherCode($code);

    // this check has passed the lock check and read the code; five wrong guesses land meanwhile
    $store->on('before', 'signup:attempts:', function () use ($signups, $token, $wrong): void {
        foreach (range(1, 5) as $ignored) {
            $signups->verify($token, $wrong);
        }
    });

    expect($signups->verify($token, $code))->toBe(SignupRefusal::Locked);
});

it('looks at the lock again after comparing: a right code loses to a lock set meanwhile', function (): void {
    $store = signupRaceStore();
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();

    // counted as the first guess; another worker locks the person before the compare is acted on
    $store->on('after', 'signup:attempts:', function (): void {
        (new RateLimiter(Cache::store('signup-race')))->hit('signup:lock:'.signupPerson(), PendingSignups::LOCK_MINUTES * 60);
    });

    expect($signups->verify($token, $code))->toBe(SignupRefusal::Locked);
});

it('hands a proved code to one session: none holds it at the claim, then only the one it is handed to, kept as a hash', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $holder = Str::random(40);
    $other = Str::random(40);

    expect($signups->verify($token, signupLastCode()))->toBeInstanceOf(PendingSignup::class)
        ->and($signups->holdsProof($token, $holder))->toBeFalse()
        ->and($signups->holdsProof($token, ''))->toBeFalse();

    $signups->holdProof($token, $holder);
    $dump = serialize((fn (): array => $this->storage)->call(Cache::store()->getStore()));
    expect($signups->holdsProof($token, $holder))->toBeTrue()
        ->and($signups->holdsProof($token, $other))->toBeFalse()
        ->and($signups->proved($token))->not->toBeNull()
        ->and($dump)->not->toContain($holder);
});

it('lets only one of two checks with the right code at once pass', function (): void {
    $store = signupRaceStore();
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();

    // this check has read the code; a second one with the same code runs to the end meanwhile
    $second = null;
    $store->on('after', 'signup:attempts:', function () use ($signups, $token, $code, &$second): void {
        $second = $signups->verify($token, $code);
    });
    $first = $signups->verify($token, $code);

    expect($second)->toBeInstanceOf(PendingSignup::class)
        ->and($first)->toBe(SignupRefusal::Expired);
});

it('never brings back a sign-up forgotten while a code was being sent or a lock set', function (): void {
    $store = signupRaceStore();
    $signups = app(PendingSignups::class);

    // forgotten while a code was on its way: the code is mailed, but the sign-up stays gone
    $sending = signupStart();
    $store->on('before', 'signup:resend:', fn () => $signups->forget($sending));
    expect($signups->sendCode($sending, '203.0.113.7'))->toBeNull()
        ->and($signups->find($sending))->toBeNull()
        ->and($signups->verify($sending, signupLastCode()))->toBe(SignupRefusal::Unknown);

    // forgotten while the fifth wrong code was locking it
    $this->travel(61)->seconds();
    Notification::fake();
    $locking = signupStart('binh@example.vn');
    $signups->sendCode($locking, '203.0.113.7');
    $wrong = signupOtherCode(signupLastCode());
    foreach (range(1, 4) as $ignored) {
        $signups->verify($locking, $wrong);
    }
    $store->on('before', 'signup:attempts:', fn () => $signups->forget($locking));
    expect($signups->verify($locking, $wrong))->toBe(SignupRefusal::Locked)
        ->and($signups->find($locking))->toBeNull();
});

it('counts sign-ups from IPv6 by the /64 and from IPv4 by the whole address', function (): void {
    config(['signup.per_ip_per_hour' => 2]);
    $signups = app(PendingSignups::class);
    $start = fn (string $ip) => $signups->start('An', 'an@example.vn', null, 'pw-pw-pw-pw', null, null, 'v1', false, $ip);

    expect($start('2001:db8:1:2::1'))->toBeString()
        ->and($start('2001:DB8:1:2:ffff:ffff:ffff:9'))->toBeString()
        ->and($start('2001:db8:1:2::abcd'))->toBe(SignupRefusal::IpLimit)
        ->and($start('2001:db8:1:3::1'))->toBeString();

    expect($start('203.0.113.7'))->toBeString()
        ->and($start('203.0.113.7'))->toBeString()
        ->and($start('203.0.113.7'))->toBe(SignupRefusal::IpLimit)
        ->and($start('::ffff:203.0.113.7'))->toBe(SignupRefusal::IpLimit)
        ->and($start('203.0.113.8'))->toBeString();
});

it('caps the codes mailed per network address an hour, whoever\'s email the sign-up names', function (): void {
    config(['signup.mails_per_ip_per_hour' => 2]);
    $signups = app(PendingSignups::class);

    expect($signups->sendCode(signupStart('binh@example.vn'), '203.0.113.7'))->toBeNull()
        ->and($signups->sendCode(signupStart('chi@example.vn'), '203.0.113.7'))->toBeNull()
        ->and($signups->sendCode(signupStart('dung@example.vn'), '203.0.113.7'))->toBe(SignupRefusal::IpLimit)
        ->and($signups->sendCode(signupStart('dung@example.vn', '203.0.113.8'), '2001:db8:1:2::1'))->toBeNull()
        ->and($signups->sendCode(signupStart('em@example.vn', '203.0.113.8'), '2001:db8:1:2::9'))->toBeNull()
        ->and($signups->sendCode(signupStart('gia@example.vn', '203.0.113.8'), '2001:db8:1:2::abcd'))->toBe(SignupRefusal::IpLimit);

    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 4);
});

it('gives each code at most five checks of its own, even when the person\'s count has lapsed', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();
    $wrong = signupOtherCode($code);

    foreach (range(1, 2) as $ignored) {
        expect($signups->verify($token, $wrong))->toBe(SignupRefusal::WrongCode);
    }
    expect($signups->triesLeft($token))->toBe(3);

    foreach (range(1, 2) as $ignored) {
        expect($signups->verify($token, $wrong))->toBe(SignupRefusal::WrongCode);
    }
    // the person's window lapses while this code is still out
    app(RateLimiter::class)->clear('signup:attempts:'.signupPerson());
    expect($signups->triesLeft($token))->toBe(1)
        // the fifth wrong check of this code drops it, and says so
        ->and($signups->verify($token, $wrong))->toBe(SignupRefusal::Expired)
        ->and($signups->lockedFor($token))->toBe(0)
        ->and($signups->triesLeft($token))->toBe(4)
        // the right one no longer works either
        ->and($signups->verify($token, $code))->toBe(SignupRefusal::Expired);
});

it('refuses a sixth check of one code uncompared, and a new code starts with five checks again', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();

    $tries = 'signup:code-tries:'.hash('sha256', $token);
    foreach (range(1, 5) as $ignored) {
        app(RateLimiter::class)->hit($tries, 600);
    }
    expect($signups->verify($token, $code))->toBe(SignupRefusal::Expired);

    $this->travel(61)->seconds();
    app(RateLimiter::class)->clear('signup:attempts:'.signupPerson());
    Notification::fake();
    expect($signups->sendCode($token, '203.0.113.7'))->toBeNull()
        ->and($signups->triesLeft($token))->toBe(5)
        ->and($signups->verify($token, signupLastCode()))->toBeInstanceOf(PendingSignup::class);
});

it('reports once when the codes of a one-hour window reach the alert number, whoever asks, and still sends them', function (): void {
    Exceptions::fake();
    config(['signup.mail_alert_per_hour' => 2]);
    $signups = app(PendingSignups::class);
    $send = fn (string $email, string $ip): ?SignupRefusal => $signups->sendCode(signupStart($email, $ip), $ip);

    expect($send('binh@example.vn', '203.0.113.7'))->toBeNull()
        // a request that is refused mails nothing and does not count
        ->and($send('binh@example.vn', '203.0.113.8'))->toBe(SignupRefusal::ResendTooSoon);
    Exceptions::assertNothingReported();

    foreach (['chi', 'dung', 'em'] as $i => $name) {
        expect($send("{$name}@example.vn", '203.0.113.'.(9 + $i)))->toBeNull();
    }
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (SignupMailSurge $e): bool => ! str_contains($e->getMessage(), '@'));
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 4);

    // the next window counts from nothing
    $this->travel(61)->minutes();
    expect($send('gia@example.vn', '203.0.113.7'))->toBeNull();
    Exceptions::assertReportedCount(1);
    expect($send('hoa@example.vn', '203.0.113.8'))->toBeNull();
    Exceptions::assertReportedCount(2);
});

it('never reports the number of codes when the alert number is 0', function (): void {
    Exceptions::fake();
    config(['signup.mail_alert_per_hour' => 0]);

    expect(app(PendingSignups::class)->sendCode(signupStart(), '203.0.113.7'))->toBeNull();
    Exceptions::assertNothingReported();
});

it('changes the email of a sign-up: a new token, the rest kept, and the old one over with its code', function (): void {
    $signups = app(PendingSignups::class);
    $old = signupStart();
    $signups->sendCode($old, '203.0.113.7');
    $oldCode = signupLastCode();

    $new = (string) $signups->changeEmail($old, ' Binh@Example.VN ', '203.0.113.7', 'browser');
    $changed = $signups->find($new);
    expect($new)->toMatch('/\A[0-9a-f]{40}\z/')->not->toBe($old)
        ->and($changed?->email)->toBe('binh@example.vn')
        ->and($changed?->emailIdentity)->toBe('binh@example.vn')
        ->and($changed?->name)->toBe('Nguyễn Văn An')
        ->and($changed?->phone)->toBe('+84901234567')
        ->and($changed?->password())->toBe('mot cau de nho 2026')
        ->and($changed?->plan)->toBe('web-san-pham')
        ->and($signups->find($old))->toBeNull()
        ->and($signups->codeOut($old))->toBeFalse()
        ->and($signups->verify($old, $oldCode))->toBe(SignupRefusal::Unknown)
        // over, but not proved: nobody proved the old email
        ->and($signups->proved($old))->toBeNull()
        ->and($signups->sendCode($old, '203.0.113.7'))->toBe(SignupRefusal::Unknown)
        ->and($signups->changeEmail($old, 'chi@example.vn', '203.0.113.7', 'browser'))->toBe(SignupRefusal::Unknown)
        ->and($signups->verify($new, signupLastCode()))->toBeInstanceOf(PendingSignup::class);
});

it('leads from the old sign-up to the changed one only the session that changed it, however often', function (): void {
    config(['signup.per_ip_per_hour' => 100]);
    $signups = app(PendingSignups::class);
    $first = signupStart();
    $second = (string) $signups->changeEmail($first, 'binh@example.vn', '203.0.113.7', 'browser');
    $third = (string) $signups->changeEmail($second, 'chi@example.vn', '203.0.113.7', 'browser');

    expect($signups->latest($first, 'browser'))->toBe($third)
        ->and($signups->latest($second, 'browser'))->toBe($third)
        ->and($signups->latest($third, 'browser'))->toBe($third)
        ->and($signups->latest($first, 'another'))->toBe($first);
});

it('counts a change against every limit of a new sign-up, so changing back and forth resets none', function (): void {
    config(['signup.per_ip_per_hour' => 3]);
    $signups = app(PendingSignups::class);
    $token = signupStart('an@example.vn');
    $signups->sendCode($token, '203.0.113.7');

    $token = (string) $signups->changeEmail($token, 'binh@example.vn', '203.0.113.7', 'browser');
    // back within the minute: the first email had a code just now
    expect($signups->changeEmail($token, 'an@example.vn', '203.0.113.7', 'browser'))->toBe(SignupRefusal::ResendTooSoon);
    $this->travel(61)->seconds();
    // the network started its three (the refused try counts too)
    expect($signups->changeEmail($token, 'an@example.vn', '203.0.113.7', 'browser'))->toBe(SignupRefusal::IpLimit)
        ->and($signups->find($token)?->email)->toBe('binh@example.vn');
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);

    // an email that had its five codes of the day gets none through a change either
    foreach (range(1, 4) as $n) {
        $other = signupStart('an@example.vn', "198.51.100.{$n}");
        expect($signups->sendCode($other, "198.51.100.{$n}"))->toBeNull();
        $this->travel(61)->seconds();
    }
    expect($signups->changeEmail($token, 'an@example.vn', '198.51.100.9', 'browser'))->toBe(SignupRefusal::DailyMailCap)
        ->and($signups->mailsUsedUp($other))->toBeTrue()
        ->and($signups->mailsUsedUp($token))->toBeFalse();
});

it('counts a sign-up whose email is being changed as over, never as proved', function (): void {
    $store = signupRaceStore();
    $signups = app(PendingSignups::class);
    $token = signupStart();

    // the claim is made and the code is out, the old sign-up not yet forgotten
    $proved = $left = null;
    $store->on('after', 'signup:mail-all', function () use ($signups, $token, &$proved, &$left): void {
        $left = $signups->find($token);
        $proved = $signups->proved($token);
    });
    $signups->changeEmail($token, 'binh@example.vn', '203.0.113.7', 'browser');

    expect($left)->toBeInstanceOf(PendingSignup::class)->and($proved)->toBeNull();
});

it('lets one sign-up change its email five times, from however many networks', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart('an@example.vn');
    foreach (range(1, PendingSignups::EMAIL_CHANGES) as $n) {
        $token = $signups->changeEmail($token, "nguoi{$n}@example.vn", "198.51.100.{$n}", 'browser');
        expect($token)->toBeString();
    }

    expect($signups->changeEmail($token, 'nua@example.vn', '198.51.100.99', 'browser'))->toBe(SignupRefusal::ChangeLimit)
        ->and($signups->find($token)?->email)->toBe('nguoi5@example.vn');
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 5);
});

it('lets only one of a right code and a change of email at once pass, and only one of two changes', function (): void {
    $store = signupRaceStore();
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();

    // the check has read the code; the email is changed meanwhile
    $changed = null;
    $store->on('after', 'signup:attempts:', function () use ($signups, $token, &$changed): void {
        $changed = $signups->changeEmail($token, 'binh@example.vn', '203.0.113.7', 'browser');
    });
    expect($signups->verify($token, $code))->toBe(SignupRefusal::Expired)
        ->and($changed)->toBeString()
        ->and($signups->proved((string) $changed))->toBeNull();

    // the change is past the look at the sign-up; the right code is checked meanwhile
    $code = signupLastCode();
    $proved = null;
    $store->on('after', 'signup:mail-day:', function () use ($signups, $changed, $code, &$proved): void {
        $proved = $signups->verify((string) $changed, $code);
    });
    expect($signups->changeEmail((string) $changed, 'chi@example.vn', '203.0.113.7', 'browser'))->toBe(SignupRefusal::Unknown)
        ->and($proved)->toBeInstanceOf(PendingSignup::class)
        ->and($signups->proved((string) $changed)?->email)->toBe('binh@example.vn');
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);

    // two changes, each to its own email: one code
    $token = signupStart('dung@example.vn');
    $second = null;
    $store->on('after', 'signup:mail-day:', function () use ($signups, $token, &$second): void {
        $second = $signups->changeEmail($token, 'em@example.vn', '203.0.113.7', 'browser');
    });
    expect($signups->changeEmail($token, 'gia@example.vn', '203.0.113.7', 'browser'))->toBe(SignupRefusal::Unknown)
        ->and($second)->toBeString()
        ->and($signups->latest($token, 'browser'))->toBe($second);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 3);
});

it('leaves the sign-up and its code as they were when the code for the new email cannot be mailed', function (): void {
    $signups = app(PendingSignups::class);
    $token = signupStart();
    $signups->sendCode($token, '203.0.113.7');
    $code = signupLastCode();

    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('no outbox'));
    expect(fn () => $signups->changeEmail($token, 'binh@example.vn', '203.0.113.7', 'browser'))->toThrow(RuntimeException::class, 'no outbox');

    expect($signups->latest($token, 'browser'))->toBe($token)
        ->and($signups->verify($token, $code))->toBeInstanceOf(PendingSignup::class);
});

it('leads the browser that read the new token of a change whose code could not be mailed back to the sign-up as it was', function (): void {
    $store = signupRaceStore();
    $signups = app(PendingSignups::class);
    $token = (string) $signups->start('Nguyễn Văn An', 'an@example.vn', null, 'mot cau de nho 2026', null, null, '2026-12', false, '203.0.113.7', 'browser');

    $during = $undoing = null;
    Notification::shouldReceive('send')->andReturnUsing(function () use ($store, $signups, $token, &$during, &$undoing): void {
        if ($during === null) {
            $during = $signups->latest($token, 'browser');
            // and once more while the change is being undone
            $store->on('drop', 'signup:pending:', function () use ($signups, $during, &$undoing): void {
                $undoing = $signups->latest($during, 'browser');
            });
            throw new RuntimeException('no outbox');
        }
    });
    expect(fn () => $signups->changeEmail($token, 'binh@example.vn', '203.0.113.7', 'browser'))->toThrow(RuntimeException::class, 'no outbox');

    expect($during)->toBeString()->not->toBe($token)
        ->and($undoing)->toBe($token)
        ->and($signups->find((string) $during))->toBeNull()
        ->and($signups->latest((string) $during, 'browser'))->toBe($token)
        ->and($signups->latest((string) $during, 'another'))->toBe($during)
        ->and($signups->latest($token, 'browser'))->toBe($token)
        ->and($signups->find($token)?->email)->toBe('an@example.vn');

    // the change that came to nothing used up none of the five, and still leads to where they end
    $last = $token;
    foreach (range(1, PendingSignups::EMAIL_CHANGES) as $n) {
        $last = $signups->changeEmail((string) $last, "nguoi{$n}@example.vn", '203.0.113.7', 'browser');
    }
    expect($signups->latest((string) $during, 'browser'))->toBe($last)
        ->and($signups->find((string) $last)?->email)->toBe('nguoi5@example.vn');
});

it('leaves one sign-up when a change whose code could not be mailed was itself changed meanwhile', function (): void {
    $signups = app(PendingSignups::class);
    $token = (string) $signups->start('Nguyễn Văn An', 'an@example.vn', null, 'mot cau de nho 2026', null, null, '2026-12', false, '203.0.113.7', 'browser');

    // the first code is being queued when the browser asks for a third email, whose code goes out
    $third = null;
    $sends = 0;
    Notification::shouldReceive('send')->twice()->andReturnUsing(function () use ($signups, $token, &$third, &$sends): void {
        if (++$sends === 1) {
            $third = $signups->changeEmail($signups->latest($token, 'browser'), 'chi@example.vn', '203.0.113.7', 'browser');
            throw new RuntimeException('no outbox');
        }
    });
    expect(fn () => $signups->changeEmail($token, 'binh@example.vn', '203.0.113.7', 'browser'))->toThrow(RuntimeException::class, 'no outbox');

    expect($third)->toBeString()
        ->and($signups->find((string) $third)?->email)->toBe('chi@example.vn')
        ->and($signups->latest($token, 'browser'))->toBe($third)
        ->and($signups->find($token))->toBeNull();
});
