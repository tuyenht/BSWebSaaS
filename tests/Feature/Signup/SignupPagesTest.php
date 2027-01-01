<?php

use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SignInRules;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Signup\Http\Controllers\SignupController;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Support\PendingSignup;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Signup\Support\SignupRefusal;
use App\Modules\Signup\Support\SignupStore;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\NotPwnedVerifier;

/*
 * The sign-up pages on the sign-up host (SIGNUP_HOST = signup.test in phpunit.xml): step 1 «Tạo tài
 * khoản» and step 2 «Xác minh email», as plain forms under the host's strict content policy. A new
 * and an already-used address get the same answer until the mailbox is proved; every request that
 * mails a code passes the bot check (failing closed) and the per-address caps; nothing reaches the
 * database before the code is proved, and step 2 ends there (the account is made by the next step).
 */

/** A proved code reads: is the email an account's, the trial claim key check, has the email had a trial. */
const SU_PROVED_BUDGET = 3;

const SU_CARD = 'https://signup.test/dang-ky?doi-email=1';

beforeEach(function (): void {
    $this->freezeSecond();
    Cache::flush();
    Notification::fake();
    fakePwnedVerifier();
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
    // no Google app: the typed form alone
    DB::table('platform_settings')->where('group_name', 'oauth_social')->where('key', 'google')->delete();
    DB::table('platform_settings')->where('group_name', 'security')->where('key', 'sign_in_rules')->delete();
    $GLOBALS['suSession'] = null;
    $GLOBALS['suIp'] = '203.0.113.7';
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->table('platform_settings')->where('key', 'sign_in_rules')->delete();
    Cache::flush(); // the form's shared copy of that number
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys restart identity');
});

/** A request on the sign-up host that keeps the session from one request to the next, as a browser does. */
function suSend(string $method, string $path, array $data = []): TestResponse
{
    $test = test();
    $test->withServerVariables(['REMOTE_ADDR' => $GLOBALS['suIp']]);
    if (is_string($GLOBALS['suSession'])) {
        $test->withCookie(SignupHost::SESSION_COOKIE, $GLOBALS['suSession']);
    } else {
        // a browser with no session yet: nothing from an earlier request is sent
        (fn () => $this->defaultCookies = [])->call($test->target);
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

/** Step 2's code form, as drawn for the session's sign-up (or for the sign-up whose form key is given: a tab left open). */
function suVerify(string $code, ?string $key = null): TestResponse
{
    return suSend('POST', '/dang-ky/xac-minh', ['code' => str_split($code)] + suKey($key));
}

/**
 * The field step 2's forms carry: the sign-up they were drawn for.
 *
 * @return array<string, string>
 */
function suKey(?string $key = null): array
{
    return [SignupController::FORM_KEY => $key ?? SignupController::formKey((string) suToken())];
}

/** Writes into the browser's session from outside a request (what a request that raced another left behind). */
function suSessionPut(string $key, mixed $value): void
{
    $session = app('session')->driver();
    $session->setId((string) $GLOBALS['suSession']);
    $session->start();
    $session->put($key, $value);
    $session->save();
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

/** Step 2 with the «Đổi email» card open. */
function suCard(): TestResponse
{
    return suSend('GET', '/dang-ky?doi-email=1')->assertOk();
}

/** @param  array<string, mixed>  $more */
function suChange(string $email, array $more = [], ?string $key = null): TestResponse
{
    return suSend('POST', '/dang-ky/doi-email', $more + ['email' => $email] + suKey($key));
}

/** A sign-up of another browser, on another network, for $email. */
function suElsewhere(string $email, string $ip = '198.51.100.9'): string
{
    return (string) app(PendingSignups::class)->start('Trần Thị Bình', $email, null, 'mot cau khac 2026', null, null, '2026-12', false, $ip);
}

/** $email was mailed $codes codes today, the last one just now. */
function suMailed(string $email, int $codes): void
{
    $token = suElsewhere($email);
    foreach (range(1, $codes) as $n) {
        if ($n > 1) {
            test()->travel(61)->seconds();
        }
        expect(app(PendingSignups::class)->sendCode($token, '198.51.100.9'))->toBeNull();
    }
    if ($codes > 1) {
        test()->travel(61)->seconds();
    }
}

/** $email is locked by five wrong codes. */
function suLocked(string $email): void
{
    $token = suElsewhere($email);
    app(PendingSignups::class)->sendCode($token, '198.51.100.9');
    $wrong = suOther(suCode());
    foreach (range(1, 5) as $ignored) {
        app(PendingSignups::class)->verify($token, $wrong);
    }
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

    // the proved sign-up goes on to step 3, with no code form left
    expect(suPage()->getContent())->toContain(__('signup.page.website.title'))->not->toContain('name="code[]"');
});

it('answers an email that already has an account exactly as a new one, and says so only to whoever proves the code', function (): void {
    $taken = User::factory()->create(['email' => suEmail('an')])->email;
    $fresh = suEmail('an');
    app(SignInRules::class)->sharedPasswordMin(); // opening the form has filled the shared copy of the password's length

    $answers = [];
    foreach ([$fresh, $taken] as $email) {
        $GLOBALS['suSession'] = null;
        $GLOBALS['suIp'] = $email === $fresh ? '203.0.113.7' : '203.0.113.8';
        $response = null;
        $queries = countQueries(function () use (&$response, $email): void {
            $response = suStart($email);
        });
        $page = (string) suPage()->getContent();
        $headers = array_keys($response->headers->all());
        sort($headers);
        $answers[] = [
            $response->getStatusCode(),
            $response->headers->get('Location'),
            $queries,
            $headers,
            array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies()),
            preg_replace(['/name="_token" value="[^"]+"/', '/name="pending" value="[^"]+"/', '/an[^@<"]*•••@cokhitanphat\.vn/'], '', $page),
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

it('asks for a password as long as the platform says, and says that length on the form', function (?array $stored, int $min): void {
    app(PlatformSettings::class)->put('security', 'sign_in_rules', $stored ?? []);
    expect((string) suPage()->getContent())->toContain(__('signup.page.field.password_hint', ['min' => $min]));

    suStart(suEmail(), ['password' => str_repeat('à', $min - 1)])
        ->assertSessionHasErrors(['password' => __('signup.page.error.password', ['min' => $min])]);
    Notification::assertNothingSent();

    suStart(suEmail(), ['password' => str_repeat('à', $min)])->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
})->with(['as shipped' => [null, 10], 'fourteen' => [['password_min' => 14], 14]]);

it('refuses a password known from a leak, asked for only once the rest and the bot check passed', function (): void {
    $asked = 0;
    app()->instance(UncompromisedVerifier::class, new class($asked) implements UncompromisedVerifier
    {
        public function __construct(private int &$asked) {}

        /** @param  array<string, mixed>  $data */
        public function verify($data): bool
        {
            $this->asked++;

            return $data['value'] !== 'mat-khau-da-lo-ra';
        }
    });
    suStart(suEmail(), ['password' => 'mat-khau-da-lo-ra', 'terms' => null])->assertSessionHasErrors('terms');
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    Http::fake(['*' => Http::response(['success' => false])]);
    suStart(suEmail(), ['password' => 'mat-khau-da-lo-ra', 'cf-turnstile-response' => 'token'])->assertSessionHasErrors('bot');
    expect($asked)->toBe(0);

    config(['services.turnstile.site_key' => '', 'services.turnstile.secret_key' => '']);
    suStart(suEmail(), ['password' => 'mat-khau-da-lo-ra'])
        ->assertSessionHasErrors('password')
        ->assertSessionDoesntHaveErrors('terms');
    $html = (string) suPage()->getContent();
    expect($asked)->toBe(1)->and(suToken())->toBeNull()
        ->and($html)->toMatch('/<input id="su-password"[^>]*aria-invalid="true"/s')->toContain('Mật khẩu này đã từng bị rò rỉ ở nơi khác.')->not->toContain('mat-khau-da-lo-ra');
    Notification::assertNothingSent();

    suStart(suEmail(), ['password' => 'mat-khau-khac-2027'])->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
});

it('lets a sign-up through when the list of leaked passwords does not answer', function (): void {
    app()->instance(UncompromisedVerifier::class, new NotPwnedVerifier(Http::getFacadeRoot(), 5));
    $asked = [];
    Http::fake(function (Request $request) use (&$asked): never {
        $asked[] = parse_url($request->url(), PHP_URL_HOST);

        throw new ConnectionException('down');
    });

    suStart()->assertSessionHasNoErrors();
    expect($asked)->toBe(['api.pwnedpasswords.com']);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
});

it('shows and checks a changed password length at once', function (): void {
    $hint = fn (int $min): string => __('signup.page.field.password_hint', ['min' => $min]);
    expect((string) suPage()->getContent())->toContain($hint(10));

    $admin = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $admin->assignRole(Role::findOrCreate('super_admin', PermissionRegistry::GUARD)));
    app(PlatformAccess::class)->forgetMemo();
    app(SignInRules::class)->change($admin, ['password_min' => 14]);
    expect((string) suPage()->getContent())->toContain($hint(14));
    suStart(suEmail(), ['password' => str_repeat('a', 13)])
        ->assertSessionHasErrors(['password' => __('signup.page.error.password', ['min' => 14])]);
});

it('draws step 1 again when a field is sent as a list, keeping only what was typed as text', function (string $field): void {
    $response = suStart(suEmail(), [$field => ['x']]);

    if ($field === 'marketing') {
        // not a box ticked: the sign-up goes on without the opt-in, and a form that passed keeps nothing typed
        $response->assertSessionHasNoErrors();
        expect(app('session')->driver()->get('_old_input'))->toBeNull()
            ->and(app(PendingSignups::class)->find((string) suToken())?->marketingOptIn)->toBeFalse();
        suPage();

        return;
    }
    $response->assertRedirect('https://signup.test/dang-ky')->assertSessionHasErrors($field);
    $html = (string) suPage()->getContent();

    Notification::assertNothingSent();
    expect($html)->not->toContain('value="x"')
        ->and($html)->toContain($field === 'name' ? 'value="0901 234 567"' : 'value="Nguyễn Văn An"');
})->with(['name', 'email', 'phone', 'password', 'terms', 'marketing']);

it('keeps a proved code when a read after it fails, so «Xác minh» again finishes the sign-up', function (): void {
    Exceptions::fake();
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $token = (string) suToken();
    $before = $GLOBALS['suSession'];

    // no trial-claim key: every check of a trial throws
    config(['billing.trial_claim_keys.current.key' => '']);
    suVerify($code)->assertRedirect('https://signup.test/dang-ky')
        ->assertSessionHasErrors(['code' => __('signup.page.error.check_failed')]);

    Exceptions::assertReported(RuntimeException::class);
    $session = app('session')->driver();
    // the session id was renewed before the reads, and the old one destroyed: a proved code is
    // finished by any six digits, so it must not stay under an id someone else may hold
    $failed = $GLOBALS['suSession'];
    expect($session->get(SignupController::TOKEN))->toBe($token)
        ->and($session->has(SignupController::VERIFIED))->toBeFalse()
        ->and($failed)->not->toBe($before)
        ->and($session->getHandler()->read($before))->toBe('')
        ->and(app(PendingSignups::class)->proved($token)?->email)->toBe($email);
    $page = suPage();
    expect(suText($page))->toContain(__('signup.page.error.check_failed'))
        ->and($page->getContent())->toContain('name="code[]"')->toContain('value="'.$code[0].'"')
        ->and($page->getContent())->not->toContain('su-otp bad')->not->toContain('aria-invalid');

    // it fails again: the session is renewed again, and the proof goes with it
    suVerify($code)->assertSessionHasErrors(['code' => __('signup.page.error.check_failed')]);
    expect($GLOBALS['suSession'])->not->toBe($failed)
        ->and($session->getHandler()->read($failed))->toBe('');
    $failed = $GLOBALS['suSession'];

    // the key is back: the same press finishes it, with a new session id
    config(['billing.trial_claim_keys.current.key' => 'base64:'.base64_encode(str_repeat('s', 32))]);
    suVerify($code)->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token)
        ->and($GLOBALS['suSession'])->not->toBe($failed);
});

it('keeps a proved code when «Gửi lại mã» is pressed after a read failed: no code is mailed, and «Xác minh» still finishes it', function (): void {
    Exceptions::fake();
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $token = (string) suToken();

    config(['billing.trial_claim_keys.current.key' => '']);
    suVerify($code)->assertSessionHasErrors(['code' => __('signup.page.error.check_failed')]);
    $this->travel(61)->seconds();

    suSend('POST', '/dang-ky/gui-lai-ma', suKey())->assertRedirect('https://signup.test/dang-ky')
        ->assertSessionHasErrors(['code' => __('signup.page.error.check_failed')]);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
    $page = suPage();
    expect(suText($page))->toContain(__('signup.page.error.check_failed'))
        ->and($page->getContent())->not->toContain('su-otp bad')
        ->and(suToken())->toBe($token)
        ->and(app(PendingSignups::class)->proved($token)?->email)->toBe($email);

    config(['billing.trial_claim_keys.current.key' => 'base64:'.base64_encode(str_repeat('s', 32))]);
    suVerify($code)->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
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

    // «Đổi email» leads out of it: the lock is the old email's
    expect($page->getContent())->toContain('href="'.SU_CARD.'"');
    $email = suEmail('binh');
    suChange($email)->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    expect(suText(suPage()))->toContain(__('signup.page.verify.lead', ['email' => SignupController::mask($email)]));
    suVerify(suCode())->assertSessionHasNoErrors();
    expect(app('session')->driver()->has(SignupController::VERIFIED))->toBeTrue();
});

it('opens the «Đổi email» card in place of the code form, and going back leaves the sign-up and its code as they were', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $token = suToken();
    $page = (string) suPage()->getContent();
    expect($page)->toContain('id="su-change" href="'.SU_CARD.'"');

    $card = suCard();
    expect($card->getContent())->toContain('<h1 class="su-h">'.__('signup.page.change.title').'</h1>')
        ->toContain(e(__('signup.page.change.lead', ['email' => $email])))
        ->toContain('aria-current="step">2. '.__('signup.page.step.verify'))
        ->toContain('autofocus')
        // back to the control the card was opened from
        ->toContain('href="https://signup.test/dang-ky#su-change">'.__('signup.page.change.back').'</a>')
        ->toContain(__('signup.page.change.submit'))
        ->not->toContain('name="code[]"')
        ->and($card->headers->get('Cache-Control'))->toContain('no-store')
        ->and(suText($card))->toContain(__('signup.page.change.new'))->toContain(__('signup.page.change.hint'));

    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
    expect(suToken())->toBe($token);
    suVerify($code)->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
});

it('goes on with the new email and everything else as entered, the old code dead and the new one working', function (): void {
    suStart(suEmail());
    $oldCode = suCode();
    $old = (string) suToken();
    $email = suEmail('binh');

    suChange($email)->assertStatus(303)->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);
    Notification::assertSentOnDemand(SignupCodeNotification::class, fn ($mail, $channels, $to): bool => $to->routes['mail'] === $email);

    $signups = app(PendingSignups::class);
    $new = (string) suToken();
    expect($new)->not->toBe($old)
        ->and($signups->find($old))->toBeNull()
        ->and($signups->verify($old, $oldCode))->toBe(SignupRefusal::Unknown);
    $page = suPage();
    expect(suText($page))->toContain(__('signup.page.verify.lead', ['email' => SignupController::mask($email)]))
        ->and($page->getContent())->toContain('data-su-resend-in="60"');

    suVerify($oldCode === suCode() ? suOther($oldCode) : $oldCode)->assertSessionHasErrors('code');
    suVerify(suCode())->assertSessionHasNoErrors();
    $proved = $signups->find((string) app('session')->driver()->get(SignupController::VERIFIED));
    expect($proved?->email)->toBe($email)
        ->and($proved?->name)->toBe('Nguyễn Văn An')
        ->and($proved?->phone)->toBe('+84901234567')
        ->and($proved?->password())->toBe('mot cau de nho 2026')
        ->and($proved?->termsVersion)->toBe('2026-12')
        ->and($proved?->marketingOptIn)->toBeTrue();
});

it('answers a change to an email that already has an account exactly as to a new one, and never looks for the account', function (): void {
    $taken = User::factory()->create(['email' => suEmail('binh')])->email;

    $answers = [];
    foreach ([suEmail('binh'), $taken] as $i => $email) {
        $GLOBALS['suSession'] = null;
        $GLOBALS['suIp'] = '203.0.113.'.(20 + $i);
        suStart(suEmail());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = suChange($email);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $headers = array_keys($response->headers->all());
        sort($headers);
        $answers[] = [
            $response->getStatusCode(),
            $response->headers->get('Location'),
            $queries,
            $headers,
            preg_replace(['/name="_token" value="[^"]+"/', '/name="pending" value="[^"]+"/', '/bi[^@<"]*•••@cokhitanphat\.vn/'], '', (string) suPage()->getContent()),
        ];
    }
    expect($answers[0])->toBe($answers[1])
        ->and($answers[0][1])->toBe('https://signup.test/dang-ky')
        // at most the list of disposable domains, as at step 1
        ->and(count($answers[0][2]))->toBeLessThanOrEqual(1)
        ->and(implode(' ', $answers[0][2]))->not->toContain('users');
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 4);

    // only whoever proves that mailbox learns it, as after step 1
    suVerify(suCode());
    expect(suText(suPage()))->toContain(__('signup.page.error.email_taken', ['sign_in' => __('signup.page.sign_in'), 'reset' => __('signup.page.reset')]));
});

it('draws the card again when the new email is refused, with the old sign-up and its code still good', function (Closure $given, string $new, string $field, Closure $message): void {
    suStart(suEmail());
    $code = suCode();
    $token = suToken();
    $given($new);
    Notification::fake();

    suChange($new)->assertStatus(303)->assertRedirect(SU_CARD)->assertSessionHasErrors([$field => $message()]);
    Notification::assertNothingSent();
    expect(suToken())->toBe($token);
    $card = suCard();
    // the cursor is in the email field, which reads the refusal out, wherever it stands
    $id = ['email' => 'su-new-email-err', 'form' => 'su-change-err', 'bot' => 'su-bot-err'][$field];
    expect($card->getContent())->toContain('value="'.$new.'"')->toContain('role="alert"')
        ->toContain('id="'.$id.'"')->toContain('aria-describedby="'.$id.' su-new-email-hint"')
        ->and(suText($card))->toContain(str_replace(':support', __('signup.page.support_call'), $message()));

    suVerify($code)->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
})->with([
    'nothing typed' => [fn () => null, '', 'email', fn () => __('signup.page.error.email')],
    'not an email' => [fn () => null, 'binh@', 'email', fn () => __('signup.page.error.email')],
    'a disposable one' => [fn () => null, 'binh@mailinator.com', 'email', fn () => __('signup.page.error.disposable')],
    'mailed less than a minute ago' => [fn (string $to) => suMailed($to, 1), 'binh@cokhitanphat.vn', 'email', fn () => __('signup.page.error.change_wait')],
    'mailed its five codes today' => [fn (string $to) => suMailed($to, 5), 'binh@cokhitanphat.vn', 'email', fn () => __('signup.page.error.mail_cap', ['change' => __('signup.page.verify.change_email_inline')])],
    'locked by five wrong codes' => [fn (string $to) => suLocked($to), 'binh@cokhitanphat.vn', 'email', fn () => __('signup.page.error.change_locked', ['minutes' => 15])],
    'the network started its sign-ups of the hour' => [fn () => config(['signup.per_ip_per_hour' => 1]), 'binh@cokhitanphat.vn', 'form', fn () => __('signup.page.error.ip_limit')],
    'the network had its codes of the hour' => [fn () => config(['signup.mails_per_ip_per_hour' => 1]), 'binh@cokhitanphat.vn', 'form', fn () => __('signup.page.error.ip_limit')],
    'the bot check did not pass' => [function (): void {
        Http::fake();
        config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    }, 'binh@cokhitanphat.vn', 'bot', fn () => __('signup.page.error.bot')],
]);

it('takes a second press of «Gửi mã tới email mới» for the first: one code, step 2, no error', function (): void {
    suStart(suEmail());
    $key = SignupController::formKey((string) suToken());
    $old = suToken();
    $email = suEmail('binh');
    suChange($email)->assertSessionHasNoErrors();
    $new = suToken();

    suChange($email, [], $key)->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    expect(suToken())->toBe($new);

    // an answer that raced the first press wrote the old sign-up back into the session: it leads on
    suSessionPut(SignupController::TOKEN, $old);
    suChange($email, [], $key)->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    expect(suToken())->toBe($new);
    suSessionPut(SignupController::TOKEN, $old);
    expect(suText(suPage()))->toContain(__('signup.page.verify.lead', ['email' => SignupController::mask($email)]))
        ->and(suToken())->toBe($new);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);

    // a page left open that asks for another email changes nothing
    suChange(suEmail('chi'), [], $key)->assertRedirect('https://signup.test/dang-ky')->assertSessionHasErrors(['form' => __('signup.page.error.stale')]);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);

    suVerify(suCode())->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($new);
});

it('checks the new code, and mails another, for a session that still names the sign-up from before the change', function (): void {
    suStart(suEmail());
    $old = (string) suToken();
    suChange(suEmail('binh'))->assertSessionHasNoErrors();
    $new = (string) suToken();
    $key = SignupController::formKey($new);
    $this->travel(61)->seconds();

    // an answer that raced the change wrote the old sign-up back into the session
    suSessionPut(SignupController::TOKEN, $old);
    suSend('POST', '/dang-ky/gui-lai-ma', suKey($key))->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 3);
    expect(suToken())->toBe($new);

    suSessionPut(SignupController::TOKEN, $old);
    suVerify(suCode(), $key)->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($new);
});

it('keeps the sign-up when its email is changed while «Xác minh» or «Gửi lại mã» is running', function (string $path, string $when): void {
    suStart(suEmail());
    $old = (string) suToken();
    $data = ['code' => str_split(suCode())] + suKey();
    $email = suEmail('binh');
    $this->travel(61)->seconds();

    // another tab of this browser changes the email once this request has read which sign-up it is for
    $new = null;
    $change = function () use ($old, $email, &$new): void {
        $new ??= app(PendingSignups::class)->changeEmail($old, $email, $GLOBALS['suIp'], (string) $GLOBALS['suSession']);
    };
    if ($when === 'bot check') {
        config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
        Http::fake(function () use ($change) {
            $change();

            return Http::response(['success' => true, 'hostname' => 'signup.test']);
        });
    } else {
        $read = false;
        // the code read: the change comes between reading the right code and claiming the sign-up with it
        [$event, $key] = $when === 'code read' ? [CacheHit::class, 'signup:code:'] : [CacheMissed::class, 'signup:used:'];
        Event::listen($event, function (CacheHit|CacheMissed $event) use ($old, $key, $change, &$read): void {
            if (! $read && $event->key === $key.hash('sha256', $old)) {
                $read = true;
                $change();
            }
        });
    }

    suSend('POST', $path, $data + ['cf-turnstile-response' => 'token'])
        ->assertRedirect('https://signup.test/dang-ky')
        ->assertSessionHasErrors(['form' => __('signup.page.error.stale')]);
    expect($new)->toBeString()->not->toBe($old)
        ->and(suToken())->toBe($new)
        ->and(suText(suPage()))->toContain(__('signup.page.verify.lead', ['email' => SignupController::mask($email)]));
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);

    suVerify(suCode())->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($new);
})->with([
    'a code checked' => ['/dang-ky/xac-minh', 'sign-up read'],
    'a right code checked, once it was read' => ['/dang-ky/xac-minh', 'code read'],
    'a new code asked for' => ['/dang-ky/gui-lai-ma', 'sign-up read'],
    'a new code asked for, during its bot check' => ['/dang-ky/gui-lai-ma', 'bot check'],
]);

it('answers step 2 when the change it asks for was made while its bot check failed, and only then', function (bool $same): void {
    suStart(suEmail());
    $old = (string) suToken();
    $email = suEmail('binh');
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    Http::fake(function () use ($old, $email) {
        app(PendingSignups::class)->changeEmail($old, $email, $GLOBALS['suIp'], (string) $GLOBALS['suSession']);

        return Http::response(['success' => false]);
    });

    $response = suChange($same ? $email : suEmail('chi'), ['cf-turnstile-response' => 'token'])->assertStatus(303);
    if ($same) {
        $response->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    } else {
        $response->assertRedirect(SU_CARD)->assertSessionHasErrors(['bot' => __('signup.page.error.bot')]);
    }
    // the check failed: this request itself changed and mailed nothing
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);
    expect(app(PendingSignups::class)->find((string) suToken())?->email)->toBe($email);
})->with(['the same email' => [true], 'another email' => [false]]);

it('refuses the email the sign-up already has as a new one, before any limit or the bot check is spent on it', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $token = suToken();
    $this->travel(61)->seconds();
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    Http::fake();
    // more often than any limit allows, typed as people do
    foreach (range(1, PendingSignups::EMAIL_CHANGES + 1) as $ignored) {
        suChange(' '.mb_strtoupper($email).' ', ['cf-turnstile-response' => 'token'])->assertStatus(303)->assertRedirect(SU_CARD)
            ->assertSessionHasErrors(['email' => __('signup.page.error.change_same')]);
    }
    Http::assertNothingSent();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
    expect(suToken())->toBe($token)
        ->and(suText(suCard()))->toContain(__('signup.page.error.change_same'));

    // the five changes, the minute's wait and the network's counts are all still there
    config(['services.turnstile.site_key' => '', 'services.turnstile.secret_key' => '', 'signup.per_ip_per_hour' => 2, 'signup.mails_per_ip_per_hour' => 2]);
    expect(app(PendingSignups::class)->resendIn((string) $token))->toBe(0);
    suVerify($code)->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);

    $GLOBALS['suSession'] = null;
    suStart(suEmail('chi'))->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);
});

it('goes on with the sign-up as it was when the code for the new email cannot be mailed, even for a request that came meanwhile', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $token = (string) suToken();

    // a second request of this browser reads the session's sign-up while the code is being queued
    $during = null;
    Notification::shouldReceive('send')->once()->andReturnUsing(function () use ($token, &$during): never {
        $during = app(PendingSignups::class)->latest($token, (string) $GLOBALS['suSession']);
        throw new RuntimeException('no outbox');
    });
    suChange(suEmail('binh'))->assertStatus(500);
    expect($during)->toBeString()->not->toBe($token);

    suSessionPut(SignupController::TOKEN, $during);
    expect(suText(suPage()))->toContain(__('signup.page.verify.lead', ['email' => SignupController::mask($email)]))
        ->and(suToken())->toBe($token);
    suVerify($code)->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
});

it('never says a code was sent to an email whose limits let none go out', function (Closure $given, Closure $why): void {
    $email = suEmail();
    $given($email);
    Notification::fake();
    suStart($email)->assertSessionHasNoErrors();
    Notification::assertNothingSent();

    $masked = ['email' => SignupController::mask($email)];
    expect(suText(suPage()))->toContain($why())
        ->not->toContain(__('signup.page.verify.lead', $masked))
        ->not->toContain(__('signup.page.verify.lead_unsent', $masked));
})->with([
    'mailed its five codes today' => [fn (string $to) => suMailed($to, 5), fn () => __('signup.page.error.mail_cap', ['change' => __('signup.page.verify.change_email_inline')])],
    'locked by five wrong codes' => [fn (string $to) => suLocked($to), fn () => __('signup.page.verify.locked', ['minutes' => 15, 'change' => __('signup.page.verify.change_email_inline')])],
]);

it('says no code was sent yet, naming no wait, once nothing keeps one from being sent', function (Closure $given, int $seconds): void {
    $email = suEmail();
    $given($email);
    suStart($email);
    $this->travel($seconds)->seconds();

    $masked = ['email' => SignupController::mask($email)];
    $page = suPage();
    expect(suText($page))->toContain(__('signup.page.verify.lead_unsent_ready', $masked))
        ->toContain(__('signup.page.verify.resend'))
        ->not->toContain(__('signup.page.verify.lead_unsent', $masked))
        ->and($page->getContent())->not->toContain('data-su-resend-in');

    suSend('POST', '/dang-ky/gui-lai-ma', suKey())->assertSessionHasNoErrors();
    expect(suText(suPage()))->toContain(__('signup.page.verify.lead', $masked));
})->with([
    'the lock it was started under is over' => [fn (string $to) => suLocked($to), 16 * 60],
    'the minute after another browser\'s code is over' => [fn (string $to) => suMailed($to, 1), 61],
]);

it('never shows the card, with the email in full, for a sign-up already proved', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $old = (string) $GLOBALS['suSession'];
    $handler = app('session')->driver()->getHandler();
    $before = $handler->read($old);
    suVerify($code)->assertSessionHasNoErrors();

    // the copy of the session from before the renewal, which still names the sign-up
    $handler->write($old, $before);
    $GLOBALS['suSession'] = $old;
    expect(suCard()->getContent())->not->toContain($email)->not->toContain('name="email"');
});

it('says when the five codes of the day are sent: no resend, the last code still good, and a way to another email', function (): void {
    config(['signup.per_ip_per_hour' => 100, 'signup.mails_per_ip_per_hour' => 100]);
    suStart(suEmail());
    foreach (range(1, 4) as $n) {
        $this->travel(61)->seconds();
        expect(suPage()->getContent())->toContain(route('signup.resend'));
        suSend('POST', '/dang-ky/gui-lai-ma', suKey())->assertSessionHasNoErrors();
    }
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 5);

    $full = __('signup.page.error.mail_cap', ['change' => __('signup.page.verify.change_email_inline')]);
    $page = suPage();
    expect(suText($page))->toContain($full)
        ->toContain(__('signup.page.verify.hint_last'))
        ->not->toContain(__('signup.page.verify.hint'))
        ->and($page->getContent())->not->toContain(route('signup.resend'))
        ->not->toContain('data-su-resend')
        ->and(substr_count((string) $page->getContent(), 'href="'.SU_CARD.'"'))->toBe(2);

    // a page drawn before that still has the button: the same words, said once, and no code
    $this->travel(61)->seconds();
    suSend('POST', '/dang-ky/gui-lai-ma', suKey())->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 5);
    expect(substr_count(suText(suPage()), $full))->toBe(1);

    // the code runs out: the page neither says it still works nor names a button that is not there
    $code = suCode();
    $this->travel(11)->minutes();
    suVerify($code)->assertSessionHasErrors(['code' => __('signup.page.error.code_unusable_last')]);
    expect(suText(suPage()))->toContain($full)->not->toContain(__('signup.page.verify.hint_last'));
});

it('takes the last code of the day', function (): void {
    $email = suEmail();
    suMailed($email, 4);
    $this->travel(61)->seconds();
    suStart($email)->assertSessionHasNoErrors();
    expect(suText(suPage()))->toContain(__('signup.page.verify.hint_last'));

    suVerify(suCode())->assertSessionHasNoErrors();
    expect(app('session')->driver()->has(SignupController::VERIFIED))->toBeTrue();
});

it('links «gọi hỗ trợ» to the support phone where a refusal names it, and keeps the words when none is set', function (?string $phone, string $words): void {
    Http::fake();
    config([
        'signup.support_phone' => $phone,
        'signup.per_ip_per_hour' => 1,
        'services.turnstile.site_key' => 'site-key',
        'services.turnstile.secret_key' => 'secret',
    ]);
    suStart(suEmail());
    $words = str_replace('%', __('signup.page.support_call'), $words);
    expect(suPage()->getContent())->toContain(str_replace(':support', $words, e(__('signup.page.error.bot'))))
        ->toContain('autofocus aria-describedby="su-bot-err"');

    suElsewhere(suEmail(), $GLOBALS['suIp']);
    suStart(suEmail());
    expect(suPage()->getContent())->toContain(str_replace(':support', $words, e(__('signup.page.error.ip_limit'))));
})->with([
    'a phone' => ['1900 6868', '<a class="su-lk" href="tel:19006868">%</a>'],
    'none' => [null, '%'],
    'no digits' => ['gọi tổng đài', '%'],
]);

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
    suStart(suEmail(), ['cf-turnstile-response' => $token])->assertSessionHasErrors(['bot' => __('signup.page.error.bot')]);
    Notification::assertNothingSent();
    expect(suToken())->toBeNull();

    // a sign-up already waiting: «Gửi lại mã» is checked too
    config(['services.turnstile.site_key' => '', 'services.turnstile.secret_key' => '']);
    suStart(suEmail());
    $this->travel(61)->seconds();
    config(['services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    suSend('POST', '/dang-ky/gui-lai-ma', ['cf-turnstile-response' => $token] + suKey())->assertSessionHasErrors(['form' => __('signup.page.error.bot_resend')]);

    // and so is «Gửi mã tới email mới»: the sign-up stays as it was
    $before = suToken();
    expect(suCard()->getContent())->toContain('class="cf-turnstile su-ts" data-sitekey="site-key"');
    suChange(suEmail('binh'), ['cf-turnstile-response' => $token])->assertRedirect(SU_CARD)->assertSessionHasErrors(['bot' => __('signup.page.error.bot')]);
    expect(suToken())->toBe($before);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
})->with([
    'rejected' => [fn () => Http::fake(['*' => Http::response(['success' => false])]), 'token'],
    'Cloudflare unreachable' => [fn () => Http::fake(fn () => throw new ConnectionException('down')), 'token'],
    'Cloudflare down (5xx)' => [fn () => Http::fake(['*' => Http::response(['success' => true], 503)]), 'token'],
    'no token at all' => [fn () => Http::fake(['*' => Http::response(['success' => true, 'hostname' => 'signup.test'])]), null],
    'solved on another host (a website form sharing the key)' => [fn () => Http::fake(['*' => Http::response(['success' => true, 'hostname' => 'shop.example.vn'])]), 'token'],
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
    suSend('POST', '/dang-ky/gui-lai-ma', suKey())->assertSessionHasNoErrors();
    expect(suPage()->getContent())->toContain(__('signup.page.verify.sent'));

    $this->travel(61)->seconds();
    suSend('POST', '/dang-ky/gui-lai-ma', suKey())->assertSessionHasErrors(['form' => __('signup.page.error.ip_limit')]);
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
    ['GET', '/dang-ky'], ['POST', '/dang-ky'], ['POST', '/dang-ky/xac-minh'], ['POST', '/dang-ky/gui-lai-ma'], ['POST', '/dang-ky/doi-email'], ['POST', '/dang-ky/lam-lai'],
    ['POST', '/dang-ky/website'], ['POST', '/dang-ky/thu-lai'], ['POST', '/dang-ky/vao-quan-tri'], ['POST', '/dang-ky/dang-xuat'], ['GET', '/dang-ky/tien-do'], ['GET', '/dang-ky/kiem-dia-chi?slug=tanphat'],
]);

it('serves the sign-up routes on the sign-up host only', function (): void {
    foreach (['signup.start', 'signup.store', 'signup.verify', 'signup.resend', 'signup.change-email', 'signup.restart', 'signup.website', 'signup.retry', 'signup.handoff', 'signup.leave', 'signup.progress', 'signup.address'] as $name) {
        expect(app('router')->getRoutes()->getByName($name)?->getDomain())->toBe('signup.test');
    }
    $status = $this->post('https://'.config('tenancy.platform_host').'/dang-ky', ['email' => 'an@example.vn'])->getStatusCode();
    expect($status)->toBeIn([404, 405]);
    Notification::assertNothingSent();
});

it('sends the strict storefront content policy and only __Host- cookies on every sign-up response', function (): void {
    // a form post sets the session cookies only when it gives the session a new id (the proved code):
    // otherwise the browser already holds that id
    $sets = fn (bool $cookies, TestResponse $response): array => [$cookies, $response];
    $responses = [
        'step 1' => $sets(true, suPage()),
        'step 1 sent' => $sets(false, suStart(suEmail())),
        'step 2' => $sets(true, suPage()),
        'a wrong code' => $sets(false, suVerify(suOther(suCode()))),
        'the proved code' => $sets(true, suVerify(suCode())),
        'the proved page' => $sets(true, suPage()),
    ];

    foreach ($responses as $label => [$cookies, $response]) {
        $names = array_map(fn ($cookie) => $cookie->getName(), $response->headers->getCookies());
        expect($response->headers->get('Content-Security-Policy'))->toBe(StorefrontCsp::header(), $label)
            ->and($response->headers->get('Content-Security-Policy'))->not->toContain('unsafe-eval')
            ->and(array_filter($names, fn (string $name): bool => ! str_starts_with($name, '__Host-')))->toBe([], $label)
            ->and(in_array(SignupHost::SESSION_COOKIE, $names, true))->toBe($cookies, $label)
            ->and(in_array(SignupHost::XSRF_COOKIE, $names, true))->toBe($cookies, $label);
    }
});

// ── «Đăng ký lại từ đầu» ──

it('offers to start over wherever a code is waited for, and nowhere else', function (Closure $given, bool $offered): void {
    $page = $given();
    expect(str_contains(suText($page), __('signup.page.restart.why').' '.__('signup.page.restart.go')))->toBe($offered)
        ->and(substr_count((string) $page->getContent(), 'action="'.route('signup.restart').'"'))->toBe($offered ? 1 : 0);
})->with([
    'step 1' => [fn () => suPage(), false],
    'waiting for the code' => [function () {
        suStart(suEmail());

        return suPage();
    }, true],
    'a wrong code' => [function () {
        suStart(suEmail());
        suVerify(suOther(suCode()));

        return suPage();
    }, true],
    'five wrong codes' => [function () {
        suStart(suEmail());
        $wrong = suOther(suCode());
        foreach (range(1, 5) as $ignored) {
            suVerify($wrong);
        }

        return suPage();
    }, true],
    'the codes of the day sent' => [function () {
        $email = suEmail();
        suMailed($email, 5);
        suStart($email);

        return suPage();
    }, true],
    'the «Đổi email» card' => [function () {
        suStart(suEmail());

        return suCard();
    }, true],
    'the card refused' => [function () {
        suStart(suEmail());
        suChange('khong-phai-email');

        return suCard();
    }, true],
    'the trial was used' => [function () {
        $email = suEmail();
        DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, $email, null, true));
        suStart($email);
        suVerify(suCode());

        return suPage();
    }, false],
    'step 3' => [function () {
        suStart(suEmail());
        suVerify(suCode());

        return suPage();
    }, false],
]);

it('drops the sign-up and its code when starting over, opens step 1 empty and keeps every count, pressed twice too', function (): void {
    $email = suEmail();
    suStart($email);
    suVerify(suOther(suCode()));
    $code = suCode();
    $token = (string) suToken();
    $key = suKey();
    $network = app(PendingSignups::class)->network($GLOBALS['suIp']);
    $counts = fn (): array => array_map(fn (string $name): mixed => SignupStore::limiter()->attempts($name.$network), ['signup:ip:', 'signup:ip-mail:']);
    $before = $counts();

    foreach (['the first press', 'the second'] as $press) {
        suSend('POST', '/dang-ky/lam-lai', $key)->assertStatus(303)->assertRedirect('https://signup.test/dang-ky')
            ->assertSessionHasNoErrors()->assertSessionMissing('_old_input');
        $page = suPage();
        $html = (string) $page->getContent();
        expect(suText($page))->toContain(__('signup.page.account.lead'), __('signup.page.field.password'))
            ->not->toContain(__('signup.page.error.gone'))
            ->and($html)->not->toContain($email)->not->toContain('Nguyễn Văn An')->not->toContain(' checked')
            ->and(preg_match('/id="su-phone"[^>]*value=""/s', $html))->toBe(1, $press)
            ->and(suToken())->toBeNull();
    }
    expect(app(PendingSignups::class)->find($token))->toBeNull()
        ->and(app(PendingSignups::class)->verify($token, $code))->toBe(SignupRefusal::Unknown)
        ->and($counts())->toBe($before);
    suVerify($code, $key[SignupController::FORM_KEY])->assertSessionHasErrors(['form' => __('signup.page.error.gone')]);

    // the same email within the minute: no code goes out, and the old one is not brought back
    suStart($email)->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
    expect(suText(suPage()))->toContain(__('signup.page.verify.lead_unsent', ['email' => SignupController::mask($email)]))
        ->and(app(PendingSignups::class)->triesLeft((string) suToken()))->toBe(4);
    suVerify($code)->assertSessionHasErrors(['code' => __('signup.page.error.code_unusable')]);
});

it('keeps an email locked and out of codes after starting over', function (Closure $given, Closure $why): void {
    $email = suEmail();
    suStart(suEmail('binh'));
    $given($email);
    suSend('POST', '/dang-ky/lam-lai', suKey());
    suStart($email);
    expect(suText(suPage()))->toContain($why());
})->with([
    'locked' => [fn (string $email) => suLocked($email), fn () => __('signup.page.verify.locked', ['minutes' => 15, 'change' => __('signup.page.verify.change_email_inline')])],
    'five codes sent' => [fn (string $email) => suMailed($email, 5), fn () => __('signup.page.error.mail_cap', ['change' => __('signup.page.verify.change_email_inline')])],
]);

it('leaves another browser\'s sign-up alone when this one starts over, the same email included', function (): void {
    $email = suEmail();
    suStart($email);
    $theirs = (string) suToken();
    $code = suCode();
    $browser = $GLOBALS['suSession'];

    $GLOBALS['suSession'] = null;
    suStart($email);
    suPage();
    expect(suToken())->not->toBe($theirs);
    // naming the other browser's sign-up drops nothing at all
    suSend('POST', '/dang-ky/lam-lai', suKey(SignupController::formKey($theirs)))->assertSessionHasErrors(['form' => __('signup.page.error.stale')]);
    expect(suToken())->toBeString();
    suSend('POST', '/dang-ky/lam-lai', suKey())->assertSessionHasNoErrors();
    expect(suToken())->toBeNull();
    // nor from a browser with no sign-up
    suSend('POST', '/dang-ky/lam-lai', suKey(SignupController::formKey($theirs)))->assertSessionHasNoErrors();

    $GLOBALS['suSession'] = $browser;
    expect(app(PendingSignups::class)->find($theirs))->not->toBeNull()
        ->and(suText(suPage()))->toContain(__('signup.page.verify.code'));
    suVerify($code)->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($theirs);
});

it('starts over from a page drawn before the email changed only once it is drawn again', function (): void {
    suStart(suEmail());
    $stale = SignupController::formKey((string) suToken());
    suChange(suEmail('binh'));
    $newer = (string) suToken();

    suSend('POST', '/dang-ky/lam-lai', suKey($stale))->assertSessionHasErrors(['form' => __('signup.page.error.stale')]);
    expect(suToken())->toBe($newer);
    suSend('POST', '/dang-ky/lam-lai', suKey())->assertSessionHasNoErrors();
    expect(app(PendingSignups::class)->find($newer))->toBeNull()->and(suToken())->toBeNull();
});

it('drops a proved sign-up on starting over only for the session that holds its proof, and not from step 3', function (): void {
    Exceptions::fake();
    suStart(suEmail());
    $code = suCode();
    $token = (string) suToken();
    $key = SignupController::formKey($token);
    $old = (string) $GLOBALS['suSession'];
    $handler = app('session')->driver()->getHandler();
    $before = $handler->read($old);
    $keys = config('billing.trial_claim_keys.current.key');
    config(['billing.trial_claim_keys.current.key' => '']);
    suVerify($code, $key)->assertSessionHasErrors(['code' => __('signup.page.error.check_failed')]);
    $new = (string) $GLOBALS['suSession'];

    // the copy of the session from before the renewal lets go of it, no more
    $handler->write($old, $before);
    $GLOBALS['suSession'] = $old;
    suSend('POST', '/dang-ky/lam-lai', suKey($key));
    expect(suToken())->toBeNull()->and(app(PendingSignups::class)->proved($token))->not->toBeNull();

    // step 3 goes on when a page of step 2 left open is pressed
    config(['billing.trial_claim_keys.current.key' => $keys]);
    $GLOBALS['suSession'] = $new;
    suVerify($code, $key)->assertSessionHasNoErrors();
    suSend('POST', '/dang-ky/lam-lai', suKey($key))->assertSessionHasNoErrors();
    expect(suPage()->getContent())->toContain(__('signup.page.website.title'));

    // the holder, its reads failed
    $GLOBALS['suSession'] = null;
    suStart(suEmail('binh'));
    $token = (string) suToken();
    config(['billing.trial_claim_keys.current.key' => '']);
    suVerify(suCode())->assertSessionHasErrors(['code' => __('signup.page.error.check_failed')]);
    suSend('POST', '/dang-ky/lam-lai', suKey())->assertSessionHasNoErrors();
    expect(app(PendingSignups::class)->find($token))->toBeNull()->and(suToken())->toBeNull();
});

it('starts nothing over without the session\'s CSRF token, nor by an address', function (): void {
    suStart(suEmail());
    $token = (string) suToken();
    expect(suSend('GET', '/dang-ky/lam-lai')->getStatusCode())->toBeIn([404, 405]);
    // the test runner skips the CSRF check; this binding puts it back for this test
    app()->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
    {
        protected function runningUnitTests(): bool
        {
            return false;
        }
    });
    suSend('POST', '/dang-ky/lam-lai', suKey(SignupController::formKey($token)))->assertStatus(419);
    expect(app(PendingSignups::class)->find($token))->not->toBeNull();
});

it('reads no table on the pages and keeps each form post within its query budget', function (): void {
    warmPlatformBrand(); // in production a request of the last minute has filled the shared copy of the platform's name
    // a form nobody opened for a minute fills the copy of the password's length: one read, then none
    Cache::forget('security:password-min');
    expect(countQueries(fn () => app(SignInRules::class)->sharedPasswordMin()))->toBe(1)
        ->and(countQueries(fn () => app(SignInRules::class)->sharedPasswordMin()))->toBe(0);
    // whether Google may be offered is asked once a minute, for every visitor
    expect(countQueries(fn () => suPage()))->toBeLessThanOrEqual(1)
        ->and(countQueries(fn () => suPage()))->toBe(0);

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

it('keeps the mailed code working when «Tiếp tục» is pressed again, or the form sent again after Back, within the minute', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $first = suToken();

    // Back, a changed name, and the form sent again: no second mail, and the first sign-up goes on
    suStart($email, ['name' => 'Trần Thị Bình'])->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
    expect(suToken())->toBe($first);

    $page = suPage();
    expect(suText($page))->toContain(__('signup.page.verify.lead', ['email' => SignupController::mask($email)]))
        ->toContain(__('signup.page.verify.kept', ['change' => __('signup.page.verify.change_email')]));

    suVerify($code)->assertSessionHasNoErrors();
    $proved = app(PendingSignups::class)->find((string) app('session')->driver()->get(SignupController::VERIFIED));
    expect($proved?->email)->toBe($email)->and($proved?->name)->toBe('Nguyễn Văn An');
});

it('keeps the mailed code working when two presses of «Tiếp tục» came back in the other order', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $first = suToken();

    // the second press mailed nothing, and its answer was written to the session last
    $second = app(PendingSignups::class)->start('Nguyễn Văn An', $email, '0901234567', 'mot cau de nho 2026', null, null, '2026-12', false, '203.0.113.7', (string) $GLOBALS['suSession']);
    suSessionPut(SignupController::TOKEN, $second);

    $page = suPage();
    expect(suToken())->toBe($first)
        ->and(app(PendingSignups::class)->find((string) $second))->toBeNull()
        ->and(suText($page))->toContain(__('signup.page.verify.lead', ['email' => SignupController::mask($email)]));

    suVerify($code)->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($first);
});

it('never hands one browser the sign-up another started for the same email: it says no code went out yet', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();

    // another browser, the same email, within the minute
    $GLOBALS['suSession'] = null;
    suStart($email)->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);

    expect(suText(suPage()))->toContain(__('signup.page.verify.lead_unsent', ['email' => SignupController::mask($email)]))
        ->not->toContain(__('signup.page.verify.kept', ['change' => __('signup.page.verify.change_email')]));
    suVerify($code)->assertSessionHasErrors(['code' => __('signup.page.error.code_unusable')]);

    // once the minute is up, «Gửi lại mã» mails this browser its own code
    $this->travel(61)->seconds();
    suSend('POST', '/dang-ky/gui-lai-ma', suKey())->assertSessionHasNoErrors();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);
    expect(suText(suPage()))->toContain(__('signup.page.verify.lead', ['email' => SignupController::mask($email)]))
        ->toContain(__('signup.page.verify.sent'));
    suVerify(suCode())->assertSessionHasNoErrors();
    expect(app('session')->driver()->has(SignupController::VERIFIED))->toBeTrue();
});

it('lets a tab left open on an older sign-up neither check, resend nor drop the newer one', function (): void {
    suStart(suEmail('an'));
    $stale = SignupController::formKey((string) suToken());
    $staleCode = suCode();

    // a second tab of the same browser starts with another email
    suStart(suEmail('binh'));
    $newer = (string) suToken();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);

    suVerify($staleCode, $stale)->assertSessionHasErrors(['form' => __('signup.page.error.stale')]);
    $this->travel(61)->seconds();
    suSend('POST', '/dang-ky/gui-lai-ma', suKey($stale))->assertSessionHasErrors(['form' => __('signup.page.error.stale')]);
    suSend('POST', '/dang-ky/doi-email', suKey($stale))->assertSessionHasErrors(['form' => __('signup.page.error.stale')]);

    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 2);
    expect(suToken())->toBe($newer)
        ->and(app(PendingSignups::class)->triesLeft($newer))->toBe(5);

    suVerify(suCode())->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($newer);
});

it('keeps a proved sign-up when step 2 is sent again in the proved session, and lets a second press that raced the first finish nothing', function (): void {
    suStart(suEmail());
    $code = suCode();
    $token = (string) suToken();
    $key = SignupController::formKey($token);
    $old = (string) $GLOBALS['suSession'];
    $handler = app('session')->driver()->getHandler();
    $before = $handler->read($old);

    suVerify($code)->assertSessionHasNoErrors();
    expect($handler->read($old))->toBe('');

    // Back and «Xác minh» again in the proved session
    suVerify($code, $key)->assertRedirect('https://signup.test/dang-ky')->assertSessionHasNoErrors();
    suSend('POST', '/dang-ky/gui-lai-ma', suKey($key))->assertSessionHasNoErrors();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);

    // the second of two presses at once, read from the session before the first renewed it: it cannot be
    // told from a copy someone else holds, so it finishes nothing and sets no cookie. The renewed session
    // still holds the proved sign-up (checked below with its id). A real browser usually ends on the
    // second answer, with the old id, and starts again at step 1; the once-guard on the form
    // (resources/js/signup.js) is what keeps a second press from being sent.
    $new = (string) $GLOBALS['suSession'];
    $handler->write($old, $before);
    $GLOBALS['suSession'] = $old;
    $second = suVerify($code, $key)->assertStatus(303);
    expect($second->headers->getCookies())->toBe([])
        ->and(app('session')->driver()->has(SignupController::VERIFIED))->toBeFalse();
    $GLOBALS['suSession'] = $new;
    suPage();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
});

it('hands a proved code to the session it renewed only: a copy of the session from before, written back by a request that raced the renewal, finishes nothing', function (): void {
    // no session lock on the route: a lock taken before the CSRF check and the per-network limit lets
    // a few posts with one made-up session id hold the shared workers
    expect(Route::getRoutes()->getByName('signup.verify')?->locksFor())->toBeNull();

    suStart(suEmail());
    $code = suCode();
    $token = (string) suToken();
    $key = SignupController::formKey($token);
    $old = (string) $GLOBALS['suSession'];
    $handler = app('session')->driver()->getHandler();
    $before = $handler->read($old);

    suVerify($code, $key)->assertSessionHasNoErrors();
    $new = (string) $GLOBALS['suSession'];
    expect($handler->read($old))->toBe('');

    // any request sent with the old id (a page, another post) that read it before the renewal and saved
    // it after brings the old session back, sign-up and all; a code proved is no longer checked, so any
    // six digits reach the proof, which is the renewed session's alone
    $handler->write($old, $before);
    $GLOBALS['suSession'] = $old;
    $copy = suVerify('000000', $key);
    $copy->assertStatus(303)->assertRedirect('https://signup.test/dang-ky');
    $session = app('session')->driver();
    expect($copy->headers->getCookies())->toBe([])
        ->and($session->getId())->toBe($old)
        ->and($session->has(SignupController::TOKEN))->toBeFalse()
        ->and($session->has(SignupController::VERIFIED))->toBeFalse();

    // the renewed session still holds the proved sign-up: step 3
    $GLOBALS['suSession'] = $new;
    expect(suPage()->getContent())->toContain(__('signup.page.website.title'))
        ->and(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
});

it('lets a copy of the session from before the renewal neither drop a proved sign-up with «Đổi email» nor read its details back', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $token = (string) suToken();
    $key = SignupController::formKey($token);
    $old = (string) $GLOBALS['suSession'];
    $handler = app('session')->driver()->getHandler();
    $before = $handler->read($old);

    suVerify($code, $key)->assertSessionHasNoErrors();
    $new = (string) $GLOBALS['suSession'];

    // the copy written back by a request that raced the renewal still names the sign-up and its form key
    $handler->write($old, $before);
    $GLOBALS['suSession'] = $old;
    $copy = suSend('POST', '/dang-ky/doi-email', suKey($key));
    $copy->assertStatus(303)->assertRedirect('https://signup.test/dang-ky')
        ->assertSessionHasErrors(['form' => __('signup.page.error.gone')])
        ->assertSessionMissing('_old_input');
    $session = app('session')->driver();
    expect($copy->headers->getCookies())->toBe([])
        ->and($session->has(SignupController::TOKEN))->toBeFalse()
        ->and(app(PendingSignups::class)->find($token))->not->toBeNull();

    // the renewed session still holds the proved sign-up: step 3
    $GLOBALS['suSession'] = $new;
    expect(suPage()->getContent())->toContain(__('signup.page.website.title'))
        ->and(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
});

it('lets a copy of the session from before the renewal not drop a proved sign-up by starting another for the same email', function (): void {
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $token = (string) suToken();
    $old = (string) $GLOBALS['suSession'];
    $handler = app('session')->driver()->getHandler();
    $before = $handler->read($old);

    suVerify($code)->assertSessionHasNoErrors();
    $new = (string) $GLOBALS['suSession'];

    // the copy, written back under the old id, starts a second sign-up for the same email once the
    // minute between codes has passed: that one holds the person's newest code, started from this id
    $handler->write($old, $before);
    $GLOBALS['suSession'] = $old;
    $this->travel(61)->seconds();
    suStart($email)->assertSessionHasNoErrors();
    expect(suToken())->not->toBe($token);

    // the copy that names the proved sign-up is put back, and step 2 opened with it: the proved
    // sign-up is not swapped for the newer one, so it is not dropped
    $handler->write($old, $before);
    suPage();
    expect(app(PendingSignups::class)->proved($token))->not->toBeNull();

    // the renewed session still holds the proved sign-up: step 3
    $GLOBALS['suSession'] = $new;
    expect(suPage()->getContent())->toContain(__('signup.page.website.title'))
        ->and(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
});

it('lets the session holding a proved code whose reads failed press «Đổi email»: the sign-up is dropped and step 1 is filled in again', function (): void {
    Exceptions::fake();
    $email = suEmail();
    suStart($email);
    $code = suCode();
    $token = (string) suToken();

    config(['billing.trial_claim_keys.current.key' => '']);
    suVerify($code)->assertSessionHasErrors(['code' => __('signup.page.error.check_failed')]);
    expect(app(PendingSignups::class)->proved($token))->not->toBeNull();

    suSend('POST', '/dang-ky/doi-email', suKey())
        ->assertStatus(303)->assertRedirect('https://signup.test/dang-ky')
        ->assertSessionHasNoErrors()
        ->assertSessionHasInput('email', $email)
        ->assertSessionHasInput('name', 'Nguyễn Văn An');
    expect(app(PendingSignups::class)->find($token))->toBeNull()
        ->and(app('session')->driver()->has(SignupController::TOKEN))->toBeFalse();

    $page = suPage();
    expect($page->getContent())->toContain('value="'.$email.'"')
        ->and(suText($page))->not->toContain(__('signup.page.error.check_failed'));
});

it('never lets a browser or a cache keep steps 1 to 3, which show the email typed or its masked form', function (): void {
    expect(suPage()->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    $email = suEmail();
    suStart($email);
    $verify = suPage();
    expect(suText($verify))->toContain(SignupController::mask($email))
        ->and($verify->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    suVerify(suCode())->assertSessionHasNoErrors();
    $website = suPage();
    expect($website->getContent())->toContain(__('signup.page.website.title'))
        ->and($website->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('keeps the browser on its proved session when a second press of «Xác minh» arrives after the first one renewed it', function (): void {
    suStart(suEmail());
    $code = suCode();
    $token = (string) suToken();
    $key = SignupController::formKey($token);
    $old = (string) $GLOBALS['suSession'];

    // the first press proves the code and moves the browser to a new session id; the old one is gone
    suVerify($code, $key)->assertSessionHasNoErrors();
    $new = (string) $GLOBALS['suSession'];
    expect($new)->not->toBe($old)
        ->and(app('session')->driver()->getHandler()->read($old))->toBe('');

    // the second press was sent with the old id: a redirect to the page that sets no cookie, so the
    // browser keeps the one the first answer gave it (a cookie set here would replace it)
    $GLOBALS['suSession'] = $old;
    $late = suVerify($code, $key);
    $names = array_map(fn ($cookie) => $cookie->getName(), $late->headers->getCookies());
    $late->assertStatus(303)->assertRedirect('https://signup.test/dang-ky');
    expect($names)->toBe([]);
    $GLOBALS['suSession'] = $late->getCookie(SignupHost::SESSION_COOKIE)?->getValue() ?? $new;

    // the page, read with the cookie the browser kept: the proved sign-up (step 3), no message
    $page = suPage();
    expect($page->getContent())->toContain(__('signup.page.website.title'))->not->toContain('name="code[]"')
        ->and(suText($page))->not->toContain(__('signup.page.error.gone'))
        ->and(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);

    // the same for «Gửi lại mã» and «Đổi email» sent late with the old id
    foreach (['/dang-ky/gui-lai-ma', '/dang-ky/doi-email'] as $path) {
        $GLOBALS['suSession'] = $old;
        $late = suSend('POST', $path, suKey($key));
        expect($late->getStatusCode())->toBe(303, $path)
            ->and($late->headers->getCookies())->toBe([], $path);
        $GLOBALS['suSession'] = $late->getCookie(SignupHost::SESSION_COOKIE)?->getValue() ?? $new;
    }
    suPage();
    expect(app('session')->driver()->get(SignupController::VERIFIED))->toBe($token);
});

it('sends a step-2 post whose session holds no sign-up to step 1, saying so, with a new session only for a browser that had none', function (): void {
    // a browser whose session the server no longer has: its cookie is left as it is, and the page says
    // the sign-up ended
    $GLOBALS['suSession'] = Str::random(40);
    $gone = suVerify('123456', str_repeat('0', 20));
    $gone->assertStatus(303)->assertRedirect('https://signup.test/dang-ky');
    expect($gone->headers->getCookies())->toBe([]);
    $page = suPage();
    expect($page->getContent())->toContain(__('signup.page.account.title'))
        ->and(suText($page))->toContain(__('signup.page.error.gone'))
        ->and($page->getCookie(SignupHost::SESSION_COOKIE))->not->toBeNull();

    // a browser with no session cookie at all gets one, and the same page
    $GLOBALS['suSession'] = null;
    $fresh = suVerify('123456', str_repeat('0', 20));
    $fresh->assertStatus(303)->assertSessionHasErrors(['form' => __('signup.page.error.gone')]);
    expect($fresh->getCookie(SignupHost::SESSION_COOKIE))->not->toBeNull();
    expect(suText(suPage()))->toContain(__('signup.page.error.gone'));
    Notification::assertNothingSent();
});

it('throttles the form posts of one network before the code is checked or Cloudflare is asked', function (): void {
    config(['signup.posts_per_ip_per_minute' => 3]);
    suStart(suEmail());
    $wrong = suOther(suCode());
    suVerify($wrong);
    suVerify($wrong);

    suVerify($wrong)->assertSessionHasErrors(['form' => __('signup.page.error.too_fast')]);
    expect(app(PendingSignups::class)->triesLeft((string) suToken()))->toBe(3);

    // another network is not held up, and the minute passes
    $GLOBALS['suIp'] = '203.0.113.99';
    suVerify($wrong)->assertSessionHasErrors(['code' => __('signup.page.error.code_wrong', ['count' => 2])]);
    $GLOBALS['suIp'] = '203.0.113.7';
    $this->travel(61)->seconds();
    suVerify($wrong)->assertSessionHasErrors(['code' => __('signup.page.error.code_wrong', ['count' => 1])]);
});

it('keeps the «Đổi email» card open, with the email typed, when the network sends too many posts in a minute', function (): void {
    config(['signup.posts_per_ip_per_minute' => 1]);
    suStart(suEmail());
    $token = suToken();
    $email = suEmail('binh');

    suChange($email)->assertStatus(303)->assertRedirect(SU_CARD)->assertSessionHasErrors(['form' => __('signup.page.error.too_fast')]);
    $card = suCard();
    expect($card->getContent())->toContain('value="'.$email.'"')
        ->and(suText($card))->toContain(__('signup.page.error.too_fast'))
        ->and(suToken())->toBe($token);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);

    // the other forms of step 2 still lead to the code form
    suVerify('000000')->assertRedirect('https://signup.test/dang-ky');
});

it('counts the form posts of a network in the sign-up store, like the other sign-up limits', function (): void {
    config(['cache.stores.signup_only' => ['driver' => 'array'], 'signup.store' => 'signup_only', 'signup.posts_per_ip_per_minute' => 2]);
    $key = 'signup:posts:'.app(PendingSignups::class)->network('203.0.113.7');

    suStart(suEmail());
    suVerify('000000');
    suVerify('000000')->assertSessionHasErrors(['form' => __('signup.page.error.too_fast')]);

    expect(Cache::store('signup_only')->get($key))->toBe(2)
        ->and(Cache::store()->get($key))->toBeNull();
});

it('takes no form post of a network whose last one of the minute another post took at the same moment', function (): void {
    config(['cache.stores.signup_only' => ['driver' => 'array'], 'signup.store' => 'signup_only', 'signup.posts_per_ip_per_minute' => 2]);
    $key = 'signup:posts:'.app(PendingSignups::class)->network('203.0.113.7');
    expect(app(PendingSignups::class)->mayPost('203.0.113.7'))->toBeTrue();
    // the other post counts right after this one has looked at the counter
    $other = true;
    Event::listen(CacheHit::class, function (CacheHit $event) use (&$other, $key): void {
        if ($other && $event->key === $key) {
            $other = false;
            Cache::store('signup_only')->increment($key);
        }
    });

    expect(app(PendingSignups::class)->mayPost('203.0.113.7'))->toBeFalse()->and($other)->toBeFalse();
});

it('tells a network over its hourly cap so without asking Cloudflare or the list of leaked passwords', function (): void {
    config(['signup.per_ip_per_hour' => 1, 'services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    Http::fake(['*' => Http::response(['success' => true, 'hostname' => 'signup.test'])]);

    suStart(suEmail(), ['cf-turnstile-response' => 'token'])->assertSessionHasNoErrors();
    $GLOBALS['suSession'] = null;
    fakePwnedVerifier(true);
    suStart(suEmail(), ['cf-turnstile-response' => 'token'])->assertSessionHasErrors(['form' => __('signup.page.error.ip_limit')]);

    Http::assertSentCount(1);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
});

it('checks the hourly mail cap of a network before asking Cloudflare, at step 1 and on «Gửi lại mã»', function (): void {
    config(['signup.mails_per_ip_per_hour' => 1, 'services.turnstile.site_key' => 'site-key', 'services.turnstile.secret_key' => 'secret']);
    Http::fake(['*' => Http::response(['success' => true, 'hostname' => 'signup.test'])]);

    suStart(suEmail(), ['cf-turnstile-response' => 'token'])->assertSessionHasNoErrors();
    Http::assertSentCount(1);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);

    // «Gửi lại mã» once the minute is over: the network has had its one mail this hour
    $this->travel(61)->seconds();
    suSend('POST', '/dang-ky/gui-lai-ma', ['cf-turnstile-response' => 'token'] + suKey())
        ->assertSessionHasErrors(['form' => __('signup.page.error.ip_limit')]);

    // another browser on the same network, another email
    $GLOBALS['suSession'] = null;
    suStart(suEmail(), ['cf-turnstile-response' => 'token'])->assertSessionHasErrors(['form' => __('signup.page.error.ip_limit')]);

    Http::assertSentCount(1);
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);
});

it('takes a person\'s name in any script, and refuses markup, addresses, digits and hidden characters', function (string $name, bool $taken): void {
    $response = suStart(suEmail(), ['name' => $name]);

    if ($taken) {
        $response->assertSessionHasNoErrors();
    } else {
        $response->assertSessionHasErrors(['name' => __('signup.page.error.name_chars')]);
        Notification::assertNothingSent();
    }
})->with([
    'Vietnamese' => ['Nguyễn Văn An', true],
    'Vietnamese with a hyphen' => ['Lê Thị Thu-Hà', true],
    'Vietnamese in capitals' => ['ĐẶNG NGỌC ÁNH', true],
    'Vietnamese, four words' => ['Tôn Nữ Thị Phượng', true],
    'Vietnamese with an en dash' => ['Hoàng–Anh Trần', true],
    'a right single quote' => ['Nguyễn O’Neil', true],
    'a left single quote' => ['D‘Angelo Phạm', true],
    'Japanese with a middle dot' => ['ジョン・スミス', true],
    'Chinese with a middle dot' => ['阿卜杜勒·拉希德', true],
    'Vietnamese typed as base letters and marks' => ["Nguye\u{0302}\u{0303}n Va\u{0306}n An", true],
    'an initial with a dot' => ['Trần T. Hà', true],
    'an apostrophe and a hyphen' => ["Jean-Luc O'Brien", true],
    'Chinese' => ['王小明', true],
    'markup' => ['<b>An</b>', false],
    'an email address' => ['an@cokhitanphat.vn', false],
    'a domain' => ['cokhitanphat.vn', false],
    'a web address' => ['https://x.vn', false],
    'a digit' => ['An 2', false],
    'a digit in a Vietnamese name' => ['Nguyễn Văn 3', false],
    'Vietnamese in markup' => ['<i>Trần Thị Hà</i>', false],
    'a Vietnamese email address' => ['hà.trần@cokhitanphat.vn', false],
    'a middle dot at the start' => ['·An', false],
    'an en dash at the end' => ['Hà–', false],
    'a middle dot between words' => ['Hà · An', false],
    'a dot joining words like a domain' => ['Hà.Trần', false],
    'a zero-width space' => ["Nguyễn\u{200B}An", false],
    'a control character' => ["Nguyễn\u{0007} An", false],
    'a right-to-left override' => ["An \u{202E}nv.x", false],
    'a Hangul filler' => ["Nguyễn\u{3164}An", false],
    'a variation selector' => ["An\u{FE0F}", false],
    'a half-width Hangul filler between letters' => ["Nguyễn\u{FFA0}An", false],
    'a Hangul vowel filler between letters' => ["Nguyễn\u{1160}An", false],
    'a Mongolian variation selector alone' => ["\u{180B}", false],
    'marks only' => ["\u{180B}\u{180B} \u{180C}", false],
    'a lone combining mark' => ["\u{0301}", false],
    'a word that starts with a mark' => ["An \u{0301}Hà", false],
    'a combining grapheme joiner' => ["An\u{034F}Bình", false],
    'a Khmer inherent vowel' => ["An\u{17B4}Bình", false],
    'another Khmer inherent vowel' => ["An\u{17B5}Bình", false],
    'Vietnamese typed as letters and marks, words ending in a mark' => ["Le\u{0302} Thi\u{0323} Ha\u{0300}", true],
    'Japanese with an ideographic variation selector' => ["葛\u{E0100}城 太郎", true],
    'traditional Mongolian with the vowel separator' => ["ᠨᠠᠷ\u{180E}ᠠ ᠪᠠᠶᠠᠷ", true],
]);

it('fills step 1 in again after a refusal with its own fields only, each cut to a bounded length', function (): void {
    suStart('khong-phai-email', ['name' => str_repeat('ễ', 5000), 'x' => str_repeat('a', 5000)])->assertSessionHasErrors(['name', 'email']);

    $old = app('session')->driver()->get('_old_input');
    expect($old)->not->toHaveKeys(['x', 'password'])
        ->and(mb_strlen($old['name']))->toBe(508)
        ->and($old['email'])->toBe('khong-phai-email');
});
