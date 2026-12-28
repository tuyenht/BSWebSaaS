<?php

use App\Modules\Admin\Livewire\Platform\Audit\Index as AuditIndex;
use App\Modules\Admin\Livewire\Platform\Plans\Edit;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Admin\Support\Customers\PlanChangePreview;
use App\Modules\Admin\Support\Plans\PlanCatalog;
use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Admin\Support\SiteFeatures;
use App\Modules\Admin\Support\Sites\SiteFeatureRows;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * The AI per-website switch (FeatureRegistry::AI_PER_WEBSITE) is a plan value only the sales catalog
 * writes (Billing's plan derivation). Staff never see it — no plan screen, customer or website page,
 * preview, report or audit entry lists or names it — and nothing they do writes or drops it: a hand-set
 * plan's save keeps what is stored, a copy does not carry it, the console refuses it, and no website
 * holds its own.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // customer 1 with websites A (1, a.test) and B (2, b.test)
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    Cache::flush();
});

function ipvStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** A hand-set plan granting 2 websites with the switch stored as $switch, customer 1 and its websites on it. */
function ipvPlan(bool $switch): Plan
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId([
        'key' => 'ipv-'.strtolower((string) Str::ulid()), 'name' => 'Nội bộ', 'is_active' => true, 'sort_order' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $admin->table('plan_features')->insert([
        ['plan_id' => $plan, 'feature_key' => 'sites.max', 'value' => '2'],
        ['plan_id' => $plan, 'feature_key' => FeatureRegistry::AI_PER_WEBSITE, 'value' => $switch ? 'true' : 'false'],
    ]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    $admin->table('sites')->update(['plan_id' => $plan]);

    return Plan::query()->findOrFail($plan);
}

/** @return array<string, string> the plan's stored table, as stored */
function ipvStored(int $plan): array
{
    return DB::table('plan_features')->where('plan_id', $plan)->orderBy('feature_key')->pluck('value', 'feature_key')->all();
}

it('never lists the switch on a staff screen, in a preview or in a report', function (): void {
    $plan = ipvPlan(true);
    $key = FeatureRegistry::AI_PER_WEBSITE;
    $name = FeatureRegistry::all()[$key]['name'];
    $preview = app(PlanChangePreview::class);
    $host = 'http://'.config('tenancy.platform_host');
    $staff = ipvStaff('super_admin');
    $tenant = (string) Str::ulid();
    $site = (string) Str::ulid();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['ulid' => $tenant]);
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['ulid' => $site]);

    // the lists every screen and preview draws from
    expect(FeatureRegistry::internal($key))->toBeTrue()
        ->and(FeatureRegistry::listed())->not->toHaveKey($key)
        ->and(FeatureRegistry::onPlans())->not->toHaveKey($key)
        ->and(FeatureRegistry::siteOnly($key))->toBeFalse()
        ->and(PlanCatalog::grantsOf($plan))->toBe(['sites.max' => 2])
        ->and(PlanCatalog::effective(PlanCatalog::grantsOf($plan)))->not->toHaveKey($key)
        ->and($preview->values([$plan->id])[$plan->id])->not->toHaveKey($key)
        ->and(array_column($preview->diff([], [$key => true]), 'key'))->not->toContain($key)
        ->and(array_column(app(SiteFeatureRows::class)->rows(Site::query()->findOrFail(1), $plan->id, $plan->id), 'key'))->not->toContain($key);

    // the pages: plan list and plan, customer, website features
    foreach (['/plans', '/plans/'.$plan->key, '/tenants/'.$tenant, '/sites/'.$site.'?tab=tinh-nang'] as $path) {
        $this->actingAs($staff)->get($host.$path)->assertOk()->assertDontSee($name)->assertDontSee($key);
    }
    // the console report of a website's features
    $this->artisan('site:feature', ['host' => 'a.test'])->doesntExpectOutputToContain($key)->assertSuccessful();
});

it('keeps the stored switch when staff save a hand-set plan, and refuses one that changes it', function (bool $switch): void {
    $plan = ipvPlan($switch);
    $staff = ipvStaff('billing');
    $stored = $switch ? 'true' : 'false';

    // the plan screen: what staff see is saved, the switch stays as stored
    Livewire::actingAs($staff)->test(Edit::class, ['key' => $plan->key])
        ->set('features.sites__max', '3')
        ->call('save')
        ->assertHasNoErrors();
    expect(ipvStored($plan->id))->toBe([FeatureRegistry::AI_PER_WEBSITE => $stored, 'sites.max' => '3']);

    // the whole table written another way leaves it alone too; giving it the value it holds changes nothing
    app(PlatformPlans::class)->setFeatures($staff, $plan, ['sites.max' => 4]);
    app(PlatformPlans::class)->setFeatures($staff, $plan, ['sites.max' => 4, FeatureRegistry::AI_PER_WEBSITE => $switch]);
    expect(ipvStored($plan->id))->toBe([FeatureRegistry::AI_PER_WEBSITE => $stored, 'sites.max' => '4'])
        ->and(fn () => app(PlatformPlans::class)->setFeatures($staff, $plan, ['sites.max' => 5, FeatureRegistry::AI_PER_WEBSITE => ! $switch]))
        ->toThrow(FeatureChangeRejectedException::class, 'unknown_feature')
        ->and(ipvStored($plan->id))->toBe([FeatureRegistry::AI_PER_WEBSITE => $stored, 'sites.max' => '4']);

    // the console's plan command neither
    $this->artisan('platform:plan', ['plan' => $plan->key, 'feature' => 'sites.max', 'value' => '6'])->assertSuccessful();
    expect(ipvStored($plan->id))->toBe([FeatureRegistry::AI_PER_WEBSITE => $stored, 'sites.max' => '6']);

    // a copy is set by hand: it does not carry the catalog's switch
    $copy = app(PlatformPlans::class)->duplicate($staff, $plan, 'Bản sao');
    expect(ipvStored($copy->id))->toBe(['sites.max' => '6']);
})->with(['stored on' => [true], 'stored off' => [false]]);

it('refuses a website its own value of the switch, and the console a plan\'s', function (): void {
    ipvPlan(true);
    $site = Site::query()->findOrFail(1);

    expect(fn () => app(SiteFeatures::class)->override(ipvStaff('super_admin'), $site, FeatureRegistry::AI_PER_WEBSITE, false, 'thử'))
        ->toThrow(FeatureChangeRejectedException::class);
    $this->artisan('site:feature', ['host' => 'a.test', 'feature' => FeatureRegistry::AI_PER_WEBSITE, 'value' => 'off'])->assertFailed();
    $this->artisan('platform:plan', ['plan' => Plan::query()->value('key'), 'feature' => FeatureRegistry::AI_PER_WEBSITE, 'value' => 'off'])->assertFailed();

    expect(DB::connection('pgsql_admin')->table('site_features')->where('feature_key', FeatureRegistry::AI_PER_WEBSITE)->count())->toBe(0);
});

it('leaves the switch out of the console\'s plan list, and refuses to set or clear it there without an audit row', function (array $args): void {
    $plan = ipvPlan(true);
    $key = FeatureRegistry::AI_PER_WEBSITE;

    $this->artisan('platform:plan')->expectsOutputToContain($plan->key)->doesntExpectOutputToContain($key)->assertSuccessful();
    $this->artisan('platform:plan', ['plan' => $plan->key, 'feature' => $key, ...$args])
        ->expectsOutputToContain('internal_feature')
        ->assertFailed();

    expect(ipvStored($plan->id))->toBe([$key => 'true', 'sites.max' => '2'])
        ->and(DB::connection('pgsql_admin')->table('audit_logs')->count())->toBe(0);
})->with([
    'set off' => [['value' => 'off']],
    'set on (what it holds)' => [['value' => 'on']],
    'cleared' => [['--clear' => true]],
]);

it('never names the switch in the audit log, nor finds a row by its name', function (): void {
    $key = FeatureRegistry::AI_PER_WEBSITE;
    $name = FeatureRegistry::all()[$key]['name'];
    AuditLog::query()->create(['action' => 'tenancy.site.feature_overridden', 'actor_label' => 'x@example.test', 'site_id' => 1, 'meta' => ['feature' => $key, 'value' => true]]);
    AuditLog::query()->create(['action' => 'tenancy.site.feature_overridden', 'actor_label' => 'x@example.test', 'site_id' => 1, 'meta' => ['feature' => 'locales.max', 'value' => 3]]);
    $rows = AuditLog::query()->orderBy('id')->get();

    expect((new AuditEntryView([], 'BS'))->target($rows[0]))->toBe('')
        ->and((new AuditEntryView([], 'BS'))->target($rows[1]))->toBe(PlanFeatureText::name('locales.max'));

    $page = Livewire::actingAs(ipvStaff('support'))->test(AuditIndex::class)
        ->assertDontSee($name)->assertDontSee($key)
        ->call('openDetail', $rows[0]->ulid)
        ->assertDontSee($name)->assertDontSee($key)
        ->call('closeDetail')
        ->set('q', VietnameseFold::text($name));
    expect(collect($page->viewData('rows'))->pluck('id')->all())->not->toContain($rows[0]->id);
});
