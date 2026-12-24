<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Support\OAuthNonces;
use App\Modules\Admin\Support\OAuthRoundTrip;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\ProviderMailbox;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SocialSignup;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Actions\ConfirmIdentity;
use App\Modules\Identity\Actions\IdentityCheck;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\CreateSignupCustomer;
use App\Modules\Signup\Data\GoogleAccount;
use App\Modules\Signup\Http\Controllers\SignupController;
use App\Modules\Signup\Http\Controllers\SignupWebsiteController;
use App\Modules\Signup\Notifications\SignupCodeNotification;
use App\Modules\Signup\Support\GoogleCards;
use App\Modules\Signup\Support\PendingSignups;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Support\SignupHost;
use App\Modules\Theme\Chrome\StorefrontCsp;
use Carbon\CarbonImmutable;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

/*
 * «Tiếp tục với Google» on the sign-up host: out through the one canonical callback with the platform's
 * shared app, back to the browser that began, the card «Hoàn tất đăng ký», and an account with a Google
 * link in place of a password. Google's answers are faked at its two addresses.
 */

require_once __DIR__.'/SignupProvisionerHelpers.php';

const SG_NONCE = '__Host-'.OAuthNonces::COOKIE;
const SG_CARD = ['name' => 'Nguyễn Văn An', 'phone' => '0901 234 567', 'terms' => '1'];

beforeEach(function (): void {
    spSetUp();
    Queue::fake();
    config(['tenancy.platform_host' => 'console.test', 'admin.oauth_callback_url' => null, 'signup.sign_in_url' => 'https://console.test/dang-nhap']);
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => 'g-app', 'client_secret' => SecretCipher::encrypt('g-secret'), 'enabled' => true]);
    Cache::forget(SocialSignup::READY_CACHE);
    $GLOBALS['sgJar'] = [];
});

afterEach(function (): void {
    DB::table('platform_settings')->where('group_name', 'oauth_social')->where('key', 'google')->delete();
    Cache::forget(SocialSignup::READY_CACHE);
    spReset();
});

/** A request of one browser on the sign-up host: its cookies come and go as they would there. */
function sgSend(string $method, string $path, array $data = []): TestResponse
{
    $test = test();
    app('session')->driver()->flush();
    $test->withServerVariables(['REMOTE_ADDR' => SP_IP]);
    (fn () => $this->defaultCookies = [])->call($test->target);
    $test->withCookies($GLOBALS['sgJar']);
    $url = str_starts_with($path, 'https://') ? $path : 'https://signup.test'.$path;
    $response = $method === 'GET' ? $test->get($url) : $test->post($url, $data);
    if (str_starts_with($url, 'https://signup.test')) {
        foreach ([SignupHost::SESSION_COOKIE, SG_NONCE] as $name) {
            $cookie = $response->getCookie($name);
            if ($cookie !== null) {
                $GLOBALS['sgJar'][$name] = (string) $cookie->getValue();
            }
        }
    }

    return $response;
}

function sgText(TestResponse $page): string
{
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $page->getContent()))));
}

function sgPage(): TestResponse
{
    return sgSend('GET', '/dang-ky')->assertOk();
}

/** @param  array<string, mixed>  $info  what Google's userinfo says, over a Gmail address it verified */
function sgGoogle(array $info = []): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'g-access-token', 'refresh_token' => 'g-refresh-token']),
        'openidconnect.googleapis.com/*' => Http::response($info + ['sub' => 'g-100', 'email' => 'an.nguyen@gmail.com', 'email_verified' => true, 'name' => 'Nguyễn Văn An']),
    ]);
}

/** Presses the button; returns the state Google is sent. */
function sgBegin(): string
{
    $away = (string) sgSend('POST', '/dang-ky/google')->assertRedirect()->headers->get('Location');
    expect($away)->toStartWith('https://accounts.google.com/o/oauth2/v2/auth?');
    parse_str((string) parse_url($away, PHP_URL_QUERY), $query);

    return (string) $query['state'];
}

/** Google sends the browser to the callback: where that sends it next. */
function sgCallback(string $state, string $query = 'code=c-1'): string
{
    return (string) sgSend('GET', 'https://console.test/oauth/callback?'.$query.'&state='.rawurlencode($state))->assertRedirect()->headers->get('Location');
}

/** The whole way there and back; the page the person then sees. */
function sgReturn(array $info = []): TestResponse
{
    sgGoogle($info);
    sgSend('GET', sgCallback(sgBegin()))->assertRedirect('https://signup.test/dang-ky');

    return sgPage();
}

/** The browser's session, read and changed from outside a request. */
function sgSession(?callable $change = null): array
{
    $session = app('session')->driver();
    $session->flush();
    $session->setId((string) ($GLOBALS['sgJar'][SignupHost::SESSION_COOKIE] ?? str_repeat('x', 40)));
    $session->start();
    if ($change !== null) {
        $change($session);
        $session->save();
    }

    return $session->all();
}

function sgAt(string $key): mixed
{
    return data_get(sgSession(), $key);
}

function sgFailed(TestResponse $page): void
{
    expect(sgText($page))->toContain(__('signup.page.google.failed'), __('signup.page.google.again'), __('signup.page.google.by_hand'));
}

function sgWebsite(): TestResponse
{
    return sgSend('POST', '/dang-ky/website', ['name' => 'Cơ khí Tân Phát', 'slug' => 'tanphat', 'type' => 'corporate']);
}

/** The code mailed to $email last. */
function sgCode(string $email): string
{
    $code = null;
    Notification::assertSentOnDemand(SignupCodeNotification::class, function (SignupCodeNotification $mail, array $channels, object $notifiable) use (&$code, $email): bool {
        if (($notifiable->routes['mail'] ?? null) === $email) {
            $code = (fn (): string => $this->code)->call($mail);
        }

        return true;
    });

    return (string) $code;
}

/** What a step 2 form carries: the sign-up it was drawn for. */
function sgKey(): array
{
    return [SignupController::FORM_KEY => SignupController::formKey((string) sgAt(SignupController::TOKEN))];
}

/** The account and its website made with Google (step 4 done): the website's id. */
function sgMadeWebsite(): int
{
    sgReturn();
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    sgWebsite();
    spRun(spJob((string) sgAt(SignupWebsiteController::MADE.'.customer')));

    return Domain::query()->where('hostname', 'tanphat.platform.test')->sole()->site_id;
}

/** «Đăng nhập bằng Google» on the new website, there and back, in a browser signed in nowhere. */
function sgSignIn(): TestResponse
{
    auth()->forgetGuards();
    $start = sgSend('GET', 'https://tanphat.platform.test/admin/oauth/google/start?purpose=login');
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
    $GLOBALS['sgJar'][OAuthNonces::name()] = (string) $start->getCookie(OAuthNonces::name())?->getValue();
    $back = sgCallback((string) ($query['state'] ?? ''));
    expect($back)->toStartWith('https://tanphat.platform.test/admin/oauth/finish?token=');

    return sgSend('GET', $back);
}

// ── the button ──

it('offers Google on step 1 only while the platform has its Google app ready, and widens form-action for that page alone', function (): void {
    $page = sgPage();
    expect(sgText($page))->toContain(__('signup.page.google.button'), __('signup.page.google.or_fill'))
        ->and($page->headers->get('Content-Security-Policy'))
        ->toBe(StorefrontCsp::header(['form-action' => ['https://accounts.google.com', 'https://console.test']]));

    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => 'g-app', 'client_secret' => SecretCipher::encrypt('g-secret'), 'enabled' => false]);
    // the button asks the settings themselves, even while the page may still show it
    sgSend('POST', '/dang-ky/google')->assertRedirect('https://signup.test/dang-ky');
    $this->travel(61)->seconds();
    $page = sgPage();
    expect(sgText($page))->not->toContain(__('signup.page.google.button'))
        ->and($page->headers->get('Content-Security-Policy'))->toBe(StorefrontCsp::header());
    sgSend('POST', '/dang-ky/google')->assertRedirect('https://signup.test/dang-ky');
    expect(sgText(sgPage()))->toContain(__('signup.page.google.failed'))->not->toContain(__('signup.page.google.again'));
});

it('reads the kept answer as Valkey gives it back, a number as text', function (string $kept, bool $offered): void {
    Cache::put(SocialSignup::READY_CACHE, $kept, 60);
    $page = sgPage();
    expect(str_contains(sgText($page), __('signup.page.google.button')))->toBe($offered)
        ->and($page->headers->get('Content-Security-Policy') === StorefrontCsp::header())->toBe(! $offered);
})->with(['ready' => ['1', true], 'not ready' => ['0', false]]);

it('starts by a post only, inside the limits of the other sign-up posts and of the network', function (): void {
    expect(sgSend('GET', '/dang-ky/google')->getStatusCode())->toBeIn([404, 405]);

    config(['signup.per_ip_per_hour' => 1]);
    app(PendingSignups::class)->start('An', 'x@cokhitanphat.vn', null, 'mat-khau-dai-1', null, null, '1', false, SP_IP);
    sgSend('POST', '/dang-ky/google')->assertRedirect('https://signup.test/dang-ky');
    expect(sgText(sgPage()))->toContain('đã đăng ký nhiều lần');

    config(['signup.per_ip_per_hour' => 100, 'signup.posts_per_ip_per_minute' => 1]);
    sgSend('POST', '/dang-ky/google');
    expect(sgText(sgPage()))->toContain(__('signup.page.error.too_fast'));
});

// ── the round trip ──

it('goes out with the shared app and comes back to the sign-up host with nothing of Google in the browser', function (): void {
    sgGoogle();
    $back = sgCallback(sgBegin());

    expect($back)->toMatch('~\Ahttps://signup\.test/dang-ky/google/tro-ve\?token=[A-Za-z0-9]{48}\z~');
    Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'https://oauth2.googleapis.com/token'
        && $r['client_id'] === 'g-app' && $r['client_secret'] === 'g-secret' && $r['redirect_uri'] === 'https://console.test/oauth/callback');

    sgSend('GET', $back)->assertRedirect('https://signup.test/dang-ky');
    $page = sgPage();
    expect(json_encode([$page->getContent(), sgSession(), $GLOBALS['sgJar']]))->not->toContain('g-access-token')->not->toContain('g-refresh-token')->not->toContain('g-100');
    $this->assertGuest();
});

it('asks Google for the account alone, with a choice of account and no lasting access', function (): void {
    $away = (string) sgSend('POST', '/dang-ky/google')->headers->get('Location');
    parse_str((string) parse_url($away, PHP_URL_QUERY), $query);

    expect($query)->toHaveKey('prompt', 'select_account')->not->toHaveKey('access_type')
        ->and($query['scope'])->toBe('openid email profile');
});

it('completes only in the browser that began, and once', function (): void {
    sgGoogle();
    $back = sgCallback(sgBegin());
    $mine = $GLOBALS['sgJar'];

    // the link opened in another browser: refused, and the token is spent
    $GLOBALS['sgJar'] = [];
    sgSend('GET', $back);
    sgFailed(sgPage());
    expect(sgAt(GoogleCards::KEY))->toBeNull();
    $GLOBALS['sgJar'] = $mine;
    sgSend('GET', $back);
    sgFailed(sgPage());

    // a second visit to a spent link opens no second card
    $back = sgCallback(sgBegin());
    $held = $GLOBALS['sgJar'][SG_NONCE];
    sgSend('GET', $back);
    expect(sgAt(GoogleCards::KEY))->toBeString();
    $GLOBALS['sgJar'] = [SG_NONCE => $held];
    sgSend('GET', $back);
    sgFailed(sgPage());
});

it('gives the session a new id when Google comes back, and the old one holds nothing', function (): void {
    sgPage();
    $before = $GLOBALS['sgJar'][SignupHost::SESSION_COOKIE];
    sgReturn();
    expect($GLOBALS['sgJar'][SignupHost::SESSION_COOKIE])->not->toBe($before)
        ->and(sgAt(GoogleCards::KEY))->toBeString();
    $GLOBALS['sgJar'][SignupHost::SESSION_COOKIE] = $before;
    expect(sgAt(GoogleCards::KEY))->toBeNull();
});

it('leaves no card in a session that held one when Google comes back again', function (): void {
    sgReturn();
    $before = $GLOBALS['sgJar'][SignupHost::SESSION_COOKIE];
    expect(sgAt(GoogleCards::KEY))->toBeString();
    sgReturn(['sub' => 'g-200', 'email' => 'binh.tran@gmail.com']);
    $GLOBALS['sgJar'][SignupHost::SESSION_COOKIE] = $before;
    expect(sgAt(GoogleCards::KEY))->toBeNull();
});

it('gives way to the Google account that came back last, over a sign-up at step 2 or 3', function (array $first, string $held): void {
    sgReturn($first);
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    expect(sgAt($held))->toBeString();

    expect(sgText(sgReturn(['sub' => 'g-200', 'email' => 'binh.tran@gmail.com'])))->toContain(__('signup.page.google.title'), 'binh.tran@gmail.com')
        ->and(sgAt(SignupController::TOKEN))->toBeNull()
        ->and(sgAt(SignupController::VERIFIED))->toBeNull();
})->with([
    'waiting for its code' => [['email' => 'an@cokhitanphat.vn'], SignupController::TOKEN],
    'proved' => [[], SignupController::VERIFIED],
]);

it('leads every failure back to the sign-up page with both ways on', function (array $info, ?string $query): void {
    sgGoogle($info);
    $back = sgCallback(sgBegin(), $query ?? 'code=c-1');
    expect($back)->toBe('https://signup.test/dang-ky/google/tro-ve');
    sgSend('GET', $back)->assertRedirect('https://signup.test/dang-ky');
    sgFailed(sgPage());
    // «Điền thông tin bằng tay»
    expect(sgText(sgPage()))->toContain(__('signup.page.field.password'));
})->with([
    'the window was closed' => [[], 'error=access_denied'],
    'no code' => [[], 'x=1'],
    'no email' => [['email' => null], null],
    'an email nobody verified' => [['email_verified' => false], null],
    'a verification in words' => [['email_verified' => 'true'], null],
    'no account id' => [['sub' => null], null],
]);

it('leads back from an email too long to keep, or that is not one', function (string $email): void {
    sgGoogle(['email' => $email]);
    sgSend('GET', sgCallback(sgBegin()))->assertRedirect('https://signup.test/dang-ky');
    sgFailed(sgPage());
    expect(sgAt(GoogleCards::KEY))->toBeNull();
})->with([
    'too long' => [str_repeat('a', 246).'@gmail.com'],
    'no address' => ['an.nguyen'],
]);

it('keeps nothing of the answer when the account cannot be looked up', function (): void {
    sgGoogle();
    $back = sgCallback(sgBegin());
    Exceptions::fake();
    SocialIdentity::addGlobalScope('broken', function (): never {
        throw new RuntimeException('unreadable');
    });
    try {
        sgSend('GET', $back)->assertRedirect('https://signup.test/dang-ky');
    } finally {
        SocialIdentity::addGlobalScope('broken', fn () => null);
    }

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'unreadable');
    expect(sgAt(GoogleCards::KEY))->toBeNull();
    sgFailed(sgPage());
});

it('takes the mailbox as run by the provider for Google alone', function (): void {
    $info = ['email' => 'an@congty.vn', 'email_verified' => true, 'hd' => 'congty.vn'];

    expect(ProviderMailbox::runs($info, 'google'))->toBeTrue()
        ->and(ProviderMailbox::runs($info, 'microsoft'))->toBeFalse()
        ->and(ProviderMailbox::runs(['hd' => ''] + $info, 'google'))->toBeFalse();
});

it('leads back when Google does not answer, and when the state is spent or too old', function (): void {
    sgGoogle();
    $state = sgBegin();
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('down', 500)]);
    expect(sgCallback($state))->toBe('https://signup.test/dang-ky/google/tro-ve')
        ->and(sgCallback($state))->toBe('https://signup.test/dang-ky/google/tro-ve');

    sgGoogle();
    $state = sgBegin();
    $this->travel(11)->minutes();
    expect(sgCallback($state))->toBe('https://signup.test/dang-ky/google/tro-ve');
    $this->travelBack();
});

it('takes the sign-up origin for a sign-up alone, and no other origin for one', function (string $purpose, string $origin): void {
    sgGoogle();
    cache()->put('oauth-state:forged', ['origin' => $origin, 'provider' => 'google', 'purpose' => $purpose, 'verifier' => 'v', 'user_id' => null, 'nonce' => 'n'], 600);
    expect(sgCallback('forged'))->toContain('oauth_error=failed')->not->toContain('token=')->not->toContain('evil.test')->not->toContain('signup.test');
    Http::assertNothingSent();
})->with([
    'a sign-in to the sign-up host' => ['login', 'https://signup.test'],
    'a link to the sign-up host' => ['connect', 'https://signup.test'],
    'a sender to the sign-up host' => ['email', 'https://signup.test'],
    'a sign-up to another host' => ['signup', 'https://evil.test'],
    'a sign-up to the console' => ['signup', 'https://console.test'],
    'a sign-up over http' => ['signup', 'http://signup.test'],
    'a sign-up to another port' => ['signup', 'https://signup.test:8443'],
    'a sign-up to a longer host' => ['signup', 'https://signup.test.evil.test'],
]);

it('takes no sign-up answer once sign-up is switched off', function (): void {
    sgGoogle();
    $state = sgBegin();
    config(['signup.enabled' => false]);
    expect(sgCallback($state))->toContain('oauth_error=failed')->not->toContain('token=');
    Http::assertNothingSent();
});

it('opens a card for a sign-up\'s own answer alone, whatever else the browser brings back', function (string $purpose, string $origin, bool $opens): void {
    sgGoogle();
    sgBegin();
    $token = OAuthRoundTrip::hold([
        'purpose' => $purpose, 'origin' => $origin, 'nonce' => hash('sha256', (string) $GLOBALS['sgJar'][SG_NONCE]),
        'answer' => ['sub' => 'g-100', 'email' => 'an.nguyen@gmail.com', 'name' => 'An', 'vouched' => true],
    ]);
    sgSend('GET', '/dang-ky/google/tro-ve?token='.$token)->assertRedirect('https://signup.test/dang-ky');

    if ($opens) {
        expect(sgAt(GoogleCards::KEY))->toBeString();

        return;
    }
    sgFailed(sgPage());
    expect(sgAt(GoogleCards::KEY))->toBeNull()
        ->and(sgAt(SignupController::TOKEN))->toBeNull()
        ->and(sgAt(SignupController::VERIFIED))->toBeNull();
    $this->assertGuest();
})->with([
    'a sign-up of this host' => ['signup', 'https://signup.test', true],
    'a link' => ['connect', 'https://signup.test', false],
    'a sign-in' => ['login', 'https://signup.test', false],
    'a sender' => ['email', 'https://signup.test', false],
    'a sign-up of another host' => ['signup', 'https://a.test', false],
]);

it('takes no website sign-in\'s token for a sign-up', function (): void {
    $user = User::factory()->create();
    sgGoogle();
    sgBegin();
    $token = str_repeat('a', 48);
    cache()->put('oauth-login:'.$token, ['uid' => $user->id, 'nonce' => hash('sha256', (string) $GLOBALS['sgJar'][SG_NONCE]), 'provider' => 'google', 'trusted' => true], 120);
    sgSend('GET', '/dang-ky/google/tro-ve?token='.$token)->assertRedirect('https://signup.test/dang-ky');

    sgFailed(sgPage());
    expect(sgAt(GoogleCards::KEY))->toBeNull();
    $this->assertGuest();
});

it('signs nobody in and links nothing with a sign-up\'s answer brought to a website', function (bool $member): void {
    $user = User::factory()->create(['email' => 'an.nguyen@gmail.com']);
    foreach (['return' => $member ? 'account?tab=linked&oauth_error=failed' : 'login?oauth_error=failed', 'finish' => 'login'] as $end => $lands) {
        sgGoogle();
        parse_str((string) parse_url(sgCallback(sgBegin()), PHP_URL_QUERY), $query);
        // even with the nonce the flow began with
        $GLOBALS['sgJar'][OAuthNonces::name()] = $GLOBALS['sgJar'][SG_NONCE];
        auth()->forgetGuards();
        if ($member) {
            $this->actingAs($user);
        }
        sgSend('GET', 'https://a.test/admin/oauth/'.$end.'?token='.$query['token'])->assertRedirect('https://a.test/admin/'.$lands);
        if (! $member) {
            $this->assertGuest();
        }
    }
    expect(SocialIdentity::query()->count())->toBe(0);
})->with(['by a guest' => [false], 'by a signed-in member' => [true]]);

// ── the card ──

it('draws the card with Google\'s email locked, the name filled in and both ticks empty', function (): void {
    $page = sgReturn();
    $html = (string) $page->getContent();
    expect(sgText($page))->toContain(__('signup.page.google.title'), __('signup.page.google.lead'), 'an.nguyen@gmail.com', __('signup.page.google.submit'), __('signup.page.google.other'))
        ->not->toContain(__('signup.page.field.password_hint'))
        ->and($html)->toContain('value="Nguyễn Văn An"')->not->toContain(' checked')->not->toContain('name="email"')
        ->and($page->headers->get('Content-Security-Policy'))->toBe(StorefrontCsp::header())
        ->and($page->headers->get('Cache-Control'))->toContain('no-store');
});

it('creates nothing without the terms, and puts the cursor in the first field to fix', function (): void {
    sgReturn();
    sgSend('POST', '/dang-ky/google/hoan-tat', ['name' => 'Nguyễn Văn An', 'phone' => '0901 234 567']);
    $page = sgPage();
    expect(sgText($page))->toContain('Còn 1 chỗ cần sửa bên dưới.', __('signup.page.error.terms'))
        ->and((string) $page->getContent())->toMatch('/id="su-terms"[^>]*aria-invalid="true"[^>]*autofocus/s')
        ->and(sgAt(SignupController::VERIFIED))->toBeNull();

    sgSend('POST', '/dang-ky/google/hoan-tat', ['name' => 'an.vn', 'phone' => '12', 'terms' => '1']);
    $page = sgPage();
    expect(sgText($page))->toContain('Còn 2 chỗ cần sửa bên dưới.', __('signup.page.error.name_chars'), __('signup.page.error.phone'))
        ->and((string) $page->getContent())->toMatch('/id="su-name"[^>]*autofocus/s')->toContain('value="an.vn"');
});

it('passes step 2 for a mailbox Google runs, whatever email the form names', function (array $info): void {
    sgReturn($info);
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD + ['email' => 'victim@cokhitanphat.vn', 'sub' => 'g-victim', 'vouched' => '1']);
    $signup = app(PendingSignups::class)->proved((string) sgAt(SignupController::VERIFIED));

    expect($signup?->email)->toBe($info['email'])
        ->and($signup->google?->sub)->toBe('g-100')
        ->and($signup->password())->toBeNull()
        ->and($signup->phone)->toBe('+84901234567')
        ->and($signup->termsVersion)->toBe('2026-12')
        ->and($signup->marketingOptIn)->toBeFalse()
        ->and(sgText(sgPage()))->toContain(__('signup.page.website.address'));
    Notification::assertNothingSent();
})->with([
    'a Gmail address' => [['email' => 'an.nguyen@gmail.com']],
    'a Workspace address' => [['email' => 'an@cokhitanphat.vn', 'hd' => 'cokhitanphat.vn']],
]);

it('mails a code for any other address, and goes on once it is proved', function (): void {
    sgReturn(['email' => 'an@cokhitanphat.vn']);
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    expect(sgAt(SignupController::VERIFIED))->toBeNull()
        ->and(sgText(sgPage()))->toContain('Đã gửi mã 6 số tới a•••@cokhitanphat.vn.');

    $code = null;
    Notification::assertSentOnDemand(SignupCodeNotification::class, function (SignupCodeNotification $mail) use (&$code): bool {
        $code = (fn (): string => $this->code)->call($mail);

        return true;
    });
    $key = SignupController::formKey((string) sgAt(SignupController::TOKEN));
    sgSend('POST', '/dang-ky/xac-minh', ['code' => $code, SignupController::FORM_KEY => $key]);
    expect(app(PendingSignups::class)->proved((string) sgAt(SignupController::VERIFIED))?->google?->sub)->toBe('g-100');
});

it('makes one sign-up of two presses, and the second goes on with the first one\'s', function (): void {
    sgReturn();
    $card = sgAt(GoogleCards::KEY);
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    $signup = sgAt(SignupController::VERIFIED);
    expect($signup)->toBeString();

    // a press that read the session before the first one saved it
    sgSession(function (Session $session) use ($card): void {
        $session->forget(SignupController::VERIFIED);
        $session->put(GoogleCards::KEY, $card);
    });
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    expect(sgAt(SignupController::VERIFIED))->toBe($signup);

    // the loser of the claim itself
    $session = app('session')->driver();
    $session->put(GoogleCards::KEY, $card);
    expect(app(GoogleCards::class)->finish($session, 'other'))->toBeFalse();
});

it('goes on with the sign-up of the press that finished the card first, and drops its own', function (): void {
    sgReturn();
    $lost = null;
    $winner = null;
    // the other press finishes the card once this one has read it and started its own sign-up
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$lost, &$winner): void {
        if ($lost !== null || ! str_starts_with($event->key, 'signup:pending:')) {
            return;
        }
        $lost = $event->key;
        $session = request()->session();
        $card = app(GoogleCards::class)->current($session);
        $signups = app(PendingSignups::class);
        $winner = (string) $signups->start('An', (string) $card?->email, null, null, null, null, '1', false, SP_IP, $session->getId(), $card);
        expect($signups->proveByGoogle($winner, $session->getId()))->toBeTrue()
            ->and(app(GoogleCards::class)->finish($session, $winner))->toBeTrue();
    });
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD)->assertRedirect('https://signup.test/dang-ky');

    expect($winner)->toBeString()
        ->and(sgAt(SignupController::VERIFIED))->toBe($winner)
        ->and(cache()->has((string) $lost))->toBeFalse()
        ->and(sgText(sgPage()))->toContain(__('signup.page.website.address'));
});

it('keeps the card when the network had its codes of the hour, unless Google proves the email', function (): void {
    config(['signup.mails_per_ip_per_hour' => 1]);
    $signups = app(PendingSignups::class);
    expect($signups->sendCode((string) $signups->start('An', 'x@cokhitanphat.vn', null, 'mat-khau-dai-1', null, null, '1', false, SP_IP), SP_IP))->toBeNull();

    sgReturn(['email' => 'an@cokhitanphat.vn']);
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    expect(sgText(sgPage()))->toContain('đã đăng ký nhiều lần', __('signup.page.google.title'))
        ->and(sgAt(SignupController::TOKEN))->toBeNull();
    Notification::assertSentOnDemandTimes(SignupCodeNotification::class, 1);

    sgReturn();
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    expect(sgAt(SignupController::VERIFIED))->toBeString();
});

it('makes the account under the email changed at step 2, once its code is proved, with the same Google link', function (): void {
    sgReturn(['email' => 'an@cokhitanphat.vn']);
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    sgSend('POST', '/dang-ky/doi-email', ['email' => 'binh@cokhitanphat.vn'] + sgKey())->assertRedirect('https://signup.test/dang-ky');
    expect(sgAt(SignupController::VERIFIED))->toBeNull()
        ->and(sgText(sgPage()))->toContain('Đã gửi mã 6 số tới bi•••@cokhitanphat.vn.');

    sgSend('POST', '/dang-ky/xac-minh', ['code' => sgCode('binh@cokhitanphat.vn')] + sgKey());
    sgWebsite()->assertRedirect('https://signup.test/dang-ky/tien-do');

    $user = User::query()->sole();
    expect($user->email)->toBe('binh@cokhitanphat.vn')
        ->and($user->getAuthPassword())->toBe('')
        ->and(SocialIdentity::query()->sole()->only(['user_id', 'provider', 'sub', 'email']))
        ->toBe(['user_id' => $user->id, 'provider' => 'google', 'sub' => 'g-100', 'email' => 'an@cokhitanphat.vn']);
});

it('says so when the card\'s time ran out, and starts step 1 again', function (): void {
    sgReturn();
    $this->travel(GoogleCards::MINUTES + 1)->minutes();
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    expect(sgText(sgPage()))->toContain(__('signup.page.error.gone'), __('signup.page.field.password'));
    $this->travelBack();
});

it('drops Google\'s answer on «Dùng email khác» and when the typed form is sent instead', function (): void {
    sgReturn();
    sgSend('POST', '/dang-ky/google/email-khac')->assertRedirect('https://signup.test/dang-ky');
    expect(sgText($page = sgPage()))->toContain(__('signup.page.field.password'))
        ->and((string) $page->getContent())->not->toContain('an.nguyen@gmail.com');

    sgReturn();
    sgSend('POST', '/dang-ky', ['name' => 'An']);
    expect(sgText(sgPage()))->toContain(__('signup.page.error.terms'), __('signup.page.field.password'));
});

it('refuses a throwaway address and a second free trial as the typed path does', function (): void {
    expect(sgText(sgReturn(['email' => 'an@mailinator.com'])))->toContain(__('signup.page.error.disposable'), 'Còn 1 chỗ cần sửa bên dưới.');

    DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, 'an.nguyen@gmail.com', null, true));
    expect(sgText(sgReturn()))->toContain('đã có một website dùng thử')->not->toContain('Đã gửi mã')
        ->and(sgAt(GoogleCards::KEY))->toBeNull();
});

it('counts the card against the sign-ups of the network', function (): void {
    config(['signup.per_ip_per_hour' => 1]);
    sgReturn();
    app(PendingSignups::class)->start('An', 'x@cokhitanphat.vn', null, 'mat-khau-dai-1', null, null, '1', false, SP_IP);
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    expect(sgText($page = sgPage()))->toContain('đã đăng ký nhiều lần', __('signup.page.google.title'))
        ->and((string) $page->getContent())->toContain('value="0901 234 567"');
});

// ── an account that is there already ──

it('says an account exists to whoever holds the mailbox now, creates nothing and signs nobody in', function (): void {
    User::factory()->create(['email' => 'an.nguyen@gmail.com']);
    $page = sgReturn();
    expect(sgText($page))->toContain('Email này đã có tài khoản.')
        ->and((string) $page->getContent())->toContain('https://console.test/dang-nhap', 'value="an.nguyen@gmail.com"')
        ->and(sgAt(GoogleCards::KEY))->toBeNull()
        ->and(User::query()->count())->toBe(1);
    $this->assertGuest();
});

it('keeps quiet about the account of an address Google does not run until its code is proved', function (): void {
    User::factory()->create(['email' => 'an@cokhitanphat.vn']);
    expect(sgText(sgReturn(['email' => 'an@cokhitanphat.vn'])))->toContain(__('signup.page.google.title'))->not->toContain('đã có tài khoản.');
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    expect(sgText(sgPage()))->toContain('Đã gửi mã 6 số tới')->not->toContain('Email này đã có tài khoản');
});

it('says so for a Google account that is linked already, whatever its email is now', function (): void {
    $user = User::factory()->create(['email' => 'khac@cokhitanphat.vn']);
    SocialIdentity::query()->create(['user_id' => $user->id, 'provider' => 'google', 'sub' => 'g-100', 'email' => 'cu@gmail.com']);
    expect(sgText(sgReturn()))->toContain('Email này đã có tài khoản.')->and(sgAt(GoogleCards::KEY))->toBeNull();
    $this->assertGuest();
});

// ── the account ──

it('makes the account at step 3 with the Google link and no password, in one go', function (): void {
    sgReturn();
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD + ['marketing' => '1']);
    expect(User::query()->count())->toBe(0)->and(SocialIdentity::query()->count())->toBe(0);
    sgWebsite()->assertRedirect('https://signup.test/dang-ky/tien-do');

    $user = User::query()->sole();
    expect($user->email)->toBe('an.nguyen@gmail.com')
        ->and($user->getAuthPassword())->toBe('')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->terms_version)->toBe('2026-12')
        ->and($user->marketing_opt_in_at)->not->toBeNull()
        ->and(SocialIdentity::query()->sole()->only(['user_id', 'provider', 'sub', 'email']))
        ->toBe(['user_id' => $user->id, 'provider' => 'google', 'sub' => 'g-100', 'email' => 'an.nguyen@gmail.com'])
        ->and(sgAt(SignupWebsiteController::MADE.'.user'))->toBe($user->id);
    $this->assertGuest();
});

it('refuses like a taken email when the Google account was linked meanwhile, and keeps nothing', function (): void {
    sgReturn();
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    $other = User::factory()->create(['email' => 'khac@cokhitanphat.vn']);
    SocialIdentity::query()->create(['user_id' => $other->id, 'provider' => 'google', 'sub' => 'g-100', 'email' => null]);

    sgWebsite()->assertRedirect('https://signup.test/dang-ky');
    expect(sgText(sgPage()))->toContain('Email này đã có tài khoản.')
        ->and(User::query()->count())->toBe(1)
        ->and(DB::table('tenants')->where('owner_user_id', '!=', $other->id)->whereNotNull('owner_user_id')->count())->toBe(0);
});

it('refuses, never fails, when the link is taken between the look and the insert', function (): void {
    sgReturn();
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    $other = User::factory()->create(['email' => 'khac@cokhitanphat.vn']);
    User::created(function (User $user) use ($other): void {
        if ($user->email === 'an.nguyen@gmail.com') {
            DB::connection('pgsql_admin')->table('social_identities')->insert(['user_id' => $other->id, 'provider' => 'google', 'sub' => 'g-100', 'created_at' => now(), 'updated_at' => now()]);
        }
    });

    try {
        sgWebsite()->assertRedirect('https://signup.test/dang-ky');
    } finally {
        User::flushEventListeners();
        User::clearBootedModels();
    }
    expect(sgText(sgPage()))->toContain('Email này đã có tài khoản.')
        ->and(User::query()->where('email', 'an.nguyen@gmail.com')->exists())->toBeFalse();
});

it('never signs in with an empty password', function (): void {
    $made = DB::transaction(fn () => app(CreateSignupCustomer::class)->handle('An', 'an.nguyen@gmail.com', null, null, '1', false, CarbonImmutable::now(), ['provider' => 'google', 'sub' => 'g-1', 'email' => 'an.nguyen@gmail.com']));
    $user = $made['user']->fresh();

    expect($user->getAuthPassword())->toBe('');
    foreach (['', ' ', '0', 'null', 'mat-khau-dai-1'] as $typed) {
        expect(Hash::check($typed, $user->getAuthPassword()))->toBeFalse()
            ->and(Auth::validate(['email' => $user->email, 'password' => $typed]))->toBeFalse()
            ->and(Auth::attempt(['email' => $user->email, 'password' => $typed]))->toBeFalse()
            ->and(app(ConfirmIdentity::class)->password($user, $typed))->toBe(IdentityCheck::NoPassword);
    }
    $this->assertGuest();
});

it('makes no account and no sign-up without one way to sign in', function (): void {
    expect(fn () => DB::transaction(fn () => app(CreateSignupCustomer::class)->handle('An', 'a@gmail.com', '', null, '1', false, CarbonImmutable::now())))->toThrow(LogicException::class)
        ->and(fn () => app(PendingSignups::class)->start('An', 'a@gmail.com', null, '', null, null, '1', false, SP_IP))->toThrow(LogicException::class)
        ->and(fn () => app(PendingSignups::class)->start('An', 'a@gmail.com', null, 'mat-khau-dai-1', null, null, '1', false, SP_IP, google: new GoogleAccount('g', 'a@gmail.com', true)))->toThrow(LogicException::class)
        ->and(User::query()->count())->toBe(0);
});

it('proves nothing without a code for a password, for an address Google does not run, or after the email changed', function (): void {
    $signups = app(PendingSignups::class);
    $start = fn (string $email, ?GoogleAccount $google) => $signups->start('An', $email, null, $google === null ? 'mat-khau-dai-1' : null, null, null, '1', false, SP_IP, 's', $google);

    expect($signups->proveByGoogle((string) $start('a@gmail.com', null), 's'))->toBeFalse()
        ->and($signups->proveByGoogle((string) $start('a@cokhitanphat.vn', new GoogleAccount('g', 'a@cokhitanphat.vn', false)), 's'))->toBeFalse()
        ->and($signups->proveByGoogle((string) $start('b@cokhitanphat.vn', new GoogleAccount('g', 'a@gmail.com', true)), 's'))->toBeFalse();

    $token = (string) $start('a@gmail.com', new GoogleAccount('g', 'a@gmail.com', true));
    expect($signups->proveByGoogle($token, 's'))->toBeTrue()
        ->and($signups->proveByGoogle($token, 't'))->toBeFalse()
        ->and($signups->holdsProof($token, 's'))->toBeTrue()
        ->and($signups->holdsProof($token, 't'))->toBeFalse();
});

it('opens the new website\'s admin from step 4 for a person without a password', function (): void {
    sgReturn();
    sgSend('POST', '/dang-ky/google/hoan-tat', SG_CARD);
    sgWebsite();
    $customer = (string) sgAt(SignupWebsiteController::MADE.'.customer');
    spRun(spJob($customer));

    $enter = (string) sgSend('POST', '/dang-ky/vao-quan-tri')->assertStatus(303)->headers->get('Location');
    expect($enter)->toStartWith('https://tanphat.platform.test/admin/signup/enter?token=');
    app('session')->driver()->flush();
    auth()->forgetGuards();
    (fn () => $this->defaultCookies = [])->call(test()->target);
    test()->get($enter)->assertRedirect('https://tanphat.platform.test/admin');
    $this->assertAuthenticatedAs(User::query()->where('email', 'an.nguyen@gmail.com')->sole());
});

it('stays on the address the page of step 4 names after «Mở trang quản trị», whatever the website\'s primary domain is', function (): void {
    $site = sgMadeWebsite();
    $domains = DB::connection('pgsql_admin')->table('domains');
    $domains->clone()->where('site_id', $site)->update(['is_primary' => false]);
    $domains->clone()->insert(['site_id' => $site, 'hostname' => 'cokhitanphat.vn', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    app(SiteResolver::class)->forgetSite($site);
    expect(app(SiteResolver::class)->resolve('tanphat.platform.test')?->primaryHost)->toBe('cokhitanphat.vn');

    expect((string) sgSend('GET', '/dang-ky/tien-do')->headers->get('Content-Security-Policy'))
        ->toBe(StorefrontCsp::header(['form-action' => ['https://tanphat.platform.test']]));
    $response = sgSend('POST', '/dang-ky/vao-quan-tri');
    app('session')->driver()->flush();
    (fn () => $this->defaultCookies = [])->call(test()->target);
    for ($hops = 0; $response->isRedirect() && $hops < 6; $hops++) {
        $to = (string) $response->headers->get('Location');
        expect($to)->toStartWith('https://tanphat.platform.test/');
        $response = test()->get($to);
    }
    $response->assertOk();
    $this->assertAuthenticated();
});

it('tells a customer whose link is spent to sign in as they signed up, naming no password', function (): void {
    sgMadeWebsite();
    $enter = (string) sgSend('POST', '/dang-ky/vao-quan-tri')->headers->get('Location');
    sgSend('GET', $enter)->assertRedirect('https://tanphat.platform.test/admin');
    auth()->forgetGuards();
    sgSend('GET', $enter)->assertRedirect('https://tanphat.platform.test/admin/login')
        ->assertSessionHasErrors(['email' => __('signup.handoff.invalid')]);
    $this->assertGuest();

    foreach (['vi' => 'mật khẩu', 'en' => 'password', 'ja' => 'パスワード', 'zh' => '密码'] as $locale => $password) {
        expect(__('signup.handoff.invalid', [], $locale))->not->toBe('signup.handoff.invalid')->not->toContain($password);
    }
});

it('lets an account made with Google sign in with Google again, and set a password through «Quên mật khẩu»', function (): void {
    fakePwnedVerifier();
    $site = sgMadeWebsite();
    $user = User::query()->where('email', 'an.nguyen@gmail.com')->sole();

    sgSignIn()->assertRedirect('https://tanphat.platform.test/admin');
    $this->assertAuthenticatedAs($user);
    auth()->forgetGuards();

    app(Tenancy::class)->enter($site, fn () => Livewire::test(ForgotPassword::class)->set('email', $user->email)->call('submit')->assertSet('sent', true));
    $link = '';
    Notification::assertSentTo($user, ResetPasswordLinkNotification::class, function (ResetPasswordLinkNotification $mail) use (&$link): bool {
        $link = (string) (new ReflectionProperty($mail, 'resetUrl'))->getValue($mail);

        return true;
    });
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    app(Tenancy::class)->enter($site, fn () => Livewire::withQueryParams($query)->test(ResetPassword::class)
        ->assertSet('linkValid', true)
        ->set('password', SP_PASSWORD)->set('password_confirmation', SP_PASSWORD)
        ->call('resetPassword')->assertHasNoErrors()->assertSet('done', true));

    expect(Auth::validate(['email' => $user->email, 'password' => SP_PASSWORD]))->toBeTrue();
    // the password is one more way in: Google still is one
    sgSignIn()->assertRedirect('https://tanphat.platform.test/admin');
    $this->assertAuthenticatedAs($user);
});

it('names its purpose in the provider settings of Google alone', function (): void {
    foreach ((array) config('oauth.providers') as $name => $provider) {
        expect(in_array(SocialSignup::PURPOSE, $provider['supports'], true))->toBe($name === 'google');
    }
});
