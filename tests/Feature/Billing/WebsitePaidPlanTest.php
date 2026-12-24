<?php

use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\SiteComposition;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Actions\KeepSiteFeatures;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 * A website paying for a plan of its own: SetSitePlan puts the plan on the website (one history row naming
 * it, the storefront told), a staff change of the customer's plan leaves such a website on the plan it
 * pays for and one nobody pays for on the free plan (ChangeCustomerPlan through SitePlanHolder), while an
 * ordinary website follows whatever its order does, and what a
 * custom plan's set in force gives one website is written as its own feature values (SiteComposition),
 * the languages bought on top added to what the plan gives and to the ones staff gave (`locales.gift`). Run with the tenant assertion strict, on the
 * starting catalog with the plans lpk and biz open.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    wppReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
});

afterEach(function (): void {
    wppReset();
});

function wppReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function wppStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function wppPlan(string $key): Plan
{
    return Plan::query()->where('key', $key)->firstOrFail();
}

/** Website $site's plan subscription on $code, active (written as a paid one will be) or pending; its id. */
function wppPaying(int $site, string $code = 'plan.biz', string $status = 'active'): int
{
    $item = (int) DB::table('billing_items')->where('code', $code)->value('id');
    $running = $status !== 'pending';

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => $site, 'item_id' => $item, 'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly',
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')
            ->orderByDesc('effective_from')->value('id'),
        'status' => $status, 'current_period_start' => $running ? now()->subDays(3) : null, 'current_period_end' => $running ? now()->addDays(27) : null,
    ]);
}

/** Website A's custom plan of $features, opened, its checkout paid and the subscription running; its id. */
function wppCustomRunning(array $features): int
{
    $opened = app(OpenCheckout::class)->composition(wppStaff(), 'SITEA000000000000000000001', $features, null, 'monthly', 'https://a.test/admin/thanh-toan');
    DB::table('billing_checkouts')->where('ulid', $opened->ulid)->update([
        'status' => 'paid', 'gateway_ref' => 'FT26345B', 'received_vnd' => $opened->amountVnd, 'paid_at' => now(), 'applied_at' => now(),
    ]);
    $id = (int) DB::table('subscriptions')->where('site_id', 1)->value('id');
    DB::table('subscriptions')->where('id', $id)->update(['status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);

    return $id;
}

/** @return array<string, array{0: bool|int, 1: string|null, 2: int|null}> website $site's own values: key => [value, reason, set_by] */
function wppOwn(int $site): array
{
    return app(Tenancy::class)->enter($site, fn (): array => DB::table('site_features')->orderBy('feature_key')->get(['feature_key', 'value', 'reason', 'set_by'])
        ->mapWithKeys(fn (object $r): array => [$r->feature_key => [json_decode((string) $r->value), $r->reason, $r->set_by === null ? null : (int) $r->set_by]])->all());
}

function wppLocaleLimit(int $site): int
{
    app()->forgetScopedInstances();

    return app(Tenancy::class)->enter($site, fn (): int => app(Entitlement::class)->localeLimit());
}

it('puts a plan on one website: one history row naming it, the storefront told, nothing when it is on it already', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $biz = wppPlan('biz');

    $was = app(SetSitePlan::class)->handle(2, $biz->id, 'Website B trả gói Doanh nghiệp');

    $row = TenantHistory::query()->sole();
    expect($was)->toBeNull()
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([null, $biz->id])
        ->and(DB::table('tenants')->value('plan_id'))->toBeNull()
        ->and([$row->tenant_id, $row->kind, $row->from_plan_id, $row->to_plan_id, $row->reason, $row->actor_user_id, $row->meta])
        ->toBe([1, TenantHistory::KIND_PLAN_CHANGED, null, $biz->id, 'Website B trả gói Doanh nghiệp', null, ['site' => 'SITEB000000000000000000001', 'site_name' => 'B']]);
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);
    Event::assertDispatched(PublicSiteChanged::class, fn (PublicSiteChanged $e): bool => $e->siteId === 2);

    expect(app(SetSitePlan::class)->handle(2, $biz->id, 'Bấm lại'))->toBe($biz->id)
        ->and(TenantHistory::query()->count())->toBe(1);
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);

    // the paid plan ends: back on the customer's plan (none), one more row
    expect(app(SetSitePlan::class)->backToCustomer(2, 'Hết hạn gói website B'))->toBe($biz->id)
        ->and(DB::table('sites')->where('id', 2)->value('plan_id'))->toBeNull()
        ->and(TenantHistory::query()->orderByDesc('id')->firstOrFail()->to_plan_id)->toBeNull();
    Event::assertDispatchedTimes(PublicSiteChanged::class, 2);
});

it('leaves a website paying for its own plan on it when staff change the customer\'s plan, and says so', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $biz = wppPlan('biz');
    $lpk = wppPlan('lpk');
    wppPaying(2);
    app(SetSitePlan::class)->handle(2, $biz->id, 'Website B trả gói Doanh nghiệp');

    $change = app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $lpk, 'Ký hợp đồng');

    expect($change->was)->toBeNull()
        ->and($change->keptSites)->toBe(['SITEB000000000000000000001'])
        ->and(DB::table('tenants')->value('plan_id'))->toBe($lpk->id)
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$lpk->id, $biz->id]);
    // the website kept on its plan shows the same: only A is told
    expect(collect(Event::dispatched(PublicSiteChanged::class))->map(fn (array $e): int => $e[0]->siteId)->all())->toBe([2, 1]);

    // its paid plan over, and left on the free plan while its customer's is another: it stays there, paused,
    // and is named as such, by the console too
    $free = wppPlan('free');
    DB::table('subscriptions')->update(['status' => 'cancelled']);
    app(SetSitePlan::class)->handle(2, $free->id, 'Website B về gói miễn phí');
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['status' => 'paused']);
    $back = app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $biz, 'Nâng gói');
    expect($back->was)->toBe($lpk->id)->and($back->keptSites)->toBe([])
        ->and($back->freeSites)->toBe(['SITEB000000000000000000001'])
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$biz->id, $free->id])
        ->and(DB::table('sites')->where('id', 2)->value('status'))->toBe('paused');
    $this->artisan('platform:plan', ['plan' => 'lpk', '--assign-to' => 'a.test', '--reason' => 'Đổi gói'])
        ->expectsOutput('1 website(s) stay on the free plan until they are paid for: SITEB000000000000000000001')
        ->assertSuccessful();
    expect(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$lpk->id, $free->id])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', 'provisioning.customer.plan_changed')->value('meta'), true)['free_sites'] ?? null)
        ->toBe(['SITEB000000000000000000001']);

    // carrying no plan at all, it takes its customer's as every website does
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['plan_id' => null]);
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $biz, 'Đổi gói');
    expect(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$biz->id, $biz->id]);
});

it('moves an ordinary website with its customer\'s plan at once, down and up, while an order for it is still to be paid', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->where('key', 'free')->update(['is_active' => true]);
    [$free, $lpk, $biz] = [wppPlan('free'), wppPlan('lpk'), wppPlan('biz')];
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $lpk, 'Ký hợp đồng');
    wppPaying(2, 'plan.biz', 'pending');
    $admin->table('sites')->update(['last_admin_seen_at' => now()->subDays(200)]);

    // the customer pays no more: nobody pays for the website either, and its idle days start now
    $down = app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $free, 'Hết hợp đồng');
    expect([$down->keptSites, $down->freeSites])->toBe([[], []])
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$free->id, $free->id])
        ->and(now()->diffInMinutes((string) DB::table('sites')->where('id', 2)->value('last_admin_seen_at'), true))->toBeLessThan(5);

    $admin->table('sites')->where('id', 2)->update(['status' => 'paused']);
    $up = app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $biz, 'Ký lại');
    expect([$up->keptSites, $up->freeSites])->toBe([[], []])
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$biz->id, $biz->id])
        ->and(DB::table('sites')->where('id', 2)->value('status'))->toBe('active')
        ->and(DB::table('subscriptions')->value('status'))->toBe('pending');

    // left on a stale plan, it is drift like any other, its order or not
    $admin->table('sites')->where('id', 2)->update(['plan_id' => $lpk->id]);
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
        ->expectsOutput("Resynced 1 website(s) to their customer's plan; drift 0.")
        ->assertSuccessful();
    expect(DB::table('sites')->where('id', 2)->value('plan_id'))->toBe($biz->id);
});

it('never counts a website nobody pays for, left on the free plan, as drift, nor moves it with --resync, and tells how many there are', function (): void {
    $lpk = wppPlan('lpk');
    $free = wppPlan('free');
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $lpk, 'Ký hợp đồng');
    app(SetSitePlan::class)->handle(2, $free->id, 'Website B hết gói trả phí');
    $apart = "1 website(s) stand apart from their customer's plan: 0 pay for their own, 1 on the free plan until paid for.";

    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 0 website(s); already set 2; no plan 0; drift 0.')->expectsOutput($apart)->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true, '--dry-run' => true])->expectsOutput($apart)->expectsOutput('0')->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
        ->expectsOutput("Resynced 0 website(s) to their customer's plan; drift 0.")->expectsOutput($apart)
        ->assertSuccessful();
    expect(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$lpk->id, $free->id]);

    // on a customer with no plan at all it stays too
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), null, 'Hết hợp đồng');
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])->expectsOutput($apart)->assertSuccessful();
    expect(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([null, $free->id]);
});

it('counts a website on the plan it pays for under a customer on another, and one waiting to pay, and a rise asks notice', function (): void {
    $lpk = wppPlan('lpk');
    $biz = wppPlan('biz');
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $lpk, 'Ký hợp đồng');
    $item = fn (string $code): object => DB::table('billing_items')->where('code', $code)->firstOrFail();
    $ids = fn (string ...$codes): array => array_map(fn (string $code): int => (int) $item($code)->id, $codes);
    $staff = wppStaff();

    expect(Catalog::withCustomers($ids('plan.lpk', 'plan.biz', 'plan.ind')))->toBe($ids('plan.lpk'));

    // B pays for Doanh nghiệp of its own while its customer stays on Landing page; A waits to pay for ind
    wppPaying(2);
    app(SetSitePlan::class)->handle(2, $biz->id, 'Website B trả gói Doanh nghiệp');
    wppPaying(1, 'plan.ind', 'pending');

    expect(DB::table('tenants')->value('plan_id'))->toBe($lpk->id)
        ->and(Catalog::withCustomers($ids('plan.lpk', 'plan.biz', 'plan.ind')))->toBe($ids('plan.lpk', 'plan.biz', 'plan.ind'));

    $this->artisan('billing:reconcile-counters')->assertSuccessful();
    expect(DB::table('billing_item_counters as c')->join('billing_items as b', 'b.id', '=', 'c.item_id')
        ->whereIn('b.code', ['plan.lpk', 'plan.biz', 'plan.ind'])->orderBy('b.code')->pluck('c.active_count', 'b.code')->all())
        ->toBe(['plan.biz' => 1, 'plan.ind' => 1, 'plan.lpk' => 1]);   // A on lpk and waiting for ind, B on biz (once, paying for it)

    // a renewal rise of the plan B pays for reaches B: it needs the notice
    $reason = null;
    try {
        app(SchedulePrice::class)->handle($staff, 'plan.biz', ['price_vnd' => 349_000]);
    } catch (CatalogChangeRejected $e) {
        $reason = $e->reason;
    }
    expect($reason)->toBe('notice');
});

it('never counts a website paying for its own plan as drift, nor moves it with --resync', function (): void {
    $lpk = wppPlan('lpk');
    $biz = wppPlan('biz');
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $lpk, 'Ký hợp đồng');
    wppPaying(2);
    app(SetSitePlan::class)->handle(2, $biz->id, 'Website B trả gói Doanh nghiệp');
    // A was left on a plan that is not its customer's, and pays for none: that one is drift
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => $biz->id]);

    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 0 website(s); already set 2; no plan 0; drift 1.')
        ->assertFailed();
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true, '--dry-run' => true])->expectsOutput('1')->assertSuccessful();
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
        ->expectsOutput("Resynced 1 website(s) to their customer's plan; drift 0.")
        ->assertSuccessful();

    expect(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$lpk->id, $biz->id]);
    $this->artisan('tenancy:backfill-site-plans')
        ->expectsOutput('Filled 0 website(s); already set 2; no plan 0; drift 0.')
        ->expectsOutput("1 website(s) stand apart from their customer's plan: 1 pay for their own, 0 on the free plan until paid for.")
        ->assertSuccessful();
});

it('writes what a running custom plan gives its website, the languages bought on top added to the plan\'s', function (): void {
    $biz = wppPlan('biz');
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $biz, 'Ký hợp đồng');
    $planLanguages = wppLocaleLimit(1);
    $subscription = wppCustomRunning(['feature.intro' => 1, 'feature.news' => 1, 'feature.lang' => 1]);

    $done = app(SiteComposition::class)->run($subscription);

    $own = wppOwn(1);
    expect($done['cleared'])->toBe([])->and($done['kept'])->toBe([])
        ->and($own)->toMatchArray([
            'locales.extra' => [1, SiteComposition::REASON, null],
            'site.pages_max' => [30, SiteComposition::REASON, null],
            'media.storage_mb' => [5000, SiteComposition::REASON, null],
            'users.max' => [10, SiteComposition::REASON, null],
            'sections.news' => [true, SiteComposition::REASON, null],
            'module.contacts' => [true, SiteComposition::REASON, null],   // included in every plan
        ])
        // the plan's languages stay the plan's: the one bought is added, never a replacement
        ->and($own)->not->toHaveKey('locales.max')
        ->and(wppLocaleLimit(1))->toBe($planLanguages + 1)
        // nothing customer-wide or the catalog's own is ever a website's
        ->and(array_intersect(array_keys($own), ['ai.words_monthly', 'ai.images_monthly', 'sites.max', 'ai.quota_per_website']))->toBe([])
        ->and(wppOwn(2))->toBe([])
        ->and(TenantHistory::query()->where('kind', TenantHistory::KIND_FEATURE_OVERRIDDEN)->count())->toBe(count($done['written']));

    // applied again: nothing changes, nothing recorded
    $rows = TenantHistory::query()->count();
    expect(app(SiteComposition::class)->run($subscription))->toBe(['written' => [], 'cleared' => [], 'kept' => []])
        ->and(TenantHistory::query()->count())->toBe($rows);
});

it('keeps a value staff gave by hand, takes over one kept while the customer had no plan, adds the languages given to the ones bought, and keeps the gift when the plan stops', function (): void {
    $staff = wppStaff();
    $planLanguages = wppLocaleLimit(1);
    app(Tenancy::class)->enter(1, function () use ($staff): void {
        app(OverrideSiteFeature::class)->handle('media.storage_mb', 100, (int) $staff->getKey(), 'Giới hạn theo hợp đồng riêng');
        app(OverrideSiteFeature::class)->handle('sections.news', true, null, KeepSiteFeatures::REASON);
        app(OverrideSiteFeature::class)->handle('locales.gift', 3, (int) $staff->getKey(), 'Tặng ba ngôn ngữ');
    });
    $subscription = wppCustomRunning(['feature.intro' => 1, 'feature.news' => 1, 'feature.lang' => 1]);

    $done = app(SiteComposition::class)->run($subscription);

    $own = wppOwn(1);
    $gift = [3, 'Tặng ba ngôn ngữ', (int) $staff->getKey()];
    expect($done['kept'])->toBe(['media.storage_mb'])
        ->and($own['media.storage_mb'])->toBe([100, 'Giới hạn theo hợp đồng riêng', (int) $staff->getKey()])
        // the same value, now the plan's
        ->and($own['sections.news'])->toBe([true, SiteComposition::REASON, null])
        // the one language bought is written beside the three given, never over them: gift 3 + bought 1 = 4
        ->and($own['locales.extra'])->toBe([1, SiteComposition::REASON, null])
        ->and($own['locales.gift'])->toBe($gift)
        ->and(wppLocaleLimit(1))->toBe($planLanguages + 4);

    DB::table('subscriptions')->where('id', $subscription)->update(['status' => 'cancelled']);
    $gone = app(SiteComposition::class)->run($subscription);

    expect($gone['written'])->toBe([])
        ->and($gone['cleared'])->toContain('sections.news', 'site.pages_max', 'locales.extra')
        // the plan stops: the bought language goes, the three given stay
        ->and(wppOwn(1))->toBe(['locales.gift' => $gift, 'media.storage_mb' => [100, 'Giới hạn theo hợp đồng riêng', (int) $staff->getKey()]])
        ->and(wppLocaleLimit(1))->toBe($planLanguages + 3);
});

it('adds languages given after one was bought: bought 1 then given 2 makes 3 on top', function (): void {
    $planLanguages = wppLocaleLimit(1);
    $subscription = wppCustomRunning(['feature.intro' => 1, 'feature.lang' => 1]);
    app(SiteComposition::class)->run($subscription);
    expect(wppLocaleLimit(1))->toBe($planLanguages + 1);

    app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('locales.gift', 2, (int) wppStaff()->getKey(), 'Tặng hai ngôn ngữ'));

    expect(wppLocaleLimit(1))->toBe($planLanguages + 3)
        // the paid plan applied again leaves the gift as it is
        ->and(app(SiteComposition::class)->run($subscription))->toBe(['written' => [], 'cleared' => [], 'kept' => []])
        ->and(wppOwn(1)['locales.gift'][0])->toBe(2)
        ->and(wppOwn(1)['locales.extra'])->toBe([1, SiteComposition::REASON, null]);
});

it('stops before writing anything when a language bought holds a value the paid plan did not write, until it is moved to the gift', function (): void {
    $staff = wppStaff();
    // a gift written to the bought key by hand before it held only what is paid
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create([
        'feature_key' => 'locales.extra', 'value' => 3, 'reason' => 'Tặng ba ngôn ngữ', 'set_by' => (int) $staff->getKey(),
    ]));
    $opened = app(OpenCheckout::class)->composition($staff, 'SITEA000000000000000000001', ['feature.intro' => 1, 'feature.lang' => 1], null, 'monthly', 'https://a.test/admin/thanh-toan');
    $subscription = (int) DB::table('subscriptions')->where('site_id', 1)->value('id');
    $history = TenantHistory::query()->count();

    // the payment applied in one transaction with what it gives: the refusal rolls the payment back too
    $pay = fn (): array => BillingLocks::run(function (BillingLocks $locks) use ($opened, $subscription): array {
        $held = $locks->subscription($subscription) ?? throw new LogicException('no subscription');
        DB::table('billing_checkouts')->where('ulid', $opened->ulid)->update([
            'status' => 'paid', 'gateway_ref' => 'FT26345B', 'received_vnd' => $opened->amountVnd, 'paid_at' => now(), 'applied_at' => now(),
        ]);
        DB::table('subscriptions')->where('id', $subscription)->update(['status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
        $held->status = 'active';

        return app(SiteComposition::class)->apply($locks, $held);
    }, 1);
    $refused = function (Closure $run): ?string {
        try {
            $run();
        } catch (FeatureChangeRejectedException $e) {
            return $e->reason;
        }

        return null;
    };

    expect($refused($pay))->toBe('bought_foreign')
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first(['status', 'applied_at']))->toEqual((object) ['status' => 'open', 'applied_at' => null])
        ->and(DB::table('subscriptions')->where('id', $subscription)->value('status'))->toBe('pending')
        ->and(wppOwn(1))->toBe(['locales.extra' => [3, 'Tặng ba ngôn ngữ', (int) $staff->getKey()]])
        ->and(TenantHistory::query()->count())->toBe($history);

    // whether the plan gives the key or not: a plan still waiting for its payment (it gives nothing) stops the same way
    expect($refused(fn () => app(SiteComposition::class)->run($subscription)))->toBe('bought_foreign')
        ->and(wppOwn(1))->toBe(['locales.extra' => [3, 'Tặng ba ngôn ngữ', (int) $staff->getKey()]]);

    // moved to the gift, the payment goes through: given 3 + bought 1
    $planLanguages = wppLocaleLimit(1) - 3;
    $this->artisan('billing:move-gift-languages')->expectsOutput('1')->assertSuccessful();
    $done = $pay();

    expect($done['written'])->toContain('locales.extra')
        ->and(wppOwn(1))->toMatchArray(['locales.extra' => [1, SiteComposition::REASON, null], 'locales.gift' => [3, 'Tặng ba ngôn ngữ', (int) $staff->getKey()]])
        ->and(wppLocaleLimit(1))->toBe($planLanguages + 4);
});

it('never writes a gift key a sales item grants, so the languages staff gave and the ones bought both stay', function (): void {
    $staff = wppStaff();
    $planLanguages = wppLocaleLimit(1);
    app(Tenancy::class)->enter(1, fn () => app(OverrideSiteFeature::class)->handle('locales.gift', 3, (int) $staff->getKey(), 'Tặng ba ngôn ngữ'));
    // a grant of the gift key stored before the catalog refused one (SaveItem: gift_key)
    DB::table('billing_item_grants')->insert([
        'item_id' => (int) DB::table('billing_items')->where('code', 'feature.lang')->value('id'), 'feature_key' => 'locales.gift', 'value' => '1',
    ]);
    $subscription = wppCustomRunning(['feature.intro' => 1, 'feature.news' => 1, 'feature.lang' => 1]);

    expect(SiteComposition::values($subscription))->toHaveKey('locales.extra')->not->toHaveKey('locales.gift');

    $done = app(SiteComposition::class)->run($subscription);

    expect($done['kept'])->toBe([])
        ->and($done['written'])->toContain('locales.extra')->not->toContain('locales.gift')
        ->and(wppOwn(1)['locales.gift'])->toBe([3, 'Tặng ba ngôn ngữ', (int) $staff->getKey()])
        ->and(wppOwn(1)['locales.extra'])->toBe([1, SiteComposition::REASON, null])
        ->and(wppLocaleLimit(1))->toBe($planLanguages + 4);
});

it('writes nothing for a custom plan still waiting for its first payment', function (): void {
    app(OpenCheckout::class)->composition(wppStaff(), 'SITEA000000000000000000001', ['feature.intro' => 1, 'feature.news' => 1], null, 'monthly', 'https://a.test/admin/thanh-toan');

    expect(app(SiteComposition::class)->run((int) DB::table('subscriptions')->value('id')))->toBe(['written' => [], 'cleared' => [], 'kept' => []])
        ->and(wppOwn(1))->toBe([]);
});
