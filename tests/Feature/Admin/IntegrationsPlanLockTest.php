<?php

use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Tracking tools («Tích hợp & theo dõi»: Pixel, GTM, Google tags, the webhook…) need the plan's
 * `tracking.integrations`. The sales catalog gives it to every paid plan and holds it back from the free
 * trial. Without it no tool is switched on, given an id, token or address, or tested, on the screen or
 * through SiteIntegrations; the website prints none and asks no consent for one. A website that loses it
 * keeps what it stored, unprinted, and may still switch a tool off; the ownership codes and the consent
 * mode stay open on every plan.
 */

const IPL_GA4 = 'G-8XY2AVML7Q';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    seedHomepage(1, 'Trang chủ A');
    seedHomepage(2, 'Trang chủ B');
    Cache::flush();
});

afterEach(function (): void {
    // a plan change's history row holds its plans (ON DELETE RESTRICT)
    DB::connection('pgsql_admin')->statement('delete from tenant_history where from_plan_id is not null or to_plan_id is not null');
    deleteAllPlans();
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups restart identity cascade');
});

function iplAdmin(int $siteId): User
{
    $admin = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($admin, 'site-admin', ['settings.manage']));

    return $admin->fresh();
}

/** The sales catalog, derived: website 1 (and its customer) on the free trial, website 2 on a paid plan of its own. */
function iplTrialAndPaid(): void
{
    test()->seed(BillingCatalogSeeder::class);
    Artisan::call('billing:rederive-plans');
    $admin = DB::connection('pgsql_admin');
    $free = (int) $admin->table('billing_items')->where('code', 'plan.free')->value('plan_id');
    $paid = (int) $admin->table('billing_items')->where('code', 'plan.biz')->value('plan_id');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $free]);
    $admin->table('sites')->where('id', 2)->update(['plan_id' => $paid]);
    Cache::flush();
}

/** Website $siteId's own value for the tools (no plan involved). */
function iplOwn(int $siteId, bool $on): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => SiteIntegrations::FEATURE_INTEGRATIONS], ['value' => $on]));
    app()->forgetScopedInstances();
}

/** Google Analytics switched on for $siteId as the screen stores it, written straight to the tables. */
function iplStored(int $siteId): void
{
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteIntegration::query()->updateOrCreate(['provider' => 'ga4'], ['enabled' => true, 'public_id' => IPL_GA4, 'load_strategy' => TrackingProviders::recommendedStrategy('ga4')]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => false, 'consent_off_at' => null]]);
    });
}

/** Whether $host's home page prints the Google tag, and the consent groups its banner would ask about. */
function iplPrinted(int $siteId, string $host): array
{
    app()->forgetScopedInstances();
    $html = (string) test()->get("http://{$host}/")->assertOk()->getContent();
    app()->forgetScopedInstances();

    return [str_contains($html, 'data-sf-gtag'), app(Tenancy::class)->enter($siteId, fn (): array => app(ConsentNotices::class)->tools())];
}

/** @return array<string, SiteIntegration> */
function iplRows(int $siteId): array
{
    return app(Tenancy::class)->enter($siteId, fn () => SiteIntegration::query()->get()->keyBy('provider')->all());
}

it('gives the tools to every paid plan of the catalog and holds them back from the free trial', function (): void {
    iplTrialAndPaid();

    $plans = DB::connection('pgsql_admin')->table('billing_items as b')->join('plans as p', 'p.id', '=', 'b.plan_id')
        ->where('b.kind', 'plan')->whereIn('b.code', ['plan.free', 'plan.lpk', 'plan.biz', 'plan.ind'])
        ->pluck('p.is_free', 'b.plan_id');
    // (the shop plan cannot be derived until ordering is built)
    expect($plans)->toHaveCount(4);
    foreach ($plans as $planId => $isFree) {
        expect(PlanComposition::stored((int) $planId)[SiteIntegrations::FEATURE_INTEGRATIONS] ?? null)->toBe(! $isFree);
    }

    $answer = fn (int $site): bool => app(Tenancy::class)->enter($site, fn (): bool => app(Entitlement::class)->featureEnabled(SiteIntegrations::FEATURE_INTEGRATIONS));
    expect($answer(1))->toBeFalse()->and($answer(2))->toBeTrue();
});

it('refuses switching on, saving and testing a tool on the free trial, and still saves the ownership codes and the consent mode', function (): void {
    iplTrialAndPaid();
    $admin = iplAdmin(1);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'ga4')->assertSet('on.ga4', false)->assertSet('toastTone', 'error')
            ->assertSee('Gói hiện tại của website chưa có công cụ theo dõi và mã nhúng')
            ->call('toggle', 'gtm')->assertSet('on.gtm', false)
            ->call('toggle', 'webhook')->assertSet('on.webhook', false)
            ->call('toggleServerSide')->assertSet('serverSide', false)
            ->call('sendTest', 'ga4')->assertSet('toastTone', 'error')
            ->assertSee('Gói hiện tại của website chưa có công cụ theo dõi và mã nhúng');

        // what is open on every plan still saves
        $page->call('toggle', 'google')->set('tokens.google', 'abcDEF123_ghiJKL456-mnoPQR789stuVWX0yz1234')
            ->set('consentMode', 'strict')
            ->call('save')->assertHasNoErrors()->assertReturned(true);
    });

    expect(iplRows(1))->toBe([])
        ->and(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'tracking')->value('value')))->toMatchArray(['consent_mode' => 'strict', 'server_side' => false]);

    // the write layer refuses as well, whoever calls it
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        test()->actingAs($admin);
        expect(fn () => app(SiteIntegrations::class)->save('ga4', true, IPL_GA4))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(SiteIntegrations::class)->save('meta', false, '1234567890123456', 'EAAGm0PX4ZCpsBAKZCtoken-9876543210'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(SiteIntegrations::class)->saveWebhook(true, 'https://hooks.example.com/hooks/catch/1/abc'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => app(SiteIntegrations::class)->saveWebhook(false, 'https://hooks.example.com/hooks/catch/1/abc'))->toThrow(InvalidArgumentException::class);
    });
    expect(iplRows(1))->toBe([]);
});

it('saves a tool on a paid plan', function (): void {
    iplTrialAndPaid();
    $admin = iplAdmin(2);

    app(Tenancy::class)->enter(2, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'ga4')->assertSet('on.ga4', true)
            ->set('ids.ga4', IPL_GA4)
            ->call('save')->assertHasNoErrors()->assertReturned(true);
    });

    expect(iplRows(2)['ga4']->only(['enabled', 'public_id']))->toBe(['enabled' => true, 'public_id' => IPL_GA4]);
});

it('prints the tag and asks consent on a paid plan, and neither on the free trial', function (): void {
    iplTrialAndPaid();
    iplStored(1);
    iplStored(2);

    expect(iplPrinted(1, 'a.test'))->toBe([false, []])
        ->and(iplPrinted(2, 'b.test'))->toBe([true, ['analytics' => ['Google Analytics 4']]]);
});

it('keeps the tools of a website that loses the feature, prints none, and lets it switch one off', function (): void {
    iplOwn(1, true);
    $admin = iplAdmin(1);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->call('toggle', 'ga4')->set('ids.ga4', IPL_GA4)
            ->call('save')->assertReturned(true);
    });
    expect(iplPrinted(1, 'a.test')[0])->toBeTrue();

    iplOwn(1, false);
    expect(iplPrinted(1, 'a.test'))->toBe([false, []])
        ->and(iplRows(1)['ga4']->only(['enabled', 'public_id']))->toBe(['enabled' => true, 'public_id' => IPL_GA4]);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)->assertSet('on.ga4', true);
        // a change to the switched-on tool is refused…
        $page->set('strategy.ga4', 'now')->call('save')->assertReturned(false)->assertSet('toastTone', 'error');
        // …switching it off is not
        $page->set('strategy.ga4', 'idle')->call('toggle', 'ga4')->call('save')->assertReturned(true);
    });
    expect(iplRows(1)['ga4']->enabled)->toBeFalse();
});
