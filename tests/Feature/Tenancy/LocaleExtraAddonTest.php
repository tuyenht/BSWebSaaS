<?php

use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Admin\Support\SiteFeatures;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\ChangeDefaultSiteLocale;
use App\Modules\Tenancy\Actions\ConfigureSiteLocale;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Actions\SetPlanFeatures;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Exceptions\SiteLocaleChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * «Thêm 1 ngôn ngữ cho một website»: languages bought for ONE website on top of its customer's plan
 * (`locales.extra`), and languages staff give it for free (`locales.gift`). Both ADD to the website's
 * `locales.max` (its own value, else its plan's) and to each other, and never replace it, so they stay
 * when the customer changes plan. No plan carries either; only the paid plan writes the bought ones
 * (no person, no operator command), only a super_admin gives the free ones. Every reader of the language
 * limit sums the three through Entitlement::localeLimitOf().
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();   // tenant 1 owns sites 1 (a.test) + 2 (b.test), each with Vietnamese as its default
    DB::connection('pgsql_admin')->statement('truncate users, audit_logs restart identity cascade');
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Cache::flush();
});

/** Move tenant 1 to a plan granting $locales languages, and return it. */
function lxPlan(string $key, int $locales): Plan
{
    $plan = Plan::query()->create(['key' => $key, 'name' => ucfirst($key)]);
    PlanFeature::query()->create(['plan_id' => $plan->id, 'feature_key' => 'locales.max', 'value' => $locales]);
    DB::table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);

    return $plan;
}

/** Give site $siteId its own value for $key (null = take it away), as the write path stores it. */
function lxOwn(int $siteId, string $key, ?int $value): void
{
    app(Tenancy::class)->enter($siteId, function () use ($key, $value): void {
        $value === null
            ? SiteFeature::query()->where('feature_key', $key)->delete()
            : SiteFeature::query()->updateOrCreate(['feature_key' => $key], ['value' => $value]);
    });
}

function lxLimit(int $siteId = 1): int
{
    return app(Tenancy::class)->enter($siteId, fn (): int => app(Entitlement::class)->localeLimit());
}

/** Why switching $locale on was refused at site $siteId, or null when it went through. */
function lxSwitchOn(string $locale, int $siteId = 1): ?string
{
    return app(Tenancy::class)->enter($siteId, function () use ($locale): ?string {
        try {
            app(ConfigureSiteLocale::class)->handle($locale, true, false);
        } catch (SiteLocaleChangeRejectedException $e) {
            return $e->reason;
        }

        return null;
    });
}

function lxStaff(string $role): User
{
    $user = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

it('is a site-only limit, 0 by default, that no plan carries', function (): void {
    expect(FeatureRegistry::all()['locales.extra'])->toBe(['name' => 'Ngôn ngữ mua thêm', 'kind' => 'limit', 'default' => 0, 'scope' => 'site', 'plans' => false, 'bought' => true, 'gift' => 'locales.gift'])
        ->and(FeatureRegistry::all()['locales.gift'])->toBe(['name' => 'Ngôn ngữ tặng thêm', 'kind' => 'limit', 'default' => 0, 'scope' => 'site', 'plans' => false])
        ->and(FeatureRegistry::onPlans())->not->toHaveKey('locales.extra')
        ->and(FeatureRegistry::onPlans())->not->toHaveKey('locales.gift')
        ->and(FeatureRegistry::siteOnly('locales.extra'))->toBeTrue()
        ->and(FeatureRegistry::siteOnly('locales.gift'))->toBeTrue()
        ->and(FeatureRegistry::bought('locales.extra'))->toBeTrue()
        ->and(FeatureRegistry::bought('locales.gift'))->toBeFalse()
        ->and(FeatureRegistry::boughtKeys())->toBe(['locales.extra'])
        ->and(FeatureRegistry::gift('locales.extra'))->toBe('locales.gift')
        ->and(FeatureRegistry::gift('locales.max'))->toBeNull()
        ->and(FeatureRegistry::isGift('locales.gift'))->toBeTrue()
        ->and(FeatureRegistry::isGift('locales.extra'))->toBeFalse()
        ->and(FeatureRegistry::isGift('locales.max'))->toBeFalse();

    // a plan cannot be given it, and a stray plan row adds nothing
    $plan = lxPlan('pro', 2);
    expect(fn () => app(SetPlanFeatures::class)->handle($plan, ['locales.extra' => 3]))->toThrow(FeatureChangeRejectedException::class);
    DB::connection('pgsql_admin')->table('plan_features')->insert(['plan_id' => $plan->id, 'feature_key' => 'locales.extra', 'value' => '3']);
    expect(lxLimit())->toBe(2);
});

it('changes nothing at its default: the limit is what locales.max gives', function (): void {
    expect(lxLimit())->toBe(1);   // no plan, no own value: the default language only

    lxPlan('pro', 3);
    expect(lxLimit())->toBe(3)
        ->and(app(Tenancy::class)->enter(1, fn (): bool|int => app(Entitlement::class)->featureValue('locales.max')))->toBe(3);
});

it('adds the bought languages to the plan, for that website only', function (): void {
    lxPlan('pro', 2);
    lxOwn(1, 'locales.extra', 1);

    expect(lxLimit(1))->toBe(3)
        ->and(lxLimit(2))->toBe(2);
});

it('keeps the bought languages on top when the customer changes plan', function (): void {
    lxPlan('pro', 3);
    lxOwn(1, 'locales.extra', 2);
    expect(lxLimit())->toBe(5);

    lxPlan('small', 1);   // the customer moves down: the add-on stays, added to the new plan
    expect(lxLimit())->toBe(3);

    lxPlan('big', 5);     // and up
    expect(lxLimit())->toBe(7);
});

it('adds the given languages to the plan and to the bought ones, for that website only', function (): void {
    lxPlan('pro', 2);
    lxOwn(1, 'locales.gift', 3);
    expect(lxLimit(1))->toBe(5)->and(lxLimit(2))->toBe(2);

    // gift 3 + bought 1: four on top of the plan
    lxOwn(1, 'locales.extra', 1);
    expect(lxLimit(1))->toBe(6)
        ->and(Entitlement::localeLimitOf(2, 1, 3))->toBe(6)
        // never fewer than the default language, and a part below 0 adds nothing
        ->and(Entitlement::localeLimitOf(0, -1, -2))->toBe(1);

    // the customer moves down: both stay
    lxPlan('small', 1);
    expect(lxLimit(1))->toBe(5);
});

it('adds on top of a website\'s own locales.max too', function (): void {
    lxPlan('pro', 2);
    lxOwn(1, 'locales.max', 4);
    expect(lxLimit())->toBe(4);

    lxOwn(1, 'locales.extra', 1);
    expect(lxLimit())->toBe(5);

    // an own locales.max of 0 still lets the default language be: at least one, plus the bought ones
    lxOwn(1, 'locales.max', 0);
    expect(lxLimit())->toBe(2);
});

it('costs no more queries than reading locales.max alone', function (): void {
    lxPlan('pro', 2);
    lxOwn(1, 'locales.extra', 1);
    lxOwn(1, 'locales.gift', 1);

    [$plain, $limit] = app(Tenancy::class)->enter(1, fn (): array => [
        countQueries(fn () => app(Entitlement::class)->featureValue('locales.max')),
        countQueries(fn () => app(Entitlement::class)->localeLimit()),
    ]);

    expect($limit)->toBe($plain);
});

it('refuses to switch a language on past the plan plus the bought languages', function (): void {
    lxPlan('pro', 2);
    expect(lxSwitchOn('en'))->toBeNull()
        ->and(lxSwitchOn('ja'))->toBe('limit_reached');

    lxOwn(1, 'locales.extra', 1);
    expect(lxSwitchOn('ja'))->toBeNull()
        ->and(lxSwitchOn('ko'))->toBe('limit_reached')
        ->and(app(Tenancy::class)->enter(1, fn (): int => DB::table('site_locales')->where('enabled', true)->count()))->toBe(3);

    // and past the given ones too
    lxOwn(1, 'locales.gift', 1);
    expect(lxSwitchOn('ko'))->toBeNull()
        ->and(lxSwitchOn('zh'))->toBe('limit_reached');
});

it('counts the bought languages when it previews a plan change', function (): void {
    lxPlan('pro', 3);
    $small = Plan::query()->create(['key' => 'small', 'name' => 'Small']);
    PlanFeature::query()->create(['plan_id' => $small->id, 'feature_key' => 'locales.max', 'value' => 1]);
    PlanFeature::query()->create(['plan_id' => $small->id, 'feature_key' => 'sites.max', 'value' => 5]);
    expect(lxSwitchOn('en', 1))->toBeNull()->and(lxSwitchOn('ja', 1))->toBeNull()   // A: three languages
        ->and(lxSwitchOn('en', 2))->toBeNull()->and(lxSwitchOn('ja', 2))->toBeNull(); // B: three languages
    lxOwn(1, 'locales.extra', 2);   // A bought two: it keeps all three on the smaller plan

    $preview = app(PlanChangePreview::class);
    $usage = $preview->usage(Site::query()->orderBy('id')->get(['id', 'name']));
    $over = $preview->overages(2, $usage, $preview->values([$small->id])[$small->id]);

    expect(array_column($usage, 'locales_extra'))->toBe([2, 0])
        ->and(array_column($usage, 'locales_gift'))->toBe([0, 0])
        ->and($over)->toBe([__('admin.customers_dlg_over_limit', ['site' => 'B', 'used' => __('admin.customers_usage_locales', ['n' => 3]), 'max' => '1'])]);

    // B is given two: it keeps all three too
    lxOwn(2, 'locales.gift', 2);
    $usage = $preview->usage(Site::query()->orderBy('id')->get(['id', 'name']));
    expect(array_column($usage, 'locales_gift'))->toBe([0, 2])
        ->and($preview->overages(2, $usage, $preview->values([$small->id])[$small->id]))->toBe([]);
    lxOwn(2, 'locales.gift', null);

    // with one bought language A is over too, and the line names the limit it would have: 1 + 1
    lxOwn(1, 'locales.extra', 1);
    $usage = $preview->usage(Site::query()->orderBy('id')->get(['id', 'name']));
    expect($preview->overages(2, $usage, $preview->values([$small->id])[$small->id]))
        ->toContain(__('admin.customers_dlg_over_limit', ['site' => 'A', 'used' => __('admin.customers_usage_locales', ['n' => 3]), 'max' => '2']));
});

it('lets only a super_admin give languages to a website, and nobody set the bought ones by hand', function (): void {
    $site = Site::query()->findOrFail(1);
    $granter = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $granter->givePermissionTo('platform.entitlements.manage'));
    app(PlatformAccess::class)->forgetMemo();

    expect(fn () => app(SiteFeatures::class)->override($granter, $site, 'locales.gift', 2, 'Tặng'))->toThrow(AuthorizationException::class)
        ->and(fn () => app(SiteFeatures::class)->override(lxStaff('billing'), $site, 'locales.gift', 2, 'Tặng'))->toThrow(AuthorizationException::class)
        ->and(lxLimit())->toBe(1);

    $super = lxStaff('super_admin');
    app(SiteFeatures::class)->override($super, $site, 'locales.gift', 2, 'Tặng 2 ngôn ngữ');
    expect(lxLimit())->toBe(3);

    // what the customer pays for is never a person's to write or take away, a super_admin's included
    $refused = function (Closure $write): ?string {
        try {
            $write();
        } catch (FeatureChangeRejectedException $e) {
            return $e->reason;
        }

        return null;
    };
    lxOwn(1, 'locales.extra', 1);   // as the paid plan writes it
    expect($refused(fn () => app(SiteFeatures::class)->override($super, $site, 'locales.extra', 2, 'Khách mua thêm 2 ngôn ngữ')))->toBe('bought_only')
        ->and($refused(fn () => app(SiteFeatures::class)->clear($super, $site, 'locales.extra')))->toBe('bought_only')
        ->and($refused(fn () => app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('locales.extra', 2, null, OverrideSiteFeature::CONSOLE_REASON))))->toBe('bought_only')
        ->and($refused(fn () => app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('locales.extra', null))))->toBe('bought_only')
        ->and($refused(fn () => app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->adopt('locales.extra', 'x'))))->toBe('bought_only')
        ->and(lxLimit())->toBe(4)
        ->and(AuditLog::query()->where('action', 'tenancy.site.feature_overridden')->count())->toBe(1);
});

it('lets the operator give languages from the console, and refuses the bought ones with the gift key to use', function (): void {
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'locales.extra', 'value' => '2'])
        ->expectsOutputToContain('bought_only')
        ->expectsOutputToContain('locales.gift')
        ->assertFailed();
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'locales.extra', '--clear' => true])->expectsOutputToContain('bought_only')->assertFailed();
    expect(lxLimit(1))->toBe(1);

    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'locales.gift', 'value' => '2'])->assertSuccessful();
    expect(lxLimit(1))->toBe(3)->and(lxLimit(2))->toBe(1);

    $this->artisan('site:locale', ['host' => 'a.test'])->expectsOutputToContain('Language limit: 3')->assertSuccessful();

    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => 'locales.gift', '--clear' => true])->assertSuccessful();
    expect(lxLimit(1))->toBe(1);
});

/** Why making $locale the default at site 1 was refused, or null when it went through. */
function lxMakeDefault(string $locale, bool $oldOn = true): ?string
{
    return app(Tenancy::class)->enter(1, function () use ($locale, $oldOn): ?string {
        try {
            app(ChangeDefaultSiteLocale::class)->handle($locale, $oldOn);
        } catch (SiteLocaleChangeRejectedException $e) {
            return $e->reason;
        }

        return null;
    });
}

it('lets a new default keep the old language on when the bought languages make room for both', function (): void {
    lxPlan('one', 1);
    expect(lxMakeDefault('en'))->toBe('limit_reached');

    lxOwn(1, 'locales.extra', 1);
    expect(lxMakeDefault('en'))->toBeNull()
        ->and(app(Tenancy::class)->enter(1, fn (): int => DB::table('site_locales')->where('enabled', true)->count()))->toBe(2);
});

it('lets a new default replace the old language when the own-website limit is 0', function (): void {
    lxPlan('one', 1);
    lxOwn(1, 'locales.max', 0);

    expect(lxMakeDefault('en', false))->toBeNull()
        ->and(app(Tenancy::class)->enter(1, fn (): string => (string) DB::table('site_locales')->where('is_default', true)->value('locale')))->toBe('en');
});
