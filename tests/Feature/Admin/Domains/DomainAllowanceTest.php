<?php

use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Admin\Support\Plans\PlanImpact;
use App\Modules\Admin\Support\Plans\WebsitePlanUsage;
use App\Modules\Admin\Support\Sites\SiteFeatureRows;
use App\Modules\Admin\Support\Sites\SiteNearLimits;
use App\Modules\Tenancy\Actions\AttachDomain;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainGroups;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteFeature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * How many domain names a website uses of its plan's limit is one figure (DomainAllowance): the step that
 * adds a name refuses by it, and the website's own pages, the console's rows, the preview of another plan,
 * the plan editor's warning (which counts in SQL) and the list of websites near a limit all show it.
 */

beforeEach(function (): void {
    seedTenancy(); // customer T1 (id 1) with websites A (id 1) and B (id 2)
    deleteAllPlans();
    app()->setLocale('vi');
    Cache::flush();
    config(['tenancy.custom_domains.target' => 'target.platform.test', 'tenancy.base_domains' => ['platform.test']]);
    $admin = DB::connection('pgsql_admin');
    $this->plan = (int) $admin->table('plans')->insertGetId(['key' => 'names', 'name' => 'Names', 'is_active' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $this->plan, 'feature_key' => 'custom_domains.max', 'value' => json_encode(9)]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $this->plan]);
});

/** Why website A may not add one more name on a limit of $limit; null when it was added. */
function daRefused(int $limit): ?string
{
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'custom_domains.max'], ['value' => $limit]));

    try {
        app(Tenancy::class)->enter(1, fn (): array => app(AttachDomain::class)->handle('them-moi.vn'));
    } catch (DomainChangeRejectedException $e) {
        return $e->reason;
    }

    return null;
}

it('counts a website\'s names the same wherever they are counted', function (array $names, int $used, int $needs): void {
    $admin = DB::connection('pgsql_admin');
    if (in_array(true, $names, true)) {
        $admin->table('domains')->where('site_id', 1)->update(['is_primary' => false]);
    }
    foreach ($names as $host => $primary) {
        $admin->table('domains')->insert(['site_id' => 1, 'hostname' => $host, 'kind' => 'custom', 'is_primary' => $primary, 'created_at' => now(), 'updated_at' => now()]);
    }
    $site = Site::query()->findOrFail(1);
    $inSite = fn (Closure $read): mixed => app(Tenancy::class)->enter(1, $read);

    // the website's own pages
    expect(app(DomainGroups::class)->used(1))->toBe($used)
        ->and($inSite(fn (): int => app(DomainGroups::class)->forSite(1)->used))->toBe($used)
        ->and(collect($inSite(fn (): array => app(WebsitePlanUsage::class)->read(false))['limits'])->firstWhere('key', 'domains')['text'])->toBe("{$used} / 9");

    // the console: the website's rows, and the preview of another plan
    expect(collect(app(SiteFeatureRows::class)->rows($site, $this->plan, $this->plan))->firstWhere('key', 'custom_domains.max')['used'])->toBe($used)
        ->and(app(PlanChangePreview::class)->usage(Site::query()->whereKey(1)->get())[0]['domains'])->toBe($used);

    // the plan editor's warning: touched one under the count, untouched at it
    $impact = fn (int $limit): array => app(PlanImpact::class)->lines($this->plan, ['custom_domains.max' => $limit]);
    expect($impact($used - 1))->toBe(['custom_domains.max' => __('admin.plans_impact_limit', ['customers' => 1, 'sites' => 1, 'list' => "A — {$used} tên miền riêng"])])
        ->and($impact($used))->toBe([]);

    // near a limit: all of it used, and more than one
    $admin->table('plan_features')->where('plan_id', $this->plan)->update(['value' => json_encode($used)]);
    $inSite(fn () => app(SiteNearLimits::class)->refresh(1));
    expect($admin->table('site_near_limits')->where('site_id', 1)->where('feature_key', 'custom_domains.max')->value('used'))->toBe($used > 1 ? $used : null);

    // the step that adds: refused one under the limit that takes the count with the new name, added at it
    expect(daRefused($needs - 1))->toBe('limit_reached')
        ->and(daRefused($needs))->toBeNull()
        ->and(app(DomainGroups::class)->used(1))->toBe($needs);
})->with([
    'one name, the website on its subdomain' => [['mot.vn' => false], 1, 2],
    'the website runs on its one name' => [['mot.vn' => true, 'www.mot.vn' => false], 1, 1],
    'the old name and its www. kept beside the new one' => [['cu.vn' => false, 'www.cu.vn' => false, 'moi.vn' => true, 'www.moi.vn' => false], 1, 2],
    'two names, the website on its subdomain' => [['mot.vn' => false, 'www.hai.vn' => false], 2, 3],
    'three names, one of them running at its www. spelling' => [['mot.vn' => false, 'www.mot.vn' => true, 'hai.vn' => false, 'www.ba.vn' => false], 2, 3],
]);
