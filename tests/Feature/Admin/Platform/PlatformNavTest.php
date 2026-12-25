<?php

use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Navigation\NavItem;
use App\Modules\Admin\Navigation\NavSection;
use App\Modules\Admin\Navigation\PlatformNav;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * Operator console nav (platform plane). Data-driven by platform permissions (PlatformNav): a
 * link shows only when its route EXISTS and the operator may see it. Full matrix now that S0–S4
 * exist: super_admin sees every section; support sees the view-scoped ones (tenants/sites/audit)
 * but NOT the super-only Settings; billing (tenants.view only) sees just Tenants. A tenant user
 * is forbidden; a guest is sent to the platform login.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
});

function navAs(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

it('shows super_admin every console section', function (): void {
    $host = (string) config('tenancy.platform_host');

    $this->actingAs(navAs('super_admin'))->get("http://{$host}/tenants")
        ->assertOk()
        ->assertSee(route('platform.tenants.index'))
        ->assertSee(route('platform.sites.index'))
        ->assertSee(route('platform.audit.index'))
        ->assertSee(route('platform.plans.index'))
        ->assertSee(route('platform.settings.general')); // super-only
});

it('shows support tenants+sites+audit but not the super-only Settings', function (): void {
    $host = (string) config('tenancy.platform_host');

    $this->actingAs(navAs('support'))->get("http://{$host}/tenants")
        ->assertOk()
        ->assertSee(route('platform.tenants.index'))
        ->assertSee(route('platform.sites.index'))
        ->assertSee(route('platform.audit.index'))
        ->assertDontSee(route('platform.plans.index'))
        ->assertDontSee(route('platform.settings.general'));
});

it('shows billing only the Tenants and Plans sections', function (): void {
    $host = (string) config('tenancy.platform_host');

    $this->actingAs(navAs('billing'))->get("http://{$host}/tenants")
        ->assertOk()
        ->assertSee(route('platform.tenants.index'))
        ->assertSee(route('platform.plans.index'))
        ->assertDontSee(route('platform.sites.index'))
        ->assertDontSee(route('platform.audit.index'))
        ->assertDontSee(route('platform.settings.general'));
});

it('forbids a tenant user (no platform role) on the platform host', function (): void {
    $host = (string) config('tenancy.platform_host');
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'admin', ['users.manage', 'entries.view']));

    $this->actingAs($user)->get("http://{$host}/tenants")->assertForbidden();
});

it('redirects a guest on the platform host to the platform login', function (): void {
    $host = (string) config('tenancy.platform_host');

    $this->get("http://{$host}/tenants")->assertRedirect(route('platform.login'));
});

it('groups the console nav under headings with an icon per link, in the design order', function (): void {
    $sections = app(PlatformNav::class)->sections(navAs('super_admin'), 'platform.tenants.index');

    expect(array_map(fn (NavSection $s): string => $s->key, $sections))->toBe(['top', 'customers', 'plans', 'operations'])
        ->and(array_map(fn (NavSection $s): ?string => $s->label, $sections))
        ->toBe([null, __('admin.platform_nav_customers'), __('admin.platform_nav_plans'), __('admin.platform_nav_operations')]);

    $links = array_merge(...array_map(fn (NavSection $s): array => $s->items, $sections));
    expect(array_map(fn (NavItem $i): string => $i->key, $links))->toBe(['dashboard', 'tenants', 'sites', 'plans', 'pricing', 'payments', 'promotions', 'ai', 'staff', 'audit', 'support', 'settings'])
        ->and(array_map(fn (NavItem $i): ?string => $i->icon, $links))
        ->toBe(['ri-dashboard-2', 'ri-building-2', 'ri-window', 'ri-price-tag-3', 'ri-calendar-schedule', 'ri-bank-card', 'ri-coupon-3', 'ri-robot-2', 'ri-user-star', 'ri-file-shield-2', 'ri-login-circle', 'ri-settings-3'])
        ->and(array_map(fn (NavItem $i): ?string => $i->url, $links))
        ->toBe([route('platform.dashboard'), route('platform.tenants.index'), route('platform.sites.index'), route('platform.plans.index'), route('platform.pricing.index'), route('platform.payments.index'), route('platform.promotions.index'), route('platform.ai.index'), route('platform.staff.index'), route('platform.audit.index'), route('platform.support.index'), route('platform.settings.general')]);
});

it('marks only the current page link active, its detail and sibling pages included', function (string $route, string $active): void {
    $sections = app(PlatformNav::class)->sections(navAs('super_admin'), $route);
    $links = array_merge(...array_map(fn (NavSection $s): array => $s->items, $sections));

    expect(array_values(array_map(fn (NavItem $i): string => $i->key, array_filter($links, fn (NavItem $i): bool => $i->active))))
        ->toBe([$active]);
})->with([
    'overview' => ['platform.dashboard', 'dashboard'],
    'customer list' => ['platform.tenants.index', 'tenants'],
    'customer detail' => ['platform.tenants.show', 'tenants'],
    'website detail' => ['platform.sites.show', 'sites'],
    'audit log' => ['platform.audit.index', 'audit'],
    'ai console' => ['platform.ai.index', 'ai'],
    'platform staff' => ['platform.staff.index', 'staff'],
    'support sessions' => ['platform.support.index', 'support'],
    'plan editor' => ['platform.plans.edit', 'plans'],
    'price board' => ['platform.pricing.index', 'pricing'],
    'payments' => ['platform.payments.index', 'payments'],
    'promotion list' => ['platform.promotions.index', 'promotions'],
    'promotion editor' => ['platform.promotions.edit', 'promotions'],
    'security settings' => ['platform.settings.security', 'settings'],
]);

it('drops a heading whose links the operator may not see', function (): void {
    $sections = app(PlatformNav::class)->sections(navAs('billing'), null);

    expect($sections)->toHaveCount(3)
        ->and($sections[0]->key)->toBe('top')
        ->and($sections[1]->key)->toBe('customers')
        ->and(array_map(fn (NavItem $i): string => $i->key, $sections[1]->items))->toBe(['tenants'])
        ->and($sections[2]->key)->toBe('plans');

    expect(array_map(fn (NavSection $s): string => $s->key, app(PlatformNav::class)->sections(navAs('support'), null)))
        ->toBe(['top', 'customers', 'plans', 'operations'])
        // support reads customers' payments and the AI log, and nothing else of that heading
        ->and(array_map(fn (NavItem $i): string => $i->key, app(PlatformNav::class)->sections(navAs('support'), null)[2]->items))->toBe(['payments', 'ai']);
});

it('returns no sections for a guest', function (): void {
    expect(app(PlatformNav::class)->sections(null, 'platform.tenants.index'))->toBe([]);
});

it('renders the sidebar with headings, the current page marked, and no link without a screen yet', function (): void {
    $host = (string) config('tenancy.platform_host');

    $html = $this->actingAs(navAs('super_admin'))->get("http://{$host}/audit")
        ->assertOk()
        ->assertSee('id="platform-sidebar"', false)
        ->assertSee(__('admin.platform_nav_customers'))
        ->assertSee(__('admin.platform_nav_operations'))
        ->assertSee(__('admin.platform_settings'))
        ->getContent();

    // aria-current sits on the audit link only among the links (the screen head's trail marks its last, unlinked step).
    expect(preg_match_all('~<a\s[^>]*aria-current="page"~', $html))->toBe(1)
        ->and($html)->toMatch('~<a href="'.preg_quote(route('platform.audit.index'), '~').'"[^>]*aria-current="page"~');

    // Screens the design still waits on have no route, so nothing points at them.
    foreach (['/site-types', '/impersonate'] as $path) {
        expect($html)->not->toContain('href="http://'.$host.$path);
    }
});

it('renders the console shell without touching any tenant context', function (): void {
    $host = (string) config('tenancy.platform_host');
    $operator = navAs('support');
    $queries = [];
    DB::listen(function (QueryExecuted $q) use (&$queries): void {
        $queries[] = $q->sql;
    });

    $this->actingAs($operator)->get("http://{$host}/tenants")
        ->assertOk()
        ->assertSee('id="platform-sidebar"', false);

    expect(app()->resolved(AdminNav::class))->toBeFalse()   // the tenant menu builder never ran
        ->and(app(CurrentSite::class)->hasId())->toBeFalse() // no site was entered
        ->and(collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'app.current_site_id')
            || str_contains($sql, 'content_sections') || str_contains($sql, 'site_modules'))->all())->toBe([]);
});
