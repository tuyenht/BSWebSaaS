<?php

use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\ReturnSiteToCustomerPlan;
use App\Modules\Billing\Exceptions\SiteReturnRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\ReturnableSites;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\SiteLimit;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
 * Staff put a website left on the free plan back on its customer's paid plan (ReturnSiteToCustomerPlan), and
 * the read that says which may go back and why the others may not (ReturnableSites). Customer 1 holds a paid
 * plan with room for two websites, website A on it and website B apart on the free plan, open and with its owner,
 * unless a test says otherwise. Run with the tenant assertion strict, on the starting catalog.
 */

const SRP_A = 'SITEA000000000000000000001';

const SRP_B = 'SITEB000000000000000000001';

const SRP_WHY = 'Khách ngừng gói riêng, dùng chung gói';

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    srpReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['free', 'biz'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    srpCustomer(srpPlan('srp-two', 2));
    srpSite(2, ['plan_id' => srpFree()]);
    blockLibraryUser(2, 'owner');
    // setting the transfer account above wrote an Audit line of its own
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
});

afterEach(function (): void {
    srpReset();
});

function srpReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function srpStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function srpFree(): int
{
    return (int) DB::table('plans')->where('key', 'free')->value('id');
}

/** A paid plan for $sites websites and seven accounts on each; its id. */
function srpPlan(string $key, int $sites): int
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId(['key' => $key, 'name' => $key, 'is_active' => true, 'is_free' => false, 'sort_order' => 99, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert([
        ['plan_id' => $plan, 'feature_key' => 'sites.max', 'value' => (string) $sites],
        ['plan_id' => $plan, 'feature_key' => 'users.max', 'value' => '7'],
    ]);

    return $plan;
}

/** Customer 1 on $plan, website A with it. */
function srpCustomer(?int $plan): void
{
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);
    srpSite(1, ['plan_id' => $plan]);
}

/** @param  array<string, mixed>  $values */
function srpSite(int $id, array $values): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', $id)->update($values);
}

/** One more website of customer $customer, C, owned, open and apart on the free plan unless $values say otherwise; its id. */
function srpThird(array $values = [], int $customer = 1): int
{
    $site = (int) DB::connection('pgsql_admin')->table('sites')->insertGetId([
        'ulid' => 'SITEC000000000000000000001', 'tenant_id' => $customer, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active',
        'plan_id' => srpFree(), 'created_at' => now(), 'updated_at' => now(), ...$values,
    ]);
    blockLibraryUser($site, 'owner');

    return $site;
}

/** The history says website $ulid was made to be paid for by itself, as ProvisionSite writes it. */
function srpMadeToBePaid(string $ulid): void
{
    TenantHistory::query()->create(['tenant_id' => 1, 'kind' => TenantHistory::KIND_SITE_CREATED,
        'meta' => ['site' => $ulid, 'site_name' => 'Website', TenantHistory::AWAITS_PAYMENT => true]]);
}

/** Moves customer 1 to plan $plan; the ulids of the websites left on the free plan by themselves. */
function srpMove(int $plan): array
{
    return app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), Plan::query()->findOrFail($plan), 'Đổi gói')->freeSites;
}

/** Website $site's own subscription to plan.biz, $status. */
function srpSubscription(int $site, string $status): void
{
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $ran = $status !== 'pending';
    DB::table('subscriptions')->insert([
        'ulid' => (string) Str::ulid(), 'tenant_id' => (int) DB::table('sites')->where('id', $site)->value('tenant_id'), 'site_id' => $site,
        'item_id' => $item, 'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly', 'status' => $status,
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')
            ->orderByDesc('effective_from')->value('id'),
        'current_period_start' => $ran ? now()->subDays(3) : null, 'current_period_end' => $ran ? now()->addDays(27) : null,
    ]);
}

function srpBack(User $staff, string $site = SRP_B, string $why = SRP_WHY): bool
{
    return app(ReturnSiteToCustomerPlan::class)->handle($staff, $site, $why);
}

/** Why putting website $site back is refused; null when it is put back. */
function srpRefused(User $staff, string $site = SRP_B, string $why = SRP_WHY): ?string
{
    try {
        srpBack($staff, $site, $why);
    } catch (SiteReturnRefused $e) {
        return $e->reason;
    }

    return null;
}

/** @return array<string, string|null> website name => why it cannot go back, as the read tells it */
function srpRead(User $staff, int $customer = 1): array
{
    return array_column(app(ReturnableSites::class)->of($staff, (string) DB::table('tenants')->where('id', $customer)->value('ulid')), 'refused', 'name');
}

/** @return array<string, mixed> everything putting a website back may write */
function srpState(): array
{
    return [
        'sites' => DB::table('sites')->orderBy('id')->get(['id', 'plan_id', 'status', 'last_admin_seen_at'])->map(fn (object $s): array => (array) $s)->all(),
        'history' => TenantHistory::query()->count(), 'audits' => DB::table('audit_logs')->count(),
    ];
}

it('puts an open website back on its customer\'s plan, once: one history row and one Audit line with the person and the reason', function (): void {
    Event::fake([PublicSiteChanged::class]);
    $staff = srpStaff();
    $plan = (int) DB::table('tenants')->where('id', 1)->value('plan_id');

    $reopened = srpBack($staff, why: '  Khách ngừng   gói riêng, dùng chung gói ');

    $history = TenantHistory::query()->sole();
    $audit = DB::table('audit_logs')->where('action', ReturnSiteToCustomerPlan::AUDIT)->sole();
    expect($reopened)->toBeFalse()
        ->and(DB::table('sites')->where('id', 2)->first(['plan_id', 'status']))->toEqual((object) ['plan_id' => $plan, 'status' => 'active'])
        ->and([$history->kind, $history->from_plan_id, $history->to_plan_id, $history->reason, $history->actor_user_id, $history->meta])
        ->toBe([TenantHistory::KIND_PLAN_CHANGED, srpFree(), $plan, SRP_WHY, $staff->id, ['site' => SRP_B, 'site_name' => 'B', TenantHistory::BACK_ON_CUSTOMER_PLAN => true]])
        ->and((int) $audit->actor_id)->toBe($staff->id)
        ->and(json_decode((string) $audit->meta, true))->toEqual(['site' => 2, 'reason' => SRP_WHY, 'from_plan' => srpFree(), 'to_plan' => $plan, 'reopened' => false])
        ->and(DB::table('audit_logs')->count())->toBe(1)
        // the plan's limits are the website's now
        ->and(app(Tenancy::class)->enter(2, fn (): bool|int => app(Entitlement::class)->featureValue('users.max')))->toBe(7);
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);

    $before = srpState();
    expect(srpRefused($staff))->toBe(SiteReturnRefused::ALREADY_BACK)
        ->and(srpState())->toBe($before);
    Event::assertDispatchedTimes(PublicSiteChanged::class, 1);

    // it follows the customer's plan again
    $change = app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), Plan::query()->findOrFail(srpPlan('srp-next', 2)), 'Nâng gói');
    expect($change->freeSites)->toBe([])
        ->and(DB::table('sites')->distinct()->count('plan_id'))->toBe(1);
});

it('opens a paused website again with the plan, through the reopening every plan change uses', function (): void {
    srpSite(2, ['status' => 'paused']);
    $staff = srpStaff();

    expect(srpBack($staff))->toBeTrue()
        ->and(DB::table('sites')->where('id', 2)->value('status'))->toBe('active')
        ->and(DB::table('audit_logs')->orderBy('id')->pluck('site_id', 'action')->all())
        ->toBe(['billing.site.reopened_paid' => 2, ReturnSiteToCustomerPlan::AUDIT => null])
        ->and(json_decode((string) DB::table('audit_logs')->where('action', ReturnSiteToCustomerPlan::AUDIT)->value('meta'), true)['reopened'])->toBeTrue()
        ->and(app(SiteLimit::class)->counted(1))->toBe(2);
});

it('follows its customer from then on, through a free plan and a paid one, though it was made to be paid for by itself', function (): void {
    // C was made the same way, and paid for a plan of its own once: neither that nor B's return puts it back
    $third = srpThird(['status' => 'paused']);
    srpMadeToBePaid(SRP_B);
    srpMadeToBePaid('SITEC000000000000000000001');
    app(SetSitePlan::class)->handle($third, srpPlan('srp-own', 1), 'Website C trả gói riêng');
    app(SetSitePlan::class)->toFreePlan($third, 'Gói riêng dừng ở cuối kỳ');
    srpSite($third, ['status' => 'paused']);
    srpBack(srpStaff());

    expect(srpMove(srpFree()))->toBe(['SITEC000000000000000000001'])
        ->and(DB::table('sites')->where('id', 2)->value('plan_id'))->toBe(srpFree());

    $next = srpPlan('srp-next', 3);
    expect(srpMove($next))->toBe(['SITEC000000000000000000001'])
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id', 'name')->all())->toBe(['A' => $next, 'B' => $next, 'C' => srpFree()]);
    $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
        ->expectsOutput("Resynced 0 website(s) to their customer's plan; drift 0.")
        ->expectsOutput("1 website(s) stand apart from their customer's plan: 0 pay for their own, 1 on the free plan until paid for.")
        ->assertSuccessful();
});

it('says a website is back on its customer\'s plan only when that is a paid one: on a free one it still waits to be paid for', function (): void {
    $own = srpPlan('srp-own', 1);
    srpMadeToBePaid(SRP_B);
    srpCustomer(srpFree());
    app(SetSitePlan::class)->handle(2, $own, 'Website B trả gói riêng');
    app(SetSitePlan::class)->backToCustomer(2, 'Gói riêng dừng ở cuối kỳ');

    expect(TenantHistory::query()->orderByDesc('id')->firstOrFail()->meta)->toBe(['site' => SRP_B, 'site_name' => 'B'])
        ->and(srpMove($own))->toBe([SRP_B]);
});

it('follows its customer once its own plan ends on the very plan the customer has: the history says so, once', function (): void {
    $same = (int) DB::table('tenants')->where('id', 1)->value('plan_id');
    srpMadeToBePaid(SRP_B);
    app(SetSitePlan::class)->handle(2, $same, 'Website B trả gói riêng');
    foreach ([1, 2] as $time) {
        app(SetSitePlan::class)->backToCustomer(2, 'Gói riêng dừng ở cuối kỳ');
    }

    $rows = TenantHistory::query()->where('meta->'.TenantHistory::BACK_ON_CUSTOMER_PLAN, true)->get();
    expect($rows)->toHaveCount(1)
        ->and([$rows->sole()->from_plan_id, $rows->sole()->to_plan_id])->toBe([$same, $same])
        ->and(srpMove(srpFree()))->toBe([])
        ->and(srpMove($same))->toBe([])
        ->and(DB::table('sites')->where('id', 2)->value('plan_id'))->toBe($same);
});

it('records nothing for an ordinary website that is on its customer\'s plan already', function (): void {
    $rows = TenantHistory::query()->count();
    app(SetSitePlan::class)->backToCustomer(1, 'Gói riêng dừng ở cuối kỳ');

    expect(TenantHistory::query()->count())->toBe($rows);
});

it('follows its customer once its own plan ends while the customer has no plan', function (): void {
    $own = srpPlan('srp-own', 1);
    srpMadeToBePaid(SRP_B);
    app(SetSitePlan::class)->handle(2, $own, 'Website B trả gói riêng');
    srpCustomer(null);
    app(SetSitePlan::class)->backToCustomer(2, 'Gói riêng dừng ở cuối kỳ');

    expect(TenantHistory::query()->orderByDesc('id')->firstOrFail()->meta[TenantHistory::BACK_ON_CUSTOMER_PLAN] ?? null)->toBeTrue()
        ->and(srpMove(srpFree()))->toBe([])
        ->and(srpMove($own))->toBe([]);
});

it('is one to be paid for by itself again after it had a plan of its own since', function (): void {
    $own = srpPlan('srp-own', 1);
    srpMadeToBePaid(SRP_B);
    srpBack(srpStaff());
    app(SetSitePlan::class)->handle(2, $own, 'Website B trả gói riêng');
    app(SetSitePlan::class)->toFreePlan(2, 'Gói riêng dừng ở cuối kỳ');

    expect(srpMove(srpFree()))->toBe([SRP_B])
        ->and(srpMove($own))->toBe([SRP_B])
        ->and(DB::table('sites')->where('id', 2)->value('plan_id'))->toBe(srpFree());
});

it('refuses a website that has nothing to go back to, or something of its own, and writes nothing', function (Closure $given, string $reason): void {
    $given();
    $staff = srpStaff();
    $before = srpState();

    expect(srpRead($staff)['B'])->toBe($reason)
        ->and(srpRefused($staff))->toBe($reason)
        ->and(srpState())->toBe($before)
        ->and((new SiteReturnRefused($reason))->text())->not->toContain('billing.');
})->with([
    'in the trash' => [fn () => srpSite(2, ['deleted_at' => now()]), SiteReturnRefused::IN_TRASH],
    'paying for a plan of its own' => [fn () => srpSubscription(2, 'active'), SiteReturnRefused::OWN_PLAN],
    'past due on a plan of its own' => [fn () => srpSubscription(2, 'past_due'), SiteReturnRefused::OWN_PLAN],
    'its customer on the free plan' => [fn () => srpCustomer(srpFree()), SiteReturnRefused::CUSTOMER_PLAN_FREE],
    'its customer on no plan' => [fn () => srpCustomer(null), SiteReturnRefused::CUSTOMER_PLAN_FREE],
    'following the customer already' => [fn () => srpSite(2, ['plan_id' => DB::table('tenants')->where('id', 1)->value('plan_id')]), SiteReturnRefused::ALREADY_BACK],
    'carrying no plan, so its customer\'s' => [fn () => srpSite(2, ['plan_id' => null]), SiteReturnRefused::ALREADY_BACK],
    'suspended by staff' => [fn () => srpSite(2, ['status' => 'suspended']), SiteReturnRefused::STOPPED],
    'archived' => [fn () => srpSite(2, ['status' => 'archived']), SiteReturnRefused::STOPPED],
    'still being made' => [fn () => srpSite(2, ['status' => 'provisioning']), SiteReturnRefused::BEING_MADE],
    'paused with no owner, its setup not finished' => [function (): void {
        srpSite(2, ['status' => 'paused']);
        DB::table('model_has_roles')->where('site_id', 2)->delete();
    }, SiteReturnRefused::NO_OWNER],
    'open, its owner role in the trash' => [fn () => DB::table('roles')->where('site_id', 2)->where('name', 'owner')->update(['deleted_at' => now()]), SiteReturnRefused::NO_OWNER],
    'with a member who is no owner' => [function (): void {
        DB::table('model_has_roles')->where('site_id', 2)->delete();
        blockLibraryUser(2, 'editor');
    }, SiteReturnRefused::NO_OWNER],
    'waiting for its first payment' => [fn () => srpSubscription(2, 'pending'), SiteReturnRefused::ORDER_WAITING],
    'no place left' => [fn () => srpThird(['plan_id' => DB::table('tenants')->where('id', 1)->value('plan_id')]), SiteReturnRefused::NO_ROOM],
]);

it('refuses while money received for the website\'s own plan waits for staff', function (): void {
    $staff = srpStaff();
    $order = app(OpenCheckout::class)->plan($staff, SRP_B, 'plan.biz', 'monthly', 'https://b.test/admin/thanh-toan');
    // the order ran out and was cancelled with its plan, then the transfer came
    DB::table('billing_checkouts')->where('ulid', $order->ulid)->update(['status' => 'cancelled']);
    DB::table('subscriptions')->where('site_id', 2)->update(['status' => 'expired']);
    expect(srpRead($staff)['B'])->toBeNull()
        ->and(app(ConfirmPayment::class)->handle($staff, $order->ulid, $order->amountVnd, 'FTSRP1', now())->result)->toBe(ConfirmedPayment::RECORDED);

    expect(srpRead($staff)['B'])->toBe(SiteReturnRefused::PAYMENT_WAITING)
        ->and(srpRefused($staff))->toBe(SiteReturnRefused::PAYMENT_WAITING);

    // settled: the website may go back
    DB::table('billing_attention_items')->update(['resolved_at' => now(), 'resolved_by' => $staff->id, 'resolution' => 'refunded']);
    expect(srpRefused($staff))->toBeNull();
});

it('counts the customer\'s other websites as when a website\'s own plan ends', function (Closure $third, bool $room): void {
    $third();
    $staff = srpStaff();

    expect(app(SiteLimit::class)->counted(1, 2, openOnly: true) < app(SiteLimit::class)->max(1))->toBe($room)
        ->and(srpRead($staff)['B'])->toBe($room ? null : SiteReturnRefused::NO_ROOM)
        ->and(srpRefused($staff))->toBe($room ? null : SiteReturnRefused::NO_ROOM);
})->with([
    'no other but the one on the plan' => [fn () => null, true],
    'one open on the free plan' => [fn () => srpThird(), false],
    'one paused' => [fn () => srpThird(['status' => 'paused']), true],
    'one suspended' => [fn () => srpThird(['status' => 'suspended']), false],
    'one in the trash' => [fn () => srpThird(['deleted_at' => now()]), true],
    'one paid up on its own plan' => [fn () => srpSubscription(srpThird(), 'active'), true],
    'one past due on its own plan' => [fn () => srpSubscription(srpThird(), 'past_due'), false],
    'one waiting for its first payment' => [fn () => srpSubscription(srpThird(), 'pending'), false],
]);

it('gives the last place once: the second paused website is refused', function (): void {
    srpSite(2, ['status' => 'paused']);
    srpThird(['status' => 'paused']);
    $staff = srpStaff();

    expect(srpRead($staff))->toBe(['A' => SiteReturnRefused::ALREADY_BACK, 'B' => null, 'C' => null])
        ->and(srpRefused($staff))->toBeNull()
        ->and(srpRead($staff))->toBe(['A' => SiteReturnRefused::ALREADY_BACK, 'B' => SiteReturnRefused::ALREADY_BACK, 'C' => SiteReturnRefused::NO_ROOM])
        ->and(srpRefused($staff, 'SITEC000000000000000000001'))->toBe(SiteReturnRefused::NO_ROOM)
        ->and(DB::table('sites')->where('id', 3)->first(['plan_id', 'status']))->toEqual((object) ['plan_id' => srpFree(), 'status' => 'paused']);
});

it('asks for a reason of at most 500 characters and a website that exists', function (): void {
    $staff = srpStaff();
    $before = srpState();

    expect(srpRefused($staff, why: "  \n"))->toBe(SiteReturnRefused::REASON_REQUIRED)
        ->and(srpRefused($staff, why: str_repeat('ă', 501)))->toBe(SiteReturnRefused::REASON_REQUIRED)
        ->and(srpRefused($staff, 'SITEZ000000000000000000001'))->toBe(SiteReturnRefused::SITE_NOT_FOUND)
        ->and(srpState())->toBe($before);

    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['deleted_at' => now()]);
    expect(srpRefused($staff))->toBe(SiteReturnRefused::SITE_NOT_FOUND)
        // the read says no more than the press
        ->and(srpRead($staff))->toBe([]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['deleted_at' => null]);

    expect(srpRefused($staff, why: str_repeat('ă', 500)))->toBeNull();
});

it('is for staff who manage billing only, never the owner nor a support session; staff who see billing may read', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $before = srpState();
    $customer = 'TENANT0000000000000000001';

    expect(fn () => srpBack(User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and(fn () => srpBack($owner))->toThrow(AuthorizationException::class)
        ->and(fn () => srpBack(srpStaff('support')))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ReturnableSites::class)->of($owner, $customer))->toThrow(AuthorizationException::class)
        ->and(srpRead(srpStaff('support')))->toBe(['A' => SiteReturnRefused::ALREADY_BACK, 'B' => null]);

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($owner);
    $agent = srpStaff();
    app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Hỗ trợ kiểm tra gói', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    expect(fn () => srpBack($agent))->toThrow(AuthorizationException::class, __('admin.support.locked'))
        ->and(srpState()['sites'])->toBe($before['sites'])
        ->and(srpState()['history'])->toBe($before['history']);
    app(SupportSession::class)->end();
});

it('neither shows, counts nor touches the websites of another customer', function (): void {
    $staff = srpStaff();
    // B and a third website are another customer's, on a plan for one website
    siteBToSecondCustomer();
    $one = srpPlan('srp-one', 1);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 2)->update(['plan_id' => $one]);
    srpThird(['status' => 'paused'], 2);
    DB::connection('pgsql_admin')->table('sites')->insert(['ulid' => 'SITED000000000000000000001', 'tenant_id' => 1, 'code' => 'dddddd', 'name' => 'D',
        'status' => 'paused', 'plan_id' => srpFree(), 'created_at' => now(), 'updated_at' => now()]);
    blockLibraryUser((int) DB::table('sites')->where('name', 'D')->value('id'), 'owner');

    expect(srpRead($staff))->toBe(['A' => SiteReturnRefused::ALREADY_BACK, 'D' => null])
        ->and(srpRead($staff, 2))->toBe(['B' => null, 'C' => SiteReturnRefused::NO_ROOM])
        ->and(srpRefused($staff))->toBeNull()
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id', 'name')->all())
        ->toBe(['A' => (int) DB::table('tenants')->where('id', 1)->value('plan_id'), 'B' => $one, 'C' => srpFree(), 'D' => srpFree()])
        ->and(TenantHistory::query()->pluck('tenant_id')->all())->toBe([2])
        ->and(srpRead($staff)['D'])->toBeNull();
});

it('reads a customer in two queries however many websites it has, and gives no id', function (): void {
    $staff = srpStaff();
    $customer = 'TENANT0000000000000000001';
    $read = function () use ($staff, $customer): array {
        $list = [];
        // the staff member's right is read once and remembered
        app(ReturnableSites::class)->of($staff, $customer);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $list['sites'] = app(ReturnableSites::class)->of($staff, $customer);
        $list['queries'] = count(array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'sites')));
        DB::disableQueryLog();

        return $list;
    };

    $two = $read();
    foreach (range(1, 20) as $n) {
        DB::connection('pgsql_admin')->table('sites')->insert(['ulid' => sprintf('SITEN%021d', $n), 'tenant_id' => 1, 'code' => sprintf('nnnn%02d', $n), 'name' => "N{$n}",
            'status' => 'paused', 'plan_id' => srpFree(), 'created_at' => now(), 'updated_at' => now()]);
    }
    $many = $read();

    expect($two['sites'][1])->toBe(['site' => SRP_B, 'name' => 'B', 'status' => 'active', 'refused' => null])
        ->and($two['queries'])->toBe(2)
        ->and($many['sites'])->toHaveCount(22)
        ->and($many['queries'])->toBe(2)
        ->and(app(ReturnableSites::class)->of($staff, 'TENANTZ000000000000000001'))->toBe([]);
});

it('has every reason in plain words in the four languages', function (): void {
    $reasons = array_values((new ReflectionClass(SiteReturnRefused::class))->getConstants());
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        app()->setLocale($locale);
        $texts = array_map(fn (string $reason): string => (new SiteReturnRefused($reason))->text(), $reasons);
        expect(array_filter($texts, fn (string $text): bool => str_starts_with($text, 'billing.')))->toBe([])
            ->and(array_unique($texts))->toHaveCount(count($reasons));
    }
});

it('names in no_room what takes a place, and sends nobody to reopen or restore a website', function (string $locale, array $takesAPlace, string $please): void {
    app()->setLocale($locale);

    expect((new SiteReturnRefused(SiteReturnRefused::NO_ROOM))->text())->toContain(...$takesAPlace)
        ->and((new SiteReturnRefused(SiteReturnRefused::IN_TRASH))->text())->not->toContain($please)
        ->and((new SiteReturnRefused(SiteReturnRefused::STOPPED))->text())->not->toContain($please);
})->with([
    'vi' => ['vi', ['Tạm ngưng', 'Lưu trữ'], 'Hãy'],
    'en' => ['en', ['suspended', 'archived'], 'first'],
    'ja' => ['ja', ['「一時停止」', '「アーカイブ」'], '先に'],
    'zh' => ['zh', ['“已暂停”', '“已归档”'], '请'],
]);
