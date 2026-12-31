<?php

use App\Modules\Admin\Http\Middleware\KeepFlashOnNavWarm;
use App\Modules\Admin\Http\Middleware\RequireUnlockedScreen;
use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Http\Middleware\ResumePausedSite;
use App\Modules\Admin\Http\Middleware\TrackSignedInDevice;
use App\Modules\Admin\Support\ScreenLock;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Identity\Actions\ConfirmIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\SignedInSession;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\SetCurrentSite;
use App\Modules\Tenancy\Support\AdminVisits;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
 * «Khóa màn hình»: while a member's session is locked, a website's admin answers it nothing but the lock
 * box until the member proves who they are. The lock is the server's, per session, and kept apart from the
 * session, so no request in flight undoes it or brings it back.
 */

const SLOCK_PASSWORD = 'scl password 123 ';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    fakePwnedVerifier();
    app()->setLocale('vi');
    // one browser: every request of a test carries the same session
    $this->withCookie(config('session.cookie'), Str::random(40))->withCredentials();
});

afterEach(function (): void {
    forgetMonitoringKeys('screen_lock');
    forgetMonitoringKeys('signed_in_device');
});

function slockMember(bool $password = true, ?string $secret = null, int $site = 1): User
{
    $user = blockLibraryUser($site, 'owner');
    $user->forceFill(['name' => 'Nguyễn Khóa', 'password' => Hash::make(SLOCK_PASSWORD)])->save();
    if ($secret !== null) {
        app(TwoFactorService::class)->enable($user, $secret, totpCode($secret, -1));
    }
    if (! $password) {
        DB::connection('pgsql_admin')->table('users')->where('id', $user->id)->update(['password' => '']);
    }
    RateLimiter::clear('confirm-identity:'.$user->id);

    return $user->fresh();
}

function slockLock(TestCase $test, User $user, string $host = 'a.test'): TestResponse
{
    return $test->actingAs($user)->postJson('http://'.$host.'/admin/session/lock', ['member' => SignedInDevices::memberTag($user)]);
}

function slockUnlock(TestCase $test, User $user, mixed $value, mixed $way = 'password', string $host = 'a.test'): TestResponse
{
    return $test->actingAs($user)->postJson('http://'.$host.'/admin/session/unlock', ['member' => SignedInDevices::memberTag($user), 'way' => $way, 'value' => $value]);
}

function slockLocked(User $user): bool
{
    return app(ScreenLock::class)->locked($user, session()->getId());
}

/** @return array<string, Route> */
function slockRoutes(): array
{
    return collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => in_array('tenant.member', $route->gatherMiddleware(), true))
        ->keyBy(fn (Route $route): string => (string) $route->getName())->all();
}

function slockSnapshot(string $html, string $name): string
{
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    foreach ($found[1] as $raw) {
        $json = html_entity_decode($raw, ENT_QUOTES);
        if ((json_decode($json, true)['memo']['name'] ?? null) === $name) {
            return $json;
        }
    }

    throw new RuntimeException("No component {$name} on the page.");
}

/** @param list<string> $snapshots */
function slockUpdate(TestCase $test, User $user, array $snapshots): TestResponse
{
    $answer = $test->actingAs($user)->withHeader('X-Livewire', '1')->postJson('http://a.test/livewire/update', [
        'components' => array_map(fn (string $snapshot): array => ['snapshot' => $snapshot, 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => [], 'metadata' => []]]], $snapshots),
    ]);
    $test->flushHeaders();

    return $answer;
}

function slockSupport(User $member): array
{
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();

    return ['support_session' => [
        'staff_id' => $staff->getKey(), 'staff_label' => 'Hỗ trợ', 'member_id' => $member->getKey(), 'reason' => 'Kiểm tra',
        'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp(), 'session_ulid' => null,
    ]];
}

// ── what a locked session is refused ──────────────────────────────────────────────────

it('refuses a locked session every route of the signed-in admin but lock and unlock', function (): void {
    $member = slockMember();
    slockLock($this, $member)->assertNoContent();
    slockLock($this, $member)->assertNoContent();   // again changes nothing
    expect(RequireUnlockedScreen::OPEN_ROUTES)->toBe(['admin.session.lock', 'admin.session.unlock']);

    $routes = array_diff_key(slockRoutes(), array_flip(RequireUnlockedScreen::OPEN_ROUTES));
    expect(count($routes))->toBeGreaterThan(60)->and(array_keys($routes))->toContain('admin.session.ping', 'admin.media.upload', 'admin.account');
    $let = [];
    foreach ($routes as $name => $route) {
        $address = 'http://a.test/'.preg_replace('/\{\w+\??\}/', '01ARZ3NDEKTSV4RRFFQ69G5FAV', $route->uri());
        $answer = $this->actingAs($member)->{strtolower($route->methods()[0])}($address);
        if ($answer->status() !== 423 || $answer->headers->get(RequireUnlockedScreen::HEADER) !== '1' || ! str_contains((string) $answer->headers->get('Cache-Control'), 'no-store')) {
            $let[$name] = $answer->status();
        }
    }
    expect($let)->toBe([]);
});

it('runs right after the check of ended sessions, before the authenticator app, on pages and updates', function (): void {
    foreach ([...array_values(slockRoutes()), app('router')->getRoutes()->getByName('livewire.update')] as $route) {
        $order = array_values(array_intersect($route->gatherMiddleware(), [TrackSignedInDevice::class, RequireUnlockedScreen::class, RequireWebsiteAuthenticator::class]));
        expect($order)->toBe([TrackSignedInDevice::class, RequireUnlockedScreen::class, RequireWebsiteAuthenticator::class]);
    }
});

it('keeps an exact list of what a website’s admin answers a locked session outside the gate', function (): void {
    $outside = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn (Route $route): bool => str_starts_with($route->uri().'/', config('admin.prefix', 'admin').'/') && $route->getDomain() === null)
        ->reject(fn (Route $route): bool => in_array(RequireUnlockedScreen::class, $route->gatherMiddleware(), true));

    // a route added outside the gate is added here on purpose
    expect($outside->map(fn (Route $route): string => (string) $route->getName())->sort()->values()->all())->toBe([
        'admin.email.not-me', 'admin.locale', 'admin.logout', 'admin.oauth.finish', 'admin.password.reset', 'admin.session.expired',
        'admin.session.state', 'admin.signup.enter', 'admin.support.enter', 'admin.verification.verify',
    ]);
});

it('answers a page with the lock box alone, and everything else with nothing', function (): void {
    $member = slockMember();
    $page = (string) $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()->getContent();
    expect($page)->toContain('data-lock-menu')->toContain('data-lock-cover')->toContain('admin-sidebar');
    slockLock($this, $member);

    $html = (string) $this->actingAs($member)->get('http://a.test/admin/account')->assertStatus(423)->getContent();
    expect($html)->toContain('data-lock-cover')->toContain('Nguyễn Khóa')->toContain('Màn hình đã khóa')->toContain('name="csrf-token" content="'.session()->token().'"')
        ->not->toContain('admin-sidebar')->not->toContain('data-lock-menu')->not->toContain('wire:snapshot')->not->toContain($member->email)
        ->and($html)->toMatch('#<title>Màn hình đã khóa</title>#');
    $this->actingAs($member)->withHeader('X-Livewire-Navigate', '1')->withHeader('Sec-Fetch-Dest', 'empty')->get('http://a.test/admin')->assertStatus(423)->assertSee('data-lock-cover', false);
    $this->flushHeaders();

    foreach (['iframe', 'empty', 'image'] as $dest) {
        expect($this->actingAs($member)->withHeader('Sec-Fetch-Dest', $dest)->get('http://a.test/admin')->assertStatus(423)->getContent())->toBe('');
        $this->flushHeaders();
    }
    expect($this->actingAs($member)->getJson('http://a.test/admin/account')->assertStatus(423)->getContent())->toBe('')
        ->and($this->actingAs($member)->post('http://a.test/admin/session/ping')->assertStatus(423)->getContent())->toBe('');
});

it('refuses the updates of a locked session, also mixed with a recovery page, and lets that page’s own through', function (): void {
    $member = slockMember();
    $account = slockSnapshot((string) $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()->getContent(), 'admin.account');
    $reset = slockSnapshot((string) $this->actingAs($member)->get('http://a.test/admin/reset-password?token=abc&email=x@example.test')->assertOk()->getContent(), 'admin.reset-password');
    slockUpdate($this, $member, [$account])->assertOk();
    slockLock($this, $member);

    foreach ([[$account], [$account, $reset], [$reset, $account], []] as $batch) {
        $answer = slockUpdate($this, $member, $batch)->assertStatus(423)->assertHeader(RequireUnlockedScreen::HEADER, '1');
        expect($answer->getContent())->toBe('');
    }
    slockUpdate($this, $member, [$reset])->assertOk();
});

it('refuses what acts with the sign-in outside the group, and leaves the way out open', function (): void {
    $member = slockMember();
    slockLock($this, $member);
    foreach (['oauth/google/start?purpose=connect', 'oauth/return', 'invitations/'.str_repeat('a', 64), 'no-such-screen',
        'login', 'forgot-password', 'two-factor/challenge', 'otp/challenge'] as $path) {
        // the box and its way on, never a form whose press would be refused without a word
        $this->actingAs($member)->get('http://a.test/admin/'.$path)->assertStatus(423)->assertSee('data-lock-cover', false)
            ->assertSee('action="http://a.test/admin/logout"', false)->assertDontSee('wire:snapshot', false);
    }
    // the storefront shows it nothing a visitor does not see
    $holds = fn (): bool => app(Tenancy::class)->enter(1, function () use ($member): bool {
        $request = request()->duplicate();
        $request->headers->set('HOST', 'a.test');
        $request->setLaravelSession(session()->driver());
        $request->setUserResolver(fn (): User => $member);

        return app(RequireUnlockedScreen::class)->holds($request) && ! app(SignedInSession::class)->stillValid($request);
    });
    expect($holds())->toBeTrue();

    $this->actingAs($member)->getJson('http://a.test/admin/session/state')->assertOk()->assertJson(['signedIn' => true]);
    $this->actingAs($member)->get('http://a.test/admin/session-expired')->assertOk();
    // the language of the page, never the one kept for the account
    $this->actingAs($member)->withHeader('X-Livewire-Navigate', '1')->get('http://a.test/admin/locale?set=en')->assertRedirect()->assertSessionHas('locale', 'en');
    $this->flushHeaders();
    expect($member->fresh()?->preferences['locale'] ?? null)->toBeNull();
    $this->actingAs($member)->get('http://a.test/admin/reset-password?token=abc&email=x@example.test')->assertOk();
    $this->actingAs($member)->post('http://a.test/admin/logout')->assertRedirect('http://a.test/admin/login');
    $this->assertGuest();
    foreach (['login', 'forgot-password'] as $path) {
        $this->get('http://a.test/admin/'.$path)->assertOk()->assertSee('wire:snapshot', false);
    }
});

it('draws no frame around an error page while the lock cannot be read', function (): void {
    config(['app.debug' => false]);
    $member = slockMember();
    slockLock($this, $member);
    $store = Redis::getFacadeRoot();
    Redis::swap(new class($store)
    {
        public function __construct(private readonly object $store) {}

        public function __call(string $method, array $arguments): mixed
        {
            if ($method === 'expire' && str_starts_with((string) $arguments[0], 'screen_lock:')) {
                throw new RuntimeException('store down');
            }

            return $this->store->{$method}(...$arguments);
        }
    });
    $html = (string) $this->actingAs($member)->get('http://a.test/admin/account')->assertStatus(500)->getContent();
    Redis::swap($store);

    expect($html)->toContain('data-te-page')->not->toContain('admin-sidebar')->not->toContain('Nguyễn Khóa')->not->toContain('store down');
});

// ── a locked session changes nothing: a paused website, a visit ───────────────────────

/** @return array{status: string, seen: string|null} */
function slockSite(): array
{
    return (array) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->first(['status', 'last_admin_seen_at as seen']);
}

function slockPause(): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'paused', 'last_admin_seen_at' => null]);
    Cache::forget(AdminVisits::key(1));
}

it('leaves a paused website paused while its owner’s session is locked, and the next page opens it', function (): void {
    $owner = slockMember();
    DB::connection('pgsql_admin')->table('roles')->where(['site_id' => 1, 'name' => 'owner'])->update(['is_system' => true]);
    slockPause();
    $paused = ['status' => 'paused', 'seen' => null];

    slockLock($this, $owner)->assertNoContent();
    expect(slockSite())->toBe($paused);
    $this->actingAs($owner)->get('http://a.test/admin')->assertStatus(423)->assertSee('data-lock-cover', false);
    $this->actingAs($owner)->withHeader(KeepFlashOnNavWarm::HEADER, '1')->get('http://a.test/admin')->assertStatus(423);
    $this->flushHeaders();
    $this->actingAs($owner)->getJson('http://a.test/admin/websites/mine')->assertStatus(423);
    slockUnlock($this, $owner, 'sai')->assertStatus(422);
    expect(slockSite())->toBe($paused);
    slockUnlock($this, $owner, SLOCK_PASSWORD)->assertOk();
    expect(slockSite())->toBe($paused);

    $this->actingAs($owner)->get('http://a.test/admin')->assertOk();
    expect(slockSite()['status'])->toBe('active')->and(slockSite()['seen'])->not->toBeNull();
});

it('lets a member who may not open a paused website lock and unlock there, and refuses them after it as before', function (): void {
    $member = slockMember();
    DB::connection('pgsql_admin')->table('roles')->where(['site_id' => 1, 'name' => 'owner'])->update(['is_system' => false]);
    slockPause();

    slockLock($this, $member)->assertNoContent();
    $this->actingAs($member)->get('http://a.test/admin')->assertStatus(423)->assertSee('data-lock-cover', false)->assertDontSee('admin-sidebar', false);
    slockUnlock($this, $member, SLOCK_PASSWORD)->assertOk();
    $this->actingAs($member)->get('http://a.test/admin')->assertForbidden()
        ->assertSee('data-te-page="paused-member"', false)->assertSee('admin-sidebar', false)->assertSee('Nguyễn Khóa');
    expect(slockSite())->toBe(['status' => 'paused', 'seen' => null]);
});

it('counts no visit to an open website while the session is locked, and the next page counts', function (): void {
    $member = slockMember();
    Cache::forget(AdminVisits::key(1));
    slockLock($this, $member);
    $this->actingAs($member)->get('http://a.test/admin/account')->assertStatus(423);
    slockUnlock($this, $member, SLOCK_PASSWORD)->assertOk();
    expect(slockSite()['seen'])->toBeNull();
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();
    expect(slockSite()['seen'])->not->toBeNull();
});

it('reads the lock once for a page of an open website', function (): void {
    $member = slockMember();
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();
    $store = Redis::getFacadeRoot();
    $counting = new class($store)
    {
        public int $reads = 0;

        public function __construct(private readonly object $store) {}

        public function __call(string $method, array $arguments): mixed
        {
            $this->reads += str_starts_with((string) (is_string($arguments[0] ?? null) ? $arguments[0] : ''), 'screen_lock:') ? 1 : 0;

            return $this->store->{$method}(...$arguments);
        }
    };
    Redis::swap($counting);
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();
    Redis::swap($store);
    expect($counting->reads)->toBe(1);
});

// ── unlocking ─────────────────────────────────────────────────────────────────────────

it('unlocks with the password as typed, or with the code of the app, and the same address then loads', function (string $way): void {
    $secret = app(TwoFactorService::class)->generateSecret();
    $member = slockMember(secret: $secret);
    slockLock($this, $member);
    $value = $way === 'code' ? implode(' ', str_split(totpCode($secret), 3)) : SLOCK_PASSWORD;

    slockUnlock($this, $member, $value, $way)->assertOk()->assertExactJson(['result' => 'confirmed']);
    expect(slockLocked($member))->toBeFalse();
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();
})->with(['password', 'code']);

it('counts wrong tries with the other places that ask again, never an empty or misshapen one', function (): void {
    $member = slockMember();
    slockLock($this, $member);
    foreach ([['', 'password', 'missing'], [str_repeat('x', 1001), 'password', 'invalid'], [['a'], 'password', 'invalid'], [null, 'password', 'invalid'], ['a', 'passkey', 'invalid'], ['a', ['password'], 'invalid'], ['123456', 'code', 'no_two_factor']] as [$value, $way, $result]) {
        slockUnlock($this, $member, $value, $way)->assertStatus(422)->assertExactJson(['result' => $result]);
    }
    foreach (range(1, 3) as $try) {
        expect(slockUnlock($this, $member, 'sai-mat-khau')->assertStatus(422)->assertExactJson(['result' => 'wrong'])->getContent())->not->toContain('sai-mat-khau');
    }
    app(ConfirmIdentity::class)->password($member, 'sai');   // the same counter
    app(ConfirmIdentity::class)->password($member, 'sai');

    $answer = slockUnlock($this, $member, SLOCK_PASSWORD)->assertStatus(422)->assertJson(['result' => 'throttled']);
    expect($answer->json('seconds'))->toBeGreaterThan(0)->toBeLessThanOrEqual(ConfirmIdentity::DECAY)
        ->and(slockLocked($member))->toBeTrue();

    // on record once for each wait
    $rows = fn (): int => DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'auth.screen_lock.throttled')->where('actor_id', $member->id)->count();
    expect($rows())->toBe(1);
    slockUnlock($this, $member, 'sai')->assertStatus(422)->assertJson(['result' => 'throttled']);
    expect($rows())->toBe(1);
    $this->travel(ConfirmIdentity::DECAY + 1)->seconds();
    foreach (range(1, ConfirmIdentity::ATTEMPTS) as $try) {
        expect($rows())->toBe(1);
        slockUnlock($this, $member, 'sai')->assertExactJson(['result' => 'wrong']);
    }
    expect($rows())->toBe(2);   // with the last try there was
    slockUnlock($this, $member, 'sai')->assertJson(['result' => 'throttled']);
    expect($rows())->toBe(2);
});

it('gives the box the ways the account has, and no other', function (bool $password, bool $app): void {
    $member = slockMember(password: $password, secret: $app ? app(TwoFactorService::class)->generateSecret() : null);
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()
        ->assertSee('\\u0022password\\u0022:'.json_encode($password).',\\u0022app\\u0022:'.json_encode($app), false)
        ->{$password || $app ? 'assertSee' : 'assertDontSee'}('data-lock-menu', false);   // no way to unlock: not offered
    if (! $password) {
        slockUnlock($this, $member, 'x')->assertStatus(422)->assertExactJson(['result' => 'no_password']);
    }
})->with(['neither' => [false, false], 'the code alone' => [false, true], 'the password alone' => [true, false], 'both' => [true, true]]);

it('takes an unlock only from a page drawn for the member who is signed in, and a lock from any page of the browser', function (): void {
    $member = slockMember();
    $other = slockMember();
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()
        ->assertSee('\\u0022member\\u0022:\\u0022'.SignedInDevices::memberTag($member).'\\u0022', false);

    // the token a page left from an earlier sign-in asks for, to lock what is signed in now
    $this->actingAs($member)->getJson('http://a.test/admin/session/state')->assertOk()->assertExactJson(['signedIn' => true, 'token' => session()->token()]);
    $this->actingAs($member)->postJson('http://a.test/admin/session/lock', ['member' => SignedInDevices::memberTag($other)])->assertNoContent();
    expect(slockLocked($member))->toBeTrue();
    foreach (range(1, ConfirmIdentity::ATTEMPTS + 1) as $try) {   // none of them counts as a try
        $this->actingAs($member)->postJson('http://a.test/admin/session/unlock', ['member' => SignedInDevices::memberTag($other), 'way' => 'password', 'value' => $try % 2 === 0 ? SLOCK_PASSWORD : 'sai'])->assertStatus(419);
    }
    foreach ([['member' => [SignedInDevices::memberTag($member)]], ['member' => ''], []] as $page) {
        $this->actingAs($member)->postJson('http://a.test/admin/session/unlock', $page + ['way' => 'password', 'value' => SLOCK_PASSWORD])->assertStatus(419);
    }
    expect(slockLocked($member))->toBeTrue();
    slockUnlock($this, $member, SLOCK_PASSWORD)->assertOk();
});

it('checks the proof also when no lock reached the server', function (): void {
    $member = slockMember();
    slockUnlock($this, $member, 'sai')->assertStatus(422)->assertExactJson(['result' => 'wrong']);
    slockUnlock($this, $member, SLOCK_PASSWORD)->assertOk();
});

// ── the lock is the server's, of one session ──────────────────────────────────────────

it('is not undone or brought back by a request in flight, and goes with a session that changes its id', function (): void {
    $member = slockMember();
    $lock = app(ScreenLock::class);
    $during = null;
    app('router')->middleware(['web', 'auth', SetCurrentSite::class, RequireUnlockedScreen::class])
        ->get('/admin/_slock-in-flight', function () use (&$during) {
            $during();

            return 'ok';
        })->name('admin.slock-in-flight');
    app('router')->getRoutes()->refreshNameLookups();
    $request = fn () => $this->actingAs($member)->get('http://a.test/admin/_slock-in-flight')->assertOk();

    $during = fn () => $lock->lock($member, session()->getId());
    $request();
    $this->actingAs($member)->get('http://a.test/admin/account')->assertStatus(423);

    $lock->unlock($member, session()->getId());
    $during = function () use ($lock, $member): void {
        $lock->lock($member, session()->getId());
        $lock->unlock($member, session()->getId());
    };
    $request();
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();

    $before = session()->getId();
    $during = function () use ($lock, $member): void {
        $lock->lock($member, session()->getId());
        session()->regenerate();
    };
    $request();
    expect(session()->getId())->not->toBe($before)->and(slockLocked($member))->toBeTrue();
});

it('goes with the sign-out, and touches no other session or member', function (): void {
    $member = slockMember();
    $other = slockMember();
    $lock = app(ScreenLock::class);
    slockLock($this, $member);
    $id = session()->getId();
    expect($lock->locked($member, $id))->toBeTrue()
        ->and($lock->locked($other, $id))->toBeFalse()
        ->and($lock->locked($member, str_repeat('b', 40)))->toBeFalse();
    $ttl = Redis::ttl('screen_lock:'.$member->id.':'.SignedInDevices::keyOf($id));
    expect($ttl)->toBeGreaterThan(ScreenLock::TTL - 60);

    $this->actingAs($member)->post('http://a.test/admin/logout')->assertRedirect();
    expect($lock->locked($member, $id))->toBeFalse();
    $this->withCookie(config('session.cookie'), Str::random(40));   // signed in again
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();
});

it('locks the session of one website only', function (): void {
    $member = slockMember();
    app(Tenancy::class)->enter(2, fn () => grantRole($member, 'editor', ['entries.view']));
    slockLock($this, $member);
    $this->actingAs($member)->get('http://a.test/admin/account')->assertStatus(423);
    $this->withCookie(config('session.cookie'), Str::random(40));
    $this->actingAs($member)->get('http://b.test/admin/account')->assertOk();
});

it('sends an ended session to the sign-in, not to the lock box', function (): void {
    $member = slockMember();
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();
    slockLock($this, $member);
    app(SignedInDevices::class)->forget($member->id, SignedInDevices::keyOf(session()->getId()));
    $this->actingAs($member)->get('http://a.test/admin/account')->assertRedirect('http://a.test/admin/login');
});

it('lets a member who must turn the authenticator app on lock and unlock', function (): void {
    app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('admin_access', 'require_authenticator', ['enabled' => true]));
    $member = slockMember();
    $this->actingAs($member)->get('http://a.test/admin/account')->assertOk()->assertSee('data-lock-menu', false);
    slockLock($this, $member)->assertNoContent();
    $this->actingAs($member)->get('http://a.test/admin')->assertStatus(423);
    slockUnlock($this, $member, SLOCK_PASSWORD)->assertOk();
});

it('never locks or holds a support session, and draws no row for it', function (): void {
    $member = slockMember();
    $support = slockSupport($member);
    $this->withSession($support)->actingAs($member)->postJson('http://a.test/admin/session/lock')->assertForbidden();
    $this->withSession($support)->actingAs($member)->postJson('http://a.test/admin/session/unlock', ['way' => 'password', 'value' => SLOCK_PASSWORD])->assertForbidden();
    app(ScreenLock::class)->lock($member, session()->getId());
    $this->withSession($support)->actingAs($member)->get('http://a.test/admin')->assertOk()
        ->assertDontSee('data-lock-menu', false)->assertDontSee('data-lock-cover', false);
});

it('fails when the store cannot answer, never as if unlocked', function (): void {
    $member = slockMember();
    Redis::shouldReceive('expire')->andThrow(new RuntimeException('store down'));
    expect(fn () => app(ScreenLock::class)->locked($member, 'x'))->toThrow(RuntimeException::class, 'store down');
});

it('asks the database nothing more on a page', function (): void {
    $member = slockMember();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $count = function () use (&$queries, $member): int {
        $queries = [];
        $this->actingAs($member)->get('http://a.test/admin/account')->assertOk();

        return count($queries);
    };
    $count();
    $with = $count();
    $screen = app(RequireUnlockedScreen::class);
    app()->when(ResumePausedSite::class)->needs(RequireUnlockedScreen::class)->give(fn () => $screen);
    app()->bind(RequireUnlockedScreen::class, fn () => new class
    {
        public function handle($request, $next)
        {
            return $next($request);
        }
    });
    expect($count())->toBe($with);
});
