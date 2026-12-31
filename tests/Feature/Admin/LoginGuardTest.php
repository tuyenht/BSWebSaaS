<?php

use App\Modules\Admin\Livewire\Login;
use App\Modules\Admin\Support\LoginTurnstile;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SignInCeilings;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Batch 2c — login guards: a Cloudflare Turnstile bot challenge gates BEFORE the credential check,
 * and a per-IP failure ceiling blunts credential spraying (one IP hitting many accounts) on top of
 * the existing per-email+IP throttle. Turnstile is skipped when unconfigured (dev/test), so the
 * other login tests are unaffected.
 */

beforeEach(function (): void {
    // platform_settings writes don't roll back between tests, so start clean (the toggle tests write it).
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    // The sign-in page on a host the platform's Turnstile widget serves (under the base `platform.test`):
    // a customer's own domain gets no widget at all (LoginBotCheckByHostTest).
    URL::forceRootUrl('https://admin.platform.test');
});

// later files of the lane must not find the platform's settings changed
afterEach(fn () => DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade'));

it('blocks a valid credential when the Turnstile challenge fails (captcha gates before auth)', function (): void {
    // BOTH keys set turns the challenge ON (isConfigured); an empty token then fails with no network
    // call (empty-token short-circuit).
    config(['services.turnstile.site_key' => 'test-site', 'services.turnstile.secret_key' => 'test-secret']);
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'correct-horse') // correct — but the missing token must block first
        ->set('turnstileToken', '')
        ->call('login')
        ->assertHasErrors('email')
        ->assertNoRedirect();

    $this->assertGuest();
});

it('does not enforce Turnstile when only one key is configured (no half-config lockout)', function (): void {
    // Secret set but site key missing → isConfigured() false → the challenge is NOT enforced, so login
    // is not locked out by a widget that never rendered. (The mirror case, site-only, is also off.)
    config(['services.turnstile.secret_key' => 'test-secret']);
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'correct-horse')
        ->set('turnstileToken', '')
        ->call('login')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.otp.challenge'));
});

it('resets the single-use Turnstile token after a rejected attempt', function (): void {
    // Turnstile tokens are single-use, so a rejected attempt must clear the token AND tell the widget
    // to issue a fresh one — else the corrected retry is refused as a duplicate (the ~5-min lockout).
    config(['services.turnstile.site_key' => 'test-site', 'services.turnstile.secret_key' => 'test-secret']);
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'correct-horse')
        ->set('turnstileToken', '')
        ->call('login')
        ->assertDispatched('bs-turnstile-reset')
        ->assertSet('turnstileToken', '');
});

it('fails open on login when Cloudflare is unreachable (no admin lockout)', function (): void {
    // A Cloudflare outage must not lock every admin out: a PRESENT token that simply can't be verified
    // lets login proceed (password + 2FA + throttle still gate). A missing token still blocks (above).
    config(['services.turnstile.site_key' => 'test-site', 'services.turnstile.secret_key' => 'test-secret']);
    Http::fake(['*' => Http::response('', 503)]); // Cloudflare siteverify unavailable
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'correct-horse')
        ->set('turnstileToken', 'present-but-unverifiable')
        ->call('login')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.otp.challenge'));
});

it('does not enforce Turnstile when the operator toggle is off, even with keys configured', function (): void {
    // The system-wide switch (super_admin) turns an already-configured challenge off without a redeploy.
    config(['services.turnstile.site_key' => 'test-site', 'services.turnstile.secret_key' => 'test-secret']);
    app(PlatformSettings::class)->put('security', 'config', ['turnstile_login_enabled' => false]);
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'correct-horse')
        ->set('turnstileToken', '') // no token — but the toggle is off, so it isn't required
        ->call('login')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.otp.challenge'));
});

it('defaults the login-Turnstile toggle to on (fail-safe), only an explicit false disables it', function (): void {
    expect(LoginTurnstile::enabled())->toBeTrue(); // never saved → on

    app(PlatformSettings::class)->put('security', 'config', ['turnstile_login_enabled' => false]);
    expect(LoginTurnstile::enabled())->toBeFalse();
});

it('lets login proceed when Turnstile is not configured (dev/test default)', function (): void {
    // No secret → verifier skips → an empty token does NOT block; a valid credential reaches 2FA.
    // Fake the notifier so the (queued) OTP send stays out of the way — we only assert the flow.
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'correct-horse')
        ->call('login')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.otp.challenge'));
});

it('blocks even a valid login once the per-IP failure ceiling is hit (spray guard)', function (): void {
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    // Saturate the per-IP failure counter as if 30 failed sprays came from this IP (127.0.0.1 in tests).
    $ipKey = 'admin-login-ip:'.sha1('127.0.0.1');
    foreach (range(1, 30) as $ignored) {
        RateLimiter::hit($ipKey, 60);
    }

    // Fresh per-email counter + VALID credentials — but the IP ceiling blocks anyway (would redirect
    // to the 2FA challenge otherwise). assertNoRedirect self-checks that 127.0.0.1 is the request IP.
    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'correct-horse')
        ->call('login')
        ->assertHasErrors('email')
        ->assertNoRedirect();

    $this->assertGuest();
});

it('draws the login Turnstile widget light, in the page language, inside the frame the page owns', function (string $locale): void {
    // The page draws the frame (auth.css .auth-turnstile), because Cloudflare's own border sits inside
    // their iframe and loses its right edge at fractional widths (Windows display scaling 125%/150%).
    // The login card is light only, so the widget must not follow a dark system theme, and its words
    // follow the page's language rather than the browser's.
    config(['services.turnstile.site_key' => 'test-site', 'services.turnstile.secret_key' => 'test-secret']);
    app()->setLocale($locale);

    Livewire::test(Login::class)
        ->assertSeeHtml('<div wire:ignore class="auth-turnstile">')
        ->assertSeeHtml('data-size="flexible" data-theme="light" data-language="'.$locale.'"');
})->with(['vi', 'en', 'ja', 'zh']);

it('puts the cursor back in the password after a wrong password', function (): void {
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'wrong-horse')
        ->call('login')
        ->assertHasErrors('email')
        ->assertDispatched('auth-focus', field: 'password');
});

it('says the password is missing and puts the cursor in the first empty field', function (): void {
    Livewire::test(Login::class)
        ->set('email', 'someone@example.test')
        ->call('login')
        ->assertHasErrors('password')
        ->assertSeeHtml('auth-alert auth-alert--error')
        ->assertDispatched('auth-focus', field: 'password');

    Livewire::test(Login::class)
        ->call('login')
        ->assertHasErrors(['email', 'password'])
        ->assertDispatched('auth-focus', field: 'email');
});

it('renders the hidden field and the send hook that hand the bot-check token to Livewire', function (): void {
    // Only the markup is checkable here (no browser in Pest): the hidden wire:model field outside
    // wire:ignore, and the capture-phase send hook that fills it from Cloudflare's own field. The waiting
    // behaviour itself was checked in Chromium, Firefox and WebKit (see the pull request).
    config(['services.turnstile.site_key' => 'test-site', 'services.turnstile.secret_key' => 'test-secret']);

    Livewire::test(Login::class)
        ->assertSeeHtml('<input type="hidden" wire:model="turnstileToken" data-bs-turnstile-token>')
        ->assertSeeHtml('input[name="cf-turnstile-response"]')
        ->assertSeeHtml("document.addEventListener('submit', function (e) {");
});

it('forgets an abandoned Google or Facebook step when the person signs in with a password', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    session(['2fa.via' => 'google']);

    Livewire::test(Login::class)
        ->set('email', $user->email)
        ->set('password', 'correct-horse')
        ->call('login');

    expect(session('2fa.user_id'))->toBe($user->getKey())
        ->and(session()->has('2fa.via'))->toBeFalse();
});

// ── each password try is counted before it is checked ────────────────────────────────
// A count looked at first and raised only after a wrong password lets tries sent side by side each
// pass the look before any of them is counted, so far more than five passwords could be tried. The
// probe reads both counts when the account is looked up, the first step of checking the password.

/**
 * The per-email and per-IP counts of $email at each password check, one pair per login call.
 *
 * @param  list<array{int, int}>  $seen
 * @return array{string, string} the per-email and per-IP limiter keys
 */
function countWhenPasswordIsChecked(string $email, array &$seen, bool &$armed): array
{
    $key = 'admin-login:'.sha1(strtolower($email).'|127.0.0.1');
    $ipKey = 'admin-login-ip:'.sha1('127.0.0.1');
    DB::listen(function (QueryExecuted $query) use ($key, $ipKey, &$seen, &$armed): void {
        if ($armed && str_contains($query->sql, 'from "users"')) {
            $armed = false;
            $seen[] = [(int) RateLimiter::attempts($key), (int) RateLimiter::attempts($ipKey)];
        }
    });

    return [$key, $ipKey];
}

/** This address's own throttled-login rows (the shared test database keeps older runs' rows). */
function throttledLogins(string $email): int
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.login.throttled')->where('actor_label', $email)->count();
}

it('counts each password try before checking it, and refuses the sixth unchecked, even a right one', function (): void {
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    $seen = [];
    $armed = false;
    [$key, $ipKey] = countWhenPasswordIsChecked($user->email, $seen, $armed);

    foreach (range(1, 5) as $try) {
        $armed = true;
        Livewire::test(Login::class)->set('email', $user->email)->set('password', 'wrong-horse')->call('login')
            ->assertHasErrors('email')->assertSee(__('auth.invalid_credentials'));
    }
    expect($seen)->toBe([[1, 1], [2, 2], [3, 3], [4, 4], [5, 5]]);

    $armed = true;
    Livewire::test(Login::class)->set('email', $user->email)->set('password', 'correct-horse')->call('login')
        ->assertHasErrors('email')->assertNoRedirect();

    // never looked up, and a try refused per address does not count on the address's network
    expect($seen)->toHaveCount(5)
        ->and(throttledLogins($user->email))->toBe(1)
        ->and(RateLimiter::attempts($ipKey))->toBe(5);
    $this->assertGuest();
});

it('counts a right password before checking it too, then clears the address count and gives the network count back', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    $seen = [];
    $armed = false;
    [$key, $ipKey] = countWhenPasswordIsChecked($user->email, $seen, $armed);

    $armed = true;
    Livewire::test(Login::class)->set('email', $user->email)->set('password', 'wrong-horse')->call('login')->assertHasErrors('email');
    $armed = true;
    Livewire::test(Login::class)->set('email', $user->email)->set('password', 'correct-horse')->call('login')
        ->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));

    // the network ceiling counts wrong passwords only: the right one's count is given back
    expect($seen)->toBe([[1, 1], [2, 2]])
        ->and(RateLimiter::attempts($key))->toBe(0)
        ->and(RateLimiter::attempts($ipKey))->toBe(1);
});

it('gives the network count of a right password back only into the window it was counted in', function (): void {
    Notification::fake();
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    $ipKey = 'admin-login-ip:'.sha1('127.0.0.1');
    $armed = true;
    // while the password is being checked, the network window runs out and another try opens a new one
    DB::listen(function (QueryExecuted $query) use ($ipKey, &$armed): void {
        if ($armed && str_contains($query->sql, 'from "users"')) {
            $armed = false;
            RateLimiter::clear($ipKey);
            $this->travel(5)->seconds();
            RateLimiter::hit($ipKey, 60);
        }
    });

    Livewire::test(Login::class)->set('email', $user->email)->set('password', 'correct-horse')->call('login')
        ->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));

    // the other try's count stays: nothing of this try's was in the new window to give back
    expect(RateLimiter::attempts($ipKey))->toBe(1);
});

it('gives the network count of a right try back whenever the second turns meanwhile', function (): void {
    $ipKey = 'admin-login-ip:'.sha1('127.0.0.1');
    $start = CarbonImmutable::parse('2026-12-27 08:00:00', 'UTC');
    $left = [];
    $turn = 0;
    // the clock goes one second on after its first reading, then after its second, and so on past the last one
    do {
        $turn++;
        $readings = 0;
        RateLimiter::clear($ipKey);
        Carbon::setTestNow(static function () use ($start, $turn, &$readings): CarbonImmutable {
            return $start->addSeconds(++$readings > $turn ? 1 : 0);
        });
        $try = new SignInCeilings(null);
        $refused = $try->take();
        $try->passed();
        $turned = $readings > $turn;
        Carbon::setTestNow($start->addSecond());
        $left[] = [$refused, (int) RateLimiter::attempts($ipKey)];
    } while ($turned);

    expect(count($left))->toBeGreaterThan(5)
        ->and(array_unique($left, SORT_REGULAR))->toBe([[null, 0]]);
});

it('gives nothing back into a window that opens in the very second the try was counted', function (): void {
    $ipKey = 'admin-login-ip:'.sha1('127.0.0.1');
    $opened = CarbonImmutable::parse('2026-12-27 08:00:00.500', 'UTC');
    RateLimiter::clear($ipKey);
    Carbon::setTestNow($opened);
    RateLimiter::hit($ipKey, 60);

    // counted 0.2 seconds before that window runs out
    Carbon::setTestNow($opened->addMilliseconds(59_800));
    $try = new SignInCeilings(null);
    expect($try->take())->toBeNull()->and((int) RateLimiter::attempts($ipKey))->toBe(2);

    // another try opens the next one 0.4 seconds later, before the answer to the first
    Carbon::setTestNow($opened->addMilliseconds(60_200));
    expect(RateLimiter::hit($ipKey, 60))->toBe(1);
    $try->passed();

    expect((int) RateLimiter::attempts($ipKey))->toBe(1);
});

it('lets a right try through with its count kept when the give-back finds no store', function (): void {
    $ipKey = 'admin-login-ip:'.sha1('127.0.0.1');
    RateLimiter::clear($ipKey);
    $try = new SignInCeilings(null);
    expect($try->take())->toBeNull();

    $store = config('cache.limiter');
    config(['cache.limiter' => 'no-such-store']);
    $try->passed();
    config(['cache.limiter' => $store]);

    expect((int) RateLimiter::attempts($ipKey))->toBe(1);
});

it('leaves the address count as it was when the network ceiling refuses a try', function (): void {
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    $seen = [];
    $armed = false;
    [$key, $ipKey] = countWhenPasswordIsChecked($user->email, $seen, $armed);
    foreach (range(1, 30) as $ignored) {
        RateLimiter::hit($ipKey, 60);
    }

    $armed = true;
    Livewire::test(Login::class)->set('email', $user->email)->set('password', 'correct-horse')->call('login')
        ->assertHasErrors('email')->assertNoRedirect();

    expect($seen)->toBe([])
        ->and(RateLimiter::attempts($key))->toBe(0)
        ->and(throttledLogins($user->email))->toBe(1);
});

// ── the platform sets how many wrong tries come before the wait ──────────────────────

/** Tries $email with $password on the sign-in page. */
function lgtTry(string $email, string $password): Testable
{
    return Livewire::test(Login::class)->set('email', $email)->set('password', $password)->call('login');
}

/** @return list<string> the reads of the stored sign-in numbers while $run ran */
function lgtRuleReads(Closure $run): array
{
    $reads = [];
    $on = true;
    DB::listen(function (QueryExecuted $query) use (&$reads, &$on): void {
        if ($on && in_array('sign_in_rules', $query->bindings, true)) {
            $reads[] = $query->sql;
        }
    });
    $run();
    $on = false;

    return $reads;
}

it('checks as many passwords as the platform allows and refuses the next one unchecked, saying how long to wait', function (int $tries): void {
    app(PlatformSettings::class)->put('security', 'sign_in_rules', ['tries' => $tries]);
    $this->freezeSecond();
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    $seen = [];
    $armed = false;
    [$key, $ipKey] = countWhenPasswordIsChecked($user->email, $seen, $armed);

    foreach (range(1, $tries) as $ignored) {
        $armed = true;
        lgtTry($user->email, 'wrong-horse')->assertHasErrors('email')->assertSee(__('auth.invalid_credentials'));
    }
    $armed = true;
    $page = lgtTry($user->email, 'correct-horse')->assertNoRedirect();

    expect($seen)->toHaveCount($tries)
        ->and($page->errors()->get('email'))->toBe([__('auth.too_many_attempts', ['seconds' => 60])])
        ->and(throttledLogins($user->email))->toBe(1)
        ->and(RateLimiter::attempts($ipKey))->toBe($tries);

    // the account is not locked: a minute later the right password gets in
    Notification::fake();
    $this->travel(61)->seconds();
    lgtTry($user->email, 'correct-horse')->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));
})->with([3, 5, 10]);

it('keeps thirty wrong tries per address network whatever the platform sets per account', function (): void {
    app(PlatformSettings::class)->put('security', 'sign_in_rules', ['tries' => 3]);
    $ipKey = 'admin-login-ip:'.sha1('127.0.0.1');
    foreach (range(1, 29) as $ignored) {
        RateLimiter::hit($ipKey, 60);
    }

    expect((new SignInCeilings('mot@example.test'))->take())->toBeNull()
        ->and((new SignInCeilings('hai@example.test'))->take())->toBeGreaterThan(0)
        // refused by the network, so it does not count on the account
        ->and((new SignInCeilings('hai@example.test'))->usedUp())->toBeGreaterThan(0)
        ->and(RateLimiter::attempts('admin-login:'.sha1('hai@example.test|127.0.0.1')))->toBe(0);
});

it('holds one try to one ceiling, though the platform changes it between the look and the count', function (): void {
    app(PlatformSettings::class)->put('security', 'sign_in_rules', ['tries' => 5]);
    foreach (range(1, 3) as $ignored) {
        (new SignInCeilings('mot@example.test'))->take();
    }

    $try = new SignInCeilings('mot@example.test');
    expect($try->usedUp())->toBeNull();
    app(PlatformSettings::class)->put('security', 'sign_in_rules', ['tries' => 3]);

    expect($try->take())->toBeNull()
        // the next try is held to the new number
        ->and((new SignInCeilings('mot@example.test'))->usedUp())->toBeGreaterThan(0);
});

it('reads the number once for a sign-in try, and never to draw the page or for a try that names no email', function (): void {
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    $page = null;

    expect(lgtRuleReads(function () use (&$page, $user): void {
        $page = Livewire::test(Login::class)->set('email', $user->email)->set('password', 'wrong-horse');
    }))->toBe([])
        ->and(lgtRuleReads(fn () => $page->call('login')->assertHasErrors('email')))->toHaveCount(1)
        ->and(lgtRuleReads(function (): void {
            $try = new SignInCeilings(null);
            $try->usedUp();
            $try->take();
        }))->toBe([]);
});

it('signs in under five tries when the stored number cannot be read, and reports it', function (): void {
    Notification::fake();
    Exceptions::fake();
    app(PlatformSettings::class)->put('security', 'sign_in_rules', ['tries' => 3]);
    $user = User::factory()->create(['email_verified_at' => now(), 'password' => 'correct-horse']);
    $on = true;
    // PostgreSQL itself raises it, so the transaction it runs in is aborted for real
    DB::beforeExecuting(function (string $query, array $bindings) use (&$on): void {
        if ($on && str_starts_with($query, 'select') && in_array('sign_in_rules', $bindings, true)) {
            DB::unprepared("do \$\$ begin raise exception 'staged' using errcode = '57014'; end \$\$");
        }
    });

    foreach (range(1, 4) as $ignored) {
        lgtTry($user->email, 'wrong-horse')->assertSee(__('auth.invalid_credentials'));
    }
    lgtTry($user->email, 'correct-horse')->assertHasNoErrors()->assertRedirect(route('admin.otp.challenge'));
    $on = false;

    Exceptions::assertReportedCount(5);
    Exceptions::assertReported(fn (QueryException $e): bool => str_contains($e->getMessage(), 'staged'));
});
