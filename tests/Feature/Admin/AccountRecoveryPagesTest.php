<?php

use App\Modules\Admin\Http\Middleware\RestrictAdminAddress;
use App\Modules\Admin\Livewire\NotMe;
use App\Modules\Admin\Livewire\ResetPassword;
use App\Modules\Admin\Notifications\ResetPasswordLinkNotification;
use App\Modules\Admin\Support\AccountRecoveryPages;
use App\Modules\Admin\Support\AdminAddressLimit;
use App\Modules\Admin\Support\EmailChangeReversals;
use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Admin\Support\SupportSessions;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\EmailChangeReversal;
use App\Modules\Identity\Models\SocialIdentity;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\ClientAddress;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Http\Middleware\EnsureSiteActive;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteSetting;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RouteItem;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;

/*
 * The two pages where a person gets their own account back with a mailed link («Không phải tôi», «Đặt mật
 * khẩu mới») work whatever sign-in the browser still holds, from every address and on a website that is
 * not open. Everything here goes over HTTP, through the Livewire update route and its middleware, each
 * request from its cookie alone. Everything after the sign-in stays as closed as it was.
 */

const RP_PASSWORD = 'Mot-mat-khau-moi-2468';
const RP_OUTSIDE = '198.51.100.8';
const RP_UA = 'Mozilla/5.0 (support desk)';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate email_change_reversals, audit_logs, password_reset_tokens, site_settings, invitations, invitation_roles restart identity cascade');
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->update(['kind' => 'subdomain']);
    DB::table('users')->where('email', 'like', '%@recovery.example.com')->delete();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    forgetMonitoringKeys('signed_in_device');
    fakePwnedVerifier();
    app()->setLocale('vi');
    config(['support.mailbox' => 'hotro@nentang.test']);
    Notification::fake();
    Mail::fake();
});

afterEach(function (): void {
    forgetMonitoringKeys('signed_in_device');
    DB::connection('pgsql_admin')->statement('truncate site_settings restart identity cascade');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
});

/** A member of website 1 (or, with $role, platform staff without the authenticator app). */
function rpPerson(string $name, ?string $role = null): User
{
    $user = User::factory()->create([
        'email' => $name.'@recovery.example.com', 'password' => Hash::make('old-password-123'), 'two_factor_confirmed_at' => null,
    ]);
    $role === null
        ? app(Tenancy::class)->enter(1, fn () => grantRole($user, 'editor', ['entries.view']))
        : app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** Somebody else moved the account of $user to another address: the token of the notice's link. */
function rpMoved(User $user): string
{
    return DB::transaction(function () use ($user): string {
        $row = User::query()->findOrFail($user->id);
        $old = $row->email;
        $row->forceFill(['email' => 'nguoila@recovery.example.com'])->save();

        return (string) app(EmailChangeReversals::class)->issue($row, $old, $row->email);
    });
}

function rpUrl(string $plane, string $path): string
{
    return $plane === 'console' ? 'http://'.config('tenancy.platform_host').$path : 'http://a.test/admin'.$path;
}

/** The next request starts from its cookie alone, in a clean container, as every request does in production. */
function rpForget(): void
{
    app('session.store')->flush();
    Auth::forgetGuards();
    app()->forgetScopedInstances();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
}

/** A browser signed in as $user on the plane's host, which has opened a page since: its session id. */
function rpSignedIn(object $test, User $user, string $plane): string
{
    $store = app('session.store');
    $store->flush();
    $store->setId(Str::random(40));
    $store->start();
    $request = Request::create(rpUrl($plane, '/login'));
    $request->setLaravelSession($store);
    app()->instance('request', $request);
    Auth::login($user);
    $store->save();
    $sid = $store->getId();
    rpGet($test, $sid, rpUrl($plane, '/account'))->assertOk();

    return $sid;
}

function rpGet(object $test, string $sid, string $url, string $ip = '203.0.113.5'): TestResponse
{
    rpForget();

    return $test->flushHeaders()->withServerVariables(['REMOTE_ADDR' => $ip])->withCookie((string) config('session.cookie'), $sid)->get($url);
}

/**
 * A Livewire update of the page drawn in $page, as its script sends it.
 *
 * @param  array<string, mixed>  $updates
 * @param  list<mixed>  $params
 */
function rpPress(object $test, string $sid, TestResponse|array $page, string $url, string $method, array $updates = [], string $ip = '203.0.113.5', array $params = []): TestResponse
{
    $snapshots = is_array($page) ? $page : [rpSnapshot($page)];
    rpForget();
    $parts = parse_url($url);

    return $test->flushHeaders()->withHeader('X-Livewire', '1')->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withCredentials()->withCookie((string) config('session.cookie'), $sid)
        ->postJson($parts['scheme'].'://'.$parts['host'].'/livewire/update', ['components' => array_map(fn (string $snapshot): array => [
            'snapshot' => $snapshot, 'updates' => $updates, 'calls' => [['method' => $method, 'params' => $params, 'metadata' => []]],
        ], $snapshots)]);
}

function rpSnapshot(TestResponse $page): string
{
    expect(preg_match('/wire:snapshot="([^"]*)"/', (string) $page->assertOk()->getContent(), $found))->toBe(1);

    return html_entity_decode($found[1], ENT_QUOTES);
}

function rpState(TestResponse $update): string
{
    return (string) json_decode((string) $update->assertOk()->json('components.0.snapshot'), true)['data']['state'];
}

function rpRedirect(TestResponse $update): string
{
    return (string) $update->assertOk()->json('components.0.effects.redirect');
}

/** Whether the reset page says the password is set, with the way to the website's sign-in page. */
function rpPasswordSet(TestResponse $update): bool
{
    $html = (string) $update->assertOk()->json('components.0.effects.html');

    return str_contains($html, 'Đã đặt mật khẩu mới') && str_contains($html, 'href="http://a.test/admin/login"');
}

/** The session the browser goes on with after $response. */
function rpNextSid(TestResponse $response): string
{
    return (string) $response->getCookie((string) config('session.cookie'))?->getValue();
}

function rpStored(string $sid): string
{
    return (string) app('session.store')->getHandler()->read($sid);
}

/** @param list<string> $addresses */
function rpLimit(array $addresses): void
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->updateOrCreate(
        ['group_name' => AdminAddressLimit::GROUP, 'key' => AdminAddressLimit::KEY],
        ['value' => ['on' => true, 'entries' => array_map(fn (string $a): array => ['address' => $a, 'note' => ''], $addresses)]],
    ));
}

/** A browser in which platform staff is signed in as a member of website 1 for support: its session id. */
function rpSupporting(object $test): string
{
    $token = app(SupportSignIn::class)->issue(rpPerson('nhanvien', 'support'), Site::query()->findOrFail(1), blockLibraryUser(1, 'owner'), 'Khách cần giúp', 15, RP_UA);
    rpForget();

    return rpNextSid($test->withHeader('User-Agent', RP_UA)->get('http://a.test/admin/support/enter?token='.$token)->assertStatus(303));
}

/** The words «Gửi liên kết mới» answers $ip with under a dead link of $email, the address blanked. */
function rpResend(object $test, string $email, string $ip): string
{
    $sid = Str::random(40);
    $url = 'http://a.test/admin/reset-password?'.http_build_query(['token' => 'abc', 'email' => $email]);
    $html = (string) rpPress($test, $sid, rpGet($test, $sid, $url, $ip)->assertSee('Gửi liên kết mới'), $url, 'resend', ip: $ip)
        ->assertOk()->json('components.0.effects.html');

    return trim((string) preg_replace(['/\s+/', '/\S+\*\*\*@/u'], [' ', '***@'], strip_tags($html)));
}

/** From the open page to the new password: press, land on the reset page, set it. Returns the last answer. */
function rpTakeBack(object $test, string $sid, string $plane, string $token, string $ip = '203.0.113.5'): TestResponse
{
    $url = rpUrl($plane, '/email/not-me?token='.$token);
    $pressed = rpPress($test, $sid, rpGet($test, $sid, $url, $ip), $url, 'block', ip: $ip);
    $to = rpRedirect($pressed);
    expect($to)->toContain('/reset-password?token=');

    $next = rpNextSid($pressed);
    $page = rpGet($test, $next, $to, $ip)->assertSee('Đã chặn xong')->assertSee('Đặt mật khẩu mới để vào lại');

    return rpPress($test, $next, $page, $to, 'resetPassword', ['password' => RP_PASSWORD, 'password_confirmation' => RP_PASSWORD], $ip);
}

// ── a browser that still holds a sign-in ────────────────────────────────────────────────

it('takes the account back and sets the password in a browser still signed in as the member', function (Closure $since): void {
    $member = rpPerson('quan');
    $sid = rpSignedIn($this, $member, 'website');
    $token = rpMoved($member);
    $since($member, $sid);

    $done = rpTakeBack($this, $sid, 'website', $token);

    expect(rpPasswordSet($done))->toBeTrue()
        ->and($member->fresh()->email)->toBe('quan@recovery.example.com')
        ->and(Hash::check(RP_PASSWORD, (string) $member->fresh()->password))->toBeTrue()
        // the sign-in this browser held is gone from the store, and the new session is a visitor's
        ->and(rpStored($sid))->toBe('');
    rpGet($this, rpNextSid($done), 'http://a.test/admin')->assertRedirect('http://a.test/admin/login');
})->with([
    'the address alone was changed' => [fn (User $member, string $sid) => null],
    'the password was changed too' => [fn (User $member, string $sid) => $member->fresh()->forceFill(['password' => Hash::make('of-somebody-else')])->save()],
    'the sign-in was ended from another device' => [fn (User $member, string $sid) => app(SignedInDevices::class)->forget($member->id, SignedInDevices::keyOf($sid))],
]);

it('takes the account back on the console, where staff without the authenticator app is signed in', function (): void {
    $member = rpPerson('quan');
    $sid = rpSignedIn($this, rpPerson('nhanvien', 'support'), 'console');

    rpTakeBack($this, $sid, 'console', rpMoved($member));

    expect($member->fresh()->email)->toBe('quan@recovery.example.com')
        ->and(Hash::check(RP_PASSWORD, (string) $member->fresh()->password))->toBeTrue()
        ->and(rpStored($sid))->toBe('');
});

it('blocks the account of signed-in staff without the authenticator app, and sends them to support', function (): void {
    $staff = rpPerson('nhanvien', 'support');
    $sid = rpSignedIn($this, $staff, 'console');
    $url = rpUrl('console', '/email/not-me?token='.rpMoved($staff));

    $pressed = rpPress($this, $sid, rpGet($this, $sid, $url), $url, 'block');

    expect(rpState($pressed))->toBe('staff_without_app')
        ->and($staff->fresh()->hasNoAddress())->toBeTrue()
        ->and(rpStored($sid))->toBe('');
    // the page still answers in the new session
    rpPress($this, rpNextSid($pressed), [(string) $pressed->json('components.0.snapshot')], $url, 'keep')->assertOk();
});

it('ends whatever sign-in the browser holds, somebody else\'s too, only there', function (): void {
    $other = rpPerson('lan');
    $other->forceFill(['remember_token' => 'remembered-elsewhere'])->save();
    $sid = rpSignedIn($this, $other, 'website');

    rpTakeBack($this, $sid, 'website', rpMoved(rpPerson('quan')));

    $key = SignedInDevices::keyOf($sid);
    expect(rpStored($sid))->toBe('')
        ->and(app(SignedInDevices::class)->exists($other->id, $key))->toBeFalse()
        ->and($other->fresh()->remember_token)->toBe('remembered-elsewhere')
        ->and($other->fresh()->password)->toBe($other->password);
});

it('leaves the sign-in alone when the page opens, for «Đúng là tôi đổi» and for a dead link', function (): void {
    $other = rpPerson('lan');
    $sid = rpSignedIn($this, $other, 'website');
    $member = rpPerson('quan');
    $token = rpMoved($member);
    $url = rpUrl('website', '/email/not-me?token='.$token);

    $page = rpGet($this, $sid, $url);
    expect(rpState(rpPress($this, $sid, $page, $url, 'keep')))->toBe('kept')
        ->and($member->fresh()->email)->toBe('nguoila@recovery.example.com');
    rpGet($this, $sid, 'http://a.test/admin/account')->assertOk();

    // used from another browser since this page opened
    app(EmailChangeReversals::class)->use($token);
    expect(rpState(rpPress($this, $sid, $page, $url, 'block')))->toBe('dead');
    rpGet($this, $sid, rpUrl('website', '/email/not-me?token='.str_repeat('a', 64)))->assertSee('Liên kết này không còn dùng được');
    rpGet($this, $sid, 'http://a.test/admin/account')->assertOk();
});

it('keeps the language of the page after the sign-in is gone', function (): void {
    $member = rpPerson('quan');
    $member->forceFill(['preferences' => ['locale' => 'en']])->save();
    $sid = rpSignedIn($this, $member->fresh(), 'website');
    $url = rpUrl('website', '/email/not-me?token='.rpMoved($member));

    $pressed = rpPress($this, $sid, rpGet($this, $sid, $url)->assertSee('Block and take my account back'), $url, 'block');

    rpGet($this, rpNextSid($pressed), rpRedirect($pressed))->assertOk()->assertSee('Set a new password to get back in');
});

it('ends a support session in this browser on record, once', function (): void {
    $sid = rpSupporting($this);

    rpTakeBack($this, $sid, 'website', rpMoved(rpPerson('quan')));

    $end = AuditLog::query()->where('action', 'support.session.ended')->sole();
    expect($end->meta)->toBe(['why' => 'logged_out'])->and($end->site_id)->toBe(1);
});

it('keeps the account taken back when the support session cannot be closed on record', function (string $verb, string $action, string $fault): void {
    $sid = rpSupporting($this);
    $member = rpPerson('quan');
    $url = rpUrl('website', '/email/not-me?token='.rpMoved($member));
    // the old address is somebody else's by now: the outcome after which the page asks the database nothing more
    User::factory()->create(['email' => 'quan@recovery.example.com']);
    $page = rpGet($this, $sid, $url);
    $code = AuditLog::query()->where('action', SupportSessions::ENTERED)->sole()->support_session_ulid;

    $armed = true;
    DB::beforeExecuting(function (string $query, array $bindings) use (&$armed, $verb, $action, $code, $fault): void {
        if ($armed && str_starts_with($query, $verb) && in_array($action, $bindings, true) && in_array($code, $bindings, true)) {
            $armed = false;
            // PostgreSQL itself raises it, so the transaction it runs in is aborted for real; Laravel knows a
            // lock conflict by these very words
            $said = $fault === '40P01' ? 'deadlock detected' : 'staged';
            DB::unprepared("do \$\$ begin raise exception '{$said}' using errcode = '{$fault}'; end \$\$");
        }
    });
    $pressed = rpPress($this, $sid, $page, $url, 'block');

    expect($armed)->toBeFalse()
        ->and(rpState($pressed))->toBe('address_taken')
        // what the page says is what is stored
        ->and($member->fresh()->hasNoAddress())->toBeTrue()
        ->and(EmailChangeReversal::query()->whereNull('used_at')->count())->toBe(0)
        ->and(rpStored($sid))->toBe('');
})->with([
    'reading its entry fails' => ['select', SupportSessions::ENTERED, '57014'],
    'writing its end fails' => ['insert', SupportSessions::ENDED, '57014'],
    'writing its end meets a lock conflict' => ['insert', SupportSessions::ENDED, '40P01'],
]);

it('sets the password of a mailed reset link in a browser signed in under the old password', function (): void {
    $member = rpPerson('quan');
    $sid = rpSignedIn($this, $member, 'website');
    $member->fresh()->forceFill(['password' => Hash::make('of-somebody-else')])->save();
    $url = rpUrl('website', '/reset-password?'.http_build_query(['token' => Password::broker()->createToken($member->fresh()), 'email' => $member->email]));

    $done = rpPress($this, $sid, rpGet($this, $sid, $url), $url, 'resetPassword', ['password' => RP_PASSWORD, 'password_confirmation' => RP_PASSWORD]);

    expect(rpPasswordSet($done))->toBeTrue()
        ->and(Hash::check(RP_PASSWORD, (string) $member->fresh()->password))->toBeTrue();
    // the old sign-in is worth no more than before
    rpGet($this, $sid, 'http://a.test/admin/account')->assertRedirect('http://a.test/admin/login');
});

// ── the website's own locks ─────────────────────────────────────────────────────────────

it('answers from an address the website\'s limit refuses, and leaves the rest behind it', function (): void {
    rpLimit(['203.0.113.0/24']);
    $member = rpPerson('quan');

    $done = rpTakeBack($this, Str::random(40), 'website', rpMoved($member), RP_OUTSIDE);
    expect(Hash::check(RP_PASSWORD, (string) $member->fresh()->password))->toBeTrue();

    $sid = rpNextSid($done);
    foreach (['/login', '/forgot-password'] as $path) {
        rpGet($this, $sid, 'http://a.test/admin'.$path, RP_OUTSIDE)->assertForbidden()->assertSee('Không vào được trang quản trị từ nơi này');
    }
    // the new password opens nothing from there either
    $sid = rpSignedIn($this, $member->fresh(), 'website');
    rpGet($this, $sid, 'http://a.test/admin/account', RP_OUTSIDE)->assertForbidden();
});

it('refuses from there an update of any other page, alone or beside a recovery page', function (): void {
    config(['app.debug' => false]); // Livewire answers a broken checksum with its own status, as in production
    $sid = Str::random(40);
    $login = rpSnapshot(rpGet($this, $sid, 'http://a.test/admin/login'));
    $recovery = rpSnapshot(rpGet($this, $sid, 'http://a.test/admin/email/not-me'));
    // a page that only calls itself one
    $renamed = str_replace('"admin.login"', '"admin.not-me"', $login);
    rpLimit(['203.0.113.0/24']);

    $status = fn (array $snapshots): int => rpPress($this, $sid, $snapshots, 'http://a.test/admin', '$refresh', ip: RP_OUTSIDE)->status();
    expect($status([$recovery]))->toBe(200)
        ->and($status([$login]))->toBe(403)
        ->and($status([$recovery, $login]))->toBe(403)
        ->and($status([$login, $recovery]))->toBe(403)
        ->and($status([]))->toBe(403)
        ->and($renamed)->not->toBe($login);

    // past the limit by its name, then refused by Livewire's own checksum
    $refused = rpPress($this, $sid, [$renamed], 'http://a.test/admin', '$refresh', ip: RP_OUTSIDE);
    expect($refused->exception)->toBeInstanceOf(CorruptComponentPayloadException::class)
        ->and($refused->status())->toBe(419);
});

it('answers on a website that is not open, and opens nothing else there', function (string $status): void {
    $member = rpPerson('quan');
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);

    $done = rpTakeBack($this, Str::random(40), 'website', rpMoved($member));

    expect(Hash::check(RP_PASSWORD, (string) $member->fresh()->password))->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('status'))->toBe($status);
    if ($status === 'suspended') {
        rpGet($this, rpNextSid($done), 'http://a.test/admin/login')->assertForbidden();
    }
})->with(['paused', 'suspended']);

it('says after the new password whether the sign-in page opens there, and shows the way to it only then', function (string $status, string $ip, ?string $why): void {
    $member = rpPerson('quan');
    SocialIdentity::query()->create(['user_id' => $member->id, 'provider' => 'google', 'sub' => 'sub-'.$member->ulid, 'email' => 'q@gmail.example.com'])
        ->forceFill(['created_at' => now()->subYear(), 'updated_at' => now()->subYear()])->saveQuietly();
    rpLimit(['203.0.113.0/24']);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);

    $done = rpTakeBack($this, Str::random(40), 'website', rpMoved($member), $ip);
    $html = (string) $done->assertOk()->json('components.0.effects.html');
    $answers = array_map(fn (string $path): int => rpGet($this, rpNextSid($done), 'http://a.test/admin'.$path, $ip)->status(), ['/login', '/forgot-password']);
    $dead = (string) rpGet($this, Str::random(40), rpUrl('website', '/email/not-me?token='.str_repeat('a', 64)), $ip)->assertOk()->getContent();
    $link = rpUrl('website', '/reset-password?'.http_build_query(['token' => Password::broker()->createToken($member->fresh()), 'email' => $member->email]));
    $form = (string) rpGet($this, Str::random(40), $link, $ip)->assertOk()->getContent();

    expect(Hash::check(RP_PASSWORD, (string) $member->fresh()->password))->toBeTrue()
        ->and($html)->toContain('Đã đặt mật khẩu mới')->toContain('Mật khẩu đã được đặt lại.')
        ->and($dead)->toContain('Liên kết này không còn dùng được')->toContain('hotro@nentang.test')
        // what the pages say is what the sign-in pages do
        ->and($answers)->toBe($why === null ? [200, 200] : [403, 403]);
    if ($why === null) {
        expect($form)->toContain('Quay lại đăng nhập')
            ->and($html)->toContain('href="http://a.test/admin/login" class="auth-submit"')->toContain('Google')
            ->not->toContain('Chưa đăng nhập được ở website này')
            ->and($dead)->toContain('Quên mật khẩu — nhận liên kết mới')->toContain('Mở trang đăng nhập')->toContain('Về trang đăng nhập')
            ->not->toContain('Chưa đăng nhập được ở website này');

        return;
    }
    expect($html)->toContain('Mật khẩu mới dùng cho mọi website bạn đang tham gia.')->toContain('Chưa đăng nhập được ở website này')->toContain($why)
        ->toContain('Làm tiếp')->toContain('hotro@nentang.test')
        ->and($dead)->toContain('Chưa đăng nhập được ở website này')->toContain(rtrim($why, '.').', nên lúc này chưa dùng được «Quên mật khẩu» ở website này.')
        ->toContain(...$status === 'active'
            ? ['Đăng nhập từ mạng website cho phép', 'Không vào được mạng đó, hoặc nghi người khác đã đổi giới hạn này']
            : ['hỗ trợ kiểm tra việc chặn đã xong chưa', 'Cần vào website này khi nó mở lại: liên hệ chủ website.'])
        ->and($form)->toContain('id="password_confirmation"')->not->toContain('Quay lại đăng nhập')
        ->and($html)
        ->not->toContain('class="auth-submit"')->not->toContain('Google')->not->toContain('Vui lòng đăng nhập.')
        // no way on that ends on a refusal, and nothing about an account
        ->and($dead)->not->toContain('Quên mật khẩu — nhận liên kết mới')->not->toContain('Mở trang đăng nhập')->not->toContain('Về trang đăng nhập')->not->toContain('@recovery');
})->with([
    'open' => ['active', '203.0.113.5', null],
    'paused as idle' => ['paused', '203.0.113.5', null],
    'suspended' => ['suspended', '203.0.113.5', 'Website này đang tạm ngưng nên trang đăng nhập của nó chưa mở.'],
    'archived' => ['archived', '203.0.113.5', 'Website này đang tạm ngưng nên trang đăng nhập của nó chưa mở.'],
    'from another network' => ['active', RP_OUTSIDE, 'và mạng bạn đang dùng không nằm trong số đó.'],
    'suspended, from another network' => ['suspended', RP_OUTSIDE, 'Website này đang tạm ngưng nên trang đăng nhập của nó chưa mở.'],
]);

it('hands the page that stays the form token of the new session', function (): void {
    $member = rpPerson('quan');
    $token = rpMoved($member);
    User::factory()->create(['email' => $member->email]);
    $sid = Str::random(40);
    $url = rpUrl('website', '/email/not-me?token='.$token);
    $page = rpGet($this, $sid, $url);
    $pressed = rpPress($this, $sid, $page, $url, 'block');

    $now = app('session.store');
    $now->setId(rpNextSid($pressed));
    $now->start();
    $html = (string) $pressed->assertOk()->json('components.0.effects.html');
    expect($html)->toContain('Đã chặn')->toContain('data-csrf="'.$now->token().'"')
        ->and((string) $page->getContent())->not->toContain($now->token())
        // the first one in the document is the one Livewire reads, unless a meta tag names a token
        ->and((string) $page->getContent())->not->toContain('csrf-token')
        ->and(strpos((string) $page->getContent(), 'data-csrf='))->toBe(strpos((string) $page->getContent(), 'data-csrf=', (int) strpos((string) $page->getContent(), '<div class="auth-glass"')));
});

it('withdraws an invitation the account sent, on a closed website and from a refused address, in this browser alone', function (): void {
    $member = rpPerson('quan');
    $invite = fn (string $to): string => app(Tenancy::class)->enter(1, fn (): string => Invitation::query()->create([
        'email' => $to, 'token_hash' => hash('sha256', $to), 'invited_by' => $member->id, 'sent_at' => now(), 'expires_at' => now()->addDay(),
    ])->ulid);
    [$first, $second] = [$invite('ngoc@khach.example.com'), $invite('kevin@khach.example.com')];
    $pending = fn (): int => DB::connection('pgsql_admin')->table('invitations')->whereNull('revoked_at')->count();
    rpLimit(['203.0.113.0/24']);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']);

    $url = rpUrl('website', '/email/not-me?token='.rpMoved($member));
    $pressed = rpPress($this, Str::random(40), rpGet($this, Str::random(40), $url, RP_OUTSIDE), $url, 'block', ip: RP_OUTSIDE);
    $to = rpRedirect($pressed);
    $mine = rpNextSid($pressed);
    $page = rpGet($this, $mine, $to, RP_OUTSIDE)->assertSee('Tài khoản này có 2 lời mời thành viên đang chờ');
    $withdraw = fn (string $sid, string $ulid): string => (string) rpPress($this, $sid, $page, $to, 'withdrawInvitation', ip: RP_OUTSIDE, params: [$ulid])
        ->assertOk()->json('components.0.effects.html');

    // the same link and the very same page in another browser: no list, and no withdrawal
    $theirs = Str::random(40);
    rpGet($this, $theirs, $to, RP_OUTSIDE)->assertSee('Đặt mật khẩu mới')->assertDontSee('lời mời thành viên');
    expect($withdraw($theirs, $first))->toContain('Chưa hủy được lời mời này')->and($pending())->toBe(2);

    expect($withdraw($mine, $first))->toContain('Đã hủy lời mời gửi tới ng***@khach.example.com')->and($pending())->toBe(1);

    // the right left the browser with the sign-in that followed there
    $store = app('session.store');
    $store->setId($mine);
    $store->start();
    Auth::login($member->fresh());
    $store->save();
    expect($withdraw($store->getId(), $second))->toContain('Chưa hủy được lời mời này')->and($pending())->toBe(1);
});

it('shows the page again when that browser reloads it, in the same session and stored nowhere, and calls the link dead in any other', function (): void {
    $member = rpPerson('quan');
    $ulid = app(Tenancy::class)->enter(1, fn (): string => Invitation::query()->create([
        'email' => 'ngoc@khach.example.com', 'token_hash' => hash('sha256', 'ngoc'), 'invited_by' => $member->id, 'sent_at' => now(), 'expires_at' => now()->addDay(),
    ])->ulid);
    $url = rpUrl('website', '/email/not-me?token='.rpMoved($member));
    rpPerson('quan');   // the earlier address is somebody else's by now
    $sid = Str::random(40);
    $pressed = rpPress($this, $sid, rpGet($this, $sid, $url), $url, 'block');
    expect(rpState($pressed))->toBe('address_taken');
    $mine = rpNextSid($pressed);

    foreach (range(1, 2) as $time) {
        $page = rpGet($this, $mine, $url)->assertOk()->assertSee('Đã chặn tài khoản')->assertSee('qu***@recovery.example.com')
            ->assertSee('Tài khoản này có 1 lời mời thành viên đang chờ')->assertSee('ng***@khach.example.com');
        expect(rpNextSid($page))->toBe($mine)
            ->and((string) $page->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
    }
    rpGet($this, Str::random(40), $url)->assertOk()->assertSee('Liên kết này không còn dùng được')
        ->assertDontSee('lời mời thành viên')->assertDontSee('recovery.example.com');

    // the reloaded page is as good as the first one
    expect((string) rpPress($this, $mine, $page, $url, 'withdrawInvitation', params: [$ulid])->assertOk()->json('components.0.effects.html'))
        ->toContain('Đã hủy lời mời gửi tới ng***@khach.example.com');
    rpGet($this, $mine, $url)->assertSee('Đã chặn tài khoản')->assertDontSee('lời mời thành viên');
});

it('mails a new reset link from a refused address and on a closed website: to a member only, within the hourly caps, with one answer', function (Closure $close): void {
    $member = rpPerson('quan');
    $outsider = User::factory()->create(['email' => 'ngoai@recovery.example.com']);
    $close();
    $source = ClientAddress::bucket(RP_OUTSIDE);
    $perAddress = fn (string $email): string => 'admin-forgot:'.sha1($email.'|'.$source);

    $answer = rpResend($this, $member->email, RP_OUTSIDE);
    expect($answer)->toContain('Kiểm tra hộp thư')
        ->and(rpResend($this, $outsider->email, RP_OUTSIDE))->toBe($answer)
        ->and(rpResend($this, 'khongco@recovery.example.com', RP_OUTSIDE))->toBe($answer)
        // every ask counts, whoever the address belongs to
        ->and((int) RateLimiter::attempts('admin-forgot-ip:'.sha1($source)))->toBe(3)
        ->and((int) RateLimiter::attempts($perAddress($member->email)))->toBe(1)
        ->and((int) RateLimiter::attempts($perAddress('khongco@recovery.example.com')))->toBe(1);
    Notification::assertSentToTimes($member, ResetPasswordLinkNotification::class, 1);
    Notification::assertCount(1);

    // past the cap: the same answer, no mail
    $other = rpPerson('lan');
    RateLimiter::increment($perAddress($other->email), 3600, 5);
    expect(rpResend($this, $other->email, RP_OUTSIDE))->toBe($answer)
        ->and(AuditLog::query()->where('action', 'auth.password.forgot_throttled')->count())->toBe(1);
    Notification::assertCount(1);
})->with([
    'an address the limit refuses' => [fn () => rpLimit(['203.0.113.0/24'])],
    'a suspended website' => [fn () => DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended'])],
]);

it('shows a visitor without a valid token the same from outside the limit as from inside', function (string $query): void {
    rpPerson('quan');
    rpLimit(['203.0.113.0/24']);
    $text = function (string $ip) use ($query): string {
        Cache::flush();
        $html = (string) rpGet($this, Str::random(40), 'http://a.test/admin/reset-password'.$query, $ip)->assertOk()->getContent();

        return trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $html))));
    };

    expect($text(RP_OUTSIDE))->toBe($text('203.0.113.5'))
        ->toContain('Chưa đặt lại được mật khẩu')
        ->not->toContain('quan@')->not->toContain('Đã chặn');
})->with([
    'no link' => '',
    'a member\'s address' => '?token=abc&email=quan@recovery.example.com',
    'an address without an account' => '?token=abc&email=khongco@recovery.example.com',
]);

it('names every page of a website\'s admin the address limit does not hold', function (): void {
    $open = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteItem $route): bool => str_starts_with((string) $route->getName(), 'admin.') && str_starts_with($route->uri(), 'admin'))
        ->reject(fn (RouteItem $route): bool => in_array(RestrictAdminAddress::class, app('router')->gatherRouteMiddleware($route), true));

    expect($open->map(fn (RouteItem $route): string => (string) $route->getName())->sort()->values()->all())->toBe([
        'admin.email.not-me',
        'admin.logout',
        'admin.password.reset',
        'admin.signup.enter',
        'admin.support.enter',
    ]);

    // the two among them that are pages are the ones whose updates pass, and ask nothing of the website's state
    $pages = $open->only($open->filter(fn (RouteItem $route): bool => in_array(ltrim((string) $route->getControllerClass(), '\\'), AccountRecoveryPages::COMPONENTS, true))->keys());
    expect($pages->map(fn (RouteItem $route): string => (string) $route->getName())->sort()->values()->all())->toBe(['admin.email.not-me', 'admin.password.reset'])
        ->and(AccountRecoveryPages::COMPONENTS)->toBe([NotMe::class, ResetPassword::class])
        ->and($pages->filter(fn (RouteItem $route): bool => collect(app('router')->gatherRouteMiddleware($route))
            ->contains(fn (mixed $m): bool => is_string($m) && str_starts_with($m, EnsureSiteActive::class)))->all())->toBe([]);
});

it('counts on the token alone: a wrong one changes nothing from anywhere', function (): void {
    $member = rpPerson('quan');
    rpMoved($member);
    $url = rpUrl('website', '/email/not-me?token='.str_repeat('b', 64));
    $sid = Str::random(40);

    expect(rpState(rpPress($this, $sid, rpGet($this, $sid, $url), $url, 'block')))->toBe('dead')
        ->and($member->fresh()->email)->toBe('nguoila@recovery.example.com')
        ->and(EmailChangeReversal::query()->whereNull('used_at')->count())->toBe(1);
});
