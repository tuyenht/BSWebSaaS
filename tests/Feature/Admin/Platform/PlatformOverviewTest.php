<?php

use App\Modules\Admin\Livewire\Platform\Overview;
use App\Modules\Admin\Support\Overview\PlatformOverview;
use App\Modules\Admin\Support\PlatformSettings;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * The console's «Tổng quan» (design board «Nền tảng · Tổng quan»): figures from grouped, short-cached reads
 * of the platform-wide tables, and what needs a look. Each figure, line and button is there only for
 * staff who may open the screen it leads to; a part that cannot be read never takes the page down.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->table('platform_settings')->whereIn('group_name', ['email', 'site_limits'])->delete();
    platOverviewForget();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->table('platform_settings')->whereIn('group_name', ['email', 'site_limits'])->delete();
    platOverviewForget();
});

function platOverviewForget(): void
{
    Cache::forget('admin:customers:base-counts:v1');
    Cache::forget('admin:overview:domains:v2');
    Cache::forget('admin:overview:near:v2');
    Cache::forget('admin:overview:websites:v1:'.app(PlatformOverview::class)->newSince()->format('Ymd'));
}

function platOverviewAs(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function platOverviewUrl(string $path = '/'): string
{
    return 'http://'.config('tenancy.platform_host').$path;
}

function platOverviewPage(object $test, User $as): HTMLDocument
{
    app(PlatformAccess::class)->forgetMemo();

    return HTMLDocument::createFromString((string) $test->actingAs($as)->get(platOverviewUrl())->assertOk()->getContent(), LIBXML_NOERROR);
}

/** @return list<string> */
function platOverviewNames(HTMLDocument $dom, string $attribute): array
{
    return array_values(array_map(fn (Element $e): string => (string) $e->getAttribute($attribute), iterator_to_array($dom->querySelectorAll("main [{$attribute}]"))));
}

function platOverviewText(HTMLDocument $dom, string $selector): string
{
    $found = $dom->querySelector($selector);
    expect($found)->not->toBeNull($selector);

    return trim((string) preg_replace('/\s+/u', ' ', (string) $found?->textContent));
}

/** A customer's own name on a website, in the state its columns say. */
function platOverviewName(int $site, string $host, ?string $verified, ?string $failing, ?string $created = null, bool $redirect = false): void
{
    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => $site, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => $redirect,
        'verified_at' => $verified, 'failing_since' => $failing, 'created_at' => $created ?? now(), 'updated_at' => now()]);
}

/** A limit a website was near to when it was last measured. */
function platOverviewNear(int $site, string $key, int $used, int $limit): void
{
    DB::connection('pgsql_admin')->table('site_near_limits')->insert(['site_id' => $site, 'feature_key' => $key, 'used' => $used, 'limit_value' => $limit]);
}

/** The websites were last measured at $at. */
function platOverviewMeasured(string $at = '2026-12-23 19:00:00+00'): void
{
    app(PlatformSettings::class)->put('site_limits', 'measured', ['at' => $at]);
}

function platOverviewMail(): void
{
    app(PlatformSettings::class)->put('email', 'config', ['provider' => 'gmail', 'method' => 'oauth', 'oauth' => ['provider' => 'google', 'refresh_token' => 'kept']]);
}

/** Every read numbered in $failing (1 = the first of the request) fails, as a database that does not answer would. */
function platOverviewBreak(array $failing): void
{
    app()->instance(BoundedRead::class, new class($failing) extends BoundedRead
    {
        private int $n = 0;

        /** @param list<int> $failing */
        public function __construct(private array $failing) {}

        public function run(Closure $read, int $milliseconds = 3000): mixed
        {
            if (in_array(++$this->n, $this->failing, true)) {
                throw new QueryException('pgsql', 'select 1', [], new PDOException('stopped'));
            }

            return parent::run($read, $milliseconds);
        }
    });
}

it('opens on «/» for the platform\'s staff, active in the menu, with the intro kept for a visitor', function (): void {
    $guest = $this->get(platOverviewUrl())->assertOk()->assertSee(__('intro.signin_heading'))->assertDontSee('data-ov-stat', false);
    expect($guest->headers->has('X-Content-Type-Options'))->toBeTrue()
        ->and($guest->headers->has('X-Robots-Tag'))->toBeFalse()
        ->and($guest->headers->has('Server-Timing'))->toBeFalse();

    $dom = platOverviewPage($this, platOverviewAs('super_admin'));
    expect(platOverviewText($dom, 'h1'))->toBe(__('admin.dashboard'))
        ->and($dom->querySelectorAll('h1'))->toHaveCount(1)
        ->and(platOverviewText($dom, '#platform-sidebar a[aria-current="page"]'))->toBe(__('admin.dashboard'))
        ->and($dom->querySelector('#platform-sidebar a[aria-current="page"]')?->getAttribute('href'))->toBe(route('platform.dashboard'));
});

it('refuses a website member who is not staff, on the page, the component and a later request', function (): void {
    $member = User::factory()->withAuthenticatorApp()->create();
    $this->actingAs($member)->get(platOverviewUrl())->assertForbidden()->assertDontSee('data-ov-stat', false);
    Livewire::actingAs($member)->test(Overview::class)->assertForbidden();

    // staff whose role is taken away while the page is open
    $support = platOverviewAs('support');
    $open = Livewire::actingAs($support)->test(Overview::class)->assertOk();
    app(PlatformAccess::class)->onPlatform(fn () => $support->syncRoles([]));
    app(PlatformAccess::class)->forgetMemo();
    $open->call('retry')->assertForbidden();
});

it('shows each role only the parts whose screen it may open', function (): void {
    platOverviewMeasured();
    platOverviewName(2, 'cho.example', null, null, now()->subDays(2)->toDateTimeString());

    $super = platOverviewPage($this, platOverviewAs('super_admin'));
    expect(platOverviewNames($super, 'data-ov-stat'))->toBe(['customers', 'sites', 'new'])
        ->and(platOverviewNames($super, 'data-ov-group'))->toBe(['wait', 'mail'])
        ->and($super->querySelector('main a[href="'.route('platform.settings.email').'"]'))->not->toBeNull();

    $support = platOverviewPage($this, platOverviewAs('support'));
    expect(platOverviewNames($support, 'data-ov-stat'))->toBe(['customers', 'sites', 'new'])
        ->and(platOverviewNames($support, 'data-ov-group'))->toBe(['wait', 'mail'])
        ->and(platOverviewText($support, '[data-ov-group="mail"] li'))->toContain(__('admin.overview.mail_locked'))
        ->and($support->querySelector('main a[href="'.route('platform.settings.email').'"]'))->toBeNull();

    // billing opens the customers, not the websites: no website's domain name or link
    $billing = platOverviewPage($this, platOverviewAs('billing'));
    expect(platOverviewNames($billing, 'data-ov-stat'))->toBe(['customers', 'new'])
        ->and(platOverviewNames($billing, 'data-ov-group'))->toBe(['mail'])
        ->and($billing->querySelector('[data-ov-tasks]'))->toBeNull()
        ->and($billing->querySelector('main a[href*="/sites"]'))->toBeNull()
        ->and((string) $billing->saveHtml())->not->toContain('cho.example');
});

it('prints the guide of the member who reads it: what their role may see, and the marks its two steps point at', function (): void {
    $dom = platOverviewPage($this, platOverviewAs('super_admin'));
    $guide = json_decode((string) $dom->querySelector('script[data-guide-ctx]')?->textContent, true);
    expect($guide['screen'])->toBe('overview')
        ->and($guide['purpose'])->toBe(__('guide.overview.purpose'))
        ->and($guide['role']['may'])->toContain(__('guide.overview.p1'))->toContain(__('guide.overview.p2'))
        ->and(array_column($guide['parts'][0]['steps'], 'id'))->toBe(['figures', 'attention'])
        ->and($dom->querySelectorAll('main [data-guide="ov-figure"]')->length)->toBeGreaterThan(0)
        ->and(platOverviewText($dom, 'main h2[data-guide="ov-attention"]'))->toBe(__('admin.overview.attention'));
});

it('counts customers and websites by status, and the websites of the last 30 days, the trash left out', function (): void {
    // 01:00 on 09/10 in Vietnam, still 08/10 in UTC: thirty days, today included, start at 00:00 on 10/09
    $this->travelTo(CarbonImmutable::parse('2026-10-08 18:00:00', 'UTC'));
    $first = CarbonImmutable::parse('2026-09-09 17:00:00', 'UTC');
    platOverviewForget();
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'status' => 'suspended', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->where('id', 2)->update(['status' => 'suspended', 'created_at' => $first->subSecond()->utc()]);
    $admin->table('sites')->where('id', 1)->update(['created_at' => $first->utc()]);
    foreach (['cccccc' => ['provisioning', null], 'dddddd' => ['archived', null], 'ffffff' => ['paused', null], 'eeeeee' => ['active', now()]] as $code => [$status, $trashed]) {
        $admin->table('sites')->insert(['ulid' => strtoupper(str_pad($code, 26, '0')), 'tenant_id' => 1, 'code' => $code, 'name' => $code, 'status' => $status,
            'deleted_at' => $trashed, 'created_at' => now(), 'updated_at' => now()]);
    }

    expect(app(PlatformOverview::class)->websites())->toBe(['all' => 5, 'active' => 1, 'provisioning' => 1, 'suspended' => 1, 'paused' => 1, 'archived' => 1, 'new' => 4]);

    $dom = platOverviewPage($this, platOverviewAs('super_admin'));
    expect(platOverviewText($dom, '[data-ov-stat="customers"] [data-ov-n]'))->toBe('2')
        ->and(platOverviewText($dom, '[data-ov-stat="customers"] ul'))->toBe(__('admin.overview.active', ['n' => 1]).' '.__('admin.overview.suspended', ['n' => 1]))
        ->and(platOverviewText($dom, '[data-ov-stat="sites"] [data-ov-n]'))->toBe('5')
        ->and(platOverviewText($dom, '[data-ov-stat="sites"] ul'))->toBe(implode(' ', array_map(fn (string $k): string => (string) __('admin.overview.'.$k, ['n' => 1]), ['active', 'provisioning', 'suspended', 'paused', 'archived'])))
        ->and(platOverviewText($dom, '[data-ov-stat="new"] [data-ov-n]'))->toBe('4')
        ->and(platOverviewText($dom, '[data-ov-stat="new"] ul'))->toContain('10/09 – 09/10/2026');
});

it('names the paused websites on the «Website» card only while there are some', function (): void {
    platOverviewForget();
    $admin = platOverviewAs('super_admin');
    $word = trim(str_replace(':n', '', (string) __('admin.overview.paused')));
    expect(platOverviewText(platOverviewPage($this, $admin), '[data-ov-stat="sites"] ul'))->not->toContain($word);

    platOverviewForget();
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'paused']);
    expect(platOverviewText(platOverviewPage($this, $admin), '[data-ov-stat="sites"] ul'))->toContain(__('admin.overview.paused', ['n' => 1]));
});

it('lists a website once under its most urgent name, with its customer, its days and the way to its «Tên miền» tab', function (): void {
    platOverviewMeasured();
    $day = fn (int $n): string => now()->subDays($n)->subHour()->toDateTimeString();
    // A: a waiting name beside a failing one: broken only; a redirecting spelling says nothing
    platOverviewName(1, 'cho-a.example', null, null, $day(9));
    platOverviewName(1, 'hong-a.example', $day(40), $day(3));
    platOverviewName(1, 'www.hong-a.example', null, $day(29), null, true);
    platOverviewName(2, 'cho-b.example', null, null, $day(2));

    $dom = platOverviewPage($this, platOverviewAs('super_admin'));
    expect(platOverviewNames($dom, 'data-ov-group'))->toBe(['wait', 'broken', 'mail'])
        ->and(platOverviewText($dom, '[data-ov-group="wait"] li'))->toContain('B cho-b.example · T1 · chờ 2 ngày')
        ->and(platOverviewText($dom, '[data-ov-group="broken"] li'))->toContain('A hong-a.example · T1 · hỏng 3 ngày — còn 27 ngày trước khi ngừng')
        ->and($dom->querySelectorAll('[data-ov-group="broken"] li'))->toHaveCount(1)
        ->and(platOverviewText($dom, '[data-ov-tasks]'))->toBe('3 việc')
        ->and($dom->querySelector('[data-ov-group="broken"] li a')?->getAttribute('href'))->toBe(route('platform.sites.show', ['ulid' => 'SITEA000000000000000000001', 'tab' => 'ten-mien']))
        // a dot stays with the words before it
        ->and((string) $dom->querySelector('[data-ov-group="wait"] li')?->textContent)->toContain("cho-b.example\u{00A0}· T1");

    // no longer served comes before everything else; a website in the trash is not listed
    platOverviewName(1, 'ngung-cu-a.example', null, $day(60));
    platOverviewName(1, 'ngung-a.example', null, $day(31));
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    platOverviewForget();
    $dom = platOverviewPage($this, platOverviewAs('support'));
    expect(platOverviewNames($dom, 'data-ov-group'))->toBe(['stopped', 'mail'])
        ->and(platOverviewText($dom, '[data-ov-group="stopped"] li'))->toContain('A ngung-a.example')->toContain(__('admin.overview.stopped_why'));
});

it('lists the websites near a limit between the domain names and the system email, each role with the way it may go', function (): void {
    app()->setLocale('vi');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['ulid' => 'TENANTNEAR0000000000000001']);
    platOverviewName(1, 'ngung-a.example', null, now()->subDays(31)->toDateTimeString());
    platOverviewNear(1, 'locales.max', 4, 5);
    platOverviewNear(2, 'media.storage_mb', 1650, 2000);
    platOverviewNear(2, 'locales.max', 4, 5);
    platOverviewMeasured();

    foreach (['super_admin', 'support'] as $role) {
        $dom = platOverviewPage($this, platOverviewAs($role));
        $rows = iterator_to_array($dom->querySelectorAll('[data-ov-group="near"] li'));
        expect(platOverviewNames($dom, 'data-ov-group'))->toBe(['stopped', 'near', 'mail'])
            ->and(platOverviewText($dom, '[data-ov-group="near"]'))->toContain('Website gần chạm hạn mức 2 mục')
            ->and($rows)->toHaveCount(2)
            // the most used first; each website once, with its most used limit
            ->and(platOverviewText($dom, '[data-ov-group="near"] li:first-child'))->toContain('B b.test · T1 · Dung lượng lưu trữ: 1.650 MB / 2.000 MB')->toContain('Mở tab Tính năng')
            ->and(platOverviewText($dom, '[data-ov-group="near"] li:last-child'))->toContain('A a.test · T1 · ')->toContain(': 4 ngôn ngữ / 5')
            ->and($dom->querySelector('[data-ov-group="near"] li:first-child a')?->getAttribute('href'))->toBe(route('platform.sites.show', ['ulid' => 'SITEB000000000000000000001', 'tab' => 'tinh-nang']))
            ->and(platOverviewText($dom, '[data-ov-tasks]'))->toBe('4 việc');
    }

    // billing reads whose website it is and goes to the customer: no address, no way to the website
    $billing = platOverviewPage($this, platOverviewAs('billing'));
    expect(platOverviewNames($billing, 'data-ov-group'))->toBe(['near', 'mail'])
        ->and(platOverviewText($billing, '[data-ov-group="near"] li:first-child'))->toContain('B T1 · Dung lượng lưu trữ: 1.650 MB / 2.000 MB')->toContain('Xem khách hàng')
        ->and($billing->querySelector('[data-ov-group="near"] li a')?->getAttribute('href'))->toBe(route('platform.tenants.show', ['ulid' => 'TENANTNEAR0000000000000001']))
        ->and($billing->querySelector('main a[href*="/sites"]'))->toBeNull()
        ->and($billing->querySelector('[data-ov-tasks]'))->toBeNull()
        ->and((string) $billing->saveHtml())->not->toContain('b.test');
});

it('neither reads nor shows the websites near a limit to staff who may open neither the websites nor the customers', function (): void {
    platOverviewNear(1, 'locales.max', 5, 5);
    $billing = platOverviewAs('billing');
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName('billing')->revokePermissionTo('platform.tenants.view'));
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked += (int) str_contains($query->sql, 'sites_near_limit');
    });

    $dom = platOverviewPage($this, $billing->fresh());
    expect(platOverviewNames($dom, 'data-ov-group'))->toBe(['mail'])->and($asked)->toBe(0);
});

it('sends a console link pressed after the session ended to the sign-in, not to the intro', function (): void {
    $this->get(platOverviewUrl(), ['X-Livewire-Navigate' => '1'])->assertRedirect(route('platform.login'));
});

it('says nothing is left to do once the names work and the system email is set up, only to who sees both', function (): void {
    platOverviewMail();
    platOverviewMeasured();
    expect(platOverviewPage($this, platOverviewAs('billing'))->querySelector('#ov-attention'))->toBeNull();

    $dom = platOverviewPage($this, platOverviewAs('super_admin'));
    expect(platOverviewNames($dom, 'data-ov-group'))->toBe([])
        ->and(platOverviewText($dom, '[data-ov-tasks]'))->toBe('0 việc')
        ->and((string) $dom->querySelector('main')?->textContent)->toContain(__('admin.overview.all_ok'));
});

it('shows a platform with no customer the first step, its button only for who may open the websites', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('sites')->update(['deleted_at' => now()]);
    $admin->table('tenants')->update(['deleted_at' => now()]);

    foreach (['super_admin' => true, 'billing' => false] as $role => $button) {
        $dom = platOverviewPage($this, platOverviewAs($role));
        expect((string) $dom->querySelector('main')?->textContent)->toContain(__('admin.overview.empty_title'))
            ->and(platOverviewNames($dom, 'data-ov-stat'))->toBe([])
            ->and($dom->querySelector('#ov-attention'))->toBeNull()
            ->and($dom->querySelector('main a[href="'.route('platform.sites.index').'"]') !== null)->toBe($button);
    }
});

it('keeps the parts it could read, says the rest could not be loaded, and reads again on «Thử lại»', function (): void {
    platOverviewMeasured();
    $super = platOverviewAs('super_admin');
    // the reads run in order: customers, websites, domain names, websites near a limit, system email
    platOverviewBreak([2, 3]);
    $dom = platOverviewPage($this, $super);
    expect(platOverviewNames($dom, 'data-ov-stat'))->toBe(['customers'])
        ->and(platOverviewText($dom, 'main [data-ov-error][role="alert"]'))->toContain(__('admin.overview.error_title'))->toContain(__('admin.list.retry'))
        // what was read of «Cần chú ý» stays, with no count and never «nothing to do»
        ->and(platOverviewNames($dom, 'data-ov-group'))->toBe(['mail'])
        ->and($dom->querySelector('[data-ov-tasks]'))->toBeNull()
        ->and((string) $dom->querySelector('main')?->textContent)->not->toContain(__('admin.overview.all_ok'));

    // the websites near a limit alone: the rest stays, and the count goes, as it would not be the whole one
    platOverviewNear(1, 'locales.max', 5, 5);
    platOverviewName(2, 'cho.example', null, null);
    platOverviewForget();
    platOverviewBreak([4]);
    $dom = platOverviewPage($this, $super);
    expect(platOverviewNames($dom, 'data-ov-stat'))->toBe(['customers', 'sites', 'new'])
        ->and(platOverviewNames($dom, 'data-ov-group'))->toBe(['wait', 'mail'])
        ->and($dom->querySelector('main [data-ov-error]'))->not->toBeNull()
        ->and($dom->querySelector('[data-ov-tasks]'))->toBeNull();

    platOverviewBreak([1, 2, 3, 4, 5]);
    $page = Livewire::actingAs($super)->test(Overview::class)->assertOk()
        ->assertSee(__('admin.overview.error_title'))->assertDontSee('data-ov-stat', false)->assertDontSee(__('admin.overview.all_ok'))
        ->assertDontSee(__('admin.overview.empty_title'));
    app()->forgetInstance(BoundedRead::class);
    $page->call('retry')->assertDontSee(__('admin.overview.error_title'))->assertSee('data-ov-stat', false)->assertDispatched('overview-focus');
});

it('costs the same few statements whatever the number of websites, and none for the figures while they are kept', function (): void {
    $super = platOverviewAs('super_admin');
    platOverviewPage($this, $super); // warms what the console itself keeps between requests
    $count = function () use ($super): int {
        app(PlatformAccess::class)->forgetMemo();
        $n = 0;
        $on = true;
        DB::listen(function () use (&$n, &$on): void {
            $n += $on ? 1 : 0;
        });
        $this->actingAs($super)->get(platOverviewUrl())->assertOk();
        $on = false;

        return $n;
    };
    platOverviewMeasured();
    platOverviewForget();
    $few = $count();

    $admin = DB::connection('pgsql_admin');
    $rows = PlatformOverview::LISTED + 5;
    for ($i = 1; $i <= $rows; $i++) {
        $id = $admin->table('sites')->insertGetId(['ulid' => sprintf('OV%024d', $i), 'tenant_id' => 1, 'code' => sprintf('zv%04d', $i), 'name' => 'Site '.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        platOverviewName($id, "cho-{$i}.example", null, null);
        platOverviewNear($id, 'media.storage_mb', 900 + $i, 1000);
    }
    platOverviewForget();
    $many = $count();
    $kept = $count();

    // the four figures' reads and the time of measuring, spared while they are kept; one of
    // the rest is the console bell's unread count
    expect($many)->toBe($few)->and($few - $kept)->toBe(5)->and($few)->toBeLessThanOrEqual(15);

    $dom = platOverviewPage($this, $super);
    expect($dom->querySelectorAll('[data-ov-group="wait"] li'))->toHaveCount(PlatformOverview::LISTED)
        ->and(platOverviewText($dom, '[data-ov-group="wait"]'))->toContain($rows.' mục')
        ->and($dom->querySelectorAll('[data-ov-group="near"] li'))->toHaveCount(PlatformOverview::LISTED)
        ->and(platOverviewText($dom, '[data-ov-group="near"]'))->toContain($rows.' mục');
});

it('says when the websites were last measured, in the console\'s clock', function (): void {
    app()->setLocale('vi');
    platOverviewNear(1, 'locales.max', 4, 5);
    // a first measuring still under way: what it found is listed, with no time yet
    $dom = platOverviewPage($this, platOverviewAs('super_admin'));
    expect(platOverviewNames($dom, 'data-ov-group'))->toContain('near')->not->toContain('near-never')
        ->and($dom->querySelector('[data-ov-group="near"] [data-ov-meta]'))->toBeNull();
    platOverviewForget();
    // 02:00 on 24/12 in Vietnam
    platOverviewMeasured('2026-12-23 19:00:00+00');

    $dom = platOverviewPage($this, platOverviewAs('super_admin'));
    expect(platOverviewText($dom, '[data-ov-group="near"] [data-ov-meta]'))->toBe('Đo lúc 02:00, 24/12/2026 — số đo cập nhật mỗi đêm một lần.');
});

it('says the limits were never measured, counting it as nothing to do and never as all checked', function (): void {
    app()->setLocale('vi');
    platOverviewMail();

    $dom = platOverviewPage($this, platOverviewAs('super_admin'));
    expect(platOverviewNames($dom, 'data-ov-group'))->toBe([])
        ->and(platOverviewText($dom, '[data-ov-tasks]'))->toBe('0 việc')
        ->and((string) $dom->querySelector('main')?->textContent)->toContain(__('admin.overview.all_ok_unmeasured'))
        ->not->toContain(__('admin.overview.all_ok'));

    // beside something to do: a group of its own, last, with no button and no lock
    platOverviewName(2, 'cho.example', null, null);
    platOverviewForget();
    $dom = platOverviewPage($this, platOverviewAs('support'));
    expect(platOverviewNames($dom, 'data-ov-group'))->toBe(['wait', 'near-never'])
        ->and(platOverviewText($dom, '[data-ov-group="near-never"]'))->toBe('Website gần chạm hạn mức chưa đo Chưa đo hạn mức lần nào '.__('admin.overview.near_never_sub'))
        ->and($dom->querySelector('[data-ov-group="near-never"] a'))->toBeNull()
        ->and($dom->querySelector('[data-ov-group="near-never"] [role="alert"]'))->toBeNull()
        ->and(platOverviewText($dom, '[data-ov-tasks]'))->toBe('1 việc');

    // billing may not open the websites: with a task of its own on the page, nothing is said of them
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'email')->delete();
    platOverviewForget();
    expect(platOverviewNames(platOverviewPage($this, platOverviewAs('billing')), 'data-ov-group'))->toBe(['mail']);
});

it('says which rows of each group it lists, only when there are more', function (): void {
    app()->setLocale('vi');
    platOverviewMeasured();
    $admin = DB::connection('pgsql_admin');
    $make = function (string $state, int $i) use ($admin): void {
        $id = $admin->table('sites')->insertGetId(['ulid' => sprintf('%s%024d', strtoupper(substr($state, 0, 2)), $i), 'tenant_id' => 1, 'code' => substr($state, 0, 2).sprintf('%04d', $i), 'name' => $state.' '.$i, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        match ($state) {
            'wait' => platOverviewName($id, "wait-{$i}.example", null, null, now()->subDays($i)->toDateTimeString()),
            'broken' => platOverviewName($id, "broken-{$i}.example", now()->subDays(100)->toDateTimeString(), now()->subDays($i)->toDateTimeString()),
            'stopped' => platOverviewName($id, "stopped-{$i}.example", null, now()->subDays(30 + $i)->toDateTimeString()),
            default => platOverviewNear($id, 'media.storage_mb', 900 + $i, 1000),
        };
    };
    $states = ['wait', 'broken', 'stopped', 'near'];
    foreach ($states as $state) {
        for ($i = 1; $i <= PlatformOverview::LISTED; $i++) {
            $make($state, $i);
        }
    }

    $super = platOverviewAs('super_admin');
    $dom = platOverviewPage($this, $super);
    foreach (['wait', 'broken', 'stopped'] as $state) {
        expect($dom->querySelectorAll('[data-ov-group="'.$state.'"] li'))->toHaveCount(20)
            ->and($dom->querySelector('[data-ov-group="'.$state.'"] [data-ov-meta]'))->toBeNull();
    }
    expect(platOverviewText($dom, '[data-ov-group="near"] [data-ov-meta]'))->not->toContain('Đang hiện');

    foreach ($states as $state) {
        $make($state, PlatformOverview::LISTED + 1);
    }
    platOverviewForget();
    $dom = platOverviewPage($this, $super);
    expect(platOverviewText($dom, '[data-ov-group="wait"] [data-ov-meta]'))->toBe('Đang hiện 20 tên miền chờ lâu nhất trong 21.')
        ->and(platOverviewText($dom, '[data-ov-group="broken"] [data-ov-meta]'))->toBe('Đang hiện 20 tên miền hỏng lâu nhất trong 21.')
        ->and(platOverviewText($dom, '[data-ov-group="stopped"] [data-ov-meta]'))->toBe('Đang hiện 20 tên miền ngừng gần nhất trong 21.')
        ->and(platOverviewText($dom, '[data-ov-group="near"] [data-ov-meta]'))->toEndWith(' Đang hiện 20 website dùng nhiều nhất trong 21.')
        // the order the words name: the longest waiting and failing first, the latest to stop first
        ->and(platOverviewText($dom, '[data-ov-group="wait"] li:first-child'))->toContain('wait-21.example')
        ->and(platOverviewText($dom, '[data-ov-group="broken"] li:first-child'))->toContain('broken-21.example')
        ->and(platOverviewText($dom, '[data-ov-group="stopped"] li:first-child'))->toContain('stopped-1.example')
        ->and((string) $dom->querySelector('[data-ov-group="stopped"]')?->textContent)->not->toContain('stopped-21.example');
});
