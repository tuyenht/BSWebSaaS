<?php

use App\Modules\Admin\Http\Middleware\AuthenticateUpdateSession;
use App\Modules\Admin\Http\Middleware\HoldSessionToHost;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\TwoFactor\TwoFactorService;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RouteItem;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * A signed-in session holds on the host it was signed in on. The session itself names its host, and every
 * page that starts a session compares it with the request's before anything else asks who is signed in: on
 * another host, or when it names none, it is ended there and the request goes on as a visitor's.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    forgetMonitoringKeys('signed_in_device');
});

afterEach(function (): void {
    forgetMonitoringKeys('signed_in_device');
});

/** Someone who works on both websites. */
function shMember(): User
{
    $user = User::factory()->create();
    foreach ([1, 2] as $site) {
        app(Tenancy::class)->enter($site, fn () => grantRole($user, 'editor', ['entries.view', 'entries.create', 'entries.edit.own']));
    }
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** Platform staff with the authenticator app, who also hold a role on website 1. */
function shOperator(): User
{
    $user = shMember();
    $service = app(TwoFactorService::class);
    $secret = $service->generateSecret();
    $service->enable($user, $secret, totpCode($secret, -1));
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** A browser that signed in as $user on $host: its session id. The session is in the store, nothing of it in this process. */
function shSignIn(User $user, string $host): string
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
    shForget();

    return $sid;
}

/** The next request starts from its cookie alone, in a clean container, as every request does in production. */
function shForget(): void
{
    app('session.store')->flush();
    Auth::forgetGuards();
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();
}

/** @param array<string, string> $headers */
function shSend(object $test, string $sid, string $url, string $method = 'GET', array $headers = []): TestResponse
{
    shForget();

    $test->flushHeaders()->withHeaders($headers)->withCookie((string) config('session.cookie'), $sid);

    return $method === 'POST' ? $test->post($url) : $test->get($url);
}

function shStored(string $sid): string
{
    return (string) app('session.store')->getHandler()->read($sid);
}

function shConsole(string $path = ''): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

it('keeps a member signed in on the host they signed in on', function (string $url): void {
    $sid = shSignIn(shMember(), 'a.test');

    shSend($this, $sid, $url)->assertOk();
    $this->assertAuthenticated();
    shSend($this, $sid, $url)->assertOk();
})->with([
    'as usual' => 'http://a.test/admin/account',
    'the host typed in capitals' => 'http://A.TEST/admin/account',
    'through another port' => 'http://a.test:8443/admin/account',
]);

it('ends a website session shown on another website before the page does anything', function (string $path): void {
    $sid = shSignIn(shMember(), 'a.test');

    shSend($this, $sid, 'http://b.test'.$path)->assertRedirect('http://b.test/admin/login');

    $this->assertGuest();
    expect(shStored($sid))->toBe('');
})->with(['/admin', '/admin/account', '/admin/content', '/admin/forms/export/'.str_repeat('a', 40)]);

it('ends a website session shown on the console, and a console session shown on a website', function (): void {
    $operator = shOperator();

    $website = shSignIn($operator, 'a.test');
    shSend($this, $website, shConsole('/tenants'))->assertRedirect(shConsole('/login'));
    $this->assertGuest();

    $console = shSignIn($operator, (string) config('tenancy.platform_host'));
    shSend($this, $console, shConsole('/tenants'))->assertOk();
    shSend($this, $console, 'http://a.test/admin')->assertRedirect('http://a.test/admin/login');
    $this->assertGuest();
    expect(shStored($console))->toBe('');
});

it('holds between two hosts of one website too', function (): void {
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'congty-a.test', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $sid = shSignIn(shMember(), 'congty-a.test');

    shSend($this, $sid, 'http://congty-a.test/admin/account')->assertOk();
    shSend($this, $sid, 'http://a.test/admin/account')->assertRedirect('http://a.test/admin/login');
    $this->assertGuest();
});

it('answers a Livewire request of a session from another host with the expired page', function (string $host): void {
    $host = $host === '' ? (string) config('tenancy.platform_host') : $host;
    $sid = shSignIn(shOperator(), 'a.test');

    shSend($this, $sid, "http://{$host}/livewire/update", 'POST', ['X-Livewire' => '1'])->assertStatus(419);

    $this->assertGuest();
    expect(shStored($sid))->toBe('');
})->with(['another website' => 'b.test', 'the console' => '']);

it('lets a Livewire request of the same host through to its component', function (): void {
    $sid = shSignIn(shMember(), 'a.test');

    // an empty update names no component
    shSend($this, $sid, 'http://a.test/livewire/update', 'POST', ['X-Livewire' => '1'])->assertNotFound();
    $this->assertAuthenticated();
});

it('treats a session from another host as a visitor\'s on pages that need no sign-in', function (): void {
    $member = shMember();

    // the exit's question
    shSend($this, shSignIn($member, 'a.test'), 'http://a.test/admin/session/state')->assertJson(['signedIn' => true]);
    shSend($this, shSignIn($member, 'a.test'), 'http://b.test/admin/session/state')->assertExactJson(['signedIn' => false, 'token' => null]);
    // an address that is no screen
    shSend($this, shSignIn($member, 'a.test'), 'http://b.test/admin/khong-co', headers: ['Sec-Fetch-Mode' => 'navigate'])->assertNotFound();
    // the start of a link acts on the signed-in account
    shSend($this, shSignIn($member, 'a.test'), 'http://b.test/admin/oauth/google/start?purpose=connect')->assertRedirect('http://b.test/admin/login');
    $this->assertGuest();
});

it('treats a session from another host as a visitor\'s on the storefront, and leaves it signed in at home', function (): void {
    $member = shMember();
    seedHomepage(2, 'Trang chủ B');
    app(Tenancy::class)->enter(2, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'maintenance'], ['value' => ['on' => true, 'messages' => [], 'reopens_at' => null]]);
    });

    shSend($this, shSignIn($member, 'b.test'), 'http://b.test/')->assertOk();

    $sid = shSignIn($member, 'a.test');
    shSend($this, $sid, 'http://b.test/')->assertStatus(503);
    shSend($this, $sid, 'http://a.test/admin/account')->assertOk();
});

it('opens no draft of another website to a session from elsewhere', function (): void {
    $member = shMember();
    $entry = app(Tenancy::class)->enter(2, function () use ($member): Entry {
        $entry = Entry::query()->create(['type' => 'page', 'status' => 'draft', 'meta' => [], 'author_id' => $member->id]);
        $entry->translations()->create(['locale' => 'vi', 'title' => 'Bản nháp B', 'slug' => 'ban-nhap-b', 'status' => 'draft', 'body' => ['blocks' => []]]);

        return $entry;
    });
    $url = 'http://b.test/admin/content/'.$entry->ulid.'/preview';

    shSend($this, shSignIn($member, 'b.test'), $url)->assertOk();
    shSend($this, shSignIn($member, 'a.test'), $url)->assertRedirect('http://b.test/admin/login');
});

it('signs out once a session that names no host; the next sign-in stays', function (): void {
    $member = shMember();
    $sid = shSignIn($member, 'a.test');
    $data = json_decode(shStored($sid), true);
    unset($data['signed_in_host']);
    app('session.store')->getHandler()->write($sid, (string) json_encode($data));

    shSend($this, $sid, 'http://a.test/admin/account')->assertRedirect('http://a.test/admin/login');
    $this->assertGuest();

    shSend($this, shSignIn($member, 'a.test'), 'http://a.test/admin/account')->assertOk();
});

it('gives a page of a session that names no host the expired answer', function (): void {
    $sid = shSignIn(shMember(), 'a.test');
    $data = json_decode(shStored($sid), true);
    unset($data['signed_in_host']);
    app('session.store')->getHandler()->write($sid, (string) json_encode($data));

    shSend($this, $sid, 'http://a.test/livewire/update', 'POST', ['X-Livewire' => '1'])->assertStatus(419);
    $this->assertGuest();
});

it('ends a support session shown on another host, on record on its own website, once', function (): void {
    $member = shMember();
    $staff = shOperator();
    $code = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'congty-a.test', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    AuditLog::query()->create([
        'action' => 'support.session.entered', 'actor_id' => $member->getKey(), 'actor_label' => $member->email,
        'impersonator_id' => $staff->getKey(), 'impersonator_label' => 'Hà', 'site_id' => 1, 'support_session_ulid' => $code,
        'meta' => ['reason' => 'Khách nhờ', 'minutes' => 30], 'created_at' => now(),
    ]);
    $open = function () use ($member, $staff, $code): string {
        $sid = shSignIn($member, 'a.test');
        app('session.store')->setId($sid);
        app('session.store')->start();
        app('session.store')->put('support_session', [
            'staff_id' => $staff->getKey(), 'staff_label' => 'Hà', 'member_id' => $member->getKey(), 'reason' => 'Khách nhờ',
            'site_id' => 1, 'expires_at' => now()->addMinutes(30)->getTimestamp(), 'session_ulid' => $code,
        ]);
        app('session.store')->save();

        return $sid;
    };
    $sid = $open();
    shSend($this, $sid, 'http://a.test/admin')->assertOk();

    shSend($this, $sid, 'http://congty-a.test/admin')->assertRedirect('http://congty-a.test/admin/login');
    $this->assertGuest();
    $end = AuditLog::query()->where('action', 'support.session.ended')->sole();
    expect($end->site_id)->toBe(1)
        ->and($end->support_session_ulid)->toBe($code)
        ->and($end->meta)->toBe(['why' => 'another_host']);

    // shown again, it ends without a second row
    shSend($this, $open(), 'http://b.test/admin')->assertRedirect('http://b.test/admin/login');
    expect(AuditLog::query()->where('action', 'support.session.ended')->count())->toBe(1);
});

it('compares the host before a route\'s middleware asks who is signed in, on every route of the session middleware', function (): void {
    $late = collect(Route::getRoutes()->getRoutes())
        ->map(fn (RouteItem $route): array => [$route->uri(), array_map(fn (mixed $m): string => is_string($m) ? Str::before($m, ':') : 'closure', app('router')->gatherRouteMiddleware($route))])
        ->filter(fn (array $r): bool => in_array(StartSession::class, $r[1], true))
        ->filter(function (array $r): bool {
            $host = array_search(HoldSessionToHost::class, $r[1], true);
            $before = array_slice($r[1], 0, $host === false ? 0 : $host);

            return $host === false || ! in_array(StartSession::class, $before, true)
                || array_intersect([Authenticate::class, AuthenticateSession::class, AuthenticateUpdateSession::class, ThrottleRequests::class], $before) !== [];
        })
        ->pluck(0)->all();

    expect($late)->toBe([]);
});

it('reads the signed-in member once per page', function (): void {
    $sid = shSignIn(shMember(), 'a.test');
    shSend($this, $sid, 'http://a.test/admin/account')->assertOk();
    $users = 0;
    DB::listen(function ($query) use (&$users): void {
        $users += preg_match('/from "users" where ("users"\.)?"id" = \?/', $query->sql);
    });

    shSend($this, $sid, 'http://a.test/admin/account')->assertOk();

    expect($users)->toBe(1);
});

it('writes the host in the session on the sign-in event, in lower case', function (): void {
    $hosts = [];
    Event::listen(Login::class, function () use (&$hosts): void {
        $hosts[] = session('signed_in_host');
    });
    shSignIn(shMember(), 'a.test');
    shSignIn(shMember(), 'B.test');

    expect($hosts)->toBe(['a.test', 'b.test']);
});
