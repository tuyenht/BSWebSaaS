<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Middleware\HoldSessionToHost;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Admin\Support\ScreenLock;
use App\Modules\Admin\Support\SessionIdle;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\SignInRules;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * A signed-in session ends once it has not been used for the number of minutes the platform chose
 * (SignInRules, 120 when nothing is stored): the next request finds it ended, on every kind of address.
 * What counts as use is what the page's own countdown counts (resources/js/admin-session.js).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    forgetMonitoringKeys('signed_in_device');
    Cache::forget('security:idle-minutes');
    $this->freezeSecond();
});

// later files of the lane must not find the platform's settings changed
afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate platform_settings restart identity cascade');
    forgetMonitoringKeys('signed_in_device');
    forgetMonitoringKeys('screen_lock');
});

function sessIdleAfter(int $minutes): void
{
    app(PlatformSettings::class)->put('security', 'sign_in_rules', ['idle_minutes' => $minutes]);
    Cache::forget('security:idle-minutes');
}

function sessIdleMember(): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view', 'entries.create', 'entries.edit.own']));
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** Platform staff with the authenticator app. */
function sessIdleOperator(): User
{
    $user = User::factory()->create();
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** The next request starts from its cookie alone, in a clean container, as every request does in production. */
function sessIdleForget(): void
{
    app('session.store')->flush();
    Auth::forgetGuards();
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();
}

/** A browser that just signed in as $user on $host: its session id. */
function sessIdleSignIn(User $user, string $host = 'a.test'): string
{
    $store = app('session.store');
    $store->flush();
    $store->setId(Str::random(40));
    $store->start();
    $request = Request::create("http://{$host}/admin/login");
    $request->setLaravelSession($store);
    app()->instance('request', $request);
    Auth::login($user);
    $store->save();
    $sid = $store->getId();
    sessIdleForget();

    return $sid;
}

/**
 * @param  array<string, string>  $headers
 * @param  array<string, mixed>  $data
 */
function sessIdleSend(object $test, string $sid, string $url, string $method = 'GET', array $headers = [], array $data = []): TestResponse
{
    sessIdleForget();
    $test->flushHeaders()->withHeaders($headers)->withCookie((string) config('session.cookie'), $sid);

    return $method === 'POST' ? $test->post($url, $data) : $test->get($url);
}

/** @return array<string, mixed> */
function sessIdleStored(string $sid): array
{
    return (array) json_decode((string) app('session.store')->getHandler()->read($sid), true);
}

/** @param  array<string, mixed>  $changes  a null takes the key away */
function sessIdleRewrite(string $sid, array $changes): void
{
    app('session.store')->getHandler()->write($sid, (string) json_encode(array_filter([...sessIdleStored($sid), ...$changes], fn (mixed $v): bool => $v !== null)));
}

/** Whether the session still opens the member's own page. */
function sessIdleSignedIn(object $test, string $sid): bool
{
    return sessIdleSend($test, $sid, 'http://a.test/admin/account')->isOk();
}

/** The website shows visitors a maintenance page, its members the pages themselves. */
function sessIdleMaintenance(): void
{
    seedHomepage(1, 'Trang chủ A');
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => ['on' => true, 'messages' => [], 'reopens_at' => null]]);
    });
}

it('keeps a session for two hours without use while nothing is stored', function (): void {
    $sid = sessIdleSignIn(sessIdleMember());

    $this->travel(7199)->seconds();
    expect(sessIdleSignedIn($this, $sid))->toBeTrue();
    $this->travel(7199)->seconds();
    expect(sessIdleSignedIn($this, $sid))->toBeTrue();
    $this->travel(7201)->seconds();
    expect(sessIdleSignedIn($this, $sid))->toBeFalse();
});

it('ends a session on the first request after the minutes chosen, whatever it asks for', function (Closure $ask, Closure $in, Closure $ended): void {
    Storage::fake('tmp-for-tests');
    sessIdleAfter(15);
    sessIdleMaintenance();
    $member = sessIdleMember();

    $sid = sessIdleSignIn($member);
    $this->travel(899)->seconds();
    $in($ask($this, $sid));
    expect(sessIdleStored($sid))->toHaveKey('signed_in_host');

    $sid = sessIdleSignIn($member);
    $this->travel(901)->seconds();
    $ended($ask($this, $sid));
    // a session signed in is left in the store only by a storefront page, which ends nothing
    if (sessIdleStored($sid) !== []) {
        expect(sessIdleSignedIn($this, $sid))->toBeFalse()->and(sessIdleStored($sid))->toBe([]);
    }
})->with([
    'a page' => [
        fn ($t, $sid) => sessIdleSend($t, $sid, 'http://a.test/admin/account'),
        fn ($r) => $r->assertOk(),
        fn ($r) => $r->assertRedirect('http://a.test/admin/login')->assertSessionHas('url.intended', 'http://a.test/admin/account'),
    ],
    'an update of a page (an empty one names no component)' => [
        fn ($t, $sid) => sessIdleSend($t, $sid, 'http://a.test/livewire/update', 'POST', ['X-Livewire' => '1']),
        fn ($r) => $r->assertNotFound(),
        fn ($r) => $r->assertStatus(419),
    ],
    'a form' => [
        fn ($t, $sid) => sessIdleSend($t, $sid, 'http://a.test/admin/session/ping', 'POST'),
        fn ($r) => $r->assertNoContent(),
        fn ($r) => $r->assertRedirect('http://a.test/admin/login'),
    ],
    'an upload' => [
        function ($t, $sid) {
            $url = 'http://a.test'.URL::temporarySignedRoute('livewire.upload-file', now()->addMinutes(5), [], false);

            return sessIdleSend($t, $sid, $url, 'POST', ['Accept' => 'application/json'], ['files' => [UploadedFile::fake()->image('a.png')]]);
        },
        fn ($r) => $r->assertOk()->assertSessionHas('signed_in_host'),
        fn ($r) => $r->assertSessionMissing('signed_in_host'),
    ],
    'the question whether it is signed in' => [
        fn ($t, $sid) => sessIdleSend($t, $sid, 'http://a.test/admin/session/state'),
        fn ($r) => $r->assertJson(['signedIn' => true]),
        fn ($r) => $r->assertExactJson(['signedIn' => false, 'token' => null]),
    ],
    'the start of a link with another account' => [
        fn ($t, $sid) => sessIdleSend($t, $sid, 'http://a.test/admin/oauth/google/start?purpose=connect'),
        fn ($r) => $r->assertSessionHas('signed_in_host'),
        fn ($r) => $r->assertRedirect('http://a.test/admin/login'),
    ],
    'a storefront page only members see' => [
        fn ($t, $sid) => sessIdleSend($t, $sid, 'http://a.test/'),
        fn ($r) => $r->assertOk(),
        fn ($r) => $r->assertStatus(503),
    ],
]);

it('ends a session of the console as well', function (): void {
    sessIdleAfter(15);
    $console = (string) config('tenancy.platform_host');
    $sid = sessIdleSignIn(sessIdleOperator(), $console);

    $this->travel(899)->seconds();
    sessIdleSend($this, $sid, "http://{$console}/tenants")->assertOk()->assertSee('lifetime\u0022:900,', false);
    $this->travel(901)->seconds();
    sessIdleSend($this, $sid, "http://{$console}/tenants")->assertRedirect("http://{$console}/login");
});

it('counts from the latest use: a page, an update, a storefront page only members see', function (string $url, string $method): void {
    sessIdleAfter(15);
    sessIdleMaintenance();
    $sid = sessIdleSignIn(sessIdleMember());

    foreach (range(1, 3) as $ignored) {
        $this->travel(600)->seconds();
        sessIdleSend($this, $sid, $url, $method, $method === 'POST' ? ['X-Livewire' => '1'] : []);
    }

    $this->travel(600)->seconds();
    expect(sessIdleSignedIn($this, $sid))->toBeTrue();
})->with([
    'a page' => ['http://a.test/admin/account', 'GET'],
    'an update that is refused for another reason' => ['http://a.test/livewire/update', 'POST'],
    'the storefront' => ['http://a.test/', 'GET'],
]);

it('counts neither the question whether it is signed in nor what a locked screen refuses', function (string $path, bool $locked, int $status): void {
    sessIdleAfter(15);
    $member = sessIdleMember();
    $sid = sessIdleSignIn($member);
    if ($locked) {
        app(ScreenLock::class)->lock($member, $sid);
    }

    $this->travel(600)->seconds();
    sessIdleSend($this, $sid, 'http://a.test/admin'.$path)->assertStatus($status);
    $this->travel(301)->seconds();
    sessIdleSend($this, $sid, 'http://a.test/admin/account')->assertRedirect('http://a.test/admin/login');
})->with(['the question' => ['/session/state', false, 200], 'a locked screen' => ['/account', true, 423]]);

it('counts neither the lock of the screen nor a refused «Mở khóa», only a screen opened again', function (string $path, string $password, int $status, bool $use): void {
    sessIdleAfter(15);
    $member = sessIdleMember();
    $sid = sessIdleSignIn($member);
    if ($path === 'unlock') {
        app(ScreenLock::class)->lock($member, $sid);
    }

    $this->travel(600)->seconds();
    sessIdleForget();
    $this->withCredentials()->withCookie((string) config('session.cookie'), $sid)
        ->postJson('http://a.test/admin/session/'.$path, ['member' => SignedInDevices::memberTag($member), 'way' => 'password', 'value' => $password])
        ->assertStatus($status);

    $this->travel(301)->seconds();
    $page = sessIdleSend($this, $sid, 'http://a.test/admin/account');
    $use ? $page->assertOk() : $page->assertRedirect('http://a.test/admin/login');
})->with([
    'the lock' => ['lock', '', 204, false],
    'a wrong password' => ['unlock', 'sai-mat-khau', 422, false],
    'the right one' => ['unlock', 'password', 200, true],
]);

it('counts the console\'s question whether it is signed in as no use', function (): void {
    sessIdleAfter(15);
    $console = (string) config('tenancy.platform_host');
    $sid = sessIdleSignIn(sessIdleOperator(), $console);

    $this->travel(600)->seconds();
    sessIdleSend($this, $sid, "http://{$console}/session/state")->assertOk();
    $this->travel(301)->seconds();
    sessIdleSend($this, $sid, "http://{$console}/tenants")->assertRedirect("http://{$console}/login");
});

it('counts an answer as use unless it says not signed in, form token expired or screen locked', function (int $status, bool $use): void {
    $request = Request::create('http://a.test/admin/account');
    $request->setLaravelSession(app('session.store'));
    app()->instance('request', $request);
    Auth::login(sessIdleMember());
    $before = now()->getTimestamp();
    expect($request->session()->get(SessionIdle::KEY))->toBe($before);

    $this->travel(60)->seconds();
    app(HoldSessionToHost::class)->handle($request, fn (): Response => new Response('', $status));

    expect($request->session()->get(SessionIdle::KEY))->toBe($use ? $before + 60 : $before);
})->with([[200, true], [404, true], [500, true], [401, false], [419, false], [423, false]]);

it('opens a locked screen for its member until the session is over, then no more', function (int $after, bool $opens): void {
    sessIdleAfter(15);
    $member = sessIdleMember();
    $sid = sessIdleSignIn($member);
    app(ScreenLock::class)->lock($member, $sid);
    sessIdleSend($this, $sid, 'http://a.test/admin/account')->assertStatus(423);

    $this->travel($after)->seconds();
    sessIdleForget();
    $answer = $this->withCredentials()->withCookie((string) config('session.cookie'), $sid)
        ->postJson('http://a.test/admin/session/unlock', ['member' => SignedInDevices::memberTag($member), 'way' => 'password', 'value' => 'password']);

    $opens ? $answer->assertOk()->assertJson(['result' => 'confirmed']) : $answer->assertRedirect('http://a.test/admin/login');
    expect(sessIdleStored($sid) !== [])->toBe($opens);
})->with([[899, true], [901, false]]);

it('is not brought back by a storefront page opened after its end', function (): void {
    sessIdleAfter(15);
    seedHomepage(1, 'Trang chủ A');
    $sid = sessIdleSignIn(sessIdleMember());

    $this->travel(901)->seconds();
    sessIdleSend($this, $sid, 'http://a.test/')->assertOk();
    sessIdleSend($this, $sid, 'http://a.test/khong-co-trang-nay')->assertNotFound();

    expect(sessIdleSignedIn($this, $sid))->toBeFalse();
});

it('counts a session that names no last use from its first request', function (mixed $lastUse): void {
    sessIdleAfter(15);
    $sid = sessIdleSignIn(sessIdleMember());
    sessIdleRewrite($sid, ['signed_in_last_use' => $lastUse]);

    $this->travel(3600)->seconds();
    expect(sessIdleSignedIn($this, $sid))->toBeTrue()
        ->and(sessIdleStored($sid)['signed_in_last_use'])->toBe(now()->getTimestamp());
    $this->travel(901)->seconds();
    expect(sessIdleSignedIn($this, $sid))->toBeFalse();
})->with(['signed in before the time was kept' => [null], 'a time that is no number' => ['x']]);

it('names the sign-in itself as the first use', function (): void {
    $sid = sessIdleSignIn(sessIdleMember());

    expect(sessIdleStored($sid)['signed_in_last_use'])->toBe(now()->getTimestamp());
});

it('never moves the last use back', function (): void {
    $sid = sessIdleSignIn(sessIdleMember());
    $later = now()->getTimestamp() + 5;
    sessIdleRewrite($sid, ['signed_in_last_use' => $later]);

    expect(sessIdleSignedIn($this, $sid))->toBeTrue()
        ->and(sessIdleStored($sid)['signed_in_last_use'])->toBe($later);
});

it('ends an unused support session on record, once', function (): void {
    sessIdleAfter(15);
    $member = sessIdleMember();
    $staff = sessIdleOperator();
    $code = (string) Str::ulid();
    AuditLog::query()->create([
        'action' => 'support.session.entered', 'actor_id' => $member->getKey(), 'actor_label' => $member->email,
        'impersonator_id' => $staff->getKey(), 'impersonator_label' => 'Hà', 'site_id' => 1, 'support_session_ulid' => $code,
        'meta' => ['reason' => 'Khách nhờ', 'minutes' => 60], 'created_at' => now(),
    ]);
    $sid = sessIdleSignIn($member);
    sessIdleRewrite($sid, ['support_session' => [
        'staff_id' => $staff->getKey(), 'staff_label' => 'Hà', 'member_id' => $member->getKey(), 'reason' => 'Khách nhờ',
        'site_id' => 1, 'expires_at' => now()->addHour()->getTimestamp(), 'session_ulid' => $code,
    ]]);

    $this->travel(899)->seconds();
    sessIdleSend($this, $sid, 'http://a.test/admin')->assertOk();
    expect(AuditLog::query()->where('action', 'support.session.ended')->count())->toBe(0);

    $this->travel(901)->seconds();
    sessIdleSend($this, $sid, 'http://a.test/admin')->assertRedirect('http://a.test/admin/login');
    sessIdleSend($this, $sid, 'http://a.test/admin')->assertRedirect('http://a.test/admin/login');
    $end = AuditLog::query()->where('action', 'support.session.ended')->sole();
    expect([$end->site_id, $end->support_session_ulid, $end->meta])->toBe([1, $code, ['why' => 'expired']]);
});

it('leaves a visitor\'s session as it is, however long it waits', function (): void {
    sessIdleAfter(15);
    $name = (string) config('session.cookie');
    $sid = (string) $this->get('http://a.test/admin/login')->assertOk()->getCookie($name)?->getValue();
    $before = sessIdleStored($sid);
    Cache::forget('security:idle-minutes');

    $this->travel(3600)->seconds();
    $answer = sessIdleSend($this, $sid, 'http://a.test/admin/session/state')->assertJson(['signedIn' => false]);

    expect($answer->getCookie($name)?->getValue())->toBe($sid)
        ->and($before)->toHaveKey('_token')
        ->and(sessIdleStored($sid))->toBe([...$before, '_previous' => sessIdleStored($sid)['_previous'] ?? $before['_previous']])
        ->and(Cache::has('security:idle-minutes'))->toBeFalse();
});

it('draws the box with the number in force', function (?int $stored, int $lifetime, int $seconds): void {
    config(['session.lifetime' => $lifetime]);
    if ($stored !== null) {
        sessIdleAfter($stored);
    }

    sessIdleSend($this, sessIdleSignIn(sessIdleMember()), 'http://a.test/admin/account')->assertSee('lifetime\u0022:'.$seconds.',', false);
})->with(['nothing stored' => [null, 120, 7200], 'fifteen' => [15, 120, 900], 'more than a session lives' => [100, 90, 5400]]);

it('follows a new number from the next request on, in a process that served the old one', function (): void {
    $member = sessIdleMember();
    $admin = sessIdleOperator();
    $first = sessIdleSignIn($member);
    $second = sessIdleSignIn($member);

    $this->travel(1200)->seconds();
    expect(sessIdleSignedIn($this, $first))->toBeTrue();
    app(SignInRules::class)->change($admin, ['idle_minutes' => 15]);
    expect(sessIdleSignedIn($this, $second))->toBeFalse()
        ->and(sessIdleSignedIn($this, $first))->toBeTrue();
});

it('reads no table for the number: none on a page with the copy kept, not even the copy on a request that draws no page', function (): void {
    sessIdleAfter(15);
    $sid = sessIdleSignIn(sessIdleMember());
    expect(sessIdleSignedIn($this, $sid))->toBeTrue();
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += (int) in_array('sign_in_rules', $query->bindings, true);
    });

    $this->travel(30)->seconds();
    expect(sessIdleSignedIn($this, $sid))->toBeTrue()->and($reads)->toBe(0);

    Cache::forget('security:idle-minutes');
    sessIdleSend($this, $sid, 'http://a.test/admin/session/ping', 'POST')->assertNoContent();
    expect($reads)->toBe(0)->and(Cache::has('security:idle-minutes'))->toBeFalse();
});
