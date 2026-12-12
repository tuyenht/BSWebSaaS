<?php

use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Signup\Http\Controllers\SignupController;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Support\PendingSignup;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The sign-up pages on the sign-up host (SIGNUP_HOST = signup.test in phpunit.xml): step 1 «Tạo tài
 * khoản» and step 2 «Xác minh email», as plain forms under the host's strict content policy. A new
 * and an already-used address get the same answer until the mailbox is proved; every request that
 * mails a code passes the bot check (failing closed) and the per-address caps; nothing reaches the
 * database before the code is proved, and step 2 ends there (the account is made by the next step).
 */

/** A proved code reads: is the email an account's, the trial claim key check, has the email had a trial. */
const SU_PROVED_BUDGET = 3;

beforeEach(function (): void {
    $this->freezeSecond();
    Cache::flush();
    Notification::fake();
    config([
        'signup.enabled' => true,
        'signup.store' => null,
        'signup.per_ip_per_hour' => 10,
        'signup.mails_per_ip_per_hour' => 20,
        'signup.terms_version' => '2026-12',
        'services.turnstile.site_key' => '',
        'services.turnstile.secret_key' => '',
        'billing.trial_claim_keys' => [
            'current' => ['version' => 1, 'key' => 'base64:'.base64_encode(str_repeat('s', 32))],
            'previous' => ['version' => 0, 'key' => ''],
        ],
    ]);
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys restart identity');
    $GLOBALS['suSession'] = null;
    $GLOBALS['suIp'] = '203.0.113.7';
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys restart identity');
});

/** A request on the sign-up host that keeps the session from one request to the next, as a browser does. */
function suSend(string $method, string $path, array $data = []): TestResponse
{
    $test = test();
    $test->withServerVariables(['REMOTE_ADDR' => $GLOBALS['suIp']]);
    if (is_string($GLOBALS['suSession'])) {
        $test->withCookie(SignupHost::SESSION_COOKIE, $GLOBALS['suSession']);
    }
    $response = $method === 'GET'
        ? $test->get('https://signup.test'.$path)
        : $test->post('https://signup.test'.$path, $data);

    $id = $response->getCookie(SignupHost::SESSION_COOKIE)?->getValue();
    if (is_string($id) && $id !== '') {
        $GLOBALS['suSession'] = $id;
    }

    return $response;
}

function suPage(): TestResponse
{
    return suSend('GET', '/dang-ky')->assertOk();
}

/** @param  array<string, mixed>  $overrides */
function suStart(string $email = 'an.nguyen@cokhitanphat.vn', array $overrides = []): TestResponse
{
    return suSend('POST', '/dang-ky', $overrides + [
        'name' => 'Nguyễn Văn An',
        'email' => $email,
        'phone' => '0901 234 567',
        'password' => 'mot cau de nho 2026',
        'terms' => '1',
        'marketing' => '1',
    ]);
}

function suVerify(string $code): TestResponse
{
    return suSend('POST', '/dang-ky/xac-minh', ['code' => str_split($code)]);
}

/** The code in the newest mail sent. */
function suCode(): string
{
    $code = null;
    Notification::assertSentOnDemand(SignupCodeNotification::class, function (SignupCodeNotification $mail) use (&$code): bool {
        $code = (fn (): string => $this->code)->call($mail);

        return true;
    });

    return (string) $code;
}

function suOther(string $code): string
{
    return str_pad((string) (((int) $code + 1) % 1000000), 6, '0', STR_PAD_LEFT);
}

function suToken(): ?string
{
    $token = app('session')->driver()->get(SignupController::TOKEN);

    return is_string($token) ? $token : null;
}

/** The page as a reader sees it: no tags, entities decoded, spaces folded. */
function suText(TestResponse $response): string
{
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $response->getContent()))));
}

/** Forgets the person's count of wrong codes, as if its 15-minute window had lapsed. */
function suLapsePersonCount(): void
{
    $signups = app(PendingSignups::class);
    $identity = (string) $signups->find((string) suToken())?->emailIdentity;
    $person = (fn (string $id): string => $this->person($id))->call($signups, $identity);
    app(RateLimiter::class)->clear('signup:attempts:'.$person);
}

function suEmail(string $local = 'an'): string
{
    return $local.strtolower(Str::random(10)).'@cokhitanphat.vn';
}

it('draws step 1 as the board has it, with no script of its own on the page', function (): void {
    $html = suPage()->getContent();

    expect($html)->toContain(__('signup.page.account.title'))
        ->toContain(__('signup.page.step.of', ['step' => 1, 'total' => 3]))
        ->toContain('name="name"')->toContain('name="email"')->toContain('name="phone"')
        ->toContain('autocomplete="new-password"')
        ->toContain('name="terms"')->toContain('name="marketing"')
        ->not->toContain('checked')
        ->not->toContain('wire:')
        ->toContain('--color-primary:')
        ->and(preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', (string) $html))->toBe(0);
});

it('runs step 1 and step 2: one code mailed, proved, and the proved sign-up kept for the next step — no account yet', function (): void {
    $email = suEmail();
    suStart($email)->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();

    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
    $token = suToken();
    expect($token)->toBeString();

    $step2 = suPage()->getContent();
    expect($step2)->toContain(__('signup.page.verify.title'))
        ->toContain(SignupController::mask($email))
        ->not->toContain($email)
        ->toContain('autocomplete="one-time-code"')
        ->toContain(__('signup.page.verify.resend_in', ['time' => '1:00']));

    $before = $GLOBALS['suSession'];
    suVerify(suCode())->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();

    $session = app('session')->driver();
    $proved = app(PendingSignups::class)->find((string) $session->get(SignupController::VERIFIED));
    expect($session->get(SignupController::VERIFIED))->toBe($token)
        ->and($session->has(SignupController::TOKEN))->toBeFalse()
        ->and($GLOBALS['suSession'])->not->toBe($before)
        ->and($proved)->toBeInstanceOf(PendingSignup::class)
        ->and($proved?->email)->toBe($email)
        ->and($proved?->phone)->toBe('+84901234567')
        ->and($proved?->termsVersion)->toBe('2026-12')
        ->and($proved?->marketingOptIn)->toBeTrue()
        ->and(User::query()->where('email', $email)->exists())->toBeFalse();

    // where these steps end for now: the card, with no code form left
    expect(suPage()->getContent())->toContain(__('signup.page.verify.title'))->not->toContain('name="code[]"');
});

it('answers an email that already has an account exactly as a new one, and says so only to whoever proves the code', function (): void {
    $taken = User::factory()->create(['email' => suEmail('an')])->email;
    $fresh = suEmail('an');

    $answers = [];
    foreach ([$fresh, $taken] as $email) {
        $GLOBALS['suSession'] = null;
        $GLOBALS['suIp'] = $email === $fresh ? '203.0.113.7' : '203.0.113.8';
        $response = suStart($email);
        $page = (string) suPage()->getContent();
        $answers[] = [
            $response->getStatusCode(),
            $response->headers->get('Location'),
            preg_replace(['/name="_token" value="[^"]+"/', '/an[^@<"]*•••@cokhitanphat\.vn/'], '', $page),
        ];
    }
    expect($answers[0])->toBe($answers[1]);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);

    suVerify(suCode())->assertRedirect('https://signup.test/dang-ky');
    $page = suPage();
    expect(suText($page))->toContain(__('signup.page.error.email_taken', ['sign_in' => __('signup.page.sign_in'), 'reset' => __('signup.page.reset')]))
        ->and($page->getContent())->toContain('value="'.$taken.'"')
        ->toContain('value="Nguyễn Văn An"')
        ->toContain(trans_choice('signup.page.account.to_fix', 1, ['count' => 1]))
        ->and(app('session')->driver()->has(SignupController::VERIFIED))->toBeFalse();
});

it('refuses a disposable email at step 1 and mails nothing', function (string $email): void {
    suStart($email)->assertSessionHasErrors(['email' => __('signup.page.error.disposable')]);

    Notification::assertNothingSent();
    expect(suToken())->toBeNull();
})->with(['the listed domain' => ['an@mailinator.com'], 'a subdomain of it' => ['an@x.mailinator.com']]);

it('checks every field at step 1, keeps what was typed (never the password) and puts the cursor on the first to fix', function (): void {
    suStart('khong-phai-email', ['phone' => '0901 234 56', 'password' => 'xyzq', 'terms' => null])
        ->assertSessionHasErrors([
            'email' => __('signup.page.error.email'),
            'phone' => __('signup.page.error.phone'),
            'password' => __('signup.page.error.password', ['min' => 10]),
            'terms' => __('signup.page.error.terms'),
        ]);
    $html = (string) suPage()->getContent();

    Notification::assertNothingSent();
    expect($html)->toContain(trans_choice('signup.page.account.to_fix', 4, ['count' => 4]))
        ->toContain('role="alert"')
        ->toContain('value="khong-phai-email"')
        ->not->toContain('xyzq')
        ->and(preg_match('/<input id="su-email"[^>]*aria-invalid="true"[^>]*autofocus/s', $html))->toBe(1)
        ->and(substr_count($html, 'autofocus'))->toBe(1);
});

it('counts Gmail dots and plus addresses as one person: one trial, and the same code limits', function (): void {
    DB::transaction(fn () => app(TrialClaims::class)->claim(TrialClaimKind::Email, 'annguyen@gmail.com', null, true));

    suStart('An.Nguyen+shop@googlemail.com');
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);

    // the same person again within the minute: step 2, but no second mail
    $GLOBALS['suSession'] = null;
    suStart('a.n.nguyen@gmail.com')->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);

    $GLOBALS['suSession'] = null;
    $this->travel(61)->seconds();
    suStart('a.n.nguyen@gmail.com');
    suVerify(suCode())->assertRedirect('https://signup.test/dang-ky');

    $page = suPage();
    expect(suText($page))->toContain(__('signup.page.verify.trial_used', ['paid' => __('signup.page.verify.paid'), 'sign_in' => __('signup.page.verify.sign_in')]))
        ->toContain('a.•••@gmail.com')
        ->and($page->getContent())->not->toContain('name="code[]"')
        ->and(app('session')->driver()->has(SignupController::VERIFIED))->toBeFalse();
});

it('says how many tries are left after a wrong code, keeps the digits typed, and a short code costs no try', function (): void {
    suStart(suEmail());
    $wrong = suOther(suCode());

    suVerify('123')->assertSessionHasErrors(['code' => __('signup.page.error.code_short')]);
    expect(app(PendingSignups::class)->triesLeft((string) suToken()))->toBe(5);

    suVerify($wrong)->assertSessionHasErrors(['code' => __('signup.page.error.code_wrong', ['count' => 4])]);
    $html = (string) suPage()->getContent();
    expect($html)->toContain(__('signup.page.error.code_wrong', ['count' => 4]))
        ->toContain('value="'.$wrong[0].'"')
        ->and(substr_count($html, 'aria-invalid="true"'))->toBe(6);
});

it('refuses an expired code and offers a new one', function (): void {
    suStart(suEmail());
    $code = suCode();
    $this->travel(11)->minutes();

    suVerify($code)->assertSessionHasErrors(['code' => __('signup.page.error.code_unusable')]);
    expect(suPage()->getContent())->toContain(__('signup.page.verify.resend'))
        ->not->toContain('data-su-resend-in');
});

it('locks the code for 15 minutes after 5 wrong ones: the boxes are shut and «Đổi email» stays open', function (): void {
    suStart(suEmail());
    $wrong = suOther(suCode());
    foreach (range(1, 5) as $ignored) {
        suVerify($wrong);
    }

    $page = suPage();
    expect(suText($page))->toContain(__('signup.page.verify.locked', ['minutes' => 15, 'change' => __('signup.page.verify.change_email_inline')]))
        ->and(substr_count((string) $page->getContent(), ' disabled'))->toBe(7);

    // the right code no longer helps while locked
    suVerify(suCode())->assertSessionHasNoErrors();
    expect(app('session')->driver()->has(SignupController::VERIFIED))->toBeFalse();

    suSend('POST', '/dang-ky/doi-email')->assertRedirect('https://signup.test/dang-ky');
    expect(suToken())->toBeNull()
        ->and(suPage()->getContent())->toContain(__('signup.page.account.title'))->toContain('value="Nguyễn Văn An"');
});

it('drops a code after its own five checks, even when the person\'s count lapsed meanwhile', function (): void {
    suStart(suEmail('binh'));
    $code = suCode();
    $wrong = suOther($code);
    foreach (range(1, 4) as $ignored) {
        suVerify($wrong);
    }
    suLapsePersonCount();

    suVerify($wrong)->assertSessionHasErrors(['code' => __('signup.page.error.code_unusable')]);
    suVerify($code)->assertSessionHasErrors(['code' => __('signup.page.error.code_unusable')]);
});

it('fails closed on the bot check: a rejected, unverifiable or missing token mails no code, at step 1 or on «Gửi lại mã»', function (Closure $cloudflare, ?string $token): void {
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    $cloudflare();

    expect(suPage()->getContent())->toContain('class="cf-turnstile su-ts" data-sitekey="site-key"');
    suStart(suEmail(), ['cf-turnstile-response' => $token])->assertSessionHasErrors(['form' => __('signup.page.error.bot')]);
    Notification::assertNothingSent();
    expect(suToken())->toBeNull();

    // a sign-up already waiting: «Gửi lại mã» is checked too
    config(['services.turnstile.site_key' => '', 'services.turnstile.secret_key' => '']);
    suStart(suEmail());
    $this->travel(61)->seconds();
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    suSend('POST', '/dang-ky/gui-lai-ma', ['cf-turnstile-response' => $token])->assertSessionHasErrors(['form' => __('signup.page.error.bot_resend')]);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
})->with([
    'rejected' => [fn () => Http::fake(['*' => Http::response(['success' => false])]), 'token'],
    'Cloudflare unreachable' => [fn () => Http::fake(fn () => throw new ConnectionException('down')), 'token'],
    'Cloudflare down (5xx)' => [fn () => Http::fake(['*' => Http::response(['success' => true], 503)]), 'token'],
    'no token at all' => [fn () => Http::fake(['*' => Http::response(['success' => true])]), null],
]);

it('caps sign-ups started per network address an hour', function (): void {
    config(['signup.per_ip_per_hour' => 1]);
    suStart(suEmail())->assertSessionHasNoErrors();

    $GLOBALS['suSession'] = null;
    suStart(suEmail())->assertSessionHasErrors(['form' => __('signup.page.error.ip_limit')]);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);

    $GLOBALS['suSession'] = null;
    $GLOBALS['suIp'] = '203.0.113.99';
    suStart(suEmail())->assertSessionHasNoErrors();
});

it('caps codes mailed per network address an hour, resends included', function (): void {
    config(['signup.mails_per_ip_per_hour' => 2]);
    suStart(suEmail());
    $this->travel(61)->seconds();
    suSend('POST', '/dang-ky/gui-lai-ma')->assertSessionHasNoErrors();
    expect(suPage()->getContent())->toContain(__('signup.page.verify.sent'));

    $this->travel(61)->seconds();
    suSend('POST', '/dang-ky/gui-lai-ma')->assertSessionHasErrors(['form' => __('signup.page.error.ip_limit')]);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);
});

it('sends a sign-up whose hour ran out back to step 1, saying so', function (): void {
    suStart(suEmail());
    $this->travel(61)->minutes();

    expect(suPage()->getContent())->toContain(__('signup.page.account.title'))->toContain(__('signup.page.error.gone'));
    suVerify('123456')->assertSessionHasErrors(['form' => __('signup.page.error.gone')]);
});

it('answers not found on every sign-up address while sign-up is switched off', function (string $method, string $path): void {
    config(['signup.enabled' => false]);

    suSend($method, $path)->assertNotFound();
    Notification::assertNothingSent();
})->with([
    ['GET', '/dang-ky'], ['POST', '/dang-ky'], ['POST', '/dang-ky/xac-minh'], ['POST', '/dang-ky/gui-lai-ma'], ['POST', '/dang-ky/doi-email'],
]);

it('serves the sign-up routes on the sign-up host only', function (): void {
    foreach (['signup.start', 'signup.store', 'signup.verify', 'signup.resend', 'signup.change-email'] as $name) {
        expect(app('router')->getRoutes()->getByName($name)?->getDomain())->toBe('signup.test');
    }
    $status = $this->post('https://'.config('tenancy.platform_host').'/dang-ky', ['email' => 'an@example.vn'])->getStatusCode();
    expect($status)->toBeIn([404, 405]);
    Notification::assertNothingSent();
});

it('sends the strict storefront content policy and only __Host- cookies on every sign-up response', function (): void {
    $responses = [suPage(), suStart(suEmail()), suPage(), suVerify('000000')];

    foreach ($responses as $response) {
        $names = array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());
        expect($response->headers->get('Content-Security-Policy'))->toBe(StorefrontCsp::header())
            ->and($response->headers->get('Content-Security-Policy'))->not->toContain('unsafe-eval')
            ->and($names)->toContain(SignupHost::SESSION_COOKIE)
            ->and($names)->toContain(SignupHost::XSRF_COOKIE)
            ->and($names)->not->toContain('XSRF-TOKEN')
            ->and($names)->not->toContain((string) config('session.cookie'));
    }
});

it('reads no table on the pages and keeps each form post within its query budget', function (): void {
    expect(countQueries(fn () => suPage()))->toBe(0);

    $start = countQueries(fn () => suStart(suEmail()));
    expect($start)->toBeLessThanOrEqual(1);
    expect(countQueries(fn () => suPage()))->toBe(0);

    $wrong = countQueries(fn () => suVerify(suOther(suCode())));
    expect($wrong)->toBe(0);

    // a proved code: is the email an account's, has it had a trial (the claim keys checked once per
    // process, as on a warm worker)
    app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'warm@example.vn');
    DB::flushQueryLog();
    DB::enableQueryLog();
    suVerify(suCode());
    $sql = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    expect($sql)->toHaveCount(SU_PROVED_BUDGET, implode("\n", $sql));
});
