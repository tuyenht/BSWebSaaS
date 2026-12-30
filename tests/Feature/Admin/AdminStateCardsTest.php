<?php

use App\Modules\Admin\Livewire\Entries\Index as EntriesIndex;
use App\Modules\Admin\Livewire\Platform\Sites\Index as SitesIndex;
use App\Modules\Admin\Livewire\Platform\Tenants\Index as TenantsIndex;
use App\Modules\Admin\Support\Dashboard\DashboardReader;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\SiteLocale as SiteLocales;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteLocale;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * The shared state cards (boards «Quản lý bài viết», «Khách hàng», «Website nền tảng»): a member whose
 * role may not open a screen gets the screen's own no-permission card, naming their role, instead of a
 * bare 403 — drawn from the same permission decision, reading nothing behind it, and every later
 * request (each action or live change) is still refused. With them: the shared plan lock, the shared
 * option row, and the two «Bắt đầu» steps of board «Tổng quan».
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
});

function scMember(string $role, array $permissions): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, $role, $permissions));
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function scStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** The website's plan allows this many languages, the default one included. */
function scLocales(int $max): void
{
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'locales.max'], ['value' => $max]));
}

/** The keys of the «Bắt đầu» steps a member is offered on website 1, in order. */
function scStepKeys(User $member): array
{
    return app(Tenancy::class)->enter(1, fn (): array => array_column(app(DashboardReader::class)->startSteps($member, []), 'key'));
}

function scPlatform(): string
{
    return 'http://'.config('tenancy.platform_host');
}

/**
 * The statements a callback ran that read one of $tables.
 *
 * @param  list<string>  $tables
 * @return list<string>
 */
function scReads(array $tables, Closure $callback): array
{
    $hits = [];
    DB::listen(function ($query) use (&$hits, $tables): void {
        foreach ($tables as $table) {
            if (preg_match('/\b(from|join|into|update)\s+"?'.preg_quote($table, '/').'"?(\s|$|\))/i', $query->sql) === 1) {
                $hits[] = $query->sql;
            }
        }
    });
    $callback();

    return $hits;
}

it('draws the content list\'s no-permission card for a member without entries.view, naming their role, and reads no entry', function (): void {
    $member = scMember('media-only', ['media.view']);
    app(Tenancy::class)->enter(1, function (): void {
        Entry::query()->create(['type' => 'post', 'status' => 'draft']);
    });

    $html = '';
    $reads = scReads(['entries', 'entry_translations'], function () use ($member, &$html): void {
        $html = (string) $this->actingAs($member)->get('http://a.test/admin/content')->assertOk()->getContent();
    });

    expect($html)
        ->toContain('data-state="noperm"')
        ->toContain(e(__('admin.state.entries_title')))
        ->toContain(e(__('admin.state.entries_text', ['role' => 'media-only'])))
        ->toContain(e(__('admin.state.back')))
        ->not->toContain('data-te-page="noperm"')
        ->and($reads)->toBe([]);

    // the card costs a handful of statements (the member, their role), never the list's
    $queries = app(Tenancy::class)->enter(1, fn (): int => countQueries(
        fn () => Livewire::actingAs($member)->test(EntriesIndex::class)->assertSeeHtml('data-state="noperm"'),
    ));
    expect($queries)->toBeLessThan(15);
});

it('still refuses every later request of the content list to that member', function (string $method, array $args): void {
    $member = scMember('media-only', ['media.view']);

    app(Tenancy::class)->enter(1, function () use ($member, $method, $args): void {
        $ulid = Entry::query()->create(['type' => 'post', 'status' => 'draft'])->ulid;
        $args = array_map(fn (mixed $a): mixed => $a === 'ULID' ? $ulid : $a, $args);

        $screen = Livewire::actingAs($member)->test(EntriesIndex::class)->assertOk()->assertSeeHtml('data-state="noperm"');
        if ($method === 'set') {
            $screen->set(...$args)->assertForbidden();
        } else {
            $screen->call($method, ...$args)->assertForbidden();
        }
        expect(Entry::query()->whereKey(Entry::query()->value('id'))->value('status'))->toBe('draft');
    });
})->with([
    'trash' => ['trash', ['ULID', true]],
    'change status' => ['changeStatus', ['ULID', 'published']],
    'duplicate' => ['duplicate', ['ULID']],
    'bulk publish' => ['bulkPublish', []],
    'search' => ['set', ['search', 'a']],
]);

it('keeps the content list for a member who may see entries', function (): void {
    $member = scMember('editor', ['entries.view']);

    $this->actingAs($member)->get('http://a.test/admin/content')->assertOk()->assertDontSee('data-state="noperm"', false);
});

it('draws the customers card for a platform member whose group may not see customers, and reads no customer', function (): void {
    $staff = scStaff('support');
    app(PlatformAccess::class)->onPlatform(fn () => Role::query()->where('name', 'support')->firstOrFail()->revokePermissionTo('platform.tenants.view'));
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    app(PlatformAccess::class)->forgetMemo();

    $html = '';
    $reads = scReads(['tenants'], function () use ($staff, &$html): void {
        $html = (string) $this->actingAs($staff)->get(scPlatform().'/tenants')->assertOk()->getContent();
    });

    expect($html)
        ->toContain('data-state="noperm"')
        ->toContain(e(__('admin.state.tenants_title')))
        ->toContain(e(__('admin.state.tenants_text', ['role' => __('rbac.role.support')])))
        ->and($reads)->toBe([]);

    $queries = countQueries(fn () => Livewire::actingAs($staff)->test(TenantsIndex::class)->assertSeeHtml('data-state="noperm"'));
    expect($queries)->toBeLessThan(15);

    Livewire::actingAs($staff)->test(TenantsIndex::class)->assertSeeHtml('data-state="noperm"')
        ->set('search', 'a')->assertForbidden();
});

it('draws the websites card for the billing group, which may not see websites, and reads no website list', function (): void {
    $staff = scStaff('billing');

    $html = (string) $this->actingAs($staff)->get(scPlatform().'/sites')->assertOk()->getContent();

    expect($html)
        ->toContain('data-state="noperm"')
        ->toContain(e(__('admin.state.sites_title')))
        ->toContain(e(__('admin.state.sites_text', ['role' => __('rbac.role.billing')])));

    $queries = countQueries(fn () => Livewire::actingAs($staff)->test(SitesIndex::class)->assertSeeHtml('data-state="noperm"'));
    $reads = scReads(['sites'], fn () => Livewire::actingAs($staff)->test(SitesIndex::class));
    expect($reads)->toBe([])->and($queries)->toBeLessThan(15);

    Livewire::actingAs($staff)->test(SitesIndex::class)->set('status', 'active')->assertForbidden();
});

it('puts the shared plan lock at every screen that shows a feature outside the plan', function (string $view, int $times): void {
    $source = (string) file_get_contents(base_path('app/Modules/Admin/resources/views/livewire/'.$view.'.blade.php'));

    expect(substr_count($source, '<x-bs-admin::plan-lock'))->toBe($times);
})->with([
    'languages' => ['language-settings', 1],
    'approval workflows' => ['workflow-settings', 1],
    'permalinks' => ['settings/permalinks', 1],
    'roles' => ['roles/index', 1],
    'members: panel and invitation' => ['users/index', 2],
    'dashboard: trial card, figure cards and storage' => ['dashboard', 3],
    'plans preview' => ['platform/plans/index', 1],
    'a paused trial website' => ['../errors/partials/paused', 1],
]);

it('draws the plan lock\'s bordered button, a picture of it, or none', function (): void {
    config(['support.mailbox' => 'hotro@example.test']);

    $cta = Blade::render('<x-bs-admin::plan-lock :offer="true" />');
    // nobody signed in may open the plans' screen: the support mailbox, and the button says so
    expect($cta)->toContain('data-plan-lock-cta')->toContain('href="mailto:hotro@example.test"')
        ->toContain(e(__('admin.pu.contact')))->not->toContain(e(__('admin.plan_lock.cta')))->toContain('border-border-input');

    $line = Blade::render('<x-bs-admin::plan-lock layout="line" :offer="true">Gói hiện tại chưa có phạm vi làm việc.</x-bs-admin::plan-lock>');
    expect($line)->toContain('data-plan-lock')->toContain('Gói hiện tại chưa có phạm vi làm việc.')->toContain('data-plan-lock-cta');

    // not told: the lock asks for itself, and nobody signed in may take a plan
    foreach (['<x-bs-admin::plan-lock />', '<x-bs-admin::plan-lock :offer="false" />'] as $lock) {
        expect(Blade::render($lock))->toContain('data-plan-lock-ask', e(__('admin.plan_lock.ask')))->not->toContain('data-plan-lock-cta')->not->toContain('href=');
    }

    $off = Blade::render('<x-bs-admin::plan-lock layout="line" :href="false">Chưa bật.</x-bs-admin::plan-lock>');
    expect($off)->toContain('Chưa bật.')->not->toContain('data-plan-lock-cta')->not->toContain('data-plan-lock-ask');

    $mock = Blade::render('<x-bs-admin::plan-lock title="Nhóm quyền tùy chỉnh" tone="accent" icon="ri-arrow-right-up" mock :href="false">Tạo nhóm riêng.</x-bs-admin::plan-lock>');
    expect($mock)->toContain('<b class="text-text-strong">Nhóm quyền tùy chỉnh</b>')->toContain('border-primary-text')
        ->toContain('data-plan-lock-cta')->not->toContain('href=');
});

it('draws a checkbox row and a radio row with the same classes', function (): void {
    $classOf = function (string $html): string {
        expect(preg_match('/<label data-option-row class="([^"]+)"/', $html, $m))->toBe(1);

        return $m[1];
    };
    $box = $classOf(Blade::render('<x-bs-admin::option-row><input type="checkbox" value="a"><span>A</span></x-bs-admin::option-row>'));
    $radio = $classOf(Blade::render('<x-bs-admin::option-row><input type="radio" name="r" value="a"><span>A</span></x-bs-admin::option-row>'));

    expect($box)->toBe($radio)->toContain('border-border-strong')->toContain('has-checked:border-primary-text');
});

it('counts six first steps on a new website, the languages and the menus turning done from what it holds', function (): void {
    $member = scMember('owner-like', ['settings.manage', 'entries.view', 'entries.edit.any', 'menus.manage', 'domains.manage']);
    scLocales(2);
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'menus', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

    app(Tenancy::class)->enter(1, function () use ($member): void {
        $home = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $home->translations()->create(['locale' => 'vi', 'title' => 'Trang chủ', 'slug' => 'trang-chu', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/', 'entry_id' => $home->id]);
        $reader = app(DashboardReader::class);
        $done = fn (): array => collect($reader->startSteps($member, []))->mapWithKeys(fn (array $s): array => [$s['key'] => $s['done']])->all();

        expect($done())->toBe(['general' => false, 'logo' => false, 'langs' => false, 'home' => false, 'menus' => false, 'domain' => false]);

        SiteLocale::query()->create(['locale' => 'en', 'enabled' => true, 'is_public' => false, 'is_default' => false]);
        app(SiteLocales::class)->forget();
        $menu = Menu::query()->create(['name' => 'Chính', 'handle' => 'primary']);
        MenuAssignment::query()->create(['region_key' => 'primary', 'locale' => 'vi', 'menu_id' => $menu->id]);

        expect($done())->toMatchArray(['langs' => true, 'menus' => true, 'general' => false]);
    });

    $this->actingAs($member)->get('http://a.test/admin')->assertOk()
        ->assertSee(__('dash.start_progress', ['done' => 2, 'total' => 6]))
        ->assertDontSee(__('dash.step_langs_sub'));
});

it('shows «0/6» on a new website for whoever runs it', function (): void {
    $member = scMember('owner-like', ['settings.manage', 'entries.view', 'entries.edit.any', 'menus.manage', 'domains.manage']);
    scLocales(2);
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'menus', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function (): void {
        $home = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $home->translations()->create(['locale' => 'vi', 'title' => 'Trang chủ', 'slug' => 'trang-chu', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/', 'entry_id' => $home->id]);
    });

    $this->actingAs($member)->get('http://a.test/admin')->assertOk()
        ->assertSee(__('dash.start_progress', ['done' => 0, 'total' => 6]))
        ->assertSee(__('dash.step_langs'))->assertSee(__('dash.step_menus'))
        ->assertSee('href="'.route('admin.settings.languages').'#add-language"', false)
        ->assertSee('href="'.route('admin.menus.index').'#menu-areas"', false);
});

it('offers no «Chọn ngôn ngữ» on a one-language plan, so the list can finish', function (): void {
    $member = scMember('owner-like', ['settings.manage', 'entries.view', 'entries.edit.any', 'menus.manage', 'domains.manage']);
    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'menus', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app(Tenancy::class)->enter(1, function (): void {
        $home = Entry::query()->create(['type' => 'page', 'status' => 'published', 'published_at' => now()]);
        $home->translations()->create(['locale' => 'vi', 'title' => 'Trang chủ', 'slug' => 'trang-chu', 'status' => 'published', 'body' => ['blocks' => []]]);
        SiteRoute::query()->create(['locale' => 'vi', 'path' => '/', 'entry_id' => $home->id]);
    });

    // the plan's default: one language, the website's own
    expect(scStepKeys($member))->toBe(['general', 'logo', 'home', 'menus', 'domain']);
    $this->actingAs($member)->get('http://a.test/admin')->assertOk()
        ->assertSee(__('dash.start_progress', ['done' => 0, 'total' => 5]))
        ->assertDontSee(__('dash.step_langs'));

    scLocales(1);
    expect(scStepKeys($member))->not->toContain('langs');

    scLocales(3);
    expect(scStepKeys($member))->toBe(['general', 'logo', 'langs', 'home', 'menus', 'domain']);
});

it('offers «Chọn ngôn ngữ» on a one-language plan once a language is bought for the website', function (): void {
    $member = scMember('owner-like', ['settings.manage', 'entries.view', 'entries.edit.any', 'menus.manage', 'domains.manage']);
    scLocales(1);
    expect(scStepKeys($member))->not->toContain('langs');

    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'locales.extra'], ['value' => 1]));
    expect(scStepKeys($member))->toContain('langs');
});

it('offers each «Bắt đầu» step only to a member who may do it, the menus only where the website has them', function (): void {
    scLocales(2);
    $all = ['settings.manage', 'entries.view', 'entries.edit.any', 'menus.manage', 'domains.manage'];

    // the website has no menus module: no «Sắp xếp trình đơn», whatever the member may do
    expect(scStepKeys(scMember('owner-like', $all)))->not->toContain('menus');

    DB::connection('pgsql_admin')->table('site_modules')->insert(['site_id' => 1, 'module_key' => 'menus', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    app()->forgetScopedInstances();   // a new request: the module memo starts empty
    expect(scStepKeys(scMember('all-steps', $all)))->toContain('menus', 'langs')
        ->and(scStepKeys(scMember('no-menus', array_values(array_diff($all, ['menus.manage'])))))->not->toContain('menus')->toContain('langs')
        ->and(scStepKeys(scMember('no-settings', array_values(array_diff($all, ['settings.manage'])))))->not->toContain('langs', 'general', 'logo')->toContain('menus');
});
