<?php

use App\Modules\Admin\Livewire\Catalog\Editor;
use App\Modules\Admin\Livewire\Media\Library;
use App\Modules\Admin\Support\Media\PickState;
use App\Modules\Admin\Support\Media\PickTicket;
use App\Modules\Admin\Support\Media\PickTickets;
use App\Modules\Admin\Support\Media\PictureSources;
use App\Modules\Admin\Support\OAuthFlow;
use App\Modules\Admin\Support\OAuthRoundTrip;
use App\Modules\Admin\Support\PassedFirstStep;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\SecretCipher;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SocialAuth;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Exceptions\DriveFileRefusedException;
use App\Modules\Media\Jobs\DeleteLargeMediaFolder;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * Choosing pictures in Google Drive: the way out to Google and the way back. The shared callback exchanges
 * nothing; the website's own host does, and only for the member, the browser and the session that began.
 */

const GDP_CLIENT = '1234567890-pictures.apps.googleusercontent.com';
const GDP_SECRET = 'GOCSPX-the-picture-secret';
const GDP_CODE = '4/the-google-code-of-this-pick';
const GDP_TOKEN = 'ya29.the-access-token';
const GDP_REFRESH = '1//the-refresh-token';

/** Two ids shaped as Google Drive's. */
const GDP_IDS = ['1AbCdEfGhIjKlMnOpQrStUvWxYz_01234', '1ZyXwVuTsRqPoNmLkJiHgFeDcBa-98765'];

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, social_identities, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    gdpKeys();
    Http::preventStrayRequests();
    // one browser: every request of a test carries the same session
    $this->withCookie(config('session.cookie'), gdpSession())->withCredentials();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
});

/** A pick code as the picker makes it: 40 letters or digits. */
function gdpPickCode(): string
{
    return Str::random(40);
}

function gdpSession(): string
{
    return str_repeat('s', 40);
}

function gdpKeys(array $over = []): void
{
    app(PlatformSettings::class)->put('picture_sources', 'google', [
        ...['client_id' => GDP_CLIENT, 'client_secret' => SecretCipher::encrypt(GDP_SECRET), 'drive' => true], ...$over,
    ]);
}

/** The app people sign in with: another one, with its own keys. */
function gdpSignInKeys(): void
{
    app(PlatformSettings::class)->put('oauth_social', 'google', ['client_id' => 'sign-in-app', 'client_secret' => SecretCipher::encrypt('sign-in-secret'), 'enabled' => true]);
}

/** @param  list<int>  $sites */
function gdpMember(array $permissions = ['media.view', 'media.upload'], array $sites = [1], array $with = []): User
{
    $user = User::factory()->create($with);
    foreach ($sites as $site) {
        app(Tenancy::class)->enter($site, fn () => grantRole($user, 'gdp-'.$user->id, $permissions));
    }
    app(TeamContext::class)->forget();

    return $user->fresh();
}

function gdpStart(object $test, User $member, string $code, array $form = [], string $host = 'a.test'): TestResponse
{
    return $test->actingAs($member)->post("http://{$host}/admin/media/sources/drive", ['pick' => $code, ...$form]);
}

/** @return array<string, string> what the start asks Google for */
function gdpAsked(TestResponse $start): array
{
    $start->assertRedirectContains('https://accounts.google.com/o/oauth2/v2/auth?');
    parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);

    return $query;
}

/** @param array<string, string> $answer */
function gdpCallback(object $test, string $state, array $answer = []): TestResponse
{
    return $test->get('http://'.config('tenancy.platform_host').'/oauth/callback?'.http_build_query(['state' => $state, ...($answer ?: ['code' => GDP_CODE, 'picked_file_ids' => implode(',', GDP_IDS)])]));
}

/**
 * The member starts on a.test and Google answers the callback, which asks Google nothing.
 *
 * @param  array<string, string>  $answer
 * @return array{0: string, 1: string} the way back to the website, and the browser's nonce
 */
function gdpThroughGoogle(object $test, User $member, string $code, array $answer = []): array
{
    $start = gdpStart($test, $member, $code);
    $return = (string) gdpCallback($test, gdpAsked($start)['state'], $answer)->headers->get('Location');
    expect($return)->toMatch('~\Ahttp://a\.test/admin/media/sources/return\?token=[A-Za-z0-9]{48}\z~');
    Http::assertNothingSent();

    return [$return, (string) $start->getCookie('oauth_login_nonce')?->getValue()];
}

function gdpBack(object $test, User $member, string $return, ?string $nonce): TestResponse
{
    $test->actingAs($member);

    return ($nonce === null ? $test : $test->withCookie('oauth_login_nonce', $nonce))->get($return);
}

/** Google's answer to the exchange of the code. */
function gdpGoogle(array $answer = [], int $status = 200): void
{
    Http::fake(['oauth2.googleapis.com/token' => Http::response($answer ?: ['access_token' => GDP_TOKEN, 'expires_in' => 3599, 'refresh_token' => GDP_REFRESH, 'token_type' => 'Bearer'], $status)]);
}

/** Runs $work with the tickets and a request of this member, website and session. */
function gdpIn(User $member, callable $work, int $site = 1, ?string $session = null): mixed
{
    $request = Request::create('http://a.test/admin/media');
    $request->setUserResolver(fn (): User => $member);
    $request->setLaravelSession(new Store('gdp', new ArraySessionHandler(10), $session ?? gdpSession()));

    return app(Tenancy::class)->enter($site, fn (): mixed => $work(app(PickTickets::class), $request));
}

function gdpTicket(User $member, string $code, int $site = 1, ?string $session = null): ?PickTicket
{
    return gdpIn($member, fn (PickTickets $tickets, Request $request): ?PickTicket => $tickets->ofCode($request, $code), $site, $session);
}

/** Nothing was asked of Google and the ticket still waits, as if the browser had never come back. */
function gdpAssertNotExchanged(User $member, string $code): void
{
    Http::assertNothingSent();
    $ticket = gdpTicket($member, $code);
    expect($ticket?->state)->toBe(PickState::Waiting)->and($ticket?->accessToken)->toBeNull()->and($ticket?->ids)->toBe([]);
}

/** Everything the cache holds, as it is kept. */
function gdpCacheDump(): string
{
    return serialize((fn (): array => $this->storage)->call(Cache::store()->getStore()));
}

/** @param list<string> $lines */
function gdpCollectLog(array &$lines): void
{
    Event::listen(MessageLogged::class, function (MessageLogged $line) use (&$lines): void {
        $fault = $line->context['exception'] ?? null;
        $lines[] = $line->message.' '.($fault instanceof Throwable ? (string) $fault.print_r(get_object_vars($fault), true) : '').' '
            .json_encode(array_diff_key($line->context, ['exception' => 1]), JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
}

/** @return array<string, mixed> */
function gdpSupport(User $member): array
{
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();

    return ['support_session' => [
        'staff_id' => $staff->getKey(), 'staff_label' => 'Hỗ trợ', 'member_id' => $member->getKey(), 'reason' => 'Kiểm tra',
        'site_id' => 1, 'expires_at' => now()->getTimestamp() + 1200, 'session_ulid' => null,
    ]];
}

// ── the way out ─────────────────────────────────────────────────────────────────────────

it('sends the member to Google with exactly the parameters of a pick', function (): void {
    $start = gdpStart($this, gdpMember(), gdpPickCode());
    $asked = gdpAsked($start);

    expect($asked['state'])->not->toBe('')->and($asked['code_challenge'])->toMatch('/\A[A-Za-z0-9_-]{43}\z/');
    unset($asked['state'], $asked['code_challenge']);
    expect($asked)->toEqualCanonicalizing([
        'client_id' => GDP_CLIENT,
        'redirect_uri' => OAuthFlow::callbackUrl(),
        'response_type' => 'code',
        'scope' => 'https://www.googleapis.com/auth/drive.file',
        'access_type' => 'online',
        'prompt' => 'consent',
        'trigger_onepick' => 'true',
        'allow_multiple' => 'true',
        'mimetypes' => 'image/jpeg,image/png,image/webp,image/gif,application/pdf',
        'code_challenge_method' => 'S256',
    ])->and(array_keys($asked))->toEqualCanonicalizing(['client_id', 'redirect_uri', 'response_type', 'scope', 'access_type', 'prompt', 'trigger_onepick', 'allow_multiple', 'mimetypes', 'code_challenge_method']);
    // the redirect after a form post is held to form-action, so the admin must send no policy that names it
    expect($start->headers->has('Content-Security-Policy'))->toBeFalse();
});

it('suggests to Google the address of the member\'s linked Google account, while it is the proved address of their own account', function (array $link, bool $proved, bool $suggested): void {
    $own = 'gdp.'.bin2hex(random_bytes(6)).'+anh@example.test';
    $google = ucfirst($own); // the same mailbox, as Google writes it
    $member = gdpMember(with: ['email' => $own, 'email_verified_at' => $proved ? now() : null]);
    SocialIdentity::query()->create([...['user_id' => $member->id, 'provider' => 'google', 'sub' => 'gdp-sub', 'email' => $google], ...$link]);
    $kept = SocialIdentity::query()->get()->toArray();

    $asked = gdpAsked(gdpStart($this, $member, gdpPickCode()));
    expect($asked['login_hint'] ?? null)->toBe($suggested ? $google : null)
        ->and($asked['scope'])->toBe('https://www.googleapis.com/auth/drive.file')->and($asked['prompt'])->toBe('consent')
        ->and(SocialIdentity::query()->get()->toArray())->toBe($kept);
})->with([
    'the proved address' => [[], true, true],
    'an address nobody proved' => [[], false, false],
    'another address' => [['email' => 'another@example.test'], true, false],
    'no address kept' => [['email' => null], true, false],
    'another provider' => [['provider' => 'facebook'], true, false],
]);

it('asks Google for the same as before for every other purpose', function (string $purpose, array $own): void {
    $url = app(OAuthFlow::class)->authorizeUrl('google', $purpose, 'id', 'https://console.test/oauth/callback', 's');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $asked);

    expect($asked)->toBe(['client_id' => 'id', 'redirect_uri' => 'https://console.test/oauth/callback', 'response_type' => 'code', ...$own]);
})->with([
    'sign-in' => ['login', ['scope' => 'openid email profile', 'state' => 's', 'access_type' => 'offline', 'prompt' => 'consent']],
    'link' => ['connect', ['scope' => 'openid email profile', 'state' => 's', 'access_type' => 'offline', 'prompt' => 'consent']],
    'mailbox' => ['email', ['scope' => 'openid email https://mail.google.com/', 'state' => 's', 'access_type' => 'offline', 'prompt' => 'consent']],
    'sign-up' => ['signup', ['scope' => 'openid email profile', 'state' => 's', 'prompt' => 'select_account']],
]);

it('is no purpose of the shared start', function (): void {
    gdpSignInKeys();

    expect(config('oauth.providers.google.supports'))->toBe(['login', 'email', 'connect', 'signup']);
    parse_str((string) parse_url((string) $this->get('http://a.test/admin/oauth/google/start?purpose=drive_pick')->headers->get('Location'), PHP_URL_QUERY), $asked);
    expect($asked['client_id'])->toBe('sign-in-app')->and($asked['scope'])->toBe('openid email profile')->and($asked)->not->toHaveKey('trigger_onepick');
});

it('is not found while the source is not ready', function (?array $row): void {
    DB::connection('pgsql_admin')->table('platform_settings')->delete();
    gdpSignInKeys(); // the app people sign in with never stands in
    if ($row !== null) {
        gdpKeys($row);
    }

    gdpStart($this, gdpMember(), $code = gdpPickCode())->assertNotFound();
    expect(app(PictureSources::class)->driveReady())->toBeFalse()->and(Cache::has('media-pick:'.PickTickets::keyOf($code)))->toBeFalse();
})->with([
    'no keys' => [null],
    'switched off' => [['drive' => false]],
    'no switch' => [['drive' => null]],
    'no client id' => [['client_id' => '']],
    'no secret' => [['client_secret' => '']],
    'a secret the settings key cannot read' => [['client_secret' => 'not-encrypted']],
]);

it('never signs anyone in with the picture keys', function (): void {
    expect(app(PictureSources::class)->driveReady())->toBeTrue()
        ->and(app(SocialAuth::class)->sharedReady('google'))->toBeFalse()
        ->and(app(SocialAuth::class)->config('google'))->toBeNull();
    $this->get('http://a.test/admin/oauth/google/start?purpose=login')->assertRedirectContains('/admin/login');
});

it('refuses a member without the right to add pictures, and a guest', function (): void {
    $code = gdpPickCode();
    gdpStart($this, gdpMember(['media.view']), $code)->assertForbidden();
    gdpStart($this, gdpMember(sites: [2]), $code)->assertForbidden();
    auth()->logout();
    $this->post('http://a.test/admin/media/sources/drive', ['pick' => $code])->assertRedirectContains('/admin/login');

    expect(Cache::has('media-pick:'.PickTickets::keyOf($code)))->toBeFalse();
});

it('refuses a support session', function (): void {
    $member = gdpMember();
    $code = gdpPickCode();
    $this->actingAs($member)->withSession(gdpSupport($member))->post('http://a.test/admin/media/sources/drive', ['pick' => $code])->assertForbidden();

    expect(Cache::has('media-pick:'.PickTickets::keyOf($code)))->toBeFalse();
});

it('refuses a paused website', function (): void {
    $code = gdpPickCode();
    $member = gdpMember();
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused']);
    gdpStart($this, $member, $code)->assertForbidden();

    expect(Cache::has('media-pick:'.PickTickets::keyOf($code)))->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('status'))->toBe('paused');
});

it('takes only what is shaped as a pick code, once', function (): void {
    $member = gdpMember();
    foreach ([null, '', 'short', str_repeat('a', 39).'-', str_repeat('a', 41), str_repeat('a', 20)."\n".str_repeat('a', 20), ['x']] as $bad) {
        $this->actingAs($member)->post('http://a.test/admin/media/sources/drive', ['pick' => $bad])->assertNotFound();
    }
    $code = gdpPickCode();
    gdpAsked(gdpStart($this, $member, $code));
    gdpStart($this, $member, $code)->assertNotFound();
});

it('keeps the folder of this website the pictures are for, and refuses any other', function (): void {
    $member = gdpMember();
    $folder = fn (int $site, string $slug): int => app(Tenancy::class)->enter($site, fn (): int => MediaFolder::query()->create(['name' => $slug, 'slug' => $slug])->id);
    $own = $folder(1, 'gdp-cua-minh');
    $folder(2, 'gdp-website-khac');
    $leaving = $folder(1, 'gdp-dang-xoa');
    Cache::put('media:folder-deleting:1:'.$leaving, 1, 60);
    expect(DeleteLargeMediaFolder::pending(1, $leaving))->toBeTrue();

    gdpAsked(gdpStart($this, $member, $code = gdpPickCode(), ['folder' => 'gdp-cua-minh']));
    expect(gdpTicket($member, $code)?->folderId)->toBe($own);
    foreach (['gdp-website-khac', 'gdp-dang-xoa', 'khong-co', ['gdp-cua-minh']] as $slug) {
        gdpStart($this, $member, $refused = gdpPickCode(), ['folder' => $slug])->assertNotFound();
        expect(gdpTicket($member, $refused))->toBeNull();
    }
});

it('answers a start it does not take with the small page of a pick that brought nothing back', function (Closure $form, bool $keys): void {
    if (! $keys) {
        gdpKeys(['client_id' => '']);
    }
    $answer = $this->actingAs(gdpMember())->post('http://a.test/admin/media/sources/drive', $form())->assertNotFound();

    $answer->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSee(__('media.drive_back_fail'))->assertSee(__('media.drive_back_fail_text'))->assertSee('id="drive-close"', false)
        ->assertDontSee(__('media.drive_back_ok'));
    expect((string) $answer->headers->get('Cache-Control'))->toContain('no-store');
})->with([
    'no code' => [fn (): array => [], true],
    'a code used before' => [function (): array {
        gdpAsked(gdpStart(test(), gdpMember(), $code = gdpPickCode()));

        return ['pick' => $code];
    }, true],
    'a folder that is not there' => [fn (): array => ['pick' => gdpPickCode(), 'folder' => 'khong-co'], true],
    'no keys of the platform' => [fn (): array => ['pick' => gdpPickCode()], false],
]);

it('counts the starts of a member', function (): void {
    $member = gdpMember();
    foreach (range(1, 10) as $ignored) {
        gdpAsked(gdpStart($this, $member, gdpPickCode()));
    }
    gdpStart($this, $member, gdpPickCode())->assertTooManyRequests();
    gdpAsked(gdpStart($this, gdpMember(), gdpPickCode()));
});

// ── the ticket ──────────────────────────────────────────────────────────────────────────

it('has a ticket only for the member, the website and the session it was opened for', function (): void {
    $member = gdpMember(sites: [1, 2]);
    gdpAsked(gdpStart($this, $member, $code = gdpPickCode()));

    expect(gdpTicket($member, $code)?->state)->toBe(PickState::Waiting)
        ->and(gdpTicket($member, $code)?->source)->toBe('drive')
        ->and(gdpTicket(gdpMember(), $code))->toBeNull()
        ->and(gdpTicket($member, $code, site: 2))->toBeNull()
        ->and(gdpTicket($member, $code, session: str_repeat('t', 40)))->toBeNull()
        ->and(gdpTicket($member, gdpPickCode()))->toBeNull();
    $member->forceFill(['password' => 'another-password-2026'])->save();
    expect(gdpTicket($member->fresh(), $code))->toBeNull();
});

it('ends a ticket after thirty minutes, or with its access token when that is sooner', function (): void {
    $this->freezeSecond();
    $member = gdpMember();
    [$early, $late] = [gdpPickCode(), gdpPickCode()];
    gdpIn($member, function (PickTickets $tickets, Request $request) use ($early, $late): void {
        foreach ([$early => 600, $late => 3599] as $code => $seconds) {
            expect($tickets->open($request, $code, 'drive', null))->toBeTrue()
                ->and($tickets->ready($tickets->ofCode($request, $code), GDP_TOKEN, $seconds, GDP_IDS))->toBeTrue();
        }
    });

    $this->travel(599)->seconds();
    expect(gdpTicket($member, $early)?->state)->toBe(PickState::Ready);
    $this->travel(1)->seconds();
    expect(gdpTicket($member, $early))->toBeNull()->and(gdpTicket($member, $late)?->idAt(1))->toBe(GDP_IDS[1]);
    $this->travel(20 * 60)->seconds();
    expect(gdpTicket($member, $late))->toBeNull();
});

it('settles a ticket once and never brings back one that was forgotten', function (): void {
    gdpIn(gdpMember(), function (PickTickets $tickets, Request $request): void {
        $tickets->open($request, $code = gdpPickCode(), 'drive', null);
        $waiting = $tickets->ofCode($request, $code);
        expect($waiting->idAt(0))->toBeNull()
            ->and($tickets->cancel($waiting))->toBeTrue()
            ->and($tickets->ready($waiting, GDP_TOKEN, 3599, GDP_IDS))->toBeFalse()
            ->and($tickets->ofCode($request, $code)?->state)->toBe(PickState::Cancelled);

        $tickets->open($request, $gone = gdpPickCode(), 'drive', null);
        $waiting = $tickets->ofCode($request, $gone);
        $tickets->forget($waiting);
        expect($tickets->ready($waiting, GDP_TOKEN, 3599, GDP_IDS))->toBeFalse()->and($tickets->ofCode($request, $gone))->toBeNull()
            // nor does its code begin another pick, while an answer to the first may still be on its way
            ->and($tickets->open($request, $gone, 'drive', null))->toBeFalse()->and($tickets->ofCode($request, $gone))->toBeNull();
    });
});

// ── the callback ────────────────────────────────────────────────────────────────────────

it('hands the answer to the website without asking Google anything', function (): void {
    [$return] = gdpThroughGoogle($this, $member = gdpMember(), $code = gdpPickCode());

    expect($return)->not->toContain(GDP_IDS[0])->not->toContain('code=');
    gdpAssertNotExchanged($member, $code);
});

it('never hands the answer to an address that is no website', function (string $origin): void {
    Cache::put('oauth-state:the-state', ['origin' => $origin, 'provider' => 'google', 'purpose' => 'drive_pick', 'verifier' => 'v', 'user_id' => 1, 'nonce' => 'n', 'ticket' => 't'], 600);

    expect((string) gdpCallback($this, 'the-state')->headers->get('Location'))->toBe('http://'.config('tenancy.platform_host').'/login?oauth_error=failed');
    Http::assertNothingSent();
})->with(['a stranger' => ['https://evil.example'], 'the console' => [fn (): string => 'http://'.config('tenancy.platform_host')]]);

it('sends no browser on to Google\'s answer twice, nor after twenty minutes', function (): void {
    $member = gdpMember();
    $used = gdpAsked(gdpStart($this, $member, gdpPickCode()))['state'];
    gdpCallback($this, $used)->assertRedirectContains('/admin/media/sources/return?token=');
    gdpCallback($this, $used)->assertRedirect('http://a.test/admin/media/sources/return');

    // another request that found the state before the first one forgot it gets nothing either
    $kept = Cache::get('oauth-state:'.($twice = gdpAsked(gdpStart($this, $member, gdpPickCode()))['state']));
    gdpCallback($this, $twice)->assertRedirectContains('/admin/media/sources/return?token=');
    gdpCallback($this, $twice.':used');
    Cache::put('oauth-state:'.$twice, $kept, 600);
    gdpCallback($this, $twice)->assertRedirect('http://a.test/admin/media/sources/return');

    [$slow, $late] = [gdpStart($this, $member, gdpPickCode()), gdpStart($this, $member, $code = gdpPickCode())];
    $this->travel(19)->minutes();
    gdpCallback($this, gdpAsked($slow)['state'])->assertRedirectContains('/admin/media/sources/return?token=');
    $this->travel(2)->minutes();
    gdpCallback($this, gdpAsked($late)['state'])->assertRedirect('http://a.test/admin/media/sources/return');
    // that page has nothing to end, and the pick is over once no answer can come
    gdpBack($this, $member, 'http://a.test/admin/media/sources/return', null)->assertOk()->assertSee('Chưa nhận được ảnh.');
    gdpAssertNotExchanged($member, $code);
    $this->travel(122)->seconds();
    expect(gdpTicket($member, $code))->toBeNull();
});

it('keeps a pick whose files were chosen past the time one may wait', function (): void {
    $member = gdpMember();
    $code = gdpPickCode();
    gdpIn($member, function (PickTickets $tickets, Request $request) use ($code): void {
        $tickets->open($request, $code, 'drive', null);
        $tickets->ready($tickets->ofCode($request, $code), GDP_TOKEN, 3599, GDP_IDS);
    });
    $this->travel(25)->minutes();
    expect(gdpTicket($member, $code)?->state)->toBe(PickState::Ready);
    $this->travel(6)->minutes();
    expect(gdpTicket($member, $code))->toBeNull();
});

it('keeps the browser\'s nonce past the slowest pick, and a sign-in at ten minutes', function (): void {
    $this->freezeSecond();
    gdpSignInKeys();
    $slowest = now()->getTimestamp() + 1200 + OAuthRoundTrip::RETURN_TTL;
    $signIn = $this->get('http://a.test/admin/oauth/google/start?purpose=login');
    // one cookie for every flow of the browser: a sign-in in another tab must not shorten a pick's
    foreach ([$signIn, gdpStart($this, gdpMember(), gdpPickCode())] as $start) {
        expect($start->getCookie('oauth_login_nonce')?->getExpiresTime())->toBeGreaterThan($slowest);
    }

    parse_str((string) parse_url((string) $signIn->headers->get('Location'), PHP_URL_QUERY), $asked);
    $this->travel(601)->seconds();
    expect(Cache::get('oauth-state:'.$asked['state']))->toBeNull();
});

// ── the way back ────────────────────────────────────────────────────────────────────────

it('exchanges the code once, for the member who began, and keeps the access token and the files', function (): void {
    gdpGoogle();
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode());

    gdpBack($this, $member, $return, $nonce)->assertOk()->assertViewHas('received', true)->assertCookieExpired('oauth_login_nonce');
    gdpBack($this, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);

    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/token'
        && $request['code'] === GDP_CODE && $request['client_id'] === GDP_CLIENT && $request['client_secret'] === GDP_SECRET
        && $request['redirect_uri'] === OAuthFlow::callbackUrl() && strlen((string) $request['code_verifier']) === 64);
    $ticket = gdpTicket($member, $code);
    expect($ticket?->state)->toBe(PickState::Ready)->and($ticket->accessToken)->toBe(GDP_TOKEN)
        ->and($ticket->ids)->toBe(GDP_IDS)->and($ticket->chosen)->toBe(2)
        ->and($ticket->idAt(0))->toBe(GDP_IDS[0])->and($ticket->idAt(2))->toBeNull()->and($ticket->idAt(-1))->toBeNull()
        // what would outlive the pick is not kept anywhere
        ->and(SecretCipher::decrypt((string) Cache::get('media-pick:'.PickTickets::keyOf($code))))->toContain(GDP_TOKEN)->not->toContain(GDP_REFRESH);
});

it('keeps only ids shaped as Google\'s, each once, twenty of them too', function (): void {
    gdpGoogle();
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode(), ['code' => GDP_CODE,
        'picked_file_ids' => implode(',', [GDP_IDS[0], 'short', '../../drive/v3/about', GDP_IDS[0], '', GDP_IDS[1]."\n", ' '.GDP_IDS[1], str_repeat('a', 129), GDP_IDS[1]])]);
    gdpBack($this, $member, $return, $nonce);
    expect(gdpTicket($member, $code)?->ids)->toBe(GDP_IDS)->and(gdpTicket($member, $code)?->chosen)->toBe(2);

    $ids = array_map(fn (int $n): string => sprintf('1drive-file-%03d', $n), range(1, 20));
    [$return, $nonce] = gdpThroughGoogleAgain($this, $member, $code = gdpPickCode(), $ids);
    gdpBack($this, $member, $return, $nonce);
    expect(gdpTicket($member, $code)?->ids)->toBe($ids)->and(gdpTicket($member, $code)?->chosen)->toBe(20);
});

it('refuses a pick of more than twenty files whole, exchanging nothing', function (int $picked): void {
    // answered, so that a request made all the same is counted
    gdpGoogle();
    $member = gdpMember();
    $ids = array_map(fn (int $n): string => sprintf('1drive-file-%03d', $n), range(1, $picked));
    // the same file named twice is one file
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode(), ['code' => GDP_CODE, 'picked_file_ids' => implode(',', [...$ids, $ids[0]])]);
    gdpBack($this, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);

    Http::assertNothingSent();
    $ticket = gdpTicket($member, $code);
    expect($ticket?->state)->toBe(PickState::Failed)->and($ticket->reason)->toBe('too_many')->and($ticket->chosen)->toBe($picked)
        ->and($ticket->ids)->toBe([])->and($ticket->accessToken)->toBeNull()->and($ticket->idAt(0))->toBeNull();
})->with([21, 26]);

/**
 * As gdpThroughGoogle(), after an earlier pick of the same test was exchanged.
 *
 * @param  list<string>  $ids
 * @return array{0: string, 1: string}
 */
function gdpThroughGoogleAgain(object $test, User $member, string $code, array $ids): array
{
    $start = gdpStart($test, $member, $code);
    $return = (string) gdpCallback($test, gdpAsked($start)['state'], ['code' => GDP_CODE, 'picked_file_ids' => implode(',', $ids)])->headers->get('Location');

    return [$return, (string) $start->getCookie('oauth_login_nonce')?->getValue()];
}

it('says a pick was cancelled, or failed at Google, without exchanging anything', function (array $answer, PickState $state, ?string $reason): void {
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode(), $answer);
    expect($return)->not->toContain('error');

    gdpBack($this, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);
    Http::assertNothingSent();
    expect(gdpTicket($member, $code)?->state)->toBe($state)->and(gdpTicket($member, $code)?->reason)->toBe($reason)->and(gdpTicket($member, $code)?->accessToken)->toBeNull();
})->with([
    'closed at Google' => [['error' => 'access_denied'], PickState::Cancelled, null],
    'no file chosen' => [['code' => GDP_CODE, 'picked_file_ids' => ''], PickState::Cancelled, null],
    'no file named' => [['code' => GDP_CODE], PickState::Cancelled, null],
    'refused by an organisation' => [['error' => 'admin_policy_enforced', 'code' => GDP_CODE, 'picked_file_ids' => GDP_IDS[0]], PickState::Failed, 'organisation'],
    'open to one organisation only' => [['error' => 'org_internal'], PickState::Failed, 'organisation'],
    'another error of Google\'s' => [['error' => 'server_error'], PickState::Failed, 'provider'],
    'an error in the words of this side' => [['error' => 'organisation'], PickState::Failed, 'provider'],
    'no code' => [['picked_file_ids' => GDP_IDS[0]], PickState::Failed, 'provider'],
    'a code that is no text' => [['code' => "4/\xC3\x28", 'picked_file_ids' => GDP_IDS[0]], PickState::Failed, 'provider'],
    'a list that is no text' => [['code' => GDP_CODE, 'picked_file_ids' => "\xC3\x28"], PickState::Cancelled, null],
]);

it('exchanges nothing when the source was switched off meanwhile', function (): void {
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode());
    gdpKeys(['drive' => false]);
    gdpBack($this, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);

    Http::assertNothingSent();
    expect(gdpTicket($member, $code)?->reason)->toBe('not_ready');
});

it('exchanges nothing in another browser, session or website, nor for another member', function (Closure $changed): void {
    $member = gdpMember(sites: [1, 2]);
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode());
    $changed($this, $member, $return, $nonce);

    gdpAssertNotExchanged($member, $code);
})->with([
    'no nonce' => [fn ($test, User $member, string $return) => gdpBack($test, $member, $return, null)->assertOk()->assertViewHas('received', false)],
    'another nonce' => [fn ($test, User $member, string $return) => gdpBack($test, $member, $return, 'another-nonce')->assertOk()->assertViewHas('received', false)],
    // the same password hash, so that the session itself is not what ends it
    'another member' => [fn ($test, User $member, string $return, string $nonce) => gdpBack($test, gdpMember(with: ['password' => $member->getRawOriginal('password')]), $return, $nonce)->assertOk()->assertViewHas('received', false)],
    'another session' => [function ($test, User $member, string $return, string $nonce): void {
        $test->flushSession();
        $test->withCookie(config('session.cookie'), str_repeat('t', 40));
        gdpBack($test, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);
    }],
    'another website' => [fn ($test, User $member, string $return, string $nonce) => gdpBack($test, $member, str_replace('a.test', 'b.test', $return), $nonce)],
    'a guest' => [function ($test, User $member, string $return, string $nonce): void {
        auth()->logout();
        $test->flushSession();
        $test->withCookie('oauth_login_nonce', $nonce)->get($return)->assertOk()->assertViewHas('received', false);
    }],
    'a support session' => [fn ($test, User $member, string $return, string $nonce) => $test->withSession(gdpSupport($member))->withCookie('oauth_login_nonce', $nonce)->get($return)->assertOk()->assertViewHas('received', false)],
    'a paused website' => [function ($test, User $member, string $return, string $nonce): void {
        DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused']);
        gdpBack($test, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);
    }],
    'the right lost' => [function ($test, User $member, string $return, string $nonce): void {
        app(Tenancy::class)->enter(1, fn () => $member->roles()->detach());
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TeamContext::class)->forget();
        gdpBack($test, $member->fresh(), $return, $nonce)->assertOk()->assertViewHas('received', false);
    }],
    'a website that now asks for the authenticator app' => [function ($test, User $member, string $return, string $nonce): void {
        app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('admin_access', 'require_authenticator', ['enabled' => true]));
        gdpBack($test, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);
    }],
]);

it('exchanges nothing for a pick that is already over', function (string $ended): void {
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode());
    gdpIn($member, function (PickTickets $tickets, Request $request) use ($code, $ended): void {
        $ticket = $tickets->ofCode($request, $code);
        match ($ended) {
            'cancelled' => $tickets->cancel($ticket),
            'failed' => $tickets->fail($ticket, PickTicket::PROVIDER),
            'ready' => $tickets->ready($ticket, 'ya29.the-first-token', 3599, [GDP_IDS[0]]),
        };
    });
    // answered, so that a request made all the same is counted
    gdpGoogle();
    gdpBack($this, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);

    Http::assertNothingSent();
    expect(gdpTicket($member, $code)?->state->value)->toBe($ended);
})->with(['cancelled', 'failed', 'ready']);

it('exchanges nothing for a ticket of another source', function (): void {
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, gdpPickCode());
    $other = gdpPickCode();
    gdpIn($member, fn (PickTickets $tickets, Request $request): bool => $tickets->open($request, $other, 'another-source', null));
    $data = (array) OAuthRoundTrip::take(substr($return, -48));
    gdpGoogle();
    gdpBack($this, $member, 'http://a.test/admin/media/sources/return?token='.OAuthRoundTrip::hold([...$data, 'ticket' => PickTickets::keyOf($other)]), $nonce)->assertOk()->assertViewHas('received', false);

    gdpAssertNotExchanged($member, $other);
});

it('exchanges nothing once the member signs in another way', function (array $change): void {
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode());
    $member->forceFill($change)->save();
    gdpBack($this, $member->fresh(), $return, $nonce);

    Http::assertNothingSent();
    expect(gdpTicket($member->fresh(), $code))->toBeNull();
})->with(['another password' => [['password' => 'another-password-2026']], 'another address' => [['email' => 'gdp-moved-'.bin2hex(random_bytes(6)).'@example.test']]]);

it('exchanges nothing when one fact of the answer is not the start\'s', function (array $over, bool $exchanged): void {
    gdpGoogle();
    $member = gdpMember(sites: [1, 2]);
    gdpAsked(gdpStart($this, $member, $code = gdpPickCode()));
    $token = OAuthRoundTrip::hold([...[
        'origin' => 'http://a.test', 'site' => 1, 'provider' => 'google', 'purpose' => 'drive_pick', 'user_id' => $member->id,
        'account' => $member->signInFingerprint(), 'nonce' => hash('sha256', 'gdp-nonce'), 'ticket' => PickTickets::keyOf($code),
        'code' => GDP_CODE, 'verifier' => 'v', 'picked_file_ids' => GDP_IDS[0],
    ], ...$over]);
    gdpBack($this, $member, 'http://a.test/admin/media/sources/return?token='.$token, 'gdp-nonce')->assertOk()->assertViewHas('received', $exchanged);

    if ($exchanged) {
        Http::assertSentCount(1);

        return;
    }
    gdpAssertNotExchanged($member, $code);
})->with([
    'all as it was' => [[], true],
    'the host' => [['origin' => 'http://b.test'], false],
    'the website' => [['site' => 2], false],
    'the member' => [['user_id' => 999_999], false],
    'how they sign in' => [['account' => 'another'], false],
    'no account' => [['account' => null], false],
    'the purpose' => [['purpose' => 'connect'], false],
    'the provider' => [['provider' => 'microsoft'], false],
    'the nonce' => [['nonce' => hash('sha256', 'another')], false],
    'the ticket' => [['ticket' => null], false],
]);

it('signs nobody in with the answer to a pick', function (string $end): void {
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode());
    auth()->logout();
    $this->flushSession();
    $this->withCookie('oauth_login_nonce', $nonce)->get(str_replace('media/sources/return', $end, $return))->assertRedirectContains('http://a.test/admin/login');

    $this->assertGuest();
    expect(PassedFirstStep::member())->toBeNull()->and(SocialIdentity::query()->count())->toBe(0);
    gdpAssertNotExchanged($member, $code);
})->with(['the end of a sign-in' => 'oauth/finish', 'the end of a link' => 'oauth/return']);

it('links no account with the answer to a pick', function (): void {
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode());
    gdpBack($this, $member, str_replace('media/sources/return', 'oauth/return', $return), $nonce)->assertRedirectContains('oauth_error=failed');

    expect(SocialIdentity::query()->count())->toBe(0);
    gdpAssertNotExchanged($member, $code);
});

// ── secrets ─────────────────────────────────────────────────────────────────────────────

it('reports a failed exchange without the code, the secret or Google\'s words', function (Closure $google, string $said): void {
    $google();
    $lines = [];
    gdpCollectLog($lines);
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode());
    gdpBack($this, $member, $return, $nonce)->assertOk()->assertViewHas('received', false);

    $ticket = gdpTicket($member, $code);
    $kept = SecretCipher::decrypt((string) Cache::get('media-pick:'.PickTickets::keyOf($code)));
    expect($ticket?->state)->toBe(PickState::Failed)->and($ticket->reason)->toBe('exchange')->and($ticket->accessToken)->toBeNull()
        ->and(implode("\n", $lines))->toContain($said);
    foreach ([GDP_SECRET, GDP_CODE, GDP_TOKEN, 'Google says'] as $hidden) {
        expect(implode("\n", $lines))->not->toContain($hidden)->and($kept)->not->toContain($hidden);
    }
})->with([
    'a refusal that repeats what it was sent' => [fn () => gdpGoogle(['error' => 'invalid_grant', 'error_description' => 'Google says '.GDP_CODE.' '.GDP_SECRET], 400), 'HTTP 400, invalid_grant'],
    'an error code of its own' => [fn () => gdpGoogle(['error' => GDP_SECRET], 500), 'HTTP 500, unnamed error'],
    'no answer' => [fn () => Http::fake(fn () => throw new ConnectionException('Google says '.GDP_SECRET)), 'ConnectionException'],
    'no access token' => [fn () => gdpGoogle(['refresh_token' => GDP_TOKEN]), 'without an access token'],
]);

it('leaves no secret, code or access token in clear in the log, an address, the database or the cache', function (): void {
    gdpGoogle();
    $lines = [];
    gdpCollectLog($lines);
    $member = gdpMember();
    $places = [];
    $start = gdpStart($this, $member, $code = gdpPickCode());
    $back = gdpCallback($this, gdpAsked($start)['state']);
    $places['cache on the way back'] = gdpCacheDump();
    $end = gdpBack($this, $member, (string) $back->headers->get('Location'), (string) $start->getCookie('oauth_login_nonce')?->getValue());
    expect(gdpTicket($member, $code)?->accessToken)->toBe(GDP_TOKEN);

    $places['cache at the end'] = gdpCacheDump();
    $places['log'] = implode("\n", $lines);
    $places['addresses'] = implode("\n", array_map(fn (TestResponse $r): string => (string) $r->headers->get('Location').$r->getContent(), [$start, $back, $end]));
    $places['database'] = json_encode(array_map(fn (string $table): array => DB::connection('pgsql_admin')->table($table)->get()->all(), ['platform_settings', 'audit_logs']), JSON_THROW_ON_ERROR);
    foreach ($places as $where => $text) {
        foreach ([GDP_SECRET, GDP_CODE, GDP_TOKEN, GDP_REFRESH, $code] as $hidden) {
            expect(str_contains(str_replace('\\/', '/', $text), $hidden))->toBeFalse($where.' holds '.$hidden);
        }
    }
});

// ── the screen ──────────────────────────────────────────────────────────────────────────

/** The source grid's Google Drive button, on the media library's upload panel. */
function gdpTile(User $member): ?Element
{
    $html = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($member)->test(Library::class)->call('openUpload')->html());

    return HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[wire\\:key="mp-src-gdrive"] > button');
}

it('opens the Google Drive tile while the source is ready, and that tile alone', function (): void {
    $member = gdpMember();
    $tile = gdpTile($member);
    expect($tile?->hasAttribute('disabled'))->toBeFalse()->and($tile->getAttribute('wire:click'))->toBe("openPickerSource('gdrive')")
        // Google's window opens in the click itself, before the click asks the server (.capture)
        ->and($tile->getAttribute('x-data'))->toBe('pickerDriveTile')->and($tile->getAttribute('x-on:click.capture'))->toBe('open()');

    $html = app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($member)->test(Library::class)->call('openUpload')->html());
    $shut = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.mp-srcstrip button[disabled]');
    expect($shut->length)->toBe(4);
});

it('keeps the tile shut and refuses the source while it is not ready', function (array $keys): void {
    gdpKeys($keys);
    $member = gdpMember();
    expect(gdpTile($member)?->hasAttribute('disabled'))->toBeTrue();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($member)->test(Library::class)->call('openUpload')
        ->call('openPickerSource', 'gdrive')->assertStatus(404));
})->with(['switched off' => [['drive' => false]], 'no keys' => [['client_id' => '']]]);

it('refuses the source without the right to add pictures, and in a support session', function (): void {
    $viewer = gdpMember(['media.view']);
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($viewer)->test(Editor::class)->call('openImagePicker', 'gallery')
        ->call('openPickerSource', 'gdrive')->assertForbidden());

    $member = gdpMember();
    // a Livewire test's requests carry no session of their own
    $session = app('session.store');
    request()->setLaravelSession($session);
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    auth()->login($member);
    app(Tenancy::class)->enter(1, fn () => app(SupportSession::class)->start($member, $member, 1, 'Kiểm tra', now()->addMinutes(30)));
    expect(gdpTile($member)?->hasAttribute('disabled'))->toBeTrue();
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($member)->test(Library::class)->call('openUpload')
        ->call('openPickerSource', 'gdrive')->assertForbidden());
});

it('draws the pane in the picker dialog and in the media library', function (string $host): void {
    app()->setLocale('vi');
    // the dialog's host is the product editor, which asks for the catalog's rights
    enableCatalog();
    $member = gdpMember(['media.view', 'media.upload', 'catalog.view', 'catalog.manage']);
    $html = app(Tenancy::class)->enter(1, function () use ($member, $host): string {
        $page = $host === 'dialog'
            ? Livewire::actingAs($member)->test(Editor::class)->call('openImagePicker', 'editor')->call('setPickerTab', 'upload')
            : Livewire::actingAs($member)->test(Library::class)->call('openUpload');

        return $page->call('openPickerSource', 'gdrive')->assertSet('pickerSource', 'gdrive')->html();
    });
    $doc = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $pane = $doc->querySelector('[data-picker-gdrive]');

    expect($pane?->getAttribute('x-data'))->toBe('pickerGdrive')->and($pane->hasAttribute('wire:ignore'))->toBeTrue()
        ->and($pane->getAttribute('data-start-url'))->toBe(route('admin.media.sources.drive'))
        ->and($pane->getAttribute('data-unloaded'))->toBe(__('media.drive_err_stopped')) // said when its code does not load
        ->and($doc->querySelector('button[wire\\:click="backToPickerSources"]'))->not->toBeNull()
        ->and(json_decode((string) $pane->getAttribute('data-labels'), true)['notStarted'] ?? null)->toBe(__('media.drive_err_not_started'))
        ->and(trim((string) $pane->querySelector('[data-gd-state="start"] h3')?->textContent))->toBe(__('media.drive_title'))
        ->and($html)->not->toContain(GDP_CLIENT)->not->toContain(GDP_SECRET)
        // a picture field takes pictures only, and says so
        ->and($pane->getAttribute('data-pictures-only'))->toBe($host === 'dialog' ? '1' : '')
        // the limits with the switch on and off, the switch on, and what it does
        ->and(trim((string) $pane->querySelector('[data-rz-hint="on"]:not([hidden])')?->textContent))->toBe($host === 'dialog'
            ? 'Mỗi lần chọn tối đa 20 tệp · JPG, PNG, WebP hoặc GIF · ảnh lớn được tự thu nhỏ · GIF và ảnh động tối đa 10 MB'
            : 'Mỗi lần chọn tối đa 20 tệp · JPG, PNG, WebP, GIF hoặc PDF · ảnh lớn được tự thu nhỏ · GIF, PDF và ảnh động tối đa 10 MB')
        ->and(trim((string) $pane->querySelector('[data-rz-hint="off"][hidden]')?->textContent))->toBe($host === 'dialog'
            ? 'Mỗi lần chọn tối đa 20 tệp · JPG, PNG, WebP hoặc GIF · tối đa 10 MB mỗi tệp'
            : 'Mỗi lần chọn tối đa 20 tệp · JPG, PNG, WebP, GIF hoặc PDF · tối đa 10 MB mỗi tệp')
        ->and(trim((string) $pane->querySelector('[data-gd-state="start"] > .mp-rz > button[role="switch"][aria-checked="true"][aria-describedby="mp-rz-note"]')?->textContent))->toBe('Tự thu nhỏ ảnh lớn')
        ->and(trim((string) $pane->querySelector('#mp-rz-note')?->textContent))->toEndWith($host === 'dialog' ? 'Ảnh động giữ nguyên.' : 'Ảnh động và PDF giữ nguyên.')
        ->and($pane->getAttribute('data-picture-url'))->toBe(route('admin.media.sources.picture'))
        ->and($pane->getAttribute('data-max-bytes'))->toBe('10485760');
})->with(['dialog', 'library']);

it('has a sentence for each reason a file of the pick did not come', function (): void {
    foreach ((new ReflectionClass(DriveFileRefusedException::class))->getReflectionConstants() as $reason) {
        if ($reason->getDeclaringClass()->getName() === DriveFileRefusedException::class) {
            expect((new DriveFileRefusedException((string) $reason->getValue()))->userMessage())->not->toStartWith('media.');
        }
    }
});

it('answers the way back with a page that only says whether the files arrived', function (bool $arrived): void {
    gdpGoogle();
    $member = gdpMember();
    [$return, $nonce] = gdpThroughGoogle($this, $member, $code = gdpPickCode(), $arrived ? [] : ['error' => 'access_denied']);
    $token = substr($return, -48);

    $page = gdpBack($this, $member, $return, $nonce)->assertOk()->assertCookieExpired('oauth_login_nonce')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertSee($arrived ? 'Đã nhận ảnh.' : 'Chưa nhận được ảnh.')->assertSee('Đóng cửa sổ')
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false)->assertSee('<html lang="vi"', false)
        ->assertSee("history.replaceState(null, '', location.pathname + '".($arrived ? '?done=1' : '')."')", false)
        ->assertSee(sprintf('<div class="mp-gstate gap-3" role="%s">', $arrived ? 'status' : 'alert'), false)->assertSee("channel.postMessage('back')", false);

    expect((string) $page->headers->get('Cache-Control'))->toContain('no-store');
    foreach ([$token, $code, GDP_TOKEN, GDP_CODE, GDP_IDS[0], $member->email] as $hidden) {
        expect((string) $page->getContent())->not->toContain($hidden);
    }
    expect((string) $page->getContent())->not->toContain('resources/js/app')
        // what the picker says once it holds the files of this very pick, and no other, closes the window
        ->toContain("var pick = '".($arrived ? hash('sha256', $code) : '')."';");
})->with(['received' => true, 'not received' => false]);

it('answers a guest with the same page', function (): void {
    $this->get('http://a.test/admin/media/sources/return?token='.str_repeat('x', 48))->assertOk()
        ->assertViewHas('received', false)->assertHeader('Referrer-Policy', 'no-referrer')->assertSee('Chưa nhận được ảnh.');
});

it('says the same when the page of a pick that ended well is loaded again', function (): void {
    $return = 'http://a.test/admin/media/sources/return';

    $this->get($return.'?done=1')->assertOk()->assertSee('Đã nhận ảnh.')->assertSee("var pick = '';", false);
    $this->get($return)->assertOk()->assertSee('Chưa nhận được ảnh.');
    $this->get($return.'?done=1&token='.str_repeat('x', 48))->assertOk()->assertSee('Chưa nhận được ảnh.');
});
