<?php

use App\Modules\Admin\Livewire\Platform\Sites\Detail;
use App\Modules\Admin\Livewire\Platform\Sites\Index;
use App\Modules\Admin\Livewire\Settings\Domains;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The console's website list and website page (design 04 "Website nền tảng"): the list pages by the
 * last row seen (newest first, never OFFSET), counts its status groups and filters in one pass, finds
 * a website by name, customer, code or address, and carries only ulids in its links; the page shows
 * a website's facts, its customer and plan, and its domain names in a tab. `sites`, `tenants`,
 * `plans`, `site_types` and `domains` are platform-wide (D6).
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // customer T1 (id 1) with websites A (a.test) and B (b.test)
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi'); // Livewire::test renders outside the locale middleware
    // the console's pages are tested where they are served: Livewire's test requests are built on this host
    $this->app->instance('request', Request::create(wsHost().'/sites'));
    // the seeded ulids are not real ones, and the screens take only ulids from the browser
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['ulid' => (string) Str::ulid()]);
    foreach ([1, 2] as $id) {
        $admin->table('sites')->where('id', $id)->update(['ulid' => (string) Str::ulid()]);
    }
});

function wsStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

function wsHost(): string
{
    return 'http://'.config('tenancy.platform_host');
}

/**
 * A website (with one platform address) for customer $tenant; its ulid. A random address ends in «-x.test», so it
 * never contains a fixed address the tests look for («a.test», «b.test»).
 *
 * @param  array<string, mixed>  $attributes
 */
function wsSite(string $name, int $tenant = 1, array $attributes = [], ?string $host = null): string
{
    $admin = DB::connection('pgsql_admin');
    $ulid = (string) Str::ulid();
    $id = (int) $admin->table('sites')->insertGetId($attributes + [
        'ulid' => $ulid, 'tenant_id' => $tenant, 'name' => $name, 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('domains')->insert([
        'site_id' => $id, 'hostname' => $host ?? 'ws-'.Str::lower(Str::random(10)).'-x.test', 'kind' => 'subdomain', 'is_primary' => true,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $ulid;
}

function wsPlan(string $key, string $name): int
{
    return (int) DB::connection('pgsql_admin')->table('plans')->insertGetId([
        'key' => $key, 'name' => $name, 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function wsType(string $key, string $vi): int
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('site_types')->insertOrIgnore(['key' => $key, 'label' => json_encode(['vi' => $vi, 'en' => $key]), 'meta' => '{}']);

    return (int) $admin->table('site_types')->where('key', $key)->value('id');
}

function wsSiteId(string $ulid): int
{
    return (int) DB::connection('pgsql_admin')->table('sites')->where('ulid', $ulid)->value('id');
}

it('lists the websites newest first with their address, customer, plan and status', function (): void {
    $plan = wsPlan('pro', 'Chuyên nghiệp');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['name' => 'Công ty An Vinh', 'plan_id' => $plan]);
    wsSite('Nha khoa Tâm Đức', host: 'tamduc.test');

    $html = $this->actingAs(wsStaff('super_admin'))->get(wsHost().'/sites')->assertOk()
        ->assertSee('Nha khoa Tâm Đức')->assertSee('tamduc.test')->assertSee('a.test')->assertSee('b.test')
        ->assertSee('Công ty An Vinh')->assertSee(__('admin.psites.plan_of', ['plan' => 'Chuyên nghiệp']))
        ->assertSee(__('admin.psites.status_active'))
        ->assertSee(__('admin.psites.open_site'))
        ->assertDontSee(__('admin.psites.role_strip_view', ['role' => __('admin.customers_role_super_admin')]))
        ->getContent();

    // newest first: the website created last, then B, then A
    expect(strpos($html, 'tamduc.test'))->toBeLessThan(strpos($html, 'b.test'))
        ->and(strpos($html, 'b.test'))->toBeLessThan(strpos($html, 'a.test'));
});

it('says a customer with no plan has none, in the list and on the website page, never «Gói Chưa có gói»', function (): void {
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => null]);
    $ulid = (string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('ulid');
    $staff = wsStaff('super_admin');
    $none = __('admin.customers_no_plan');
    $customer = (string) DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->value('name');

    $this->actingAs($staff)->get(wsHost().'/sites')->assertOk()
        ->assertSee($none)->assertDontSee(__('admin.psites.plan_of', ['plan' => $none]));
    $this->actingAs($staff)->get(wsHost().'/sites/'.$ulid)->assertOk()
        ->assertSee($none)->assertDontSee(__('admin.psites.plan_of_customer', ['customer' => $customer]));
});

it('lets support see every website with a note that changes are locked, and draws billing the no-permission card', function (): void {
    $this->actingAs(wsStaff('support'))->get(wsHost().'/sites')->assertOk()
        ->assertSee('a.test')
        ->assertSee(__('admin.psites.role_strip_view_imp', ['role' => __('admin.customers_role_support')]))
        // support may open a customer (platform.tenants.view)
        ->assertSee(__('admin.psites.view_customer'));

    $billing = wsStaff('billing');
    $this->actingAs($billing)->get(wsHost().'/sites')->assertOk()
        ->assertSee('data-state="noperm"', false)->assertDontSee('a.test');
    Livewire::actingAs($billing)->test(Index::class)->assertSeeHtml('data-state="noperm"')->set('search', 'a')->assertForbidden();
    $ulid = (string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('ulid');
    $this->actingAs($billing)->get(wsHost().'/sites/'.$ulid)->assertForbidden();
});

it('forbids a member with no platform role, on the page and on every update', function (): void {
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'admin', ['users.manage', 'entries.view']));
    $ulid = (string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('ulid');

    $this->actingAs($user)->get(wsHost().'/sites')->assertForbidden();
    $this->actingAs($user)->get(wsHost().'/sites/'.$ulid)->assertForbidden();
    Livewire::actingAs($user)->test(Index::class)->assertSeeHtml('data-state="noperm"')->call('older', $ulid)->assertForbidden();
    Livewire::actingAs($user)->test(Detail::class, ['ulid' => $ulid])->assertForbidden();
});

it('pages by the last row seen, forward and back, with no gap or repeat among websites created in the same instant', function (): void {
    $same = Carbon::parse('2026-11-30 08:00:00');
    $ulids = [];
    for ($i = 0; $i < 23; $i++) {
        $ulids[] = wsSite(sprintf('Cùng giờ %02d', $i), attributes: ['created_at' => $same, 'updated_at' => $same]);
    }
    $all = DB::connection('pgsql_admin')->table('sites')->orderByDesc('id')->pluck('name')->all(); // 25 rows
    $directory = app(SiteDirectory::class);

    $seen = [];
    $pages = [];
    $after = '';
    do {
        $page = $directory->page('', '', [], [], 10, $after, '');
        $pages[] = $page;
        array_push($seen, ...$page['rows']->pluck('name')->all());
        $after = $page['older'] ?? '';
    } while ($after !== '');

    expect($seen)->toBe($all)
        ->and(count($pages))->toBe(3)
        ->and($pages[0]['newer'])->toBeNull()
        ->and($pages[2]['older'])->toBeNull()
        ->and($pages[0]['groups']['all'])->toBe(25);

    // back from the last page: the middle page again, then the first
    $back = $directory->page('', '', [], [], 10, '', (string) $pages[2]['newer']);
    expect($back['rows']->pluck('name')->all())->toBe($pages[1]['rows']->pluck('name')->all())
        ->and($back['older'])->toBe($pages[1]['older']);
    $first = $directory->page('', '', [], [], 10, '', (string) $back['newer']);
    expect($first['rows']->pluck('name')->all())->toBe(array_slice($all, 0, 10))
        ->and($first['newer'])->toBeNull();

    // a link to a website that is gone: the first page
    $gone = $directory->page('', '', [], [], 10, (string) Str::ulid(), '');
    expect($gone['rows']->pluck('name')->all())->toBe(array_slice($all, 0, 10));
});

it('turns pages through the screen with ulids only, and a changed filter starts again from the first page', function (): void {
    for ($i = 0; $i < 12; $i++) {
        wsSite(sprintf('Trang %02d', $i));
    }
    $admin = wsStaff('super_admin');
    $component = Livewire::actingAs($admin)->test(Index::class)->set('per', 10);
    $html = $component->html();
    expect($html)->toContain('Trang 11')->not->toContain('Trang 00');

    $last = (string) DB::connection('pgsql_admin')->table('sites')->orderByDesc('id')->skip(9)->value('ulid');
    $component->call('older', $last)->assertSet('after', $last)->assertSee('Trang 01')->assertSee('Trang 00')->assertDontSee('Trang 11');
    $component->set('search', 'trang')->assertSet('after', '')->assertSee('Trang 11');
    // a cursor that is no ulid is dropped
    $component->call('older', '42')->assertSet('after', '');
});

it('never puts a bigint id in a link', function (): void {
    wsSite('Một website');
    $html = $this->actingAs(wsStaff('super_admin'))->get(wsHost().'/sites')->assertOk()->getContent();
    preg_match_all('#/(?:sites|tenants)/([^"\'/?\s]+)#', $html, $links);

    expect($links[1])->not->toBeEmpty();
    foreach ($links[1] as $segment) {
        // «Tạo website» opens /sites/new: a fixed word, not a row's key
        expect($segment)->toMatch('/^(?:[0-9A-Z]{26}|new)$/');
    }
});

it('counts every status group, and filters by status, type and the customer plan', function (): void {
    $pro = wsPlan('pro', 'Chuyên nghiệp');
    $basic = wsPlan('basic', 'Cơ bản');
    $shop = wsType('shop', 'Bán hàng');
    $corp = wsType('corporate', 'Doanh nghiệp');
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $pro]);
    $other = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Khách hai', 'plan_id' => $basic, 'status' => 'active', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->whereIn('id', [1, 2])->update(['site_type_id' => $corp]);
    wsSite('Shop ngưng', $other, ['status' => 'suspended', 'site_type_id' => $shop]);
    wsSite('Shop chạy', $other, ['status' => 'active', 'site_type_id' => $shop]);
    wsSite('Cũ', 1, ['status' => 'archived', 'site_type_id' => $corp]);

    $page = app(SiteDirectory::class)->page('', '', [], [], 20, '', '');
    expect($page['groups'])->toBe(['all' => 5, 'active' => 3, 'provisioning' => 0, 'suspended' => 1, 'paused' => 0, 'archived' => 1])
        ->and($page['types'])->toEqual([$corp => 3, $shop => 2])
        ->and($page['plans'])->toEqual([$pro => 3, $basic => 2]);

    // a chosen type narrows the groups and the plan counts, never its own counts
    $byShop = app(SiteDirectory::class)->page('', '', [$shop], [], 20, '', '');
    expect($byShop['rows']->pluck('name')->sort()->values()->all())->toBe(['Shop chạy', 'Shop ngưng'])
        ->and($byShop['groups']['all'])->toBe(2)
        ->and($byShop['types'])->toEqual([$corp => 3, $shop => 2])
        ->and($byShop['plans'])->toEqual([$basic => 2]);

    $staff = wsStaff('super_admin');
    Livewire::actingAs($staff)->test(Index::class)->set('tab', 'suspended')
        ->assertSee('Shop ngưng')->assertDontSee('Shop chạy')->assertDontSee('a.test');
    Livewire::actingAs($staff)->test(Index::class)->set('plans', ['pro'])
        ->assertSee('a.test')->assertSee('Cũ')->assertDontSee('Shop chạy')
        ->assertSee(__('admin.psites.chip_plan', ['plan' => 'Chuyên nghiệp']))
        ->call('removePlan', 'pro')->assertSet('plans', [])->assertSee('Shop chạy');
    Livewire::actingAs($staff)->test(Index::class)->set('types', ['shop'])->set('tab', 'archived')
        ->assertSee(__('admin.psites.nomatch_title'))
        ->call('clearFilters')->assertSet('types', [])->assertSet('tab', 'all')->assertSee('Shop chạy');
    // a group the screen does not know is the whole list
    Livewire::actingAs($staff)->test(Index::class)->set('tab', 'drop table')->assertSet('tab', 'all');
});

it('finds a website by its name, its customer, its code or part of its address', function (): void {
    $admin = DB::connection('pgsql_admin');
    $other = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Phòng khám Minh Tâm', 'status' => 'active', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $mt = wsSite('Cơ sở Đà Nẵng', $other, host: 'minhtam-dn.example.vn');
    $code = (string) $admin->table('sites')->where('ulid', $mt)->value('code');
    $directory = app(SiteDirectory::class);
    $names = fn (string $q): array => $directory->page($q, '', [], [], 20, '', '')['rows']->pluck('name')->all();

    expect($names('da nang'))->toBe(['Cơ sở Đà Nẵng'])
        ->and($names('MINH TAM'))->toBe(['Cơ sở Đà Nẵng'])
        ->and($names($code))->toBe(['Cơ sở Đà Nẵng'])
        ->and($names('example.vn'))->toBe(['Cơ sở Đà Nẵng'])
        // a word with no dot is not looked for in the addresses
        ->and($names('example'))->toBe([])
        ->and($directory->page('minh', '', [], [], 20, '', '')['groups']['all'])->toBe(1);
});

it('says what needs doing about a customer domain name on its row', function (): void {
    $admin = DB::connection('pgsql_admin');
    $add = function (string $site, array $domain) use ($admin): void {
        $admin->table('domains')->insert($domain + ['site_id' => wsSiteId($site), 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
    };
    $wait = wsSite('Chờ trỏ');
    $add($wait, ['hostname' => 'cho.vn']);
    $broken = wsSite('Hỏng');
    $add($broken, ['hostname' => 'hong.vn', 'verified_at' => now()->subDays(20), 'failing_since' => now()->subDays(3)->subHour()]);
    $stopped = wsSite('Ngừng');
    $add($stopped, ['hostname' => 'ngung.vn', 'failing_since' => now()->subDays(40)]);
    $ip = wsSite('Dãy số');
    $add($ip, ['hostname' => 'ip.vn', 'verified_at' => now(), 'pointing_method' => 'a_record']);

    Livewire::actingAs(wsStaff('super_admin'))->test(Index::class)
        ->assertSee(__('admin.psites.domain_wait'))
        ->assertSee(__('admin.psites.domain_broken', ['days' => 3, 'left' => 27]))
        ->assertSee(__('admin.psites.domain_stopped'))
        ->assertSee(__('admin.psites.domain_ip'));
});

/**
 * Websites in every domain state, with names in a less urgent state beside the most urgent one so the
 * filter must follow the badge's order (stopped, broken, wait, ip); name => ulid.
 *
 * @return array<string, string>
 */
function wsDomainSites(): array
{
    $admin = DB::connection('pgsql_admin');
    $add = function (string $site, string $host, array $domain = []) use ($admin): void {
        $admin->table('domains')->insert($domain + ['site_id' => wsSiteId($site), 'hostname' => $host, 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
    };
    $sites = [];
    $sites['Web Ngừng'] = wsSite('Web Ngừng');
    $add($sites['Web Ngừng'], 'ngung.vn', ['failing_since' => now()->subDays(40)]);
    $add($sites['Web Ngừng'], 'ngung-cho.vn'); // waiting too: the badge says stopped
    $sites['Web Hỏng'] = wsSite('Web Hỏng');
    $add($sites['Web Hỏng'], 'hong.vn', ['verified_at' => now()->subDays(20), 'failing_since' => now()->subDays(3)]);
    $add($sites['Web Hỏng'], 'hong-ip.vn', ['verified_at' => now(), 'pointing_method' => 'a_record']);
    $sites['Web Chờ'] = wsSite('Web Chờ');
    $add($sites['Web Chờ'], 'cho.vn');
    $add($sites['Web Chờ'], 'cho-ip.vn', ['verified_at' => now(), 'pointing_method' => 'a_record']);
    $sites['Web Dãy số'] = wsSite('Web Dãy số');
    $add($sites['Web Dãy số'], 'dayso.vn', ['verified_at' => now(), 'pointing_method' => 'a_record']);
    $sites['Web Ổn'] = wsSite('Web Ổn');
    $add($sites['Web Ổn'], 'on.vn', ['verified_at' => now(), 'pointing_method' => 'alias']);
    // a spelling that only redirects is no name of its own: the website still has only its platform address
    $sites['Web Chuyển'] = wsSite('Web Chuyển');
    $add($sites['Web Chuyển'], 'www.chuyen.vn', ['verified_at' => now(), 'is_redirect' => true, 'failing_since' => now()->subDays(40)]);

    return $sites;
}

it('filters by the state of the customer domain names, by the rule the row badge reads', function (): void {
    wsDomainSites();
    $directory = app(SiteDirectory::class);
    $names = fn (array $domains): array => $directory->page('', '', [], [], 50, '', '', $domains)['rows']->pluck('name')->sort()->values()->all();

    expect($names(['stopped']))->toBe(['Web Ngừng'])
        ->and($names(['broken']))->toBe(['Web Hỏng'])
        ->and($names(['wait']))->toBe(['Web Chờ'])
        ->and($names(['ip']))->toBe(['Web Dãy số'])
        ->and($names(['sub']))->toBe(['A', 'B', 'Web Chuyển'])
        ->and($names(['wait', 'ip']))->toBe(['Web Chờ', 'Web Dãy số'])
        ->and($names([]))->toHaveCount(8)
        // a key the filter does not know matches nothing it could add
        ->and($names(['nope']))->toHaveCount(8);

    // every website lands in the option its badge names (or «Chỉ địa chỉ tạm» when it has no name of its own)
    ['rows' => $all, 'domains' => $counts] = $directory->page('', '', [], [], 50, '', '');
    foreach (SiteDirectory::DOMAIN_STATES as $state) {
        $expected = $all->filter(function (Site $site) use ($state): bool {
            $own = $site->domains->contains(fn ($d): bool => $d->kind === 'custom' && ! $d->is_redirect);

            return $state === 'sub' ? ! $own : (SiteDirectory::domainState($site)['state'] ?? null) === $state;
        })->pluck('name')->sort()->values()->all();
        expect($names([$state]))->toBe($expected)
            // and is counted there, beside that option
            ->and($counts[$state])->toBe(count($expected));
    }
    expect(array_keys($counts))->toBe(SiteDirectory::DOMAIN_STATES);

    // the status groups count within the filter
    expect($directory->page('', '', [], [], 50, '', '', ['sub'])['groups']['all'])->toBe(3);
});

it('combines the domain filter with the type and plan filters, and counts those within it', function (): void {
    $sites = wsDomainSites();
    $pro = wsPlan('pro', 'Chuyên nghiệp');
    $shop = wsType('shop', 'Bán hàng');
    $admin = DB::connection('pgsql_admin');
    $other = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Khách hai', 'plan_id' => $pro, 'status' => 'active', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->whereIn('id', [wsSiteId($sites['Web Chờ']), wsSiteId($sites['Web Ngừng'])])->update(['tenant_id' => $other]);
    $admin->table('sites')->whereIn('id', [wsSiteId($sites['Web Chờ']), wsSiteId($sites['Web Dãy số'])])->update(['site_type_id' => $shop]);
    $directory = app(SiteDirectory::class);
    $names = fn (array $types, array $plans, array $domains): array => $directory->page('', '', $types, $plans, 50, '', '', $domains)['rows']->pluck('name')->sort()->values()->all();

    expect($names([$shop], [], ['wait', 'ip', 'stopped']))->toBe(['Web Chờ', 'Web Dãy số'])
        ->and($names([], [$pro], ['wait', 'ip', 'stopped']))->toBe(['Web Chờ', 'Web Ngừng'])
        ->and($names([$shop], [$pro], ['wait', 'ip', 'stopped']))->toBe(['Web Chờ'])
        ->and($names([$shop], [$pro], ['sub']))->toBe([]);

    $page = $directory->page('', '', [], [], 50, '', '', ['wait', 'ip']);
    expect($page['types'])->toEqual([$shop => 2])
        ->and($page['plans'])->toEqual([$pro => 1])
        ->and($page['groups']['all'])->toBe(2)
        // each domain option counts within the other filters, never within its own
        ->and($page['domains'])->toBe(['ip' => 1, 'wait' => 1, 'broken' => 1, 'stopped' => 1, 'sub' => 3]);
    // and a type or a plan counts within the domain states chosen
    $waiting = $directory->page('', '', [], [], 50, '', '', ['wait']);
    expect($waiting['types'])->toEqual([$shop => 1])->and($waiting['plans'])->toEqual([$pro => 1]);
    expect($directory->page('', '', [], [], 50, '', '', ['ip'])['plans'])->toEqual([]);
    $counts = fn (string $search, string $status, array $types, array $plans): array => $directory->page($search, $status, $types, $plans, 50, '', '', ['wait'])['domains'];
    expect($counts('', '', [$shop], []))->toBe(['ip' => 1, 'wait' => 1, 'broken' => 0, 'stopped' => 0, 'sub' => 0])
        ->and($counts('', '', [], [$pro]))->toBe(['ip' => 0, 'wait' => 1, 'broken' => 0, 'stopped' => 1, 'sub' => 0])
        ->and($counts('ngung.vn', '', [], []))->toBe(['ip' => 0, 'wait' => 0, 'broken' => 0, 'stopped' => 1, 'sub' => 0])
        // whatever the status group shown
        ->and($counts('', 'archived', [], [])['sub'])->toBe(3);

    // the screen gives each option its number, so one no website falls in is not offered
    Livewire::actingAs(wsStaff('super_admin'))->test(Index::class)->assertViewHas('domainCounts', $counts('', '', [], []))
        ->assertSeeHtml('value="broken"')
        ->set('types', ['shop'])->assertSeeHtml('value="ip"')->assertDontSeeHtml('value="broken"')->assertDontSeeHtml('value="sub"');
    Livewire::actingAs(wsStaff('super_admin'))->test(Index::class)->set('types', ['shop'])->set('domains', ['wait'])
        ->assertSee('Web Chờ')->assertDontSee('Web Dãy số')
        ->assertSee(__('admin.psites.chip_domain', ['domain' => __('admin.psites.domain_wait')]))
        ->call('removeDomain', 'wait')->assertSet('domains', [])->assertSee('Web Dãy số')
        ->set('domains', ['ip'])->call('clearFilters')->assertSet('domains', [])->assertSet('types', []);
});

it('keeps the domain filter in the address, drops keys it does not know, and pages within it', function (): void {
    wsDomainSites();
    $admin = DB::connection('pgsql_admin');
    for ($i = 0; $i < 12; $i++) {
        $site = wsSite(sprintf('Web Chờ %02d', $i));
        $admin->table('domains')->insert(['site_id' => wsSiteId($site), 'hostname' => "cho{$i}.vn", 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
    }
    $staff = wsStaff('super_admin');

    // the address the screen writes is the one it reads back
    $html = $this->actingAs($staff)->get(wsHost().'/sites?domain[]=wait&domain[]=drop')->assertOk()->getContent();
    expect($html)->toContain('Web Chờ 11')->not->toContain('Web Dãy số')->not->toContain('Web Ngừng');
    Livewire::withQueryParams(['domain' => ['stopped', 'drop table']])->actingAs($staff)->test(Index::class)
        ->assertSet('domains', ['stopped'])->assertSee('Web Ngừng')->assertDontSee('Web Chờ');

    // pages by the last row seen within the filter: 13 waiting websites, no gap, no repeat, no other state
    $directory = app(SiteDirectory::class);
    $seen = [];
    $after = '';
    $pages = 0;
    do {
        $page = $directory->page('', '', [], [], 5, $after, '', ['wait']);
        array_push($seen, ...$page['rows']->pluck('name')->all());
        $after = $page['older'] ?? '';
        $pages++;
    } while ($after !== '' && $pages < 10);
    $expected = $admin->table('sites')->where('name', 'like', 'Web Chờ%')->orderByDesc('id')->pluck('name')->all();
    expect($seen)->toBe($expected)->and($seen)->toHaveCount(13)->and($pages)->toBe(3);

    // through the screen: a changed domain filter starts again from the first page
    $last = (string) $admin->table('sites')->where('name', 'like', 'Web Chờ%')->orderByDesc('id')->skip(9)->value('ulid');
    Livewire::actingAs($staff)->test(Index::class)->set('per', 10)->set('domains', ['wait'])
        ->call('older', $last)->assertSet('after', $last)->assertSee('Web Chờ 01')->assertDontSee('Web Chờ 11')
        ->set('domains', ['wait', 'ip'])->assertSet('after', '')->assertSee('Web Chờ 11');
});

it('reads the list and a website in a fixed number of queries, however many there are', function (): void {
    $staff = wsStaff('support');
    $admin = DB::connection('pgsql_admin');
    $plan = wsPlan('pro', 'Chuyên nghiệp');
    $type = wsType('shop', 'Bán hàng');
    // every relation is loaded once already (an eager load with no key to look up runs no query)
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    $admin->table('sites')->whereIn('id', [1, 2])->update(['site_type_id' => $type]);
    $ulid = (string) $admin->table('sites')->where('id', 1)->value('ulid');
    $listQueries = function () use ($staff): int {
        $this->actingAs($staff)->get(wsHost().'/sites')->assertOk(); // warm up: grants, settings

        return countQueries(fn () => $this->actingAs($staff)->get(wsHost().'/sites')->assertOk());
    };
    // the domain filter is part of the list's own statements: no query of its own
    $filteredQueries = function () use ($staff): int {
        $this->actingAs($staff)->get(wsHost().'/sites?domain[]=wait&domain[]=sub')->assertOk();

        return countQueries(fn () => $this->actingAs($staff)->get(wsHost().'/sites?domain[]=wait&domain[]=sub')->assertOk());
    };
    $detailQueries = function () use ($staff, $ulid): int {
        $this->actingAs($staff)->get(wsHost().'/sites/'.$ulid)->assertOk();

        return countQueries(fn () => $this->actingAs($staff)->get(wsHost().'/sites/'.$ulid)->assertOk());
    };
    // the «Quy trình duyệt» tab, as support sees it (the lock card, with the website's switched-on count)
    $workflowQueries = function () use ($staff, $ulid): int {
        $this->actingAs($staff)->get(wsHost().'/sites/'.$ulid.'?tab=quy-trinh')->assertOk();

        return countQueries(fn () => $this->actingAs($staff)->get(wsHost().'/sites/'.$ulid.'?tab=quy-trinh')->assertOk());
    };

    $fewList = $listQueries();
    $fewFiltered = $filteredQueries();
    $fewDetail = $detailQueries();
    $fewWorkflow = $workflowQueries();
    for ($t = 0; $t < 5; $t++) {
        $tenant = (int) $admin->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Khách '.$t, 'plan_id' => $plan, 'status' => 'active', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        for ($i = 0; $i < 4; $i++) {
            $site = wsSite("Web {$t}-{$i}", $tenant, ['site_type_id' => $type]);
            $admin->table('domains')->insert(['site_id' => wsSiteId($site), 'hostname' => "w{$t}{$i}.vn", 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
    $admin->table('domains')->insert(['site_id' => 1, 'hostname' => 'them.vn', 'kind' => 'custom', 'is_primary' => false, 'created_at' => now(), 'updated_at' => now()]);

    expect($listQueries())->toBe($fewList)
        ->and($fewFiltered)->toBe($fewList)
        ->and($filteredQueries())->toBe($fewList)
        ->and($detailQueries())->toBe($fewDetail)
        ->and($workflowQueries())->toBe($fewWorkflow)
        ->and($fewList)->toBeLessThanOrEqual(30)
        ->and($fewDetail)->toBeLessThanOrEqual(30)
        ->and($fewWorkflow)->toBeLessThanOrEqual(15); // 14 measured
});

it('shows a website page with its facts, its customer and plan, and its domain names in a tab', function (): void {
    $plan = wsPlan('pro', 'Chuyên nghiệp');
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->where('id', 1)->update(['name' => 'Công ty An Vinh', 'plan_id' => $plan]);
    $admin->table('sites')->where('id', 1)->update(['name' => 'An Vinh', 'status' => 'suspended']);
    $site = $admin->table('sites')->where('id', 1)->first(['ulid', 'code']);
    $tenantUlid = (string) $admin->table('tenants')->where('id', 1)->value('ulid');
    $staff = wsStaff('support');

    $this->actingAs($staff)->get(wsHost().'/sites/'.$site->ulid)->assertOk()
        ->assertSee('An Vinh')->assertSee('a.test')->assertSee($site->code)
        ->assertSee(__('admin.psites.suspended_alert'))
        ->assertSee(__('admin.psites.tab_tong_quan'))->assertSee(__('admin.psites.tab_ten_mien'))
        ->assertSee('Công ty An Vinh')->assertSee('Chuyên nghiệp')
        ->assertSee(route('platform.tenants.show', $tenantUlid), false)
        ->assertSee(__('admin.psites.role_strip_view_imp', ['role' => __('admin.customers_role_support')]));

    $this->actingAs($staff)->get(wsHost().'/sites/'.$site->ulid.'?tab=ten-mien')->assertOk()
        ->assertSee(__('admin.domains_card_title'))
        ->assertSee(__('admin.domains_readonly_platform'))
        // the website page has the title; the embedded domain screen draws none of its own
        ->assertDontSee(__('admin.domains_desc'));

    Livewire::actingAs($staff)->test(Detail::class, ['ulid' => $site->ulid])
        ->set('tab', 'ten-mien')->assertSee(__('admin.domains_card_title'))
        ->set('tab', 'nhat-ky')->assertSet('tab', 'tong-quan');
});

it('answers an unknown website address with the not-found card', function (): void {
    $this->actingAs(wsStaff('super_admin'))->get(wsHost().'/sites/'.Str::ulid())
        ->assertNotFound()
        ->assertSee(__('admin.psites.notfound_title'))
        ->assertSee(__('admin.psites.notfound_cta'));
});

it('keeps the shown columns and the page size per member and gives them back on a fresh page', function (): void {
    $a = wsStaff('super_admin');
    $b = wsStaff('super_admin');

    Livewire::actingAs($a)->test(Index::class)
        ->assertSet('cols', Index::DEFAULT_COLS)->assertSet('per', 20)
        ->set('cols', ['kh', 'type'])->set('per', 50);

    Livewire::actingAs($a->fresh())->test(Index::class)->assertSet('cols', ['kh', 'type'])->assertSet('per', 50);
    Livewire::actingAs($b->fresh())->test(Index::class)->assertSet('cols', Index::DEFAULT_COLS)->assertSet('per', 20);
});

it('continues after a page whose last row was moved to the trash meanwhile', function (): void {
    for ($i = 0; $i < 12; $i++) {
        wsSite(sprintf('Trang %02d', $i));
    }
    $directory = app(SiteDirectory::class);
    $first = $directory->page('', '', [], [], 10, '', '');
    $anchor = (string) $first['older'];
    DB::connection('pgsql_admin')->table('sites')->where('ulid', $anchor)->update(['deleted_at' => now()]);

    $next = $directory->page('', '', [], [], 10, $anchor, '');

    expect($next['rows'])->toHaveCount(4)
        ->and(array_intersect($next['rows']->pluck('name')->all(), $first['rows']->pluck('name')->all()))->toBe([]);
});

it('refreshes the website page header after a change in its embedded domain tab', function (): void {
    $ulid = wsSite('Trang tên miền', host: 'cu.test');
    $id = wsSiteId($ulid);
    $staff = wsStaff('super_admin');

    $detail = Livewire::actingAs($staff)->test(Detail::class, ['ulid' => $ulid])->assertSee('cu.test');

    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('site_id', $id)->update(['is_primary' => false]);
    $admin->table('domains')->insert([
        'site_id' => $id, 'hostname' => 'moi.test', 'kind' => 'custom', 'is_primary' => true,
        'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $detail->dispatch('site-domains-changed')->assertSee('moi.test');
});

it('tells the website page when the embedded domain tab changed something, and only then', function (): void {
    $ulid = wsSite('Trang tên miền', host: 'cu.test');
    $id = wsSiteId($ulid);
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->insert([
        ['site_id' => $id, 'hostname' => 'moi.test', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ['site_id' => $id, 'hostname' => 'www.moi.test', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => true, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $staff = wsStaff('super_admin');

    Livewire::actingAs($staff)->test(Domains::class, ['ulid' => $ulid, 'embedded' => true])
        ->call('askPrimary', 'moi.test')->assertNotDispatched('site-domains-changed')
        ->call('confirmOk')->assertDispatched('site-domains-changed');

    expect((bool) $admin->table('domains')->where('hostname', 'moi.test')->value('is_primary'))->toBeTrue();

    // how `@` is pointed is shown on the website page too
    Livewire::actingAs($staff)->test(Domains::class, ['ulid' => $ulid, 'embedded' => true])
        ->call('pickApex', 'moi.test', 'move')->assertDispatched('site-domains-changed');
    expect($admin->table('domains')->where('hostname', 'moi.test')->value('pointing_method'))->toBe('alias');
});

it('does not tell the website page about a refused change, nor outside the website page', function (): void {
    $ulid = wsSite('Trang tên miền', host: 'cu.test');
    $id = wsSiteId($ulid);
    DB::connection('pgsql_admin')->table('domains')->insert([
        ['site_id' => $id, 'hostname' => 'moi.test', 'kind' => 'custom', 'is_primary' => false, 'is_redirect' => false, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()],
    ]);
    $staff = wsStaff('super_admin');

    // the hourly help requests are used up: the request is refused, nothing changed
    for ($i = 0; $i < Cast::int(config('support.help_requests_per_hour'), 3); $i++) {
        RateLimiter::hit('domain-help:'.$id, 3600);
    }
    Livewire::actingAs($staff)->test(Domains::class, ['ulid' => $ulid, 'embedded' => true])
        ->call('requestHelp', 'moi.test')->assertNotDispatched('site-domains-changed')
        ->assertSet('toast', __('admin.domains_toast_help_wait'));

    // the same page opened on its own (not inside the website page) never announces
    Livewire::actingAs($staff)->test(Domains::class, ['ulid' => $ulid])
        ->call('askPrimary', 'moi.test')->call('confirmOk')->assertNotDispatched('site-domains-changed');
    expect((bool) DB::connection('pgsql_admin')->table('domains')->where('hostname', 'moi.test')->value('is_primary'))->toBeTrue();
});
