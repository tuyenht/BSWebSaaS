<?php

use App\Modules\Admin\Livewire\Settings\Domains;
use App\Modules\Admin\Notifications\DomainHelpRequestNotification;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\AttachDomain;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DnsLookup;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\PointingMethod;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Jobs\IssueDomainCertificate;
use App\Modules\Tenancy\Jobs\ProbeDomain;
use Dom\HTMLDocument;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\FakeDns;
use Tests\Fixtures\LastPlaceTaken;

/*
 * A website's Domains screen (design.md §28): its owner adds their own name, points it, proves it
 * is theirs when another site holds it, turns HTTPS on, picks the main name and the spelling that
 * runs, asks support for help — and sees what went wrong. `domains` has no row-level security, so
 * the screen only ever finds a name inside the site it is about; a name of another site is "not
 * found". Reading needs domains.view (support staff may look); every change needs domains.manage
 * and is never made on a member's behalf.
 */

beforeEach(function (): void {
    app()->setLocale('vi');
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate users, audit_logs, site_notifications restart identity cascade');
    // Both sites may use their own domains (entitlement comes before any permission).
    DB::connection('pgsql_admin')->table('site_modules')->insert([
        ['site_id' => 1, 'module_key' => 'domains', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => 2, 'module_key' => 'domains', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
    foreach (['domain-help:1', 'domain-help:2', 'domain-https:tencongty.vn', 'domain-https:www.tencongty.vn'] as $key) {
        RateLimiter::clear($key);
    }
    config([
        'tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test'],
        'tenancy.custom_domains.ip' => FakeDns::PLATFORM_IP,
    ]);
    $this->dns = FakeDns::install();
    Queue::fake();
});

/** A fresh member of $site holding the corporate role template $name. */
function dsMember(int $site, string $name): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $perms = $tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions'];
    $user = User::factory()->create(['name' => 'Member '.$name]);

    app(Tenancy::class)->enter($site, function () use ($name, $tpl, $perms, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($perms);
        $user->assignRole($role);
    });
    app(TeamContext::class)->forget();

    return $user;
}

function dsStaff(string $role): User
{
    $user = User::factory()->create(['name' => 'Staff '.$role]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

/** A pair of spellings on $site: $runs runs and gets $columns; its twin redirects. */
function dsPair(int $site, string $runs, array $columns = [], array $twin = []): void
{
    $base = ['site_id' => $site, 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()];
    $table = DB::connection('pgsql_admin')->table('domains');
    $table->insert([...$base, 'hostname' => $runs, 'is_redirect' => false, ...$columns]);
    $table->insert([...$base, 'hostname' => str_starts_with($runs, 'www.') ? substr($runs, 4) : 'www.'.$runs, 'is_redirect' => true, ...$twin]);
}

function dsLive(int $site, string $runs, bool $primary = false): void
{
    if ($primary) {
        DB::connection('pgsql_admin')->table('domains')->where('site_id', $site)->update(['is_primary' => false]);
    }
    dsPair($site, $runs, ['verified_at' => now(), 'ssl_status' => 'active', 'is_primary' => $primary], ['verified_at' => now(), 'ssl_status' => 'active']);
}

/** Staff sign in as $user for support, in the session the screen's requests use. */
function dsSupport(User $user, int $site = 1): void
{
    $session = app('session')->driver();
    app(SupportSession::class)->start(dsStaff('support'), $user, $site, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware, so nothing starts the session on them;
    // hand each one this session, as StartSession does on a real request.
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
}

/** The screen as $user sees it on the admin of $site. */
function dsScreen(User $user, int $site = 1, bool $support = false): Testable
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($user);
    if ($support) {
        dsSupport($user, $site);
    }

    return app(Tenancy::class)->enter($site, fn () => Livewire::actingAs($user)->test(Domains::class));
}

/** Run $then inside $site, where the screen's later calls happen. */
function dsIn(int $site, Closure $then): mixed
{
    return app(Tenancy::class)->enter($site, $then);
}

/** The answers to the last check of $host, asked for as the queue's worker does (outside any site). */
function dsAnswer(?string $host = null): void
{
    $job = Queue::pushed(ProbeDomain::class, fn (ProbeDomain $job): bool => $host === null || $job->host === $host)->last();
    assert($job instanceof ProbeDomain);
    app()->call([$job, 'handle']);
}

/** Press «Kiểm tra» on $name, let the queue ask DNS, and let the screen's poll fetch the outcome. */
function dsCheck(Testable $screen, string $name): Testable
{
    dsIn(1, fn () => $screen->call('check', $name));
    dsAnswer();

    return dsIn(1, fn () => $screen->call('finishChecks'));
}

/** DNS that must not be asked now: any lookup breaks. */
function dsNoDns(): void
{
    app()->instance(DnsLookup::class, new class implements DnsLookup
    {
        #[Override]
        public function addresses(string $host): never
        {
            throw new RuntimeException("DNS was asked about {$host}");
        }

        #[Override]
        public function txt(string $host): never
        {
            throw new RuntimeException("DNS was asked about {$host}");
        }
    });
}

/** Take the module, or the member's permission to change names, away from site 1. */
function dsTakeAway(string $what, User $member): void
{
    if ($what === 'the plan') {
        DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->delete();
        app()->forgetScopedInstances(); // the next request reads the plan again

        return;
    }

    app(Tenancy::class)->enter(1, function () use ($member, $what): void {
        $role = Role::findOrCreate('narrowed', PermissionRegistry::GUARD);
        $role->forceFill(['level' => 50])->save();
        $role->syncPermissions($what === 'the change permission' ? ['domains.view'] : []);
        $member->syncRoles([$role]);
    });
    app(TeamContext::class)->forget();
}

const DS_UNKNOWN = 'Chưa hỏi được máy chủ tên miền của tencongty.vn lúc này — hệ thống sẽ tự kiểm tra lại.';
const DS_THROTTLE = 'Vừa kiểm tra — thử lại sau ít phút. Hệ thống vẫn tự kiểm tra.';

/** What the one status line of $name reads out now. */
function dsSaid(Testable $screen, string $name): string
{
    $lines = HTMLDocument::createFromString('<!doctype html>'.$screen->html(), LIBXML_NOERROR)
        ->querySelectorAll('[wire\\:key="dg-'.$name.'"] [role="status"]');
    expect($lines->length)->toBe(1);

    return trim((string) $lines->item(0)?->textContent);
}

function dsHosts(int $site): array
{
    return DB::connection('pgsql_admin')->table('domains')->where('site_id', $site)->orderBy('hostname')->pluck('hostname')->all();
}

function dsRow(string $host, int $site = 1): ?object
{
    return DB::connection('pgsql_admin')->table('domains')->where('site_id', $site)->where('hostname', $host)->first();
}

function dsTrail(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'tenancy.domain.%')->orderBy('id')->pluck('action')->all();
}

// ── Who sees what ────────────────────────────────────────────────────────────

it('shows the site\'s own names to whoever may view them, and none of another site\'s', function (): void {
    dsLive(1, 'tencongty.vn', primary: true);
    dsPair(2, 'cua-site-b.vn');

    dsScreen(dsMember(1, 'owner'))
        ->assertOk()
        ->assertSee('Tên miền của website')
        ->assertSee('tencongty.vn')
        ->assertSee('a.test')
        ->assertDontSee('cua-site-b.vn')
        ->assertDontSee('b.test');
});

it('lets an editor look but not change: read-only, no add, no next step', function (): void {
    dsPair(1, 'tencongty.vn');

    dsScreen(dsMember(1, 'editor'))
        ->assertOk()
        ->assertSee('Bạn chỉ xem được tên miền. Thêm, kiểm tra, gỡ cần quyền quản lý tên miền.')
        ->assertDontSeeHtml('wire:click="openAdd"')
        ->assertSee('Trỏ tên miền về hệ thống');
});

it('tells a member without the view permission so, naming their role', function (): void {
    dsScreen(dsMember(1, 'author'))
        ->assertOk()
        ->assertSee('Bạn chưa có quyền quản lý tên miền')
        ->assertSee('Nhóm quyền “'.__('rbac.role.author').'” không có quyền quản lý tên miền.')
        ->assertDontSee('a.test');
});

it('refuses every action to a member without the view permission', function (string $method, array $args): void {
    dsPair(1, 'tencongty.vn');

    dsScreen(dsMember(1, 'author'))->call($method, ...$args)->assertForbidden();

    expect(dsHosts(1))->toBe(['a.test', 'tencongty.vn', 'www.tencongty.vn']);
})->with([
    ['openAdd', []], ['submitAdd', []], ['check', ['tencongty.vn']], ['enableHttps', ['tencongty.vn']],
    ['askPrimary', ['tencongty.vn']], ['askRemove', ['tencongty.vn']], ['switchSpelling', ['tencongty.vn']],
    ['confirmOk', []], ['requestHelp', ['tencongty.vn']], ['togglePanel', ['tencongty.vn']],
    ['pickApex', ['tencongty.vn', 'ip']], ['copied', ['target', 'tencongty.vn']], ['acknowledgeTaken', ['X']],
]);

it('gives the poll of a member who may not look the no-permission screen, and nothing else', function (): void {
    dsPair(1, 'tencongty.vn');

    dsScreen(dsMember(1, 'author'))->call('finishChecks')->assertSee('Bạn chưa có quyền quản lý tên miền')->assertDontSee('a.test');
});

it('refuses a change to a member who may only look', function (): void {
    dsPair(1, 'tencongty.vn');

    dsScreen(dsMember(1, 'editor'))->call('askRemove', 'tencongty.vn')->assertForbidden();

    expect(dsHosts(1))->toContain('tencongty.vn');
});

it('lets support staff signed in as a member look, and never change a name', function (): void {
    Notification::fake();
    dsPair(1, 'tencongty.vn');

    $screen = dsScreen(dsMember(1, 'owner'), support: true)
        ->assertOk()
        ->assertSee('Không làm được việc này khi nhân viên hỗ trợ đang đăng nhập thay thành viên. Bạn vẫn xem được tên miền và bảng trỏ.');

    foreach ([['openAdd'], ['check', 'tencongty.vn'], ['askRemove', 'tencongty.vn'], ['requestHelp', 'tencongty.vn']] as $call) {
        dsIn(1, fn () => $screen->call(...$call))
            ->assertSet('toast', 'Không làm được việc này khi nhân viên hỗ trợ đang đăng nhập thay thành viên.')
            ->assertSet('toastTone', 'error');
    }

    expect(dsHosts(1))->toContain('tencongty.vn')->and(dsTrail())->toBe([]);
    Notification::assertNothingSent();
});

// ── Tenancy: another site's name is never found ─────────────────────────────

it('treats a name of another site as not found, whatever the browser sends', function (string $method): void {
    dsLive(2, 'cua-site-b.vn', primary: true);
    $before = DB::connection('pgsql_admin')->table('domains')->where('site_id', 2)->orderBy('id')->get()->toJson();

    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call($method, 'cua-site-b.vn'))
        ->assertSet('toast', 'Không tìm thấy tên miền này trong website.')
        ->assertSet('confirm', null);

    expect(DB::connection('pgsql_admin')->table('domains')->where('site_id', 2)->orderBy('id')->get()->toJson())->toBe($before)
        ->and(dsTrail())->toBe([]);
})->with(['check', 'enableHttps', 'askPrimary', 'askRemove', 'switchSpelling', 'requestHelp', 'togglePanel']);

it('never confirms a change for a name the dialog was not opened on', function (): void {
    dsLive(1, 'tencongty.vn');
    dsLive(2, 'cua-site-b.vn');

    $screen = dsScreen(dsMember(1, 'owner'));

    expect(fn () => $screen->set('confirmName', 'cua-site-b.vn'))->toThrow(Exception::class);
});

// ── Adding a name ────────────────────────────────────────────────────────────

it('adds a pasted address as its name, turning www on when it was typed', function (): void {
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('openAdd')->set('addName', 'https://WWW.TenCongTy.vn/abc'))
        ->assertSet('addWww', true)
        ->assertSee('Website sẽ chạy ở https://www.tencongty.vn — tencongty.vn tự chuyển về đây. Bạn nhập có www nên công tắc “Dùng www” đã bật.');

    dsIn(1, fn () => $screen->call('submitAdd'))
        ->assertHasNoErrors()
        ->assertSet('addStep', 2)
        ->assertSee('Đã thêm tencongty.vn vào danh sách. Việc tiếp theo: trỏ tên miền về hệ thống.');

    expect(dsRow('www.tencongty.vn')?->is_redirect)->toBeFalse()
        ->and(dsRow('tencongty.vn')?->is_redirect)->toBeTrue()
        ->and(dsTrail())->toBe(['tenancy.domain.attached']);
});

it('keeps the www choice the owner made by hand', function (): void {
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('openAdd')->call('toggleWww')->call('toggleWww')->set('addName', 'www.tencongty.vn'))
        ->assertSet('addWww', false);
});

it('accepts a name with diacritics', function (): void {
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('openAdd')->set('addName', 'bảo-sơn.vn')->call('submitAdd'))
        ->assertHasNoErrors()
        ->assertSee('Đã thêm bảo-sơn.vn vào danh sách.');

    expect(dsHosts(1))->toContain('xn--bo-sn-xob2903c.vn');
});

it('says in plain words why a name cannot be added, and keeps what was typed', function (string $typed, string $message): void {
    dsPair(1, 'da-co.vn');
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => '3'])->assertSuccessful();

    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('openAdd')->set('addName', $typed)->call('submitAdd'))
        ->assertHasErrors('addName')
        ->assertSee($message)
        ->assertSet('addName', $typed)
        ->assertSet('addStep', 1);
})->with([
    'empty' => ['', 'Nhập tên miền của bạn, ví dụ tencongty.vn.'],
    'not a name' => ['ten mien sai', 'Tên miền chưa đúng dạng — chỉ gồm chữ, số, dấu gạch nối và dấu chấm, ví dụ tencongty.vn.'],
    'platform name' => ['shop.platform.test', 'Tên miền dạng …platform.test do nền tảng cấp. Website đã có sẵn a.test.'],
    'platform itself' => ['platform.test', 'Đây là tên miền của nền tảng, không gắn được. Hãy dùng tên miền riêng của bạn.'],
    'already there' => ['www.da-co.vn', 'Tên miền này đã có trong danh sách của website.'],
]);

it('counts a stopped name against the plan, and says how to free a place', function (): void {
    dsPair(1, 'da-ngung.vn', ['failing_since' => now()->subDays(40), 'failure_reason' => 'not_pointing']);

    $screen = dsScreen(dsMember(1, 'owner'))
        ->assertSee('Đã dùng 1 / 1 tên miền riêng')
        ->assertSee('Khóa theo gói')
        ->assertSee('Gói hiện tại cho 1 tên miền riêng (có và không www tính là 1) — đã dùng 1. Gỡ bớt tên không dùng để thêm tên mới. Nên giữ tên cũ ít nhất 180 ngày sau khi đổi, để người bấm kết quả Google cũ vẫn tới được website. Gỡ tên miền đã ngừng để thêm tên mới. Cần thêm? Liên hệ hỗ trợ.');

    dsIn(1, fn () => $screen->call('openAdd'))->assertSet('addOpen', false)->assertSet('toastTone', 'error');
    dsIn(1, fn () => $screen->set('addName', 'moi.vn')->call('submitAdd'))->assertHasErrors('addName');

    expect(dsHosts(1))->not->toContain('moi.vn');
});

it('advises removing a stopped name only when that makes room for another', function (): void {
    dsPair(1, 'moi.vn', ['failing_since' => now()->subDays(40), 'failure_reason' => 'not_pointing']);
    dsLive(1, 'cu.vn');
    $advice = 'Gỡ tên miền đã ngừng để thêm tên mới.';

    // the main name stopped, so the website is back on its subdomain and the name kept beside it counts
    dsScreen(dsMember(1, 'owner'))->assertSee('Đã dùng 2 / 1 tên miền riêng')->assertSee('Gỡ bớt tên không dùng để thêm tên mới.')->assertDontSee($advice);

    // the kept name made the main one: the stopped one is the only thing in the way, which the general advice covers
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->update(['is_primary' => DB::raw("hostname = 'cu.vn'")]);
    dsScreen(dsMember(1, 'owner'))->assertSee('Đã dùng 1 / 1 tên miền riêng')->assertSee('Gỡ bớt tên không dùng để thêm tên mới.')->assertDontSee($advice);
    dsIn(1, fn () => DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('hostname', 'like', '%moi.vn')->delete());
    expect(dsIn(1, fn () => app(AttachDomain::class)->handle('khac.vn')))->not->toBeNull();
});

it('offers another name exactly when one may be added, on the website\'s own page and on the console\'s', function (array $names, ?string $main, int $limit, bool $offered, ?string $says): void {
    foreach ($names as $name) {
        dsLive(1, $name, primary: $name === $main);
    }
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => (string) $limit])->assertSuccessful();

    $open = static function (Testable $screen): bool {
        $button = HTMLDocument::createFromString('<!doctype html>'.$screen->html(), LIBXML_NOERROR)->querySelector('[wire\\:click="openAdd"]');

        return $button !== null && $button->getAttribute('aria-disabled') !== 'true';
    };
    $ops = dsStaff('super_admin');
    $this->actingAs($ops);
    $console = Livewire::actingAs($ops)->test(Domains::class, ['ulid' => 'SITEA000000000000000000001']);
    expect($open($console))->toBe($offered);

    $screen = dsScreen(dsMember(1, 'owner'));
    expect($open($screen))->toBe($offered)
        ->and(str_contains($screen->html(), 'id="tm-lim-why"'))->toBe(! $offered && $limit > 0);
    if ($says !== null) {
        $screen->assertSee($says);
    }

    dsIn(1, fn () => $screen->set('addName', 'moi.vn')->call('checkName'));
    $offered ? $screen->assertHasNoErrors('addName') : $screen->assertHasErrors('addName');
    dsIn(1, fn () => $screen->call('openAdd'))->assertSet('addOpen', $offered);

    $refused = null;
    try {
        dsIn(1, fn () => app(AttachDomain::class)->handle('moi.vn'));
    } catch (DomainChangeRejectedException $e) {
        $refused = $e->reason;
    }
    expect($refused)->toBe($offered ? null : 'limit_reached');
})->with([
    'no name yet' => [[], null, 1, true, 'Đã dùng 0 / 1 tên miền riêng'],
    'one name, the website still on its subdomain' => [['mot.vn'], null, 1, false, 'Đặt mot.vn làm tên miền chính để thêm được một tên nữa. Cần thêm? Liên hệ hỗ trợ.'],
    'the website runs on its one name' => [['mot.vn'], 'mot.vn', 1, true, 'Đang dùng 1/1 tên miền · thêm được 1 tên nữa để đổi tên miền'],
    'the old name kept beside the new one' => [['mot.vn', 'hai.vn'], 'hai.vn', 1, false, 'Đã dùng 1 / 1 tên miền riêng'],
    'a plan of two with the old name kept' => [['mot.vn', 'hai.vn'], 'hai.vn', 2, true, 'Đã dùng 1 / 2 tên miền riêng'],
    'a plan of two, all used' => [['mot.vn', 'hai.vn', 'ba.vn'], 'hai.vn', 2, false, 'Đã dùng 2 / 2 tên miền riêng'],
    'a plan without names, one left from an earlier plan' => [['mot.vn'], 'mot.vn', 0, false, null],
]);

it('marks the one name kept beside the main one, and no other', function (array $names, ?string $main, ?string $marked, int $limit = 1): void {
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => (string) $limit])->assertSuccessful();
    foreach ($names as $name => $with) {
        $with === [] || $name === $main ? dsLive(1, $name, primary: $name === $main) : dsPair(1, $name, $with);
        if ($with !== [] && $name === $main) {
            DB::connection('pgsql_admin')->table('domains')->where('hostname', $name)->update($with);
        }
    }

    $marks = [];
    foreach (HTMLDocument::createFromString('<!doctype html>'.dsScreen(dsMember(1, 'owner'))->html(), LIBXML_NOERROR)->querySelectorAll('[wire\\:key^="dg-"]') as $row) {
        if (str_contains((string) $row->textContent, 'Chỉ chuyển hướng về tên chính, không tính vào gói')) {
            $marks[] = substr((string) $row->getAttribute('wire:key'), 3);
        }
    }

    expect($marks)->toBe($marked === null ? [] : [$marked]);
})->with([
    'the old name beside the new one' => [['cu.vn' => [], 'moi.vn' => []], 'moi.vn', 'cu.vn'],
    'the latest of two others' => [['cu.vn' => [], 'moi.vn' => [], 'ba.vn' => []], 'moi.vn', 'ba.vn'],
    'the other one still waits to point here' => [['cu.vn' => [], 'moi.vn' => ['failing_since' => null]], 'cu.vn', null],
    'the website runs on its subdomain' => [['cu.vn' => [], 'moi.vn' => []], null, null],
    'the main name alone' => [['cu.vn' => []], 'cu.vn', null],
    'the main name does not point here, so the other one serves the website' => [['cu.vn' => [], 'moi.vn' => ['failing_since' => now()->subDays(2), 'failure_reason' => 'not_pointing']], 'moi.vn', null],
    'a plan with no names of its own' => [['cu.vn' => [], 'moi.vn' => []], 'moi.vn', null, 0],
]);

it('advises removing the stopped names when a website on its own name is over its plan by them', function (): void {
    dsLive(1, 'chinh.vn', primary: true);
    foreach (['mot.vn', 'hai.vn'] as $name) {
        dsPair(1, $name, ['failing_since' => now()->subDays(40), 'failure_reason' => 'not_pointing']);
    }

    dsScreen(dsMember(1, 'owner'))->assertSee('Đã dùng 2 / 1 tên miền riêng')->assertSee('Gỡ bớt tên không dùng để thêm tên mới.')->assertSee('Gỡ tên miền đã ngừng để thêm tên mới.');
});

it('shows the ownership proof right away for a name another site serves', function (): void {
    dsLive(2, 'tranh-chap.vn', primary: true);
    $owner = dsMember(1, 'owner');
    $screen = dsScreen($owner);

    dsIn(1, fn () => $screen->call('openAdd')->set('addName', 'tranh-chap.vn')->call('submitAdd'))
        ->assertSee('Đã thêm tranh-chap.vn — cần chứng minh bạn là chủ tên miền.')
        ->assertSee('Tên miền này đang gắn ở website khác')
        ->assertSee(app(OwnershipProof::class)->recordValue(1, 'tranh-chap.vn'))
        ->assertDontSee('cua-site-b')
        ->assertDontSee('SITEB');

    dsScreen($owner)
        ->assertSee('Thêm dòng xác minh ở nơi quản lý tên miền')
        ->assertDontSee('Thêm một dòng xác minh');
});

// ── Checking, HTTPS, primary, spelling, removal ─────────────────────────────

it('checks a waiting name and says it is not pointed yet, then holds a second check for a minute', function (): void {
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));

    dsCheck($screen, 'tencongty.vn')
        ->assertSet('toast', 'Chưa thấy tencongty.vn trỏ về hệ thống. Nơi quản lý tên miền có thể cần thêm thời gian — hệ thống tự kiểm tra lại và tự bật kết nối bảo mật khi trỏ đúng.')
        ->assertSet('toastTone', 'error');

    $this->dns->pointHere('tencongty.vn', 'www.tencongty.vn');

    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'))
        ->assertSet('toast', 'Vừa kiểm tra — thử lại sau ít phút. Hệ thống vẫn tự kiểm tra.');

    expect(dsRow('tencongty.vn')?->verified_at)->toBeNull();
});

it('verifies a pointed name and says the secure connection turns on by itself', function (): void {
    dsPair(1, 'tencongty.vn');
    $this->dns->pointHere('tencongty.vn', 'www.tencongty.vn');

    $screen = dsScreen(dsMember(1, 'owner'));

    dsCheck($screen, 'tencongty.vn')
        ->assertSet('toast', 'tencongty.vn đã trỏ đúng. Kết nối bảo mật sẽ tự bật, bạn không cần làm gì thêm.')
        ->assertSee('Bật kết nối bảo mật');

    expect(dsRow('tencongty.vn')?->verified_at)->not->toBeNull();
});

it('takes a contested name over once its owner published the proof', function (): void {
    dsLive(2, 'tranh-chap.vn', primary: true);
    dsPair(1, 'tranh-chap.vn', ['failure_reason' => 'needs_proof']);
    $this->dns->pointHere('tranh-chap.vn', 'www.tranh-chap.vn');
    // Each spelling is proved by its own TXT record.
    foreach (['tranh-chap.vn', 'www.tranh-chap.vn'] as $host) {
        $this->dns->txt['_site-verification.'.$host] = [app(OwnershipProof::class)->recordValue(1, $host)];
    }

    $screen = dsScreen(dsMember(1, 'owner'));

    dsCheck($screen, 'tranh-chap.vn')
        ->assertSet('toast', 'Đã xác minh bạn là chủ tranh-chap.vn. Website kia đã nhận thông báo. Kết nối bảo mật sẽ tự bật, bạn không cần làm gì thêm.');

    expect(dsHosts(2))->toBe(['b.test']);
});

it('turns HTTPS on, looks again while the certificate is on its way, and says when it is on', function (): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now()], ['verified_at' => now()]);
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('enableHttps', 'tencongty.vn'))
        ->assertSee('Đang bật kết nối bảo mật')
        ->assertSeeHtml('wire:poll.5s');

    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('kind', 'custom')->update(['ssl_status' => 'active']);

    dsIn(1, fn () => $screen->call('$refresh'))
        ->assertSet('toast', 'Đã bật kết nối bảo mật cho tencongty.vn — địa chỉ bắt đầu bằng https:// và có ổ khóa.')
        ->assertDontSeeHtml('wire:poll.5s');
});

it('keeps showing the certificate on its way when the step is pressed again while it is being issued', function (): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now()], ['verified_at' => now()]);
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('enableHttps', 'tencongty.vn'));
    RateLimiter::clear('domain-https:tencongty.vn');   // past the five minutes: only the job in flight holds it back

    dsIn(1, fn () => $screen->call('enableHttps', 'tencongty.vn'))
        ->assertHasNoErrors()
        ->assertNotSet('toastTone', 'error')
        ->assertSee('Đang bật kết nối bảo mật')
        ->assertDontSee('Vừa thử nhiều lần');

    Queue::assertPushed(IssueDomainCertificate::class, 2);   // one per spelling, none added
});

it('says the certificate was not issued this time, never that a name just verified does not point here', function (): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued']);

    dsScreen(dsMember(1, 'owner'))
        ->assertSee('Nơi cấp chứng chỉ chưa cấp chứng chỉ ở lần này. Nguyên nhân thường gặp: dòng trỏ đang bật đám mây cam (proxy) của Cloudflare, hoặc bản ghi CAA chặn. Hệ thống sẽ tự thử lại khi dòng trỏ đã tắt proxy và trỏ đúng. Sửa xong, bạn cũng có thể bấm Thử lại.')
        ->assertSee('Nếu dùng Cloudflare: chuyển dòng này sang “DNS only” (đám mây xám) và giữ nguyên như vậy.')
        ->assertDontSee('Tên miền chưa trỏ về hệ thống nên chưa bật được');
});

it('asks the certificate step to wait five minutes after a failed try, also after a reload', function (): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'failed', 'failure_reason' => 'points_elsewhere']);

    dsScreen(dsMember(1, 'owner'))
        ->assertSee('Tên miền đang trỏ tới nơi khác. Xóa dòng trỏ cũ ở nơi quản lý tên miền: khi tên miền trỏ đúng, hệ thống sẽ tự thử lại. Sửa xong, bạn cũng có thể bấm Thử lại.')
        ->assertDontSee('Thử lại sau 5 phút');

    RateLimiter::hit('domain-https:tencongty.vn', 300);
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('enableHttps', 'tencongty.vn'))
        ->assertSee('Tên miền đang trỏ tới nơi khác. Xóa dòng trỏ cũ ở nơi quản lý tên miền: khi tên miền trỏ đúng, hệ thống sẽ tự thử lại. Sửa xong, bạn cũng có thể bấm Thử lại.')
        ->assertSee('Thử lại sau 5 phút')
        ->assertSee('Vừa thử nhiều lần — hãy thử lại sau 5 phút.');

    // Read from the limiter itself: a fresh page says the same.
    dsScreen(dsMember(1, 'owner'))->assertSee('Thử lại sau 5 phút')->assertSee('Vừa thử nhiều lần — hãy thử lại sau 5 phút.');
});

it('makes a live name the main one after a confirmation', function (): void {
    dsLive(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('askPrimary', 'tencongty.vn'))
        ->assertSet('confirm', 'primary')
        ->assertSee('Đặt tencongty.vn làm tên miền chính?')
        ->assertSee('Địa chỉ công khai của website đổi từ a.test sang tencongty.vn.');

    dsIn(1, fn () => $screen->call('confirmOk'))
        ->assertSet('confirm', null)
        ->assertSet('toast', 'Đã đặt tencongty.vn làm tên miền chính. Các tên miền khác tự chuyển về đây.');

    expect(dsRow('tencongty.vn')?->is_primary)->toBeTrue();
});

it('will not make a name main before HTTPS is on', function (): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now()], ['verified_at' => now()]);
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('askPrimary', 'tencongty.vn'))
        ->assertSet('confirm', null)
        ->assertSet('toast', 'Bật kết nối bảo mật trước, rồi mới đặt làm tên miền chính.');

    expect(dsRow('tencongty.vn')?->is_primary)->toBeFalse();
});

it('switches the spelling of a non-main name at once, with an undo', function (): void {
    dsLive(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('switchSpelling', 'tencongty.vn'))
        ->assertSet('toast', 'Đã đổi: website chạy ở www.tencongty.vn.')
        ->assertSet('toastUndo', true);
    expect(dsRow('www.tencongty.vn')?->is_redirect)->toBeFalse();

    dsIn(1, fn () => $screen->call('undo'))->assertSet('toastUndo', false);
    expect(dsRow('tencongty.vn')?->is_redirect)->toBeFalse()
        ->and(dsTrail())->toBe(['tenancy.domain.spelling_changed', 'tenancy.domain.spelling_changed']);
});

it('asks before switching the spelling of the main name', function (): void {
    dsLive(1, 'tencongty.vn', primary: true);
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('switchSpelling', 'tencongty.vn'))
        ->assertSet('confirm', 'spelling')
        ->assertSee('Đổi cách viết của tên miền chính?');

    dsIn(1, fn () => $screen->call('confirmOk'))
        ->assertSet('toast', 'Website giờ chạy ở www.tencongty.vn. Cách viết kia tự chuyển về đây.');

    expect(dsRow('www.tencongty.vn')?->is_primary)->toBeTrue();
});

it('removes the main name after a confirmation that states the consequence, and the platform name takes over', function (): void {
    dsLive(1, 'tencongty.vn', primary: true);
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('askRemove', 'tencongty.vn'))
        ->assertSee('Gỡ tencongty.vn khỏi website?')
        ->assertSee('a.test sẽ thành tên miền chính. Khách mở tencongty.vn sẽ không vào được website.')
        ->assertSee('Nhớ xóa 2 dòng đã trỏ ở nơi quản lý tên miền: “@” và “www”.');

    dsIn(1, fn () => $screen->call('confirmOk'))
        ->assertSet('toast', 'Đã gỡ tencongty.vn. Nhớ xóa 2 dòng đã trỏ ở nơi quản lý tên miền. Tên miền chính giờ là a.test.');

    expect(dsHosts(1))->toBe(['a.test'])->and(dsRow('a.test')?->is_primary)->toBeTrue();
});

// ── Pointing panel, help, notices ───────────────────────────────────────────

it('shows the pointing rows, and the server address once the owner picks it for “@”', function (): void {
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'))
        ->assertSee('target.platform.test')
        ->assertSee('Để chuyển hướng về tencongty.vn');

    dsIn(1, fn () => $screen->call('pickApex', 'tencongty.vn', 'ip'))
        ->assertSee(FakeDns::PLATFORM_IP)
        ->assertSee('Đang dùng tạm dãy số máy chủ cho dòng “@”.');

    // Stored on both spellings (who to warn before the server moves), so a reload keeps it.
    expect(dsRow('tencongty.vn')?->pointing_method)->toBe(PointingMethod::ARecord->value)
        ->and(dsRow('www.tencongty.vn')?->pointing_method)->toBe(PointingMethod::ARecord->value)
        ->and(dsTrail())->toBe(['tenancy.domain.pointing_changed']);
    dsScreen(dsMember(1, 'owner'))->assertSee('Đang dùng tạm dãy số máy chủ cho dòng “@”.');

    dsIn(1, fn () => $screen->call('pickApex', 'tencongty.vn', 'move'))->assertDontSee('Đang dùng tạm dãy số máy chủ cho dòng “@”.');
    expect(dsRow('tencongty.vn')?->pointing_method)->toBe(PointingMethod::Alias->value);

    // The "move" answer is kept as well: a reload still shows it chosen.
    dsScreen(dsMember(1, 'owner'))->assertSet('apex', ['tencongty.vn' => 'move']);
});

it('adds a name with no answer for “@” yet, so nothing shows as chosen', function (): void {
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('openAdd')->set('addName', 'moi.vn')->call('submitAdd'));

    expect(dsRow('moi.vn')?->pointing_method)->toBeNull();
    dsScreen(dsMember(1, 'owner'))->assertSet('apex', []);
});

it('shows the server address to a member who may only look, without storing their choice', function (): void {
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'editor'));

    dsIn(1, fn () => $screen->call('pickApex', 'tencongty.vn', 'ip'))->assertSee(FakeDns::PLATFORM_IP);

    expect(dsRow('tencongty.vn')?->pointing_method)->toBeNull()->and(dsTrail())->toBe([]);
});

it('offers no server address when the platform has none configured, and never asks DNS for it', function (): void {
    config(['tenancy.custom_domains.ip' => '']);
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    $this->dns->lookups = 0;

    dsIn(1, fn () => $screen->call('pickApex', 'tencongty.vn', 'ip'))
        ->assertSet('toast', 'Chưa có dãy số máy chủ để dùng cho dòng “@”. Hãy nhờ hỗ trợ trỏ giúp.')
        ->assertDontSee('Đang dùng tạm dãy số máy chủ cho dòng “@”.');

    expect($this->dns->lookups)->toBe(0)->and(dsRow('tencongty.vn')?->pointing_method)->toBeNull();
});

it('starts on the server address when the name was attached to point by number', function (): void {
    dsPair(1, 'tencongty.vn', ['pointing_method' => PointingMethod::ARecord->value]);

    dsScreen(dsMember(1, 'owner'))->assertSee('Đang dùng tạm dãy số máy chủ cho dòng “@”.');
});

it('sends no help request when another one at the same moment took the last of the hour', function (): void {
    Notification::fake();
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    LastPlaceTaken::on('domain-help:1', 3);

    dsIn(1, fn () => $screen->call('requestHelp', 'tencongty.vn'))->assertSet('toastTone', 'error');

    Notification::assertNothingSent();
});

it('sends a help request to the support mailbox, notes it in the trail, and holds back a flood', function (): void {
    Notification::fake();
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));

    foreach (range(1, 3) as $ignored) {
        dsIn(1, fn () => $screen->call('requestHelp', 'tencongty.vn'))
            ->assertSet('toast', 'Đã gửi yêu cầu. Nhân viên hỗ trợ sẽ trả lời qua email để trỏ giúp tencongty.vn.');
    }
    dsIn(1, fn () => $screen->call('requestHelp', 'tencongty.vn'))->assertSet('toastTone', 'error');

    Notification::assertSentOnDemandTimes(DomainHelpRequestNotification::class, 3);
    Notification::assertSentTo(new AnonymousNotifiable, DomainHelpRequestNotification::class,
        fn (DomainHelpRequestNotification $n, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'support@platform.test'
            && $n->domain === 'tencongty.vn' && $n->site === 'A' && $n->tenantSiteId === null);
    expect(dsTrail())->toBe(['tenancy.domain.help_requested', 'tenancy.domain.help_requested', 'tenancy.domain.help_requested']);
});

it('never lets a typed website or member name become a link or an image in the help mail', function (): void {
    app()->setLocale('vi');
    $mail = (new DomainHelpRequestNotification('[Bấm vào đây](https://lua-dao.test)', 'tencongty.vn', '![x](https://lua-dao.test/p.png)', 'lan@khach.test', []))
        ->toMail(new AnonymousNotifiable);
    $html = (string) $mail->render();

    expect($html)->not->toContain('href="https://lua-dao.test')
        ->and($html)->not->toContain('src="https://lua-dao.test')
        ->and($html)->toContain('[Bấm vào đây](https://lua-dao.test)')
        ->and($mail->subject)->toBe('Nhờ trỏ giúp tên miền tencongty.vn (website [Bấm vào đây](https://lua-dao.test))');
});

it('tells the site a name was taken until the member says they understood', function (): void {
    $owner = dsMember(1, 'owner');
    $notice = dsIn(1, fn () => SiteNotification::query()->create([
        'user_id' => $owner->id, 'kind' => 'security.domain_taken_over',
        'data' => ['domains' => 'mat-roi.vn, www.mat-roi.vn', 'until' => '', 'target' => 'target.platform.test'],
    ]));

    $screen = dsScreen($owner)->assertSee('Tên miền mat-roi.vn đã được chủ tên miền gắn sang website khác.');

    dsIn(1, fn () => $screen->call('acknowledgeTaken', $notice->ulid))
        ->assertDontSee('Tên miền mat-roi.vn đã được chủ tên miền gắn sang website khác.');

    expect(dsIn(1, fn () => $notice->fresh()?->read_at))->not->toBeNull();
});

it('marks a name that works again', function (): void {
    $owner = dsMember(1, 'owner');
    dsLive(1, 'tencongty.vn');
    dsIn(1, fn () => SiteNotification::query()->create([
        'user_id' => $owner->id, 'kind' => 'system.domain_problem',
        'data' => ['sentence' => 'recovered', 'domains' => 'tencongty.vn, www.tencongty.vn', 'until' => '', 'target' => 'target.platform.test'],
    ]));

    dsScreen($owner)->assertSee('Hoạt động trở lại');
});

// ── Cost and the platform console ───────────────────────────────────────────

it('reads the screen on a flat query budget and never asks DNS while drawing it', function (): void {
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => '5'])->assertSuccessful();
    $owner = dsMember(1, 'owner');
    dsPair(1, 'mot.vn');
    // A name pointed by number draws the server's address too — from config, never from DNS.
    dsPair(1, 'so.vn', ['pointing_method' => PointingMethod::ARecord->value]);
    $this->actingAs($owner)->get('http://a.test/admin/settings/domains')->assertOk(); // warm the per-process caches
    $this->dns->lookups = 0;

    $one = countQueries(fn () => $this->actingAs($owner)->get('http://a.test/admin/settings/domains')->assertOk()->assertSee('mot.vn')->assertSee(FakeDns::PLATFORM_IP));

    foreach (['hai.vn', 'ba.vn', 'bon.vn'] as $name) {
        dsPair(1, $name);
    }
    $four = countQueries(fn () => $this->actingAs($owner)->get('http://a.test/admin/settings/domains')->assertOk()->assertSee('bon.vn'));

    // One read of the names, one yes/no on names served elsewhere, the notices, the site's
    // entitlement (2, remembered for the request: the page and the admin nav share it), the settings
    // menu's read of whether Email and Tích hợp are set up (its «Chưa cấu hình» dot; measured +1 here),
    // the shell's read of the plan's domain limit (a screen with «Thêm tên miền» sits as a top-level
    // screen; measured +1), and for who may read what the website pays (the owner here) whether they still may
    // and whether there is anything to pay (2) — never one per name.
    expect($one)->toBeLessThanOrEqual(18) // +1: the account menu's security reminder (one passkey lookup on this address); +1: the payment band under the top bar, one read
        ->and($four)->toBe($one)
        ->and($this->dns->lookups)->toBe(0);
});

it('serves the platform console\'s view of one site behind the platform permissions', function (): void {
    dsLive(1, 'tencongty.vn');
    $viewer = dsStaff('support');

    $this->actingAs($viewer);
    Livewire::actingAs($viewer)->test(Domains::class, ['ulid' => 'SITEA000000000000000000001'])
        ->assertOk()
        ->assertSee('Đang xem tên miền của website A từ trang nền tảng. Mọi thao tác được ghi vào nhật ký của website.')
        ->assertSee('Nhóm quyền nền tảng của bạn chỉ xem được tên miền. Thêm, kiểm tra, gỡ cần quyền quản lý website.')
        ->assertSee('tencongty.vn')
        ->call('askRemove', 'tencongty.vn')
        ->assertForbidden();

    expect(dsHosts(1))->toContain('tencongty.vn');
});

it('opens inside the settings frame for the website\'s owner, the add button on the frame\'s title row', function (): void {
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => '2'])->assertSuccessful();
    $html = (string) $this->actingAs(dsMember(1, 'owner'))->get('http://a.test/admin/settings/domains')->assertOk()->getContent();
    $dom = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $shell = $dom->querySelector('[data-set-shell]');

    expect($shell)->not->toBeNull()
        ->and($dom->querySelectorAll('h1')->length)->toBe(1)
        ->and(trim((string) $shell->querySelector('nav[data-set-nav] a[aria-current="page"]')?->textContent))->toBe('Tên miền')
        ->and(substr_count($html, 'wire:click="openAdd"'))->toBe(1)
        ->and($shell->querySelector('[data-set-main] [wire\\:click="openAdd"]'))->toBeNull()
        ->and($shell->querySelector('[data-set-savebar]'))->toBeNull()
        // the «Tên miền của website» card sits 16px inside the section card, as the board draws it
        ->and(explode(' ', (string) $shell->querySelector('[data-set-main] > [data-set-card]')?->getAttribute('class')))->toContain('p-4')->not->toContain('p-[1.375rem]');
});

it('keeps the console\'s own title and the add button on the card, outside the settings frame', function (): void {
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => '2'])->assertSuccessful();
    $ops = dsStaff('super_admin');

    $this->actingAs($ops);
    $html = Livewire::actingAs($ops)->test(Domains::class, ['ulid' => 'SITEA000000000000000000001'])->assertOk()->html();

    expect($html)->not->toContain('data-set-shell')
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and(substr_count($html, 'wire:click="openAdd"'))->toBe(1)
        ->and($html)->toMatch('/<section[^>]*aria-labelledby="tm-h-list".*wire:click="openAdd"/s');
});

it('lets platform staff who manage sites change a site\'s names, logged on that site', function (): void {
    dsLive(1, 'tencongty.vn');
    $ops = dsStaff('super_admin');

    $this->actingAs($ops);
    Livewire::actingAs($ops)->test(Domains::class, ['ulid' => 'SITEA000000000000000000001'])
        ->call('askRemove', 'tencongty.vn')
        ->call('confirmOk')
        ->assertSet('toast', 'Đã gỡ tencongty.vn. Nhớ xóa 2 dòng đã trỏ ở nơi quản lý tên miền.');

    expect(dsHosts(1))->toBe(['a.test'])
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'tenancy.domain.removed')->value('site_id'))->toBe(1);
});

it('keeps the console page off a website\'s own host', function (): void {
    $this->actingAs(dsMember(1, 'owner'))->get('http://a.test/sites/SITEA000000000000000000001/domains')->assertNotFound();
});

// ── Both spellings held by another site: one proof per spelling ─────────────

it('shows a second TXT pair for the other spelling when another site holds both, in the list and the add dialog', function (): void {
    dsLive(2, 'tranh-chap.vn', primary: true);
    $proof = app(OwnershipProof::class);
    $screen = dsScreen(dsMember(1, 'owner'));

    dsIn(1, fn () => $screen->call('openAdd')->set('addName', 'tranh-chap.vn')->call('submitAdd'))
        ->assertSee($proof->recordName('tranh-chap.vn'))
        ->assertSee($proof->recordValue(1, 'tranh-chap.vn'))
        ->assertSee($proof->recordName('www.tranh-chap.vn'))
        ->assertSee($proof->recordValue(1, 'www.tranh-chap.vn'))
        ->assertSee('www.tranh-chap.vn cũng đang gắn ở website kia, nên cần thêm dòng thứ hai này cho cách viết đó. Thêm đủ cả hai dòng rồi mới bấm “Kiểm tra”.');

    dsIn(1, fn () => $screen->call('closeAdd'))
        ->assertSee($proof->recordValue(1, 'www.tranh-chap.vn'))
        ->assertSee('Thêm đủ cả hai dòng rồi mới bấm “Kiểm tra”.');

    dsIn(1, fn () => $screen->call('copied', 'txt2_value', 'tranh-chap.vn'))
        ->assertSet('toast', 'Đã sao chép giá trị dòng xác minh thứ hai.');
    dsIn(1, fn () => $screen->call('copied', 'txt2_name', 'tranh-chap.vn', false))
        ->assertSet('toast', 'Chưa sao chép được — bôi đen rồi chép tay: '.$proof->recordName('www.tranh-chap.vn'));
});

it('shows one TXT pair only when the other spelling is free', function (): void {
    DB::connection('pgsql_admin')->table('domains')->insert([
        'site_id' => 2, 'hostname' => 'tranh-chap.vn', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    dsPair(1, 'tranh-chap.vn');

    dsScreen(dsMember(1, 'owner'))
        ->assertSee(app(OwnershipProof::class)->recordValue(1, 'tranh-chap.vn'))
        ->assertDontSee(app(OwnershipProof::class)->recordValue(1, 'www.tranh-chap.vn'))
        ->assertDontSee('Thêm đủ cả hai dòng');
});

it('verifies each spelling by its own proof, and says when the other one still needs its line', function (): void {
    dsLive(2, 'tranh-chap.vn', primary: true);
    dsPair(1, 'tranh-chap.vn', ['failure_reason' => 'needs_proof'], ['failure_reason' => 'needs_proof']);
    $this->dns->pointHere('tranh-chap.vn', 'www.tranh-chap.vn');
    $proof = app(OwnershipProof::class);
    $this->dns->txt['_site-verification.tranh-chap.vn'] = [$proof->recordValue(1, 'tranh-chap.vn')];

    $screen = dsScreen(dsMember(1, 'owner'));

    dsCheck($screen, 'tranh-chap.vn')
        ->assertSet('toast', 'Đã xác minh bạn là chủ tranh-chap.vn. Website kia đã nhận thông báo. Kết nối bảo mật sẽ tự bật, bạn không cần làm gì thêm.')
        ->assertSet('toastTone', 'success')
        // Only the other spelling's pair is left (design 21, disputeHalf), with its own
        // "Kiểm tra lại" in the block and its row saying another website holds it.
        ->assertDontSee($proof->recordValue(1, 'tranh-chap.vn'))
        ->assertSee($proof->recordValue(1, 'www.tranh-chap.vn'))
        ->assertSee('www.tranh-chap.vn vẫn đang gắn ở website khác, nên cách viết đó cần dòng xác minh riêng dưới đây. Thêm dòng này rồi bấm “Kiểm tra lại”.')
        ->assertSee('Đang gắn ở website khác')
        ->assertSeeHtml('data-check-alt');

    expect(dsRow('tranh-chap.vn')?->verified_at)->not->toBeNull()
        ->and(dsRow('www.tranh-chap.vn')?->verified_at)->toBeNull()
        ->and(dsHosts(2))->toBe(['b.test', 'www.tranh-chap.vn']);

    $this->dns->txt['_site-verification.www.tranh-chap.vn'] = [$proof->recordValue(1, 'www.tranh-chap.vn')];
    RateLimiter::clear('domain-check:1:tranh-chap.vn');

    dsCheck($screen, 'tranh-chap.vn')
        ->assertSet('toast', 'Đã xác minh bạn là chủ www.tranh-chap.vn. Website kia đã nhận thông báo; www.tranh-chap.vn giờ tự chuyển về tranh-chap.vn.')
        ->assertSet('toastTone', 'success')
        ->assertDontSee($proof->recordValue(1, 'www.tranh-chap.vn'))
        ->assertDontSee('Đang gắn ở website khác')
        ->assertDontSeeHtml('data-check-alt');

    expect(dsHosts(2))->toBe(['b.test']);
});

it('names “Kiểm tra lại” only where that button is: wherever only the other spelling still needs its line', function (string $runs, bool $half): void {
    // www.mot-nua.vn is held by another site; the running spelling is in state $runs.
    dsPair(1, 'mot-nua.vn', match ($runs) {
        'wait' => [],
        'lost' => ['failing_since' => now()->subDays(40), 'failure_reason' => 'not_pointing'],
        'active' => ['verified_at' => now(), 'ssl_status' => 'active'],
        'failing' => ['verified_at' => now(), 'ssl_status' => 'active', 'failing_since' => now()->subDays(3), 'failure_reason' => 'not_pointing'],
        'claim' => ['failure_reason' => 'needs_proof'],
    }, ['failure_reason' => 'needs_proof']);
    $twinOnly = 'www.mot-nua.vn vẫn đang gắn ở website khác, nên cách viết đó cần dòng xác minh riêng dưới đây. Thêm dòng này rồi bấm “Kiểm tra lại”.';

    $screen = dsScreen(dsMember(1, 'owner'))->assertSee(app(OwnershipProof::class)->recordValue(1, 'www.mot-nua.vn'));

    $half
        ? $screen->assertSee($twinOnly)->assertSeeHtml('data-check-alt')->assertDontSee('Thêm đủ cả hai dòng')
        : $screen->assertDontSee($twinOnly)->assertDontSeeHtml('data-check-alt')->assertSee('Thêm đủ cả hai dòng rồi mới bấm “Kiểm tra”.');
})->with([
    'waiting' => ['wait', true],
    'lost' => ['lost', true],
    'live' => ['active', true],
    'failing' => ['failing', true],
    'both spellings held elsewhere' => ['claim', false],
]);

it('shows the other spelling\'s line in the add dialog without naming a button the dialog lacks', function (): void {
    // Another site serves www.moi.vn only; moi.vn itself is free there.
    dsPair(2, 'moi.vn', [], ['verified_at' => now(), 'ssl_status' => 'active']);
    $proof = app(OwnershipProof::class);
    $screen = dsScreen(dsMember(1, 'owner'));

    $html = dsIn(1, fn () => $screen->call('openAdd')->set('addName', 'moi.vn')->call('submitAdd'))->html();

    // The list behind the dialog shows the half block (sentence + button) once; the dialog adds
    // only the pair. A copy field holds its value twice: the text and the copy call.
    expect(substr_count($html, $proof->recordValue(1, 'www.moi.vn')))->toBe(4)
        ->and(substr_count($html, 'www.moi.vn vẫn đang gắn ở website khác'))->toBe(1)
        ->and(substr_count($html, 'data-check-alt="'))->toBe(1);
});

// ── Checks, spelling, polling ───────────────────────────────────────────────

it('holds a second check for a minute whatever the name\'s state', function (): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'active'], []);
    $screen = dsScreen(dsMember(1, 'owner'));
    $this->dns->pointHere('tencongty.vn');

    dsCheck($screen, 'tencongty.vn')->assertSet('toast', 'Chưa thấy www.tencongty.vn trỏ về hệ thống. Nơi quản lý tên miền có thể cần thêm thời gian — hệ thống tự kiểm tra lại và tự bật kết nối bảo mật khi trỏ đúng.');
    $this->dns->lookups = 0;

    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'))
        ->assertSet('toast', 'Vừa kiểm tra — thử lại sau ít phút. Hệ thống vẫn tự kiểm tra.');
    expect($this->dns->lookups)->toBe(0);
});

it('says why the main name cannot run at its other spelling yet, in the menu and when asked', function (?string $twinSsl, bool $twinVerified, string $why): void {
    DB::connection('pgsql_admin')->table('domains')->where('hostname', 'a.test')->update(['is_primary' => false]);
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'active', 'is_primary' => true],
        ['verified_at' => $twinVerified ? now() : null, 'ssl_status' => $twinSsl]);
    $screen = dsScreen(dsMember(1, 'owner'))->assertSee($why);

    dsIn(1, fn () => $screen->call('switchSpelling', 'tencongty.vn'))->assertSet('confirm', 'spelling');
    dsIn(1, fn () => $screen->call('confirmOk'))->assertSet('toast', $why)->assertSet('toastTone', 'error');

    expect(dsRow('tencongty.vn')?->is_primary)->toBeTrue();
})->with([
    'not pointed' => [null, false, 'Chưa chạy được ở www.tencongty.vn: cách viết này chưa trỏ về hệ thống. Trỏ xong rồi thử lại.'],
    'no HTTPS' => ['failed', true, 'Chưa chạy được ở www.tencongty.vn: cách viết này chưa bật kết nối bảo mật.'],
]);

it('looks again for a certificate every 5 seconds at first, then every 30, then stops', function (): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'pending'], ['verified_at' => now(), 'ssl_status' => 'pending']);
    $screen = dsScreen(dsMember(1, 'owner'))->assertSeeHtml('wire:poll.5s');

    $this->travel(5)->minutes();
    dsIn(1, fn () => $screen->call('$refresh'))->assertSeeHtml('wire:poll.30s');

    $this->travel(30)->minutes();
    dsIn(1, fn () => $screen->call('$refresh'))->assertDontSeeHtml('wire:poll')->assertSee('Đang bật kết nối bảo mật');
});

// ── Messages ────────────────────────────────────────────────────────────────

it('hides a success message after 6 seconds, an undo after 10, and keeps an error until it is closed', function (): void {
    dsLive(1, 'tencongty.vn');
    dsPair(1, 'cho.vn');
    $screen = dsScreen(dsMember(1, 'owner'));

    $seq = dsIn(1, fn () => $screen->call('copied', 'target', 'cho.vn'))->get('toastSeq');
    dsIn(1, fn () => $screen->call('$refresh'))->assertSeeHtml('this.$wire.dismissToast('.$seq.')')->assertSeeHtml('init() { this.place(); this.arm(6000) }');
    dsIn(1, fn () => $screen->call('switchSpelling', 'tencongty.vn'))->assertSeeHtml('init() { this.place(); this.arm(10000) }');
    dsCheck($screen, 'cho.vn')->assertSet('toastTone', 'error')->assertDontSeeHtml('arm(');

    // The same words again are a new message, with a timer of their own.
    $first = dsIn(1, fn () => $screen->call('copied', 'target', 'cho.vn'))->get('toastSeq');
    expect(dsIn(1, fn () => $screen->call('copied', 'target', 'cho.vn'))->get('toastSeq'))->toBe($first + 1);
});

it('lets a message\'s timer clear only that message, never a newer one that arrived first', function (): void {
    dsPair(1, 'cho.vn');
    $screen = dsScreen(dsMember(1, 'owner'));

    // A success message starts its 6-second timer; the owner presses Check, whose error answers
    // before that timer fires.
    $old = dsIn(1, fn () => $screen->call('copied', 'target', 'cho.vn'))->get('toastSeq');
    dsCheck($screen, 'cho.vn')->assertSet('toastTone', 'error');
    $error = $screen->get('toast');

    // The old timer fires now: the error must stay until it is closed.
    dsIn(1, fn () => $screen->call('dismissToast', $old))->assertSet('toast', $error)->assertSet('toastTone', 'error');
    expect($error)->not->toBe('');

    // "Đóng" on the error itself carries its own number and clears it.
    dsIn(1, fn () => $screen->call('dismissToast', $old + 1))->assertSet('toast', '');
});

// ── Entitlement before permission ───────────────────────────────────────────

it('has no Domains page or link on a site not entitled to its own domains', function (): void {
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->delete();
    $owner = dsMember(1, 'owner');

    $this->actingAs($owner)->get('http://a.test/admin/settings/domains')->assertForbidden();
    $this->actingAs($owner)->get('http://a.test/admin/account')->assertOk()->assertDontSee('/admin/settings/domains');
});

// ── What the screen says while the secure connection waits ────────────────────────────────

it('says the name servers could not be asked, never that the name is not pointed, when DNS gives no answer', function (): void {
    dsPair(1, 'tencongty.vn');
    $this->dns->unknown = ['tencongty.vn', 'www.tencongty.vn'];
    $screen = dsScreen(dsMember(1, 'owner'));

    dsCheck($screen, 'tencongty.vn')
        ->assertSet('toast', 'Chưa hỏi được máy chủ tên miền của tencongty.vn lúc này — hệ thống sẽ tự kiểm tra lại.')
        ->assertDontSee('Chưa thấy tencongty.vn trỏ về hệ thống');

    expect(dsRow('tencongty.vn')?->verified_at)->toBeNull()
        ->and(dsRow('tencongty.vn')?->failure_reason)->toBeNull();
});

it('shows a certificate request that got no result as an error to retry, and one still on its way as on its way', function (): void {
    dsPair(1, 'cu.vn', ['verified_at' => now(), 'ssl_status' => 'pending', 'updated_at' => now()->subHours(2)],
        ['verified_at' => now(), 'ssl_status' => 'pending', 'updated_at' => now()->subHours(2)]);
    dsPair(1, 'moi.vn', ['verified_at' => now(), 'ssl_status' => 'pending'], ['verified_at' => now(), 'ssl_status' => 'pending']);

    $html = dsScreen(dsMember(1, 'owner'))->html();

    expect($html)->toContain('Lần bật trước chưa có kết quả. Hệ thống sẽ tự thử lại, hoặc bạn bấm Thử lại.')
        ->and(substr_count($html, 'Lần bật trước chưa có kết quả'))->toBe(1)
        ->and($html)->toContain('Đang bật kết nối bảo mật');
});

it('keeps an old request on its way while its job is still queued or running', function (): void {
    dsPair(1, 'cu.vn', ['verified_at' => now(), 'ssl_status' => 'pending', 'updated_at' => now()->subHours(2)],
        ['verified_at' => now(), 'ssl_status' => 'active']);
    IssueDomainCertificate::dispatch(1, 'cu.vn');

    dsScreen(dsMember(1, 'owner'))
        ->assertSee('Đang bật kết nối bảo mật')
        ->assertDontSee('Lần bật trước chưa có kết quả');
});

it('states the real wait after a certificate job ended in failure, on the page and on the retry', function (): void {
    $this->freezeTime();
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued']);
    // The job's last try was 20 minutes ago: the name is held for the 40 minutes left of that hour.
    Cache::put('domain-https:hold:tencongty.vn', now()->getTimestamp() + 40 * 60, 40 * 60);

    dsScreen(dsMember(1, 'owner'))->assertSee('Thử lại sau 40 phút');

    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('enableHttps', 'tencongty.vn'))
        ->assertSet('toast', 'Vừa thử nhiều lần — hãy thử lại sau 40 phút.');

    expect(dsRow('tencongty.vn')?->ssl_status)->toBe('failed');
    Queue::assertNothingPushed();
});

it('never states a wait of 0 minutes when the hold ends while the retry is refused', function (): void {
    $this->freezeTime();
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'failed', 'failure_reason' => 'certificate_not_issued']);
    Cache::put('domain-https:hold:tencongty.vn', now()->getTimestamp() + 30, 30);
    $screen = dsScreen(dsMember(1, 'owner'));

    // The hold is read once to refuse the retry and once more to say how long is left: it ends in between.
    $reads = 0;
    Event::listen(CacheHit::class, function (CacheHit $e) use (&$reads): void {
        if ($e->key === 'domain-https:hold:tencongty.vn' && ++$reads === 2) {
            $this->travel(60)->seconds();
        }
    });

    dsIn(1, fn () => $screen->call('enableHttps', 'tencongty.vn'))
        ->assertSet('toast', 'Vừa thử nhiều lần — hãy thử lại sau 1 phút.');

    expect($reads)->toBeGreaterThanOrEqual(2);
    Queue::assertNothingPushed();
});

// ── What the screen says while a live name fails ────────────────────────────────────────────

it('says what to look at for the reason a live name fails', function (string $reason, string $says): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'active', 'failing_since' => now()->subDays(3), 'failure_reason' => $reason]);

    dsScreen(dsMember(1, 'owner'))->assertSee($says);
})->with([
    'its name servers stopped answering' => ['dns_unknown', 'Máy chủ tên miền của tencongty.vn không trả lời mấy ngày nay. Kiểm tra dịch vụ DNS ở nơi quản lý tên miền (có thể đã hết hạn hoặc bị tắt).'],
    'its name servers no longer serve it' => ['dns_lame', 'Máy chủ tên miền của tencongty.vn vẫn trả lời nhưng không còn phục vụ tên miền này.'],
    'it points elsewhere' => ['points_elsewhere', 'Tên miền đang trỏ tới nơi khác, không còn về website.'],
    'it points nowhere' => ['not_pointing', 'Tên miền đang trỏ tới nơi khác, không còn về website.'],
]);

it('never tells a name whose records point elsewhere to look at its DNS service', function (): void {
    dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'active', 'failing_since' => now()->subDays(3), 'failure_reason' => 'points_elsewhere']);

    dsScreen(dsMember(1, 'owner'))->assertDontSee('Kiểm tra dịch vụ DNS');
});

// ── A check asks DNS on the queue, and the member's own next request writes it ──────────────────────

it('returns from a check at once without asking DNS, and shows the name as being checked until the outcome is in', function (): void {
    dsPair(1, 'tencongty.vn');
    dsNoDns();
    $screen = dsScreen(dsMember(1, 'owner'))->assertDontSeeHtml('finishChecks');

    dsIn(1, function () use ($screen): void {
        $screen->call('check', 'tencongty.vn')
            ->assertSet('toast', '')
            ->assertSeeHtml('wire:poll.2s.keep-alive="finishChecks"')
            ->assertSeeHtml('wire:key="tm-checking-tencongty.vn"');
        // Which row it is stays on the server.
        expect(array_keys($screen->get('checks')['tencongty.vn']))->toBe(['token', 'since', 'runs', 'alt', 'state', 'altClaim']);
        // Handed to the queue only once the request commits.
        Queue::assertNotPushed(ProbeDomain::class);
    });
    Queue::assertPushedOn('tracking', ProbeDomain::class, fn (ProbeDomain $job): bool => $job->siteId === 1 && $job->host === 'tencongty.vn');

    // Not in yet: nothing is said, the screen goes on asking.
    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('toast', '')->assertSeeHtml('finishChecks');
    expect(dsRow('tencongty.vn')?->checked_at)->toBeNull();

    $this->dns = FakeDns::install()->pointHere('tencongty.vn', 'www.tencongty.vn');
    dsAnswer();
    // The job itself writes nothing.
    expect(dsRow('tencongty.vn')?->checked_at)->toBeNull()->and(dsTrail())->toBe([]);

    dsNoDns();
    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSet('toast', 'tencongty.vn đã trỏ đúng. Kết nối bảo mật sẽ tự bật, bạn không cần làm gì thêm.')
        ->assertSet('checks', [])
        ->assertDontSeeHtml('finishChecks')
        ->assertSeeHtml('wire:poll.5s');   // the certificate's own poll
    expect(dsTrail())->toBe(['tenancy.domain.verified', 'tenancy.domain.verified', 'tenancy.domain.https_requested']);
});

it('checks the name the add dialog created the same way', function (): void {
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'custom_domains.max', 'value' => '2'])->assertSuccessful();
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('openAdd')->set('addName', 'tencongty.vn')->call('submitAdd'));
    dsIn(1, fn () => $screen->call('checkFromAdd'))->assertSet('addOpen', false)->assertSeeHtml('wire:key="tm-checking-tencongty.vn"');
    dsAnswer();

    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('toastTone', 'error')->assertSee('Chưa thấy tencongty.vn trỏ về hệ thống.');
});

it('checks two names at once and tells each outcome in turn', function (): void {
    dsPair(1, 'tencongty.vn');
    dsPair(1, 'cho.vn');
    $this->dns->pointHere('cho.vn', 'www.cho.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsIn(1, fn () => $screen->call('check', 'cho.vn'))
        ->assertSeeHtml('wire:key="tm-checking-tencongty.vn"')->assertSeeHtml('wire:key="tm-checking-cho.vn"');

    // The second one answers first.
    dsAnswer('cho.vn');
    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSet('toast', 'cho.vn đã trỏ đúng. Kết nối bảo mật sẽ tự bật, bạn không cần làm gì thêm.')
        ->assertSeeHtml('wire:key="tm-checking-tencongty.vn"')->assertDontSeeHtml('wire:key="tm-checking-cho.vn"');

    dsAnswer('tencongty.vn');
    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSee('Chưa thấy tencongty.vn trỏ về hệ thống.')->assertSet('checks', []);

    expect(dsRow('cho.vn')?->verified_at)->not->toBeNull()->and(dsRow('tencongty.vn')?->verified_at)->toBeNull();
});

it('reads each name\'s check out from one line that is always there', function (): void {
    dsPair(1, 'tencongty.vn');
    dsPair(1, 'cho.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    expect(dsSaid($screen, 'tencongty.vn'))->toBe('')->and(dsSaid($screen, 'cho.vn'))->toBe('');

    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    expect(dsSaid($screen, 'tencongty.vn'))->toBe('Đang kiểm tra…')->and(dsSaid($screen, 'cho.vn'))->toBe('');

    dsAnswer();
    dsIn(1, fn () => $screen->call('finishChecks'));
    expect(dsSaid($screen, 'tencongty.vn'))->toBe('');
});

it('tells the same outcome when the screen asks again before the first reply reached it, and writes it once', function (string $case): void {
    $case === 'the other spelling of a live name'
        ? dsPair(1, 'tencongty.vn', ['verified_at' => now(), 'ssl_status' => 'active'])
        : dsPair(1, 'tencongty.vn');
    if ($case !== 'not pointed') {
        $this->dns->pointHere('tencongty.vn', 'www.tencongty.vn');
    }
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsAnswer();
    $unanswered = clone $screen;

    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('checks', []);
    $said = [$screen->get('toast'), $screen->get('toastTone')];
    $written = [dsRow('tencongty.vn'), dsRow('www.tencongty.vn'), dsTrail()];
    $this->travel(5)->seconds();

    expect($said[0])->not->toBe('')->and($said[1])->toBe($case === 'not pointed' ? 'error' : 'success')
        ->and($unanswered->get('checks'))->toHaveKey('tencongty.vn');
    dsIn(1, fn () => $unanswered->call('finishChecks'))
        ->assertSet('toast', $said[0])->assertSet('toastTone', $said[1])->assertSet('checks', []);
    expect([dsRow('tencongty.vn'), dsRow('www.tencongty.vn'), dsTrail()])->toEqual($written);
})->with(['not pointed', 'verified', 'the other spelling of a live name']);

it('keeps saying which names DNS could not be asked about when the next outcome comes in', function (): void {
    foreach (['tencongty.vn', 'hai.vn', 'cho.vn'] as $name) {
        dsPair(1, $name);
    }
    $this->dns->unknown = ['tencongty.vn', 'www.tencongty.vn', 'hai.vn', 'www.hai.vn'];
    $screen = dsScreen(dsMember(1, 'owner'));
    foreach (['tencongty.vn', 'hai.vn', 'cho.vn'] as $name) {
        dsIn(1, fn () => $screen->call('check', $name));
        dsAnswer($name);
    }

    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('toast', DS_UNKNOWN);
    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSet('toast', str_replace('tencongty.vn', 'tencongty.vn, hai.vn', DS_UNKNOWN));
    $both = str_replace('tencongty.vn', 'tencongty.vn, hai.vn', DS_UNKNOWN).' Chưa thấy cho.vn trỏ về hệ thống.';
    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSet('toast', fn (string $toast): bool => str_starts_with($toast, $both))->assertSet('toastTone', 'error')->assertSet('checks', []);

    // Asked about again, a name leaves that sentence.
    $this->dns->unknown = ['hai.vn', 'www.hai.vn'];
    $this->dns->pointHere('tencongty.vn', 'www.tencongty.vn');
    RateLimiter::clear('domain-check:1:tencongty.vn');
    dsCheck($screen, 'tencongty.vn')
        ->assertSet('toast', str_replace('tencongty.vn', 'hai.vn', DS_UNKNOWN).' tencongty.vn đã trỏ đúng. Kết nối bảo mật sẽ tự bật, bạn không cần làm gì thêm.');

    // Read and closed: the next outcome stands alone.
    dsIn(1, fn () => $screen->call('dismissToast', $screen->get('toastSeq')));
    RateLimiter::clear('domain-check:1:cho.vn');
    dsCheck($screen, 'cho.vn')->assertSet('toast', fn (string $toast): bool => str_starts_with($toast, 'Chưa thấy cho.vn trỏ về hệ thống.'));
});

it('stops saying DNS could not be asked about a name another look settled, or that was removed', function (string $since): void {
    dsPair(1, 'tencongty.vn');
    dsPair(1, 'cho.vn');
    $this->dns->unknown = ['tencongty.vn', 'www.tencongty.vn'];
    $screen = dsScreen(dsMember(1, 'owner'));
    dsCheck($screen, 'tencongty.vn')->assertSet('toast', DS_UNKNOWN);

    $since === 'verified'
        ? DB::connection('pgsql_admin')->table('domains')->where('hostname', 'tencongty.vn')->update(['verified_at' => now()])
        : DB::connection('pgsql_admin')->table('domains')->whereIn('hostname', ['tencongty.vn', 'www.tencongty.vn'])->delete();

    dsCheck($screen, 'cho.vn')
        ->assertSet('toast', fn (string $toast): bool => str_starts_with($toast, 'Chưa thấy cho.vn trỏ về hệ thống.'))
        ->assertSet('unasked', []);
})->with(['verified', 'removed']);

it('keeps the names DNS could not be asked about when a certificate comes in or a check has to wait', function (): void {
    dsPair(1, 'cho.vn', ['verified_at' => now()], ['verified_at' => now()]);
    dsPair(1, 'tencongty.vn');
    $this->dns->unknown = ['tencongty.vn', 'www.tencongty.vn'];
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('enableHttps', 'cho.vn'));
    dsCheck($screen, 'tencongty.vn')->assertSet('toast', DS_UNKNOWN);

    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'))->assertSet('toast', DS_UNKNOWN.' '.DS_THROTTLE);

    DB::connection('pgsql_admin')->table('domains')->whereIn('hostname', ['cho.vn', 'www.cho.vn'])->update(['ssl_status' => 'active']);
    dsIn(1, fn () => $screen->call('$refresh'))
        ->assertSet('toast', DS_UNKNOWN.' Đã bật kết nối bảo mật cho cho.vn — địa chỉ bắt đầu bằng https:// và có ổ khóa.')
        ->assertSet('toastTone', 'error');
});

it('tells the outcome of a check, not the certificate that came in with it', function (): void {
    dsPair(1, 'cho.vn', ['verified_at' => now()], ['verified_at' => now()]);
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('enableHttps', 'cho.vn'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsAnswer('tencongty.vn');
    DB::connection('pgsql_admin')->table('domains')->whereIn('hostname', ['cho.vn', 'www.cho.vn'])->update(['ssl_status' => 'active']);

    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSet('toast', fn (string $toast): bool => str_starts_with($toast, 'Chưa thấy tencongty.vn trỏ về hệ thống.'));
});

it('says DNS could not be asked when no answer came in 45 seconds, and stops looking', function (): void {
    $this->freezeSecond();
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));

    $this->travel(44)->seconds();
    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('toast', '')->assertSeeHtml('finishChecks');

    $this->travel(2)->seconds();
    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSet('toast', DS_UNKNOWN)->assertSet('toastTone', 'error')->assertSet('checks', [])->assertDontSeeHtml('finishChecks');
    expect(dsRow('tencongty.vn')?->checked_at)->toBeNull();
});

it('still writes an answer that is in when a tab in the background asks late', function (): void {
    dsPair(1, 'tencongty.vn');
    $this->dns->pointHere('tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsAnswer();
    $this->travel(100)->seconds();

    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('toastTone', 'success');
    expect(dsRow('tencongty.vn')?->verified_at)->not->toBeNull();
});

it('ends a check without a word when the name was settled meanwhile and no answer came', function (): void {
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('kind', 'custom')->update(['verified_at' => now(), 'ssl_status' => 'active']);
    $this->travel(50)->seconds();

    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('toast', '')->assertSet('checks', []);
});

it('says DNS could not be asked when the look broke, and changes nothing', function (): void {
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsNoDns();
    $job = Queue::pushed(ProbeDomain::class)->last();

    // The worker reports what a job throws, then calls failed().
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'DNS was asked about');
    $job->failed(new RuntimeException('broken'));

    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('toast', DS_UNKNOWN)->assertSet('checks', []);
    expect(dsRow('tencongty.vn')?->checked_at)->toBeNull()->and(dsTrail())->toBe([]);
});

it('says DNS could not be asked when the queue takes no job, never an error page', function (): void {
    Exceptions::fake();
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    Bus::shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue down'));

    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'))->assertOk();
    dsIn(1, fn () => $screen->call('finishChecks'))->assertSet('toast', DS_UNKNOWN)->assertSet('checks', []);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'queue down');
});

it('lets a website start five checks a minute, and a press refused for that leaves the name its turn', function (): void {
    foreach (['mot.vn', 'hai.vn', 'ba.vn', 'bon.vn', 'nam.vn', 'tencongty.vn'] as $name) {
        dsPair(1, $name);
    }
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'mot.vn'));
    // Refused by the name's own turn: costs the website nothing.
    dsIn(1, fn () => $screen->call('check', 'mot.vn'))->assertSet('toast', DS_THROTTLE);
    foreach (['hai.vn', 'ba.vn', 'bon.vn', 'nam.vn'] as $name) {
        dsIn(1, fn () => $screen->call('dismissToast', $screen->get('toastSeq')));
        dsIn(1, fn () => $screen->call('check', $name))->assertSet('toast', '');
    }

    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'))->assertSet('toast', DS_THROTTLE)->assertSet('toastTone', 'error');
    Queue::assertPushed(ProbeDomain::class, 5);
    expect(RateLimiter::attempts('domain-check:1:tencongty.vn'))->toBe(0);

    RateLimiter::clear('domain-checks:1');
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    Queue::assertPushed(ProbeDomain::class, 6);
});

it('writes nothing and stops looking when the member may no longer change names as the answer comes in', function (string $what, string $sees): void {
    dsPair(1, 'tencongty.vn');
    $this->dns->pointHere('tencongty.vn');
    $owner = dsMember(1, 'owner');
    $screen = dsScreen($owner);
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsAnswer();
    dsTakeAway($what, $owner);
    auth()->setUser($owner->fresh());

    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertOk()->assertSet('checks', [])->assertSet('toast', '')->assertDontSeeHtml('finishChecks')->assertSee($sees);

    expect(dsRow('tencongty.vn')?->verified_at)->toBeNull()->and(dsTrail())->toBe([]);
})->with([
    ['the change permission', 'Bạn chỉ xem được tên miền. Thêm, kiểm tra, gỡ cần quyền quản lý tên miền.'],
    ['the view permission', 'Bạn chưa có quyền quản lý tên miền'],
    ['the plan', 'Bạn chưa có quyền quản lý tên miền'],
]);

it('writes nothing for support staff who signed in as the member while the check ran', function (): void {
    dsPair(1, 'tencongty.vn');
    $this->dns->pointHere('tencongty.vn');
    $owner = dsMember(1, 'owner');
    $screen = dsScreen($owner);
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsAnswer();
    request()->setLaravelSession(app('session')->driver());
    dsSupport($owner);

    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSet('toast', 'Không làm được việc này khi nhân viên hỗ trợ đang đăng nhập thay thành viên.')
        ->assertSet('checks', [])->assertDontSeeHtml('finishChecks');

    expect(dsRow('tencongty.vn')?->verified_at)->toBeNull()->and(dsTrail())->toBe([]);
});

it('says a name removed while its check ran is not on the website', function (): void {
    dsPair(1, 'tencongty.vn');
    $this->dns->pointHere('tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsAnswer();
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('kind', 'custom')->delete();

    dsIn(1, fn () => $screen->call('finishChecks'))
        ->assertSet('toast', 'Không tìm thấy tên miền này trong website.')->assertSet('checks', []);
    expect(dsTrail())->toBe([]);
});

it('forgets the running check of a name removed in the same tab', function (): void {
    dsPair(1, 'tencongty.vn');
    $screen = dsScreen(dsMember(1, 'owner'));
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsIn(1, fn () => $screen->call('askRemove', 'tencongty.vn'));

    dsIn(1, fn () => $screen->call('confirmOk'))->assertSet('checks', [])->assertDontSeeHtml('finishChecks');
});

it('loses only the message when the page is left before the answer: the automatic look still verifies the name', function (): void {
    dsPair(1, 'tencongty.vn');
    $this->dns->pointHere('tencongty.vn', 'www.tencongty.vn');
    $owner = dsMember(1, 'owner');
    $screen = dsScreen($owner);
    dsIn(1, fn () => $screen->call('check', 'tencongty.vn'));
    dsAnswer();

    dsScreen($owner)->assertSet('checks', [])->assertDontSeeHtml('finishChecks')->assertSee('tencongty.vn');
    $this->artisan('domains:recheck-waiting', ['--recent' => true])->assertSuccessful();

    expect(dsRow('tencongty.vn')?->verified_at)->not->toBeNull();
});

it('never lets the browser choose which answers it takes', function (): void {
    $screen = dsScreen(dsMember(1, 'owner'));

    expect(fn () => dsIn(1, fn () => $screen->set('checks', ['tencongty.vn' => ['token' => 'x']])))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

it('runs a check of a website from the platform console the same way, told to the website page once', function (): void {
    dsPair(1, 'tencongty.vn');
    $this->dns->pointHere('tencongty.vn');
    $ops = dsStaff('super_admin');
    $this->actingAs($ops);
    $screen = Livewire::actingAs($ops)->test(Domains::class, ['ulid' => 'SITEA000000000000000000001', 'embedded' => true])
        ->call('check', 'tencongty.vn')->assertNotDispatched(Domains::CHANGED)
        ->call('finishChecks')->assertNotDispatched(Domains::CHANGED);
    dsAnswer();

    $screen->call('finishChecks')->assertDispatched(Domains::CHANGED)->assertSet('toastTone', 'success');
    expect(dsRow('tencongty.vn')?->verified_at)->not->toBeNull()
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'tenancy.domain.verified')->first())
        ->site_id->toBe(1)->actor_id->toBe($ops->id);
});
