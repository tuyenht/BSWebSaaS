<?php

use App\Modules\Admin\Livewire\AdvancedSettings;
use App\Modules\Admin\Livewire\IntegrationsSettings;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Billing\Console\FillCatalogDefaults;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Shared\Contracts\SecretBox;
use App\Modules\Storefront\Tracking\Consent\ConsentNotices;
use App\Modules\Storefront\Tracking\SiteIntegration;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\TestEvent;
use App\Modules\Storefront\Tracking\TestEventOutcome;
use App\Modules\Storefront\Tracking\TrackingProviders;
use App\Modules\Storefront\Tracking\Webhook\HostResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\SiteSetting;
use Database\Seeders\BillingCatalogSeeder;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

/**
 * The statements opening the screen runs, the plan's answer among them, website 2's tools saved, the
 * cookie notice panel's own among them (its version, its notices, the Home page its preview opens). Two of
 * them read the website's main address for a saved pixel: a browser's request already names it, this
 * component test has no request host. With a measuring or advertising tool on, one more looks for the
 * privacy page it may have to correct.
 */
const IPL_PAGE_QUERIES = 24;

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
    app(UpgradeInvitation::class)->set(false);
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

/** A member who runs the settings and handles the payments, without being the website's owner. */
function iplPayer(int $siteId): User
{
    $payer = User::factory()->create();
    app(Tenancy::class)->enter($siteId, fn () => grantRole($payer, 'ipl-payer', ['settings.manage', 'billing.manage']));

    return $payer->fresh();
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

/** Website $siteId's own value for sending from the server (no plan involved). */
function iplOwnServer(int $siteId, bool $on): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => SiteIntegrations::FEATURE_SERVER_SIDE], ['value' => $on]));
    app()->forgetScopedInstances();
}

/** The page's strip for a plan without the tools. */
function iplStrip(string $html): string
{
    $from = (int) strpos($html, 'data-state="plan-paused"');
    $to = strpos($html, e(__('admin.int.hero_title')), $from);
    expect($from)->toBeGreaterThan(0)->and($to)->toBeGreaterThan($from);

    return substr($html, $from, (int) $to - $from);
}

/** The switch on the page that names $reason as its explanation. */
function iplServerSwitch(string $html, string $reason): string
{
    expect(preg_match('/<button[^>]*aria-describedby="'.$reason.'"[^>]*>/', $html, $found))->toBe(1);

    return $found[0];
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

/*
 * The release path for an install whose trial plan was composed before the catalog held the tools back
 * (prod: the trial's table says `tracking.integrations` true, from the feature sold in every plan).
 * The gate queries below are the release's, word for word (PR #1766 «Release notes»).
 */

/** Trial websites (trashed ones too) whose own value, else their plan's, gives the tools: 0 after the release. */
const IPL_TRIAL_TOOLS_ON_SQL = "select count(*) from sites s join tenants t on t.id = s.tenant_id join plans p on p.id = coalesce(s.plan_id, t.plan_id) where p.is_free and coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'tracking.integrations'), (select pf.value from plan_features pf where pf.plan_id = p.id and pf.feature_key = 'tracking.integrations')) = 'true'::jsonb";

/** Websites not on the trial with a tool or the embed code switched on whose value is not true: 0 at step 0 and step 3. */
const IPL_PAID_TOOLS_AT_RISK_SQL = "select count(*) from sites s join tenants t on t.id = s.tenant_id left join plans p on p.id = coalesce(s.plan_id, t.plan_id) where p.is_free is not true and (exists (select 1 from site_integrations i where i.site_id = s.id and i.enabled) or exists (select 1 from site_settings ss where ss.site_id = s.id and ss.group_name = 'storefront' and ss.key = 'embed_code' and ss.value->>'on' = 'true')) and coalesce((select sf.value from site_features sf where sf.site_id = s.id and sf.feature_key = 'tracking.integrations'), (select pf.value from plan_features pf where pf.plan_id = p.id and pf.feature_key = 'tracking.integrations')) is distinct from 'true'::jsonb";

/** Websites with no plan (neither their own nor their customer's) holding no value of the key: 0 after the keep run. */
const IPL_PLANLESS_NO_VALUE_SQL = "select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is null and t.plan_id is null and not exists (select 1 from site_features sf where sf.site_id = s.id and sf.feature_key = 'tracking.integrations')";

function iplCount(string $sql): int
{
    return (int) DB::connection('pgsql_admin')->scalar($sql);
}

/** The extra embed code switched on for $siteId, written straight to its row. */
function iplEmbed(int $siteId, bool $on = true): void
{
    app(Tenancy::class)->enter($siteId, fn () => SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'embed_code'], ['value' => [
        'on' => $on, 'code' => ['head' => '<meta name="ipl-embed" content="1">', 'body_top' => '', 'body_end' => '', 'foot' => ''], 'acknowledged_at' => '2026-11-22T03:00:00Z', 'acknowledged_by' => null,
    ]]));
}

/** Whether $host's home page prints the embed code. */
function iplEmbedPrinted(string $host): bool
{
    app()->forgetScopedInstances();
    $html = (string) test()->get("http://{$host}/")->assertOk()->getContent();
    app()->forgetScopedInstances();

    return str_contains($html, 'name="ipl-embed"');
}

it('holds the tools back from a trial plan composed before, customers on it, through the release\'s two commands', function (): void {
    // the install as prod has it: the trial's own grants without the key, its table derived with it on
    test()->seed(BillingCatalogSeeder::class);
    $admin = DB::connection('pgsql_admin');
    $free = $admin->table('billing_items')->where('code', 'plan.free')->first(['id', 'plan_id']);
    $admin->table('billing_item_grants')->where('item_id', $free->id)->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->delete();
    // and one trial grant someone took away by hand: never put back by the fill
    $admin->table('billing_item_grants')->where('item_id', $free->id)->where('feature_key', 'trial.footer_notice')->delete();
    Artisan::call('billing:rederive-plans');
    expect(PlanComposition::stored((int) $free->plan_id)[SiteIntegrations::FEATURE_INTEGRATIONS])->toBeTrue();

    // a customer on the trial, its website with a tool and embed code it saved, both printed today
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $free->plan_id]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $free->plan_id]);
    Cache::flush();
    iplStored(1);
    iplEmbed(1);
    expect(iplPrinted(1, 'a.test')[0])->toBeTrue()
        ->and(iplEmbedPrinted('a.test'))->toBeTrue()
        // both websites of the customer: website 2 carries no plan of its own
        ->and(iplCount(IPL_TRIAL_TOOLS_ON_SQL))->toBe(2);

    // 1. the catalog's missing trial grant; a second run adds nothing
    Artisan::call('billing:fill-catalog-defaults', ['--preview' => true]);
    expect(Artisan::output())->toContain('Rows to change: 1 (feature roles to set: 0; AI costing to add: 0; custom plan to add: 0; trial grants to add: 1)');
    Artisan::call('billing:fill-catalog-defaults');
    expect(Artisan::output())->toContain('trial grants added: 1 — plan.free tracking.integrations')
        ->and($admin->table('billing_item_grants')->where('item_id', $free->id)->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->value('value'))->toBe('false')
        ->and($admin->table('billing_item_grants')->where('item_id', $free->id)->where('feature_key', 'trial.footer_notice')->exists())->toBeFalse()
        ->and(array_intersect_key(BillingCatalogSeeder::data()['trial_overrides'], array_flip(FillCatalogDefaults::TRIAL_GRANTS)))->toBe([SiteIntegrations::FEATURE_INTEGRATIONS => false]);
    Artisan::call('billing:fill-catalog-defaults', ['--preview' => true]);
    expect(Artisan::output())->toContain('Rows to change: 0');

    // 2. a plain rederive leaves a plan its customers would lose a key on…
    Artisan::call('billing:rederive-plans');
    expect(Artisan::output())->toContain('plan.free: left as it is, its customers would lose tracking.integrations.')
        ->and(PlanComposition::stored((int) $free->plan_id)[SiteIntegrations::FEATURE_INTEGRATIONS])->toBeTrue();
    // …only a key whose lowering keeps what was stored may be named…
    expect(Artisan::call('billing:rederive-plans', ['--lower' => ['module.catalog']]))->toBe(1);
    // …and naming it writes the trial, which a re-preview then counts as done
    Artisan::call('billing:rederive-plans', ['--dry-run' => true, '--lower' => [SiteIntegrations::FEATURE_INTEGRATIONS]]);
    expect(Artisan::output())->toContain('Would write 1 plan(s): plan.free.');
    Artisan::call('billing:rederive-plans', ['--lower' => [SiteIntegrations::FEATURE_INTEGRATIONS]]);
    expect(Artisan::output())->toContain('Wrote 1 plan(s); refused 0.');
    Artisan::call('billing:rederive-plans', ['--dry-run' => true, '--lower' => [SiteIntegrations::FEATURE_INTEGRATIONS]]);
    expect(trim(Artisan::output()))->toEndWith("\n0");

    Cache::flush();
    expect(PlanComposition::stored((int) $free->plan_id)[SiteIntegrations::FEATURE_INTEGRATIONS])->toBeFalse()
        ->and(PlanComposition::inStep((int) $free->id, (int) $free->plan_id))->toBeTrue()
        ->and(iplCount(IPL_TRIAL_TOOLS_ON_SQL))->toBe(0)
        // what the website stored is kept, and printed no more
        ->and(iplPrinted(1, 'a.test'))->toBe([false, []])
        ->and(iplEmbedPrinted('a.test'))->toBeFalse()
        ->and(iplRows(1)['ga4']->only(['enabled', 'public_id']))->toBe(['enabled' => true, 'public_id' => IPL_GA4])
        ->and(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'embed_code')->value('value'))['on'])->toBeTrue();
});

it('keeps the tools and the embed code of a website with no plan once the keep run has given it the key, and gives the trial nothing', function (): void {
    test()->seed(BillingCatalogSeeder::class);
    Artisan::call('billing:rederive-plans');
    $free = (int) DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.free')->value('plan_id');
    // website 1 with no plan (nor its customer), website 2 on the trial of its own
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['plan_id' => $free]);
    Cache::flush();
    iplStored(1);
    iplEmbed(1);
    iplStored(2);
    expect(iplCount(IPL_PLANLESS_NO_VALUE_SQL))->toBe(1)
        ->and(iplCount(IPL_PAID_TOOLS_AT_RISK_SQL))->toBe(1);

    Artisan::call('billing:keep-existing-features', ['--key' => [SiteIntegrations::FEATURE_INTEGRATIONS]]);
    Cache::flush();

    expect(iplCount(IPL_PLANLESS_NO_VALUE_SQL))->toBe(0)
        ->and(iplCount(IPL_PAID_TOOLS_AT_RISK_SQL))->toBe(0)
        ->and(iplCount(IPL_TRIAL_TOOLS_ON_SQL))->toBe(0)
        ->and(iplPrinted(1, 'a.test'))->toBe([true, ['analytics' => ['Google Analytics 4']]])
        ->and(iplEmbedPrinted('a.test'))->toBeTrue()
        ->and(iplPrinted(2, 'b.test'))->toBe([false, []])
        ->and(app(Tenancy::class)->enter(2, fn () => SiteFeature::query()->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->exists()))->toBeFalse();
});

it('refuses switching on, adding or changing the embed code on the free trial, keeps what is saved unprinted, and lets it be switched off', function (): void {
    iplTrialAndPaid();
    iplEmbed(1);
    $owner = blockLibraryUser(1, 'owner');
    $before = app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'embed_code')->value('value'));
    expect(iplEmbedPrinted('a.test'))->toBeFalse();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        // switched on but not printed, so the screen does not say it is running
        $page = Livewire::actingAs($owner)->test(AdvancedSettings::class)->assertSet('codeOn', true)->assertSet('codeRunning', false);
        // a change to the code switched on is refused, before the confirm dialog
        $page->set('code.foot', '<script src="https://www.googletagmanager.com/gtm.js?id=GTM-IPL"></script>')
            ->call('save', true)->assertReturned(false)->assertSet('askCode', false)->assertSet('toastTone', 'error')
            ->assertSee('Gói hiện tại của website chưa có công cụ theo dõi và mã nhúng');
        // switched off, new code is still refused
        $page->call('toggleCode')->call('save')->assertReturned(false)->assertSet('toastTone', 'error');
        // switching off what is saved is not
        $page->set('code.foot', '')->call('save')->assertReturned(true);
    });
    $after = app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'embed_code')->value('value'));
    expect($after['on'])->toBeFalse()
        ->and($after['code'])->toBe($before['code']);

    // nor may it be switched on again
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->call('toggleCode')->call('save', true)->assertReturned(false)->assertSet('toastTone', 'error');
    });
    expect(app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->where('group_name', 'storefront')->where('key', 'embed_code')->value('value'))['on'])->toBeFalse();
});

it('saves and prints the embed code on a paid plan', function (): void {
    iplTrialAndPaid();
    $owner = blockLibraryUser(2, 'owner');

    app(Tenancy::class)->enter(2, function () use ($owner): void {
        Livewire::actingAs($owner)->test(AdvancedSettings::class)
            ->call('toggleCode')->set('code.head', '<meta name="ipl-embed" content="1">')
            ->call('save')->assertSet('askCode', true)
            ->call('save', true)->assertReturned(true);
    });

    expect(iplEmbedPrinted('b.test'))->toBeTrue();
});

/** Website 1, on the free trial, with a tool's secret saved and the server switch and its plan feature on. */
function iplServerReady(): void
{
    iplTrialAndPaid();
    app(Tenancy::class)->enter(1, function (): void {
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'mode', 'server_side' => true, 'consent_off_at' => null]]);
        SiteFeature::query()->updateOrCreate(['feature_key' => SiteIntegrations::FEATURE_SERVER_SIDE], ['value' => true]);
    });
    app()->forgetScopedInstances();
    Cache::flush();
}

it('sends no test event for a tool saved on a website whose plan lacks the tools, whoever calls it', function (): void {
    iplServerReady();
    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->updateOrCreate(['provider' => 'meta'], [
        'enabled' => true, 'public_id' => '123456789012345',
        'secret_enc' => app(SecretBox::class)->encrypt('EAAG-meta-secret-token-ipl-0001'), 'secret_last4' => '0001',
    ]));
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response(['id' => '123456789012345'])]);

    $outcome = app(Tenancy::class)->enter(1, fn () => app(TestEvent::class)->run('meta')['outcome']);

    Http::assertNothingSent();
    expect($outcome)->toBe(TestEventOutcome::NotConnected);
});

it('sends no webhook test for a website whose plan lacks the tools, whoever calls it', function (): void {
    iplServerReady();
    app(Tenancy::class)->enter(1, fn () => SiteIntegration::query()->updateOrCreate(['provider' => TrackingProviders::WEBHOOK], [
        'enabled' => true, 'public_id' => null,
        'secret_enc' => app(SecretBox::class)->encrypt(json_encode(['url' => 'https://hooks.example.com/lead', 'key' => bin2hex(random_bytes(32))], JSON_THROW_ON_ERROR)),
        'secret_last4' => '.com',
    ]));
    // the address resolves to a public host, so without the plan check the test would really be sent
    app()->instance(HostResolver::class, new class implements HostResolver
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response('', 200)]);

    $outcome = app(Tenancy::class)->enter(1, fn () => app(TestEvent::class)->run(TrackingProviders::WEBHOOK)['outcome']);

    Http::assertNothingSent();
    expect($outcome)->toBe(TestEventOutcome::NotConnected);
});

it('refuses to lower a key when the plan would lose a second one, and leaves the plan untouched', function (): void {
    test()->seed(BillingCatalogSeeder::class);
    $admin = DB::connection('pgsql_admin');
    $free = $admin->table('billing_items')->where('code', 'plan.free')->first(['id', 'plan_id']);
    // the trial's table as composed before: the tools on, and one more key on that its grants now turn off
    $admin->table('billing_item_grants')->where('item_id', $free->id)->where('feature_key', SiteIntegrations::FEATURE_INTEGRATIONS)->delete();
    Artisan::call('billing:rederive-plans');
    $other = (string) collect(PlanComposition::stored((int) $free->plan_id))->filter(fn ($v, $k): bool => $v === true && $k !== SiteIntegrations::FEATURE_INTEGRATIONS)->keys()->sort()->first();
    expect($other)->not->toBe('');
    $admin->table('billing_item_grants')->updateOrInsert(['item_id' => $free->id, 'feature_key' => $other], ['value' => 'false']);
    $admin->table('billing_item_grants')->updateOrInsert(['item_id' => $free->id, 'feature_key' => SiteIntegrations::FEATURE_INTEGRATIONS], ['value' => 'false']);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $free->plan_id]);
    Cache::flush();
    $before = PlanComposition::stored((int) $free->plan_id);
    expect($before[SiteIntegrations::FEATURE_INTEGRATIONS])->toBeTrue()->and($before[$other])->toBeTrue();

    Artisan::call('billing:rederive-plans', ['--lower' => [SiteIntegrations::FEATURE_INTEGRATIONS]]);

    expect(Artisan::output())->toContain("plan.free: left as it is, its customers would lose {$other}.");
    Cache::flush();
    expect(PlanComposition::stored((int) $free->plan_id))->toBe($before);
});

/*
 * What the screen says on a website whose plan lacks the tools: the strip above them, each saved tool
 * as paused, none of them in the summary. With the plan it says nothing of the kind.
 */

/** Website $siteId with Google Analytics, a server-side Meta pixel, the webhook and a Google ownership code saved. */
function iplSavedForPage(int $siteId): void
{
    iplStored($siteId);
    app(Tenancy::class)->enter($siteId, function (): void {
        SiteIntegration::query()->updateOrCreate(['provider' => 'meta'], [
            'enabled' => true, 'public_id' => '123456789012345',
            'load_strategy' => TrackingProviders::recommendedStrategy('meta'), 'tag_scope' => TrackingProviders::recommendedScope('meta'),
            'secret_enc' => app(SecretBox::class)->encrypt('EAAG-meta-secret-token-ipl-0001'), 'secret_last4' => '0001',
        ]);
        SiteIntegration::query()->updateOrCreate(['provider' => TrackingProviders::WEBHOOK], [
            'enabled' => true, 'public_id' => null,
            'secret_enc' => app(SecretBox::class)->encrypt(json_encode(['url' => 'https://hooks.example.com/lead', 'key' => bin2hex(random_bytes(32))], JSON_THROW_ON_ERROR)),
            'secret_last4' => '.com',
        ]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'tracking', 'key' => 'config'], ['value' => ['consent_mode' => 'off', 'server_side' => true, 'consent_off_at' => '2026-12-01T00:00:00+00:00']]);
        SiteSetting::query()->updateOrCreate(['group_name' => 'storefront', 'key' => 'verification'], ['value' => ['google' => ['on' => true, 'token' => 'abcDEF123_ghiJKL456-mnoPQR789stuVWX0yz1234']]]);
    });
    app()->forgetScopedInstances();
    Cache::flush();
}

/** The HTML of one tool's row. */
function iplRow(string $html, string $tool): string
{
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $row = $document->querySelector("[data-int-tool=\"{$tool}\"]");
    expect($row)->not->toBeNull();

    return (string) $document->saveHtml($row);
}

it('marks every saved tool as paused on a plan without the tools and leaves them out of the summary', function (): void {
    iplTrialAndPaid();
    iplSavedForPage(1);
    $owner = blockLibraryUser(1, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $page = Livewire::actingAs($owner)->test(IntegrationsSettings::class)
            ->assertSeeHtml('data-state="plan-paused"')
            ->assertSee(__('admin.int.cwv_note_paused'));
        foreach (['ga4', 'meta', TrackingProviders::WEBHOOK] as $tool) {
            expect(iplRow($page->html(), $tool))->toContain('data-held')->toContain('data-paused-chip')->toContain('data-paused-status')
                ->toContain(e(__('admin.int.paused_status')))
                ->not->toContain('sendTest')
                ->not->toContain(e(__('admin.int.server_badge_title')))
                ->not->toContain(e(__('admin.int.conn_server')))
                ->not->toContain(e(__('admin.int.conn_browser')))
                ->not->toContain(e(__('admin.int.valid')));
        }
        expect(iplRow($page->html(), 'server'))->toContain('data-paused-chip')->not->toContain(e(__('admin.int.server_badge_title')));

        $board = $page->viewData('board');
        expect([$board['kb'], $board['cats'], $board['origins'], $board['hint']])->toBe([0, [], [], null]);

        // asking is off and the plan lets no tool run: nothing to warn of
        $page->assertSee(__('admin.int.sec_consent_none'))->assertDontSee(__('admin.int.consent_ga_unasked'))->assertDontSee(__('admin.int.sec_consent_on'));

        // the ownership code is not tied to the plan
        $page->assertSee(__('admin.int.status_added'));

        // a later request of the same page says the same
        $page->call('replaceSecret', 'meta')->assertSeeHtml('data-state="plan-paused"')->assertSeeHtml('data-paused-chip');
    });
});

it('lets a paused tool be switched off and saved, and refuses to switch it on again', function (): void {
    iplTrialAndPaid();
    iplSavedForPage(1);
    $admin = iplAdmin(1);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertSeeHtml('data-paused-chip')
            ->call('toggle', 'ga4')->assertSet('on.ga4', false)
            ->call('save')->assertHasNoErrors()->assertReturned(true)
            ->call('toggle', 'ga4')->assertSet('on.ga4', false)->assertSet('toast', __('admin.int.tools_locked'));
    });

    expect(iplRows(1)['ga4']->enabled)->toBeFalse()
        ->and(iplRows(1)['meta']->enabled)->toBeTrue();
});

it('offers the higher plan to who handles the payments and tells anyone else to ask, both only while the platform invites upgrades', function (bool $invites): void {
    iplTrialAndPaid();
    config(['support.mailbox' => 'support@example.test']);
    app(UpgradeInvitation::class)->set($invites);
    $payers = [blockLibraryUser(1, 'owner'), iplPayer(1)];
    $admin = iplAdmin(1);

    app(Tenancy::class)->enter(1, function () use ($payers, $admin, $invites): void {
        foreach ($payers as $payer) {
            $page = Livewire::actingAs($payer)->test(IntegrationsSettings::class)
                ->assertSeeHtml('data-state="plan-paused"')->assertDontSeeHtml('data-plan-ask');
            // the strip's own button; the locked server switch under it, tested below, has one too
            expect(str_contains(iplStrip($page->html()), 'data-plan-lock-cta'))->toBe($invites)
                ->and($page->html())->toContain('data-server-lock');
        }

        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertSeeHtml('data-state="plan-paused"')->assertDontSeeHtml('data-plan-lock-cta');
        expect(str_contains(iplStrip($page->html()), 'data-plan-ask'))->toBe($invites);
    });
})->with([true, false]);

it('locks the server switch on a plan with the tools but not the sending from the server, and says why under it', function (bool $invites): void {
    iplOwn(1, true);
    iplOwnServer(1, false);
    config(['support.mailbox' => 'support@example.test']);
    app(UpgradeInvitation::class)->set($invites);
    $payers = [blockLibraryUser(1, 'owner'), iplPayer(1)];
    $admin = iplAdmin(1);

    app(Tenancy::class)->enter(1, function () use ($payers, $admin, $invites): void {
        foreach ($payers as $payer) {
            $page = Livewire::actingAs($payer)->test(IntegrationsSettings::class)
                ->assertDontSeeHtml('data-state="plan-paused"')->assertDontSeeHtml('data-server-ask')
                ->assertSee(__('admin.int.server_locked'));
            $invites ? $page->assertSeeHtml('data-plan-lock-cta') : $page->assertDontSeeHtml('data-plan-lock-cta');
        }

        // both places that draw the switch: nothing to press, read as locked, and tied to its reason
        foreach (['int-server-lock', 'int-server-row-lock'] as $reason) {
            $switch = iplServerSwitch($page->html(), $reason);
            expect($switch)->toContain('aria-disabled="true"')->toContain('aria-checked="false"')->not->toContain('wire:click')
                ->and(substr_count($page->html(), 'id="'.$reason.'"'))->toBe(1);
        }

        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertSee(__('admin.int.server_locked'))->assertDontSeeHtml('data-plan-lock-cta');
        $invites
            ? $page->assertSeeHtml('data-server-ask')->assertSee('Muốn bật, nhờ người quản lý thanh toán của website nâng gói.')
            : $page->assertDontSeeHtml('data-server-ask');
    });
})->with([true, false]);

it('advises the server switch for a heavy page only on a plan that has it', function (bool $has): void {
    iplOwn(1, true);
    iplOwnServer(1, $has);
    $admin = iplAdmin(1);

    app(Tenancy::class)->enter(1, function () use ($admin, $has): void {
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class);
        foreach (['ga4', 'gads', 'linkedin', 'x_ads', 'reddit', 'pinterest', 'snapchat'] as $tool) {
            $page->call('toggle', $tool);
        }
        $board = $page->viewData('board');
        $server = explode(':kb', trans('admin.int.cwv_over_server'))[0];
        expect($board['kb'])->toBeGreaterThan(30);
        $has ? expect($board['hint'])->toStartWith($server)->not->toBe(__('admin.int.cwv_over_fc'))
            : expect($board['hint'])->toBe(__('admin.int.cwv_over_fc'));
    });
})->with([true, false]);

it('leaves the server switch open on a plan that has it, and to be switched off on a plan that lost it', function (): void {
    iplOwn(1, true);
    iplOwnServer(1, true);
    $admin = iplAdmin(1);

    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)
            ->assertDontSeeHtml('data-server-lock')->assertSeeHtml('wire:click="toggleServerSide"')
            ->call('toggleServerSide')->call('save')->assertHasNoErrors();
    });

    iplOwnServer(1, false);
    app(Tenancy::class)->enter(1, function () use ($admin): void {
        Livewire::actingAs($admin)->test(IntegrationsSettings::class)->assertSet('serverSide', true)
            ->assertDontSeeHtml('data-server-lock')->assertSeeHtml('wire:click="toggleServerSide"')
            ->call('toggleServerSide')->assertSet('serverSide', false)
            ->assertSeeHtml('data-server-lock')->assertDontSeeHtml('wire:click="toggleServerSide"');
    });
});

it('changes nothing on the page of a plan with the tools, and reads the plan with the settings it opens with', function (): void {
    iplTrialAndPaid();
    iplSavedForPage(2);
    $admin = iplAdmin(2);
    warmPlatformBrand(); // in production a request of the last minute has filled the shared copy of the platform's name
    warmAiProviderStates(); // likewise which AI providers may be called

    app(Tenancy::class)->enter(2, function () use ($admin): void {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = Livewire::actingAs($admin)->test(IntegrationsSettings::class);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $page->assertDontSeeHtml('data-state="plan-paused"')->assertDontSeeHtml('data-held')->assertDontSeeHtml('data-paused-chip');
        foreach (['ga4', 'meta'] as $tool) {
            expect(iplRow($page->html(), $tool))->toContain('sendTest')->toContain(e(__('admin.int.valid')));
        }
        expect(iplRow($page->html(), 'meta'))->toContain(e(__('admin.int.server_badge_title')));
        expect($page->viewData('board')['cats'])->toBe(['analytics', 'marketing'])
            ->and($page->viewData('board')['kb'])->toBeGreaterThan(0);

        // the plan's answer rides the one statement that reads the two settings the page opens with
        expect(array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'from "site_settings"') && str_contains($sql, 'integrations_allowed') && str_contains($sql, 'server_side_allowed'))))->not->toBe([])
            ->and(count($queries))->toBeLessThanOrEqual(IPL_PAGE_QUERIES);
    });
});
