<?php

declare(strict_types=1);

use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Admin\Support\Sites\MemberWebsites;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/*
 | The website switcher of the admin frame: the button on every page and the rows its panel asks for. Site A (1) and
 | site B (2) of the seed belong to one customer; further ones are added per test.
 */
beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Mail::fake();
});

/** $user with the system role $role on website $site. */
function switcherMember(int $site, string $role = 'editor', ?User $user = null): User
{
    $user ??= User::factory()->create();
    app(Tenancy::class)->enter($site, function () use ($user, $role): void {
        grantRole($user, $role, ['entries.view']);
        Role::query()->where('name', $role)->update(['is_system' => true, 'level' => PermissionRegistry::tenantRoleTemplates('corporate')[$role]['level']]);
    });
    app(TeamContext::class)->forget();

    return $user->fresh();
}

/** One more website of the same customer, at $host; its id. */
function switcherSite(string $name, string $host, string $status = 'active'): int
{
    $admin = DB::connection('pgsql_admin');
    $id = (int) $admin->table('sites')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => $name, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('domains')->insert(['site_id' => $id, 'hostname' => $host, 'kind' => 'subdomain', 'is_primary' => true, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('site_locales')->insert(['site_id' => $id, 'locale' => 'vi', 'is_default' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** @return list<array<string, mixed>> */
function switcherRows(mixed $test, User $user, string $host = 'a.test'): array
{
    app('auth')->forgetGuards();

    return $test->actingAs($user)->getJson("http://{$host}/admin/websites/mine")->assertOk()->json('sites');
}

function switcherPage(mixed $test, User $user, string $host = 'a.test'): string
{
    app('auth')->forgetGuards();

    return (string) $test->actingAs($user)->get("http://{$host}/admin")->assertOk()->getContent();
}

it('lists exactly the two websites of one person, the current one first and marked, each at its own admin', function (): void {
    $user = switcherMember(2, 'admin', switcherMember(1));

    $page = switcherPage($this, $user);
    expect($page)->toContain('data-bs-lazy="bsSiteSwitcher"', 'data-bs-lazy="bsSiteButton"', 'Đang quản trị A — đổi website');

    $answer = $this->actingAs($user)->getJson('http://a.test/admin/websites/mine')->assertOk();
    expect($answer->headers->get('Cache-Control'))->toContain('no-store');
    $rows = $answer->json('sites');
    expect(array_map(fn (array $row): array => [$row['name'], $row['domain'], $row['role'], $row['url'], $row['current']], $rows))->toBe([
        ['A', 'a.test', __('rbac.role.editor', [], 'vi'), 'http://a.test/admin', true],
        ['B', 'b.test', __('rbac.role.admin', [], 'vi'), 'https://b.test/admin', false],
    ])->and(array_keys($rows[0]))->toBe(['name', 'domain', 'role', 'mark', 'tone', 'current', 'url']);
});

it('draws no switcher for a person of one website, and names nobody else\'s', function (): void {
    $user = switcherMember(1);
    $other = switcherSite('Website của người khác', 'nguoi-khac.test');
    switcherMember($other);

    $page = switcherPage($this, $user);
    expect($page)->not->toContain('bsSiteSwitcher')->not->toContain('bsSiteButton')->not->toContain('nguoi-khac');
});

it('never lists another person\'s website of the same customer', function (): void {
    $user = switcherMember(2, 'editor', switcherMember(1));
    $other = switcherSite('Website của người khác', 'nguoi-khac.test');
    switcherMember($other, 'owner');

    expect(array_column(switcherRows($this, $user), 'domain'))->toBe(['a.test', 'b.test']);
    expect(switcherPage($this, $user))->not->toContain('nguoi-khac')->not->toContain('Website của người khác');
});

it('leaves a website out as soon as the role there is gone', function (): void {
    $user = switcherMember(2, 'editor', switcherMember(1));
    expect(switcherRows($this, $user))->toHaveCount(2);

    DB::connection('pgsql_admin')->table('model_has_roles')->where(['site_id' => 2, 'model_id' => $user->id])->delete();

    expect(array_column(switcherRows($this, $user), 'domain'))->toBe(['a.test'])
        ->and(switcherPage($this, $user))->not->toContain('bsSiteSwitcher');
});

it('lists only a website whose admin opens for the person', function (): void {
    $user = switcherMember(1);
    foreach (['active', 'provisioning', 'suspended', 'archived', 'paused'] as $status) {
        switcherMember(switcherSite('Ban '.$status, $status.'.test', $status), 'editor', $user);
    }
    switcherMember(switcherSite('Ban nghỉ', 'nghi.test', 'paused'), 'owner', $user);
    $gone = switcherSite('Ban xóa', 'xoa.test');
    switcherMember($gone, 'editor', $user);
    DB::connection('pgsql_admin')->table('sites')->where('id', $gone)->update(['deleted_at' => now()]);

    expect(collect(switcherRows($this, $user))->pluck('domain')->sort()->values()->all())->toBe(['a.test', 'active.test', 'nghi.test']);
});

it('leads to the primary domain while it is in service, to the platform\'s own address while it is not, and leaves out a website with neither', function (): void {
    $user = switcherMember(2, 'editor', switcherMember(1));
    $domains = DB::connection('pgsql_admin')->table('domains');
    (clone $domains)->where('site_id', 2)->update(['is_primary' => false]);
    (clone $domains)->insert(['site_id' => 2, 'hostname' => 'rieng.example', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now(), 'ssl_status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    expect(array_column(switcherRows($this, $user), 'url')[1])->toBe('https://rieng.example/admin');

    (clone $domains)->where('hostname', 'rieng.example')->update(['failing_since' => now()]);
    expect(array_column(switcherRows($this, $user), 'url')[1])->toBe('https://b.test/admin');

    (clone $domains)->where('hostname', 'b.test')->update(['verified_at' => null]);
    expect(switcherRows($this, $user))->toHaveCount(1)
        ->and(switcherPage($this, $user))->not->toContain('bsSiteSwitcher');
});

it('shows a domain with marks as people write it, and leads to it as browsers ask for it', function (): void {
    $user = switcherMember(2, 'editor', switcherMember(1));
    DB::connection('pgsql_admin')->table('domains')->where('site_id', 2)->update(['hostname' => 'xn--cng-ty-ixa.vn']);

    $row = switcherRows($this, $user)[1];
    expect($row['domain'])->toBe('công-ty.vn')
        ->and($row['url'])->toBe('https://xn--cng-ty-ixa.vn/admin');
});

it('leaves out a website whose only role is in the trash', function (): void {
    $user = switcherMember(2, 'editor', switcherMember(1));
    DB::connection('pgsql_admin')->table('roles')->where('site_id', 2)->where('name', 'editor')->update(['deleted_at' => now()]);

    expect(array_column(switcherRows($this, $user), 'domain'))->toBe(['a.test'])
        ->and(switcherPage($this, $user))->not->toContain('bsSiteSwitcher');
});

it('leaves out a website where the person holds only another website\'s role, as its admin page does', function (): void {
    $user = switcherMember(1);
    $admin = DB::connection('pgsql_admin');
    $admin->table('model_has_roles')->insert(['site_id' => 2] + (array) $admin->table('model_has_roles')->where(['site_id' => 1, 'model_id' => $user->id])->first(['role_id', 'model_type', 'model_id']));

    expect(array_column(switcherRows($this, $user), 'domain'))->toBe(['a.test'])
        ->and(switcherPage($this, $user))->not->toContain('bsSiteSwitcher');
    app('auth')->forgetGuards();
    $this->actingAs($user)->get('http://b.test/admin')->assertForbidden();
});

it('names the highest of two roles on a website', function (): void {
    $user = switcherMember(2, 'editor', switcherMember(1));
    switcherMember(2, 'admin', $user);

    $rows = switcherRows($this, $user);
    expect($rows)->toHaveCount(2)->and($rows[1]['role'])->toBe(__('rbac.role.admin', [], 'vi'));
});

it('lists a hundred websites at the most, the current one always first', function (): void {
    $user = switcherMember(1);
    $admin = DB::connection('pgsql_admin');
    $held = (array) $admin->table('model_has_roles')->where(['site_id' => 1, 'model_id' => $user->id])->first(['model_type', 'model_id']);
    $at = ['created_at' => now(), 'updated_at' => now()];
    $admin->table('sites')->insert(array_map(fn (int $n): array => ['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'name' => '0 '.$n, 'status' => 'active'] + $at, range(1, 105)));
    $made = $admin->table('sites')->where('name', 'like', '0 %')->pluck('id')->all();
    $admin->table('domains')->insert(array_map(fn (int $id): array => ['site_id' => $id, 'hostname' => "nhieu-{$id}.test", 'kind' => 'subdomain', 'is_primary' => true, 'verified_at' => now()] + $at, $made));
    $admin->table('roles')->insert(array_map(fn (int $id): array => ['site_id' => $id, 'name' => 'editor', 'guard_name' => PermissionRegistry::GUARD, 'is_system' => true] + $at, $made));
    $roles = $admin->table('roles')->whereIn('site_id', $made)->get(['id', 'site_id'])->all();
    $admin->table('model_has_roles')->insert(array_map(fn (stdClass $role): array => ['site_id' => $role->site_id, 'role_id' => $role->id] + $held, $roles));

    $rows = switcherRows($this, $user);
    expect($rows)->toHaveCount(MemberWebsites::MAX)
        ->and($rows[0]['domain'])->toBe('a.test')
        ->and(array_filter(array_column($rows, 'current')))->toHaveCount(1);
});

it('offers a further website only to who may order one', function (): void {
    $user = switcherMember(2, 'owner', switcherMember(1, 'owner'));
    $create = fn (User $user): mixed => $this->actingAs($user)->getJson('http://a.test/admin/websites/mine')->assertOk()->json('create');
    Cache::flush();
    expect($create($user))->toBeNull();

    // the account owner, who may see what the website pays, while ordering is on and the plan leaves room
    $admin = DB::connection('pgsql_admin');
    $switch = ['group_name' => 'billing', 'key' => CheckoutSwitch::KEY];
    $plan = Plan::query()->create(['key' => 'switcher-'.strtolower((string) Str::ulid()), 'name' => 'Gói đang dùng', 'is_active' => true, 'is_free' => false, 'sort_order' => 1]);
    try {
        $admin->table('plan_features')->insert(['plan_id' => $plan->id, 'feature_key' => 'sites.max', 'value' => json_encode(5)]);
        $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => $user->id, 'plan_id' => $plan->id]);
        DB::table('platform_settings')->updateOrInsert($switch, ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
        app(Tenancy::class)->enter(1, fn () => grantRole($user, 'owner', ['entries.view', 'billing.manage']));
        app(TeamContext::class)->forget();

        expect($create($user->fresh()))->toBe('http://a.test/admin/websites/new')
            ->and($create(switcherMember(2, 'editor', switcherMember(1))))->toBeNull();

        // nor to a member whose pages wait for the authenticator app the website asks for: that page would be refused
        app(Tenancy::class)->enter(1, fn () => app(SettingsRepository::class)->put('admin_access', 'require_authenticator', ['enabled' => true]));
        expect($create($user->fresh()))->toBeNull();
        $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        expect($create($user->fresh()))->toBe('http://a.test/admin/websites/new');
    } finally {
        DB::table('platform_settings')->where($switch)->delete();
        $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => null, 'plan_id' => null]);
        $admin->table('plans')->where('id', $plan->id)->delete();
        Cache::flush();
    }
});

it('answers nobody but a member of the website', function (): void {
    $this->get('http://a.test/admin/websites/mine')->assertRedirect('http://a.test/admin/login');

    $this->actingAs(switcherMember(2))->getJson('http://a.test/admin/websites/mine')->assertForbidden();
});

it('has no place on the platform console', function (): void {
    $staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();
    switcherMember(2, 'editor', switcherMember(1, 'editor', $staff));
    $console = 'http://'.config('tenancy.platform_host');

    $this->actingAs($staff->fresh())->get($console.'/account')->assertOk()->assertDontSee('bsSiteSwitcher')->assertDontSee('bsSiteButton');
    $this->getJson($console.'/websites/mine')->assertNotFound();
});

it('is not there in a support session', function (): void {
    $member = switcherMember(2, 'owner', switcherMember(1, 'owner'));
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $agent = 'Mozilla/5.0 (support desk)';
    $token = app(SupportSignIn::class)->issue($staff, Site::query()->findOrFail(1), $member, 'Khách nhờ xem giúp', 30, $agent);

    $this->withHeader('User-Agent', $agent)->get('http://a.test/admin/support/enter?token='.$token)->assertRedirect();
    $this->get('http://a.test/admin')->assertOk()->assertSee('data-support-bar', false)->assertDontSee('bsSiteSwitcher')->assertDontSee('bsSiteButton');
    $this->getJson('http://a.test/admin/websites/mine')->assertForbidden();
});

it('adds no statement to a page, and the list the same few whatever the number of websites', function (): void {
    $one = switcherMember(1);
    $two = switcherMember(2, 'editor', switcherMember(1));
    $about = fn (): int => count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], '"sites" as "s"') && str_contains($query['query'], '"model_has_roles" as "m"')));
    foreach ([$one, $two] as $user) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        switcherPage($this, $user);
        // read with the passkey the account menu asks about, so the switcher adds no statement of its own
        $passkeys = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], '"user_passkeys"'));
        expect($about())->toBe(1)->and($passkeys)->toHaveCount(1)
            ->and(array_values($passkeys)[0]['query'])->toContain('"model_has_roles" as "m"');
    }

    $count = function () use ($two): int {
        switcherRows($this, $two);
        DB::flushQueryLog();
        switcherRows($this, $two);

        return count(DB::getQueryLog());
    };
    $few = $count();
    foreach (range(1, 6) as $n) {
        switcherMember(switcherSite('Thêm '.$n, 'them-'.$n.'.test'), 'editor', $two);
    }
    expect($count())->toBe($few)->and(switcherRows($this, $two))->toHaveCount(8);
});

it('has its words in the four languages', function (): void {
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        $words = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);
        foreach (['title', 'tip', 'find', 'placeholder', 'none', 'loaded', 'refused'] as $key) {
            expect($words['admin.site_switch.'.$key] ?? '')->not->toBe('');
        }
        expect($words['admin.site_switch.tip'])->toContain(':name');
    }
});

it('draws the frame without the switcher where no website is resolved', function (): void {
    $this->actingAs(switcherMember(2, 'admin', switcherMember(1)));
    app(CurrentSite::class)->clear();
    $view = view('admin::layouts.app');
    app('view')->callComposer($view);

    expect($view->getData())->toHaveKey('siteSwitch', null)->toHaveKey('hasPasskey', null);
});
