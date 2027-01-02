<?php

use App\Modules\Billing\Actions\CancelSubscription;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Actions\ReturnSiteToCustomerPlan;
use App\Modules\Billing\Actions\RollPeriod;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\SiteReturnRefused;
use App\Modules\Billing\Support\BillingLocks;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\Seller;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\SiteAwaitsPaymentException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Jobs\MakePaidWebsite;
use App\Modules\Provisioning\Support\PaidWebsiteRuns;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteEnd;
use App\Modules\Shared\Sites\PaidWebsiteOrder;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Actions\SetSitePlan;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Fixtures\FakeBillingGateway;

/*
 * A further website a customer buys (PaidWebsiteStarter, MakePaidWebsite): what the press refuses, the run
 * and who may read it, the website made on the free plan with its one order, the customer's limit, and every
 * place the job can fail and be tried again without a second website, address or order. Customer 1 has the
 * websites A and B and a paid plan of the test's own; the catalog is the seeder's, with plan.biz on sale.
 */

const PW_HOST = 'chinhanh.platform.test';

const PW_CUSTOMER = 'TENANT0000000000000000001 '; // as char(26) gives it back

beforeEach(function (): void {
    Cache::flush();
    pwReset();
    config(['billing.trial_claim_keys' => [
        'current' => ['version' => 1, 'key' => 'base64:'.base64_encode(str_repeat('w', 32))],
        'previous' => ['version' => 0, 'key' => ''],
    ]]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->whereIn('key', ['biz', 'free'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $this->gateway = FakeBillingGateway::install();
    pwPlan(3);
    $this->owner = pwOwner();
    Queue::fake();
});

afterEach(function (): void {
    pwReset();
    Cache::flush();
});

function pwReset(): void
{
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys, tenant_history, billing_discount_groups, audit_logs restart identity cascade');
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->delete();
}

/** Puts customer 1 on a paid plan that allows $max websites. */
function pwPlan(int $max): int
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->updateOrInsert(['key' => 'pw-held'], ['name' => 'Gói đang dùng', 'is_active' => false, 'is_free' => false, 'sort_order' => 99, 'created_at' => now(), 'updated_at' => now()]);
    $plan = (int) $admin->table('plans')->where('key', 'pw-held')->value('id');
    $admin->table('plan_features')->updateOrInsert(['plan_id' => $plan, 'feature_key' => 'sites.max'], ['value' => json_encode($max)]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan]);

    return $plan;
}

/** The account owner of customer $customer, holding the owner role on website $site. */
function pwOwner(int $customer = 1, int $site = 1): User
{
    $user = blockLibraryUser($site, 'owner');
    DB::connection('pgsql_admin')->table('tenants')->where('id', $customer)->update(['owner_user_id' => $user->id]);

    return $user;
}

function pwTotal(): int
{
    return app(QuoteSiteComposition::class)->plan('plan.biz', 'monthly')->totals['amount'];
}

/** @return array<string, mixed> */
function pwBuyer(array $with = []): array
{
    return ['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567',
        'address' => 'Số 1 Tràng Tiền, Hà Nội', 'invoice_email' => 'ketoan@anvinh.test', ...$with];
}

/** @param  array<string, mixed>  $with */
function pwWebsite(array $with = []): PaidWebsite
{
    return new PaidWebsite(...['name' => 'Chi nhánh Đà Nẵng', 'hostname' => PW_HOST, 'locale' => 'vi', 'planCode' => 'plan.biz',
        'cycle' => 'monthly', 'shownVnd' => $with['shownVnd'] ?? pwTotal(), 'buyer' => pwBuyer(), ...$with]);
}

/** @param  array<string, mixed>  $with */
function pwPress(User $actor, array $with = [], int $site = 1): PaidWebsiteRun
{
    $website = pwWebsite($with);

    return app(Tenancy::class)->enter($site, fn (): PaidWebsiteRun => app(PaidWebsiteStarter::class)->start($actor, $website));
}

/** @param  array<string, mixed>  $with */
function pwRefusal(User $actor, array $with = []): ?string
{
    try {
        pwPress($actor, $with);
    } catch (PaidWebsiteRefused $e) {
        return $e->reason;
    }

    return null;
}

function pwRead(User $actor, string $run, int $site = 1): ?PaidWebsiteRun
{
    return app(Tenancy::class)->enter($site, fn (): ?PaidWebsiteRun => app(PaidWebsiteStarter::class)->run($actor, $run));
}

/** The queued job of run $run. */
function pwJob(string $run): MakePaidWebsite
{
    $job = Queue::pushed(MakePaidWebsite::class, fn (MakePaidWebsite $job): bool => $job->run === $run)->last();
    assert($job instanceof MakePaidWebsite);

    return $job;
}

function pwWork(MakePaidWebsite $job): void
{
    app()->call([$job, 'handle']);
}

/** Runs $job, which must throw. */
function pwWorkThrows(MakePaidWebsite $job): Throwable
{
    try {
        pwWork($job);
    } catch (Throwable $e) {
        return $e;
    }

    throw new RuntimeException('The job was expected to throw.');
}

/** Throws $failure (or runs $instead) once, right after the first statement that holds $needle. */
function pwOnce(string $needle, Closure $then): void
{
    $left = 1;
    DB::listen(function (QueryExecuted $query) use ($needle, $then, &$left): void {
        if ($left > 0 && str_contains($query->sql, $needle)) {
            $left--;
            $then($query);
        }
    });
}

/** Staff signed in as $member on website A. */
function pwSupport(User $member): void
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($member);
    app(SupportSession::class)->start(User::factory()->create(), $member, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
}

function pwPlatformStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** Staff confirm the transfer for order $order. */
function pwPay(User $staff, string $order): void
{
    $amount = (int) DB::table('billing_checkouts')->where('ulid', $order)->value('amount_vnd');
    expect(app(ConfirmPayment::class)->handle($staff, $order, $amount, 'FTPW'.Str::upper(Str::random(8)), now())->result)->toBe(ConfirmedPayment::APPLIED);
}

/** What website $site's member $actor is told of the order the customer has waiting. */
function pwWaiting(User $actor, ?string $order = null, int $site = 1): ?PaidWebsiteOrder
{
    return app(Tenancy::class)->enter($site, fn (): ?PaidWebsiteOrder => app(PaidWebsiteStarter::class)->waiting($actor, $order));
}

/** The order of a website made, paused and waiting: customer 1 has no room for another free one. */
function pwPausedOrder(User $owner): string
{
    pwPlan(2);
    $run = pwPress($owner)->ulid;
    pwWork(pwJob($run));
    expect(pwSite()?->status)->toBe('paused');

    return (string) pwRead($owner, $run)?->order;
}

/** Customer 2 with its website C (id 3); its account owner. */
function pwOtherOwner(): User
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

    return pwOwner(2, 3);
}

function pwSite(string $host = PW_HOST): ?stdClass
{
    return DB::table('sites as s')->join('domains as d', 'd.site_id', '=', 's.id')->where('d.hostname', $host)->first(['s.*']);
}

/** A higher price of plan.biz, in force now. */
function pwRaisePrice(): void
{
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $now = (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('price_vnd');
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => $now + 50_000, 'yearly_months' => 10, 'apply_to' => 'renewal',
    ]);
}

/** The news feature on its own costs more from a minute ago. */
function pwRaiseNews(): void
{
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => DB::table('billing_items')->where('code', 'feature.news')->value('id'),
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 199_000, 'apply_to' => 'renewal',
    ]);
}

/** Every order and plan subscription of website $site ended unpaid. */
function pwEndUnpaid(int $site): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($site): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('subscriptions')->where('site_id', $site)->update(['status' => 'cancelled']);
        $admin->table('billing_checkouts')->where('site_id', $site)->update(['status' => 'cancelled']);
    });
}

/** The first plan waiting, as made $days days and $more ago, its order $status and past its time to pay. */
function pwPlanMade(string $status, int $days, string $more): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($status, $days, $more): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update('update subscriptions set created_at = now() - make_interval(days => ?) - ?::interval', [$days, $more]);
        $admin->update("update billing_checkouts set status = ?, created_at = now() - interval '8 days', expires_at = now() - interval '1 day'", [$status]);
    });
}

/** One website at the address, one order for it still to be paid, and nothing more. */
function pwExpectOneOfEach(string $order): void
{
    $site = pwSite();
    expect($site)->not->toBeNull()
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3)
        ->and(DB::table('domains')->where('hostname', PW_HOST)->count())->toBe(1)
        ->and(DB::table('billing_checkouts')->where('status', 'open')->get(['ulid', 'site_id', 'amount_vnd'])->map(fn (stdClass $c): array => (array) $c)->all())
        ->toBe([['ulid' => $order, 'site_id' => $site->id, 'amount_vnd' => pwTotal()]])
        ->and(DB::table('subscriptions')->where('status', 'pending')->pluck('site_id')->all())->toBe([$site->id]);
}

describe('the press', function (): void {
    it('queues one run and makes nothing yet, keeping the caller\'s website', function (): void {
        $website = pwWebsite();
        $run = app(Tenancy::class)->enter(1, function () use ($website): PaidWebsiteRun {
            $run = app(PaidWebsiteStarter::class)->start($this->owner, $website);
            expect(app(CurrentSite::class)->id())->toBe(1);
            Queue::assertNothingPushed();

            return $run;
        });

        expect($run->state)->toBe(PaidWebsiteRun::WAITING)
            ->and(Str::isUlid($run->ulid))->toBeTrue()
            ->and(pwJob($run->ulid)->customer)->toBe(PW_CUSTOMER)
            ->and(pwSite())->toBeNull();
        Queue::assertPushed(MakePaidWebsite::class, 1);
    });

    it('takes the run back when the request rolls back', function (): void {
        $website = pwWebsite();
        $run = null;
        try {
            app(Tenancy::class)->enter(1, function () use ($website, &$run): void {
                $run = app(PaidWebsiteStarter::class)->start($this->owner, $website)->ulid;

                throw new RuntimeException('the request fails');
            });
        } catch (RuntimeException) {
        }

        expect($run)->toBeString()
            ->and(pwRead($this->owner, (string) $run))->toBeNull()
            ->and(app(PaidWebsiteRuns::class)->current(PW_CUSTOMER))->toBeNull();
        Queue::assertNotPushed(MakePaidWebsite::class);
    });

    it('refuses a support session', function (): void {
        pwSupport($this->owner);

        expect(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::SUPPORT_SESSION);
        Queue::assertNotPushed(MakePaidWebsite::class);
    });

    it('refuses a member without the right to pay, and one who has it without being the account owner', function (): void {
        expect(pwRefusal(blockLibraryUser(1, 'editor', ['entries.view'])))->toBe(PaidWebsiteRefused::NOT_ALLOWED)
            ->and(pwRefusal(blockLibraryUser(1, 'payer', ['billing.manage'])))->toBe(PaidWebsiteRefused::OWNER_ONLY)
            // the right counts where it is held: not on website B
            ->and(fn () => pwPress($this->owner, site: 2))->toThrow(PaidWebsiteRefused::class, PaidWebsiteRefused::NOT_ALLOWED);
        Queue::assertNotPushed(MakePaidWebsite::class);
    });

    it('refuses while checkout is switched off, and a customer with no owner', function (): void {
        DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => null]);
        expect(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::NO_OWNER);

        DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);
        expect(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::CHECKOUT_OFF);
    });

    it('refuses while a website of the customer waits for its payment', function (): void {
        $first = pwPress($this->owner);
        pwWork(pwJob($first->ulid));

        expect(pwRefusal($this->owner, ['hostname' => 'khac.platform.test']))->toBe(PaidWebsiteRefused::WAITING);
    });

    it('refuses a plan that is not on sale, the free plan, and a total that is not the one in force', function (): void {
        $total = pwTotal();

        DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_quote_only' => true]);
        expect(pwRefusal($this->owner, ['shownVnd' => $total]))->toBe(PaidWebsiteRefused::PLAN_NOT_ON_SALE);
        DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_quote_only' => false]);

        expect(pwRefusal($this->owner, ['planCode' => 'plan.ind']))->toBe(PaidWebsiteRefused::PLAN_NOT_ON_SALE)
            ->and(pwRefusal($this->owner, ['planCode' => 'plan.free']))->toBe(PaidWebsiteRefused::PLAN_NOT_ON_SALE)
            ->and(pwRefusal($this->owner, ['planCode' => 'khong-co']))->toBe(PaidWebsiteRefused::PLAN_NOT_ON_SALE)
            ->and(pwRefusal($this->owner, ['cycle' => 'weekly']))->toBe(PaidWebsiteRefused::PLAN_NOT_ON_SALE)
            ->and(pwRefusal($this->owner, ['shownVnd' => $total - 1]))->toBe(PaidWebsiteRefused::TOTAL_CHANGED);
        Queue::assertNotPushed(MakePaidWebsite::class);
    });

    it('refuses while no account receives the money', function (): void {
        $total = pwTotal();
        DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', '!=', CheckoutSwitch::KEY)
            ->where('key', 'like', '%transfer%')->delete();
        expect(TransferAccount::current())->toBeNull()
            ->and(pwRefusal($this->owner, ['shownVnd' => $total]))->toBe(PaidWebsiteRefused::UNAVAILABLE);
    });

    it('refuses an address that is not the platform\'s to give, or not free', function (string $host, string $reason): void {
        DB::connection('pgsql_admin')->table('domains')->insert([
            ['site_id' => 2, 'hostname' => 'daco.platform.test', 'kind' => 'subdomain', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()],
            ['site_id' => 2, 'hostname' => 'dangcho.platform.test', 'kind' => 'subdomain', 'is_primary' => false, 'verified_at' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        expect(pwRefusal($this->owner, ['hostname' => $host]))->toBe($reason);
        Queue::assertNotPushed(MakePaidWebsite::class);
    })->with([
        'a customer domain' => ['anvinh.vn', PaidWebsiteRefused::ADDRESS_INVALID],
        'not a hostname' => ['khong hop le', PaidWebsiteRefused::ADDRESS_INVALID],
        'two labels deep' => ['a.b.platform.test', PaidWebsiteRefused::ADDRESS_INVALID],
        'a website of the same customer' => ['daco.platform.test', PaidWebsiteRefused::ADDRESS_TAKEN],
        'a name still being proven' => ['dangcho.platform.test', PaidWebsiteRefused::ADDRESS_TAKEN],
    ]);

    it('refuses a website with no name, a name too long, or a language the platform does not have', function (array $with): void {
        expect(pwRefusal($this->owner, $with))->toBe(PaidWebsiteRefused::DETAILS);
    })->with([[['name' => " \t "]], [['name' => str_repeat('a', 256)]], [['locale' => 'xx']]]);

    it('refuses an invoice detail with its own words', function (): void {
        expect(fn () => pwPress($this->owner, ['buyer' => pwBuyer(['tax_code' => '123'])]))->toThrow(ValidationException::class, __('billing.account.tax_code_shape'));
        Queue::assertNotPushed(MakePaidWebsite::class);
    });

    it('refuses a customer holding a website past its limit already', function (): void {
        pwPlan(1);

        expect(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::OVER_LIMIT);
    });

    it('gives the same run for the same press, and refuses another one while it is under way', function (): void {
        $first = pwPress($this->owner);
        $second = pwPress($this->owner);

        expect($second->ulid)->toBe($first->ulid)
            ->and(pwRefusal($this->owner, ['hostname' => 'khac.platform.test']))->toBe(PaidWebsiteRefused::RUNNING)
            ->and(pwRefusal($this->owner, ['buyer' => pwBuyer(['buyer_name' => 'Công ty khác'])]))->toBe(PaidWebsiteRefused::RUNNING);
        Queue::assertPushed(MakePaidWebsite::class, 1);

        pwWork(pwJob($first->ulid));
        $done = pwPress($this->owner);
        expect($done->ulid)->toBe($first->ulid)->and($done->state)->toBe(PaidWebsiteRun::DONE)->and($done->order)->toBeString();
        Queue::assertPushed(MakePaidWebsite::class, 1);
    });

    it('goes past a run lost on the way, and the lost job then makes nothing', function (): void {
        $lost = pwPress($this->owner);
        $this->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
        expect(pwRead($this->owner, $lost->ulid))->toEqual(new PaidWebsiteRun($lost->ulid, PaidWebsiteRun::FAILED, null, PaidWebsiteRefused::ERROR));

        $next = pwPress($this->owner);
        expect($next->ulid)->not->toBe($lost->ulid)
            ->and(pwJob($next->ulid)->site)->toBe(pwJob($lost->ulid)->site);
        pwWork(pwJob($lost->ulid));
        expect(pwSite())->toBeNull();
        $this->travelBack();
    });
});

/** News and services on a website of several pages: no ready plan. */
const PW_COMPOSED = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];

/**
 * A press for a plan the customer put together, at $shown or at its total now.
 *
 * @param  array<array-key, mixed>  $features
 * @return array<string, mixed>
 */
function pwComposed(array $features = PW_COMPOSED, ?int $shown = null): array
{
    return ['planCode' => '', 'composition' => $features,
        'shownVnd' => $shown ?? app(QuoteSiteComposition::class)->composition($features)->totals['amount']];
}

describe('a plan the customer put together', function (): void {
    it('is one of the two, and paid by the month', function (array $with, string $reason): void {
        expect(fn () => pwWebsite($with))->toThrow(PaidWebsiteRefused::class, $reason);
    })->with([
        'beside a ready plan' => [['composition' => PW_COMPOSED], PaidWebsiteRefused::COMPOSITION],
        'for a year' => [['planCode' => '', 'composition' => PW_COMPOSED, 'cycle' => 'yearly'], PaidWebsiteRefused::COMPOSITION],
        'neither' => [['planCode' => ''], PaidWebsiteRefused::PLAN_NOT_ON_SALE],
    ]);

    it('is ordered at the total shown, as the custom plan with its features', function (): void {
        $run = pwPress($this->owner, pwComposed())->ulid;
        expect(pwJob($run)->composition)->toBe(PW_COMPOSED)->and(pwJob($run)->planCode)->toBe('');
        pwWork(pwJob($run));

        $order = pwRead($this->owner, $run)?->order;
        $row = DB::table('billing_checkouts')->where('ulid', $order)->first();
        $plan = DB::table('subscriptions as s')->join('billing_items as i', 'i.id', '=', 's.item_id')->where('s.site_id', pwSite()?->id)->get(['s.status', 'i.code', 'i.is_composition']);
        // 377 000 less 5 % for two tasks, down to 349 000, and 10 % tax
        expect((int) $row?->amount_vnd)->toBe(383_900)
            ->and($row?->status)->toBe('open')
            ->and($plan)->toHaveCount(1)
            ->and($plan[0]->is_composition)->toBeTrue()
            ->and($plan[0]->status)->toBe('pending')
            ->and(DB::table('billing_checkout_lines as l')->join('billing_items as i', 'i.id', '=', 'l.item_id')->where('l.checkout_id', $row?->id)->orderBy('i.code')->pluck('l.quantity', 'i.code')->all())
            ->toBe(PW_COMPOSED)
            ->and(pwWaiting($this->owner)?->amountVnd)->toBe(383_900);
    });

    it('is ordered as the ready plan when it is exactly one', function (): void {
        $run = pwPress($this->owner, pwComposed([...PW_COMPOSED, 'feature.proj' => 1], pwTotal()))->ulid;
        pwWork(pwJob($run));

        pwExpectOneOfEach((string) pwRead($this->owner, $run)?->order);
        expect(DB::table('subscriptions as s')->join('billing_items as i', 'i.id', '=', 's.item_id')->where('s.site_id', pwSite()?->id)->pluck('i.code')->all())->toBe(['plan.biz']);
    });

    it('is refused in words when it cannot be sold as asked', function (array $features): void {
        expect(pwRefusal($this->owner, pwComposed($features, 383_900)))->toBe(PaidWebsiteRefused::COMPOSITION);
        Queue::assertNotPushed(MakePaidWebsite::class);
    })->with([
        'an unknown code' => [['feature.intro' => 1, 'feature.nope' => 1]],
        'a plan among the features' => [['feature.intro' => 1, 'plan.biz' => 1]],
        'a list, not codes' => [['feature.intro', 'feature.news']],
        'one in every plan already' => [['feature.intro' => 1, 'feature.seo' => 1]],
        'one not sold yet' => [['feature.intro' => 1, 'feature.vb' => 1]],
        'more than an order takes' => [['feature.intro' => 1, 'feature.lang' => 21]],
        'more than there is use for' => [['feature.intro' => 1, 'feature.news' => 2]],
        'none' => [['feature.intro' => 1, 'feature.news' => 0]],
        'less than none' => [['feature.intro' => 1, 'feature.lang' => -1]],
        'a number as text' => [['feature.intro' => 1, 'feature.news' => '1']],
        'a list as a quantity' => [['feature.intro' => 1, 'feature.news' => [1]]],
        'no website base' => [['feature.news' => 1]],
        'two bases' => [['feature.intro' => 1, 'feature.lp' => 1]],
        'one page with what needs several' => [['feature.lp' => 1, 'feature.news' => 1]],
    ]);

    it('is refused at another total, and while the catalog has no custom plan', function (): void {
        $composed = pwComposed();
        expect(pwRefusal($this->owner, pwComposed(shown: 383_899)))->toBe(PaidWebsiteRefused::TOTAL_CHANGED);

        $custom = DB::connection('pgsql_admin')->table('billing_items')->where('is_composition', true);
        $custom->delete();
        expect(pwRefusal($this->owner, $composed))->toBe(PaidWebsiteRefused::COMPOSITION)
            ->and(pwRefusal($this->owner, pwComposed([...PW_COMPOSED, 'feature.proj' => 1])))->toBeNull();
    });

    it('is asked again by the job, which makes nothing at another price or for a feature sold no more', function (Closure $change, string $reason): void {
        $run = pwPress($this->owner, pwComposed())->ulid;
        $change();
        pwWork(pwJob($run));

        expect(pwRead($this->owner, $run))->toEqual(new PaidWebsiteRun($run, PaidWebsiteRun::FAILED, null, $reason))
            ->and(pwSite())->toBeNull();
    })->with([
        'another price' => [fn () => DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
            'item_id' => DB::table('billing_items')->where('code', 'feature.news')->value('id'),
            'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 199_000, 'apply_to' => 'renewal',
        ]), PaidWebsiteRefused::TOTAL_CHANGED],
        'sold no more' => [fn () => DB::connection('pgsql_admin')->table('billing_items')->where('code', 'feature.news')->update(['is_sold' => false]), PaidWebsiteRefused::COMPOSITION],
    ]);

    it('is not ordered when its price changes once the website is made', function (): void {
        $run = pwPress($this->owner, pwComposed())->ulid;
        pwOnce('INSERT INTO billing_accounts', fn () => pwRaiseNews());
        pwWork(pwJob($run));

        expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::TOTAL_CHANGED)
            ->and(pwSite()?->status)->toBe('active')
            ->and(DB::table('billing_checkouts')->count())->toBe(0);
    });

    it('says how many of a feature the waiting order holds', function (): void {
        $run = pwPress($this->owner, pwComposed([...PW_COMPOSED, 'feature.lang' => 3]))->ulid;
        pwWork(pwJob($run));

        expect(pwRead($this->owner, $run))->toMatchObject(['state' => PaidWebsiteRun::DONE])
            ->and(pwWaiting($this->owner)?->labels)->toContain('Extra language × 3')->toContain('News')
            ->and(implode('', pwWaiting($this->owner)->labels ?? []))->not->toContain(' · ');
    });

    it('gives the same run whatever the order it was put together in, and refuses another composition meanwhile', function (): void {
        $first = pwPress($this->owner, pwComposed());

        expect(pwPress($this->owner, pwComposed(array_reverse(PW_COMPOSED, true)))->ulid)->toBe($first->ulid)
            // same total asked, other features
            ->and(pwRefusal($this->owner, pwComposed(['feature.intro' => 1, 'feature.news' => 1, 'feature.proj' => 1])))->toBe(PaidWebsiteRefused::RUNNING)
            ->and(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::RUNNING);
        Queue::assertPushed(MakePaidWebsite::class, 1);
    });

    it('is refused to a member who is not the owner, and in a support session', function (): void {
        expect(pwRefusal(blockLibraryUser(1, 'payer', ['billing.manage']), pwComposed()))->toBe(PaidWebsiteRefused::OWNER_ONLY);
        pwSupport($this->owner);
        expect(pwRefusal($this->owner, pwComposed()))->toBe(PaidWebsiteRefused::SUPPORT_SESSION);
        Queue::assertNotPushed(MakePaidWebsite::class);
    });

    it('leaves a job queued before plans were put together a ready plan\'s', function (): void {
        $run = pwPress($this->owner)->ulid;
        $written = serialize(pwJob($run));
        $old = preg_replace_callback('/^O:(\d+):"([^"]+)":(\d+):/', fn (array $m): string => 'O:'.$m[1].':"'.$m[2].'":'.((int) $m[3] - 1).':',
            str_replace('s:11:"composition";a:0:{}', '', $written));
        expect($old)->not->toContain('composition');

        $job = unserialize((string) $old);
        assert($job instanceof MakePaidWebsite);
        expect($job->composition)->toBe([]);
        pwWork($job);
        pwExpectOneOfEach((string) pwRead($this->owner, $run)?->order);
    });
});

describe('the run', function (): void {
    it('is told only to those who may read what its customer pays', function (): void {
        $other = pwOtherOwner();
        $run = pwPress($this->owner)->ulid;

        expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::WAITING)
            ->and(pwRead($other, $run, 3))->toBeNull()
            // not by asking from the other customer's website either
            ->and(pwRead($other, $run))->toBeNull()
            ->and(pwRead(blockLibraryUser(1, 'editor', ['entries.view']), $run))->toBeNull()
            ->and(pwRead($this->owner, (string) Str::ulid()))->toBeNull()
            ->and(app(PaidWebsiteStarter::class)->run($this->owner, $run))->toBeNull();
    });

    it('never holds the invoice details, which travel encrypted', function (): void {
        $run = pwPress($this->owner)->ulid;
        $kept = json_encode([Cache::get('paid-website:run:'.$run), Cache::get('paid-website:customer:'.PW_CUSTOMER)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        expect(pwJob($run))->toBeInstanceOf(ShouldBeEncrypted::class);
        foreach (['An Vinh', '0101234567', 'Tràng Tiền', 'ketoan@'] as $detail) {
            expect($kept)->not->toContain($detail);
        }
    });

    it('is read the same from a store that gives numbers back as text', function (): void {
        $run = pwPress($this->owner)->ulid;
        $record = Cache::get('paid-website:run:'.$run);
        Cache::put('paid-website:run:'.$run, [...$record, 'at' => (string) $record['at']], 600);

        expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::WAITING)
            ->and(pwPress($this->owner)->ulid)->toBe($run);
    });

    it('has words for every reason, in every admin language', function (): void {
        foreach (PaidWebsiteRefused::REASONS as $reason) {
            foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
                expect(Lang::has('provisioning.paid_website.'.$reason, $locale, false))->toBeTrue("{$reason} in {$locale}");
            }
        }
    });
});

describe('the order that waits', function (): void {
    it('is read by the account owner from another website of the customer, with how to pay it', function (): void {
        $order = pwPausedOrder($this->owner);

        $told = pwWaiting($this->owner, $order);
        expect($told)->not->toBeNull()
            ->and([$told?->website, $told?->name, $told?->address])->toBe([pwSite()?->ulid, 'Chi nhánh Đà Nẵng', PW_HOST])
            ->and($told?->order)->toBe($order)
            ->and($told?->amountVnd)->toBe(pwTotal())
            ->and($told?->cycle)->toBe('monthly')
            ->and($told?->labels)->toHaveCount(1)
            ->and($told?->late)->toBeFalse()
            ->and($told?->expiresAt->isFuture())->toBeTrue()
            ->and($told?->transfer?->accountNumber)->toBe('0123456789')
            ->and($told?->transfer?->amountVnd)->toBe(pwTotal())
            ->and($told?->transfer?->content)->toContain((string) $told?->code)
            ->and((string) $told?->qrText)->toContain((string) $told?->code)
            ->and((string) $told?->qrSvg)->toContain('<svg')
            // by its code, and with no reference kept
            ->and(pwWaiting($this->owner, strtolower((string) $told?->code)))->toEqual($told)
            ->and(pwWaiting($this->owner))->toEqual($told)
            // the reads of one website still end at that website
            ->and(app(Tenancy::class)->enter(1, fn () => app(CustomerBilling::class)->order($this->owner, $order)))->toBeNull()
            ->and(app(Tenancy::class)->enter(1, fn () => app(CustomerBilling::class)->payment($this->owner, $order)))->toBeNull();
    });

    it('is told to nobody else, and is not there once paid, cancelled or its website is in the trash', function (): void {
        $other = pwOtherOwner();
        $order = pwPausedOrder($this->owner);
        $sites = DB::connection('pgsql_admin')->table('sites')->where('ulid', pwSite()?->ulid);

        expect(pwWaiting($other, $order, 3))->toBeNull()
            ->and(pwWaiting($other, $order))->toBeNull()
            ->and(pwWaiting(blockLibraryUser(1, 'payer', ['billing.manage']), $order))->toBeNull()
            // the owner, from a website where the right is not held
            ->and(pwWaiting($this->owner, $order, 2))->toBeNull()
            ->and(app(PaidWebsiteStarter::class)->waiting($this->owner, $order))->toBeNull()
            ->and(pwWaiting($this->owner, (string) Str::ulid()))->toBeNull()
            ->and(pwWaiting($this->owner, 'không phải mã'))->toBeNull();

        (clone $sites)->update(['deleted_at' => now()]);
        expect(pwWaiting($this->owner, $order))->toBeNull();
        (clone $sites)->update(['deleted_at' => null]);
        expect(pwWaiting($this->owner, $order))->not->toBeNull();

        pwPay(pwPlatformStaff(), $order);
        expect(pwWaiting($this->owner, $order))->toBeNull()->and(pwWaiting($this->owner))->toBeNull();
    });

    it('is told paid apart from cancelled once it waits no more, to the account owner alone', function (): void {
        $other = pwOtherOwner();
        $order = pwPausedOrder($this->owner);
        $ended = fn (User $actor, string $order, int $site = 1): ?PaidWebsiteEnd => app(Tenancy::class)->enter($site, fn (): ?PaidWebsiteEnd => app(PaidWebsiteStarter::class)->ended($actor, $order));
        expect($ended($this->owner, $order))->toBeNull();

        pwPay(pwPlatformStaff(), $order);
        $told = $ended($this->owner, $order);
        expect([$told?->state, $told?->name, $told?->address])->toBe([PaidWebsiteEnd::PAID, 'Chi nhánh Đà Nẵng', PW_HOST])
            ->and($told?->websiteOpen)->toBe(pwSite()?->status === 'active')
            ->and($ended($other, $order, 3))->toBeNull()
            ->and($ended(blockLibraryUser(1, 'payer', ['billing.manage']), $order))->toBeNull()
            ->and($ended($this->owner, (string) Str::ulid()))->toBeNull()
            ->and($ended($this->owner, 'không phải mã'))->toBeNull();

        pwSupport($this->owner);
        expect($ended($this->owner, $order))->toBeNull();
    });

    it('is told cancelled when it was', function (): void {
        $order = pwPausedOrder($this->owner);
        pwEndUnpaid((int) pwSite()?->id);
        $told = app(Tenancy::class)->enter(1, fn (): ?PaidWebsiteEnd => app(PaidWebsiteStarter::class)->ended($this->owner, $order));
        expect([$told?->state, $told?->websiteOpen])->toBe([PaidWebsiteEnd::CANCELLED, false]);
    });

    it('has a payment request to print once the seller is set: who sells, its day and its own lines, which add up', function (): void {
        $order = pwPausedOrder($this->owner);
        expect(pwWaiting($this->owner, $order))->not->toBeNull()->and(pwWaiting($this->owner, $order)?->request)->toBeNull();

        Seller::tidy('Công ty Thử Nghiệm', '0109999999', 'Số 1 Phố Thử, Hà Nội')->save();
        $made = DB::table('billing_checkouts')->where('ulid', $order)->sole();
        pwRaisePrice();
        $told = pwWaiting($this->owner, $order);
        $request = $told?->request;
        expect([$request?->sellerName, $request?->sellerTaxCode, $request?->sellerAddress])->toBe(['Công ty Thử Nghiệm', '0109999999', 'Số 1 Phố Thử, Hà Nội'])
            ->and($request?->madeAt->equalTo($made->created_at))->toBeTrue()
            ->and(array_column($request->lines ?? [], 'label'))->toBe($told?->labels)
            ->and(array_sum(array_column($request->lines ?? [], 'amount')) + (int) $told?->vatVnd)->toBe((int) $made->amount_vnd)
            ->and([$request?->promotionVnd, $request?->vatRateBp])->toBe([0, 1000])
            ->and(pwWaiting(pwOtherOwner(), $order, 3))->toBeNull()
            ->and(pwWaiting(blockLibraryUser(1, 'payer', ['billing.manage']), $order))->toBeNull();

        DB::table('platform_settings')->where('key', TransferAccount::KEY)->delete();
        expect(pwWaiting($this->owner, $order))->not->toBeNull()->and(pwWaiting($this->owner, $order)?->request)->toBeNull();
    });

    it('tells what a promotion took off apart from the lines of the payment request', function (): void {
        Seller::tidy('Công ty Thử Nghiệm', '0109999999', 'Số 1 Phố Thử, Hà Nội')->save();
        $order = pwPausedOrder($this->owner);
        $before = pwWaiting($this->owner, $order);
        DB::connection('pgsql_admin')->transaction(function ($admin): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->update('update billing_checkout_lines set discount_vnd = discount_vnd + 50000, promotion_discount_vnd = 50000, net_vnd = net_vnd - 50000');
            $admin->update('update billing_checkouts set net_vnd = net_vnd - 50000, vat_vnd = vat_vnd - 5000, amount_vnd = amount_vnd - 55000');
        });

        $told = pwWaiting($this->owner, $order);
        expect($told?->request?->lines)->toBe($before?->request?->lines)
            ->and($told?->request?->promotionVnd)->toBe(50_000)
            ->and(array_sum(array_column($told?->request?->lines ?? [], 'amount')) - 50_000 + (int) $told?->vatVnd)->toBe($told?->amountVnd);
    });

    it('names as buyer on the payment request who the invoice would be made out to now', function (array $kept, array $told, array $later): void {
        Seller::tidy('Công ty Thử Nghiệm', '0109999999', 'Số 1 Phố Thử, Hà Nội')->save();
        $order = pwPausedOrder($this->owner);
        $accounts = DB::connection('pgsql_admin')->table('billing_accounts')->where('tenant_id', 1);
        expect((clone $accounts)->update($kept))->toBe(1);
        expect(pwWaiting($this->owner, $order)?->request?->buyer)->toBe($told);

        // the details change while the order waits: the next read tells the new ones, as the invoice then does
        (clone $accounts)->update(['buyer_name' => 'Tên Mới']);
        expect(pwWaiting($this->owner, $order)?->request?->buyer)->toBe($later);
        pwPay(pwPlatformStaff(), $order);
        $invoice = json_decode((string) DB::table('einvoices')->sole()->buyer_snapshot, true);
        expect(['name' => $invoice['buyer_name'], 'tax_code' => $invoice['tax_code'] ?? null, 'address' => $invoice['address'] ?? null])->toBe($later);
    })->with([
        'a company' => [
            ['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Số 1 Tràng Tiền, Hà Nội'],
            ['name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Số 1 Tràng Tiền, Hà Nội'],
            ['name' => 'Tên Mới', 'tax_code' => '0101234567', 'address' => 'Số 1 Tràng Tiền, Hà Nội'],
        ],
        'a person' => [
            ['buyer_kind' => 'person', 'buyer_name' => ' Lê Thị Thử ', 'tax_code' => null, 'address' => ' '],
            ['name' => 'Lê Thị Thử', 'tax_code' => null, 'address' => null],
            ['name' => 'Tên Mới', 'tax_code' => null, 'address' => null],
        ],
    ]);

    it('names no buyer on the payment request when the customer has no details, and never another customer’s', function (): void {
        Seller::tidy('Công ty Thử Nghiệm', '0109999999', 'Số 1 Phố Thử, Hà Nội')->save();
        $order = pwPausedOrder($this->owner);
        pwOtherOwner();
        expect(DB::connection('pgsql_admin')->table('billing_accounts')->where('tenant_id', 1)->update(['tenant_id' => 2]))->toBe(1);

        expect(pwWaiting($this->owner, $order)?->request)->not->toBeNull()->and(pwWaiting($this->owner, $order)?->request?->buyer)->toBeNull();
    });

    it('still tells the order and its payment request when the buyer cannot be read', function (): void {
        Seller::tidy('Công ty Thử Nghiệm', '0109999999', 'Số 1 Phố Thử, Hà Nội')->save();
        $order = pwPausedOrder($this->owner);
        Exceptions::fake();
        pwOnce('from "billing_accounts" as "a"', fn () => DB::select('select 1/0'));

        [$told, $goesOn] = app(Tenancy::class)->enter(1, fn (): array => [app(PaidWebsiteStarter::class)->waiting($this->owner, $order), DB::scalar('select 7')]);
        expect($told?->request)->not->toBeNull()->and($told?->request?->buyer)->toBeNull()->and($goesOn)->toBe(7);
        Exceptions::assertReported(QueryException::class);
    });

    it('is not told in a support session', function (): void {
        $order = pwPausedOrder($this->owner);
        pwSupport($this->owner);

        expect(pwWaiting($this->owner, $order))->toBeNull()->and(pwWaiting($this->owner))->toBeNull();
    });
});

describe('an unpaid website', function (): void {
    it('gets a new order by the same press once its order is gone, and is neither opened nor given new free time', function (Closure $gone, bool $kept): void {
        $order = pwPausedOrder($this->owner);
        $before = pwSite();
        $gone($order, (int) $before?->id);
        if (! $kept) {
            Cache::flush();
        }

        $again = pwPress($this->owner);
        expect($again->state)->toBe(PaidWebsiteRun::WAITING)
            ->and(pwJob($again->ulid)->site)->toBe($before?->ulid);
        pwWork(pwJob($again->ulid));

        $new = (string) pwRead($this->owner, $again->ulid)?->order;
        expect($new)->not->toBe($order)
            ->and(pwSite()?->status)->toBe('paused')
            ->and(pwSite()?->last_admin_seen_at)->toBe($before?->last_admin_seen_at)
            ->and(DB::table('billing_checkouts')->where('ulid', $order)->value('status'))->toBe('cancelled')
            ->and(pwWaiting($this->owner)?->order)->toBe($new);
        pwExpectOneOfEach($new);
    })->with([
        'cancelled by staff' => [fn (string $order, int $site) => CheckoutCancellation::run(null, $order, 'billing.checkout.cancelled')],
        'run out unpaid' => [fn (string $order, int $site) => pwEndUnpaid($site)],
        'past its time to pay' => [fn (string $order, int $site) => DB::connection('pgsql_admin')->transaction(function ($admin) use ($order): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->table('billing_checkouts')->where('ulid', $order)->update(['status' => 'expired']);
        })],
    ])->with(['its run kept' => true, 'its run no longer kept' => false]);

    it('asks the price again for the new order', function (): void {
        $total = pwTotal();
        $order = pwPausedOrder($this->owner);
        CheckoutCancellation::run(null, $order, 'billing.checkout.cancelled');
        pwRaisePrice();

        expect(pwRefusal($this->owner, ['shownVnd' => $total]))->toBe(PaidWebsiteRefused::TOTAL_CHANGED);
    });

    it('gets no second order while one is open, and none this way once it was paid for', function (): void {
        $order = pwPausedOrder($this->owner);
        Cache::flush();
        expect(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::WAITING)
            ->and(pwWaiting($this->owner)?->order)->toBe($order);

        pwPay(pwPlatformStaff(), $order);
        expect(pwSite()?->status)->toBe('active')
            ->and(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::ADDRESS_TAKEN);
    });

    it('gets no new order once its plan leaves too little time to pay one, and is told so whatever the state of its order', function (string $status, string $made): void {
        $order = pwPausedOrder($this->owner);
        $more = ['hostname' => 'mot-dia-chi-khac.platform.test'];
        // pressed while a new one is taken, worked once none is
        pwPlanMade($status, ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS, '-'.(ExpireBilling::ORDER_HOURS + 1).' hours');
        Cache::flush();
        $run = $status === 'expired' ? pwPress($this->owner)->ulid : null;
        pwPlanMade($status, ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS, $made);
        if ($run !== null) {
            pwWork(pwJob($run));
            expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::FAILED)->and(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::LAST_DAYS);
        }

        expect(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::LAST_DAYS)
            ->and(pwRefusal($this->owner, $more))->toBe(PaidWebsiteRefused::LAST_DAYS)
            ->and(pwOrderRefusal($this->owner))->toBe(PaidWebsiteRefused::LAST_DAYS)
            ->and(pwWaiting($this->owner)?->order)->toBe($order)
            ->and(pwWaiting($this->owner)?->renewable)->toBeFalse()
            ->and(pwWaiting($this->owner)?->againAfter?->isFuture())->toBeTrue()
            ->and(DB::table('billing_checkouts')->pluck('status', 'ulid')->all())->toBe([$order => $status]);
        // the plan screen asks this on every render: one read of the orders, never the whole order
        DB::flushQueryLog();
        DB::enableQueryLog();
        pwOrderRefusal($this->owner);
        $reads = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'billing_checkouts'));
        DB::disableQueryLog();
        expect(count($reads))->toBe(1);
    })->with(['expired', 'open'])->with(['an hour less than that time left' => '-23 hours', 'in its last days' => '1 hour', 'the pass that gives it up late' => '3 days 5 hours']);

    it('is told no day to order again while ordering is off or staff have stopped it', function (Closure $stop): void {
        $order = pwPausedOrder($this->owner);
        pwPlanMade('expired', ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS, '1 hour');
        Cache::flush();
        expect(pwWaiting($this->owner)?->againAfter)->not->toBeNull();

        $stop();
        expect(pwWaiting($this->owner)?->order)->toBe($order)
            ->and(pwWaiting($this->owner)?->againAfter)->toBeNull()
            ->and(pwWaiting($this->owner)?->renewable)->toBeFalse();
    })->with([
        'ordering off' => [fn () => DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false'])],
        'stopped' => [fn () => DB::connection('pgsql_admin')->table('sites')->where('ulid', pwSite()?->ulid)->update(['status' => 'suspended'])],
    ]);

    it('is told to pay an order that is still to be paid, and is opened by it, though no new one is taken any more', function (): void {
        $order = pwPausedOrder($this->owner);
        pwPlanMade('open', ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS, '-1 hour');
        DB::connection('pgsql_admin')->transaction(function ($admin): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->update("update billing_checkouts set expires_at = now() + interval '5 days'");
        });
        Cache::flush();
        $told = pwWaiting($this->owner);

        expect(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::WAITING)
            ->and(pwRefusal($this->owner, ['hostname' => 'mot-dia-chi-khac.platform.test']))->toBe(PaidWebsiteRefused::WAITING)
            ->and(pwOrderRefusal($this->owner))->toBe(PaidWebsiteRefused::WAITING)
            ->and($told?->late)->toBeFalse()->and($told?->renewable)->toBeFalse()->and($told?->againAfter)->not->toBeNull();
        pwPay(pwPlatformStaff(), $order);
        expect(pwSite()?->status)->toBe('active');
    });

    it('holds a free trial at another address while its money is being checked, and none at its own', function (string $made, string $status): void {
        $order = pwPausedOrder($this->owner);
        pwPlanMade($status, ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS, $made);
        Cache::flush();

        expect(pwRefusal($this->owner, [...PW_TRIAL, 'hostname' => 'mot-dia-chi-khac.platform.test']))->toBe(PaidWebsiteRefused::LAST_DAYS)
            // a trial orders nothing: what refuses it here is the trial's own rule
            ->and([null, PaidWebsiteRefused::LAST_DAYS, PaidWebsiteRefused::WAITING])->not->toContain(pwRefusal($this->owner, PW_TRIAL))
            ->and(DB::table('billing_checkouts')->pluck('status', 'ulid')->all())->toBe([$order => $status]);
    })->with(['in its last days' => '1 hour', 'the pass that gives it up late' => '3 days 5 hours'])->with(['expired', 'open']);

    it('orders nothing for a website staff stopped after the press', function (string $status): void {
        pwPausedOrder($this->owner);
        $site = (int) pwSite()?->id;
        pwEndUnpaid($site);
        Cache::flush();
        $run = pwPress($this->owner)->ulid;
        $orders = DB::table('billing_checkouts')->count();
        DB::connection('pgsql_admin')->table('sites')->where('id', $site)->update(['status' => $status]);
        pwWork(pwJob($run));

        expect(pwRead($this->owner, $run))->toEqual(new PaidWebsiteRun($run, PaidWebsiteRun::FAILED, null, PaidWebsiteRefused::ADDRESS_TAKEN))
            ->and(DB::table('billing_checkouts')->count())->toBe($orders)
            ->and(pwSite()?->status)->toBe($status);
    })->with(['suspended', 'archived']);

    it('is told as done to the same press once it was paid for', function (): void {
        $run = pwPress($this->owner)->ulid;
        pwWork(pwJob($run));
        $order = pwRead($this->owner, $run)?->order;
        pwPay(pwPlatformStaff(), (string) $order);

        expect(pwPress($this->owner))->toEqual(new PaidWebsiteRun($run, PaidWebsiteRun::DONE, $order));
        Queue::assertPushed(MakePaidWebsite::class, 1);
    });

    it('keeps the free plan, paused, whatever plan staff put the customer on, a free one in between included, and is no drift', function (bool $open): void {
        pwPausedOrder($this->owner);
        $site = pwSite();
        if (! $open) {
            pwEndUnpaid((int) $site?->id);
        }
        $free = Plan::query()->where('key', 'free')->firstOrFail();
        $biz = Plan::query()->where('key', 'biz')->firstOrFail();

        foreach (['Nâng gói' => $biz, 'Hết hợp đồng' => $free, 'Ký lại' => $biz] as $reason => $plan) {
            $change = app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $plan, $reason);
            $this->artisan('tenancy:backfill-site-plans')->assertSuccessful();
            $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
                ->expectsOutput("Resynced 0 website(s) to their customer's plan; drift 0.")
                ->assertSuccessful();

            expect($change->freeSites)->toBe([$site?->ulid])
                ->and($change->keptSites)->toBe([])
                ->and(pwSite()?->plan_id)->toBe($free->id)
                ->and(pwSite()?->status)->toBe('paused')
                // its free time does not start again
                ->and(pwSite()?->last_admin_seen_at)->toBe($site?->last_admin_seen_at)
                ->and(DB::table('sites')->whereIn('id', [1, 2])->pluck('plan_id')->unique()->all())->toBe([$plan->id]);
        }
    })->with(['its order open' => true, 'its order run out' => false]);

    it('is an ordinary website of the customer once staff put it back on its plan: no order this way, and it follows every change', function (): void {
        pwPausedOrder($this->owner);
        $site = (string) pwSite()?->ulid;
        pwEndUnpaid((int) pwSite()?->id);
        Cache::flush();
        $held = pwPlan(3);

        expect(app(ReturnSiteToCustomerPlan::class)->handle(pwPlatformStaff(), $site, 'Khách dùng chung gói'))->toBeTrue()
            ->and([pwSite()?->status, pwSite()?->plan_id])->toBe(['active', $held])
            ->and(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::ADDRESS_TAKEN);

        foreach (['free', 'biz'] as $key) {
            $plan = Plan::query()->where('key', $key)->firstOrFail();
            expect(app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $plan, 'Đổi gói')->freeSites)->toBe([])
                ->and(pwSite()?->plan_id)->toBe($plan->id);
        }
    });
});

it('pauses the extra website when its paid plan ends past the customer\'s limit, and leaves one within it as it was', function (int $max): void {
    $staff = pwPlatformStaff();
    $order = pwPausedOrder($this->owner);
    pwPay($staff, $order);
    $held = pwPlan($max);
    [$site, $subscription] = [pwSite(), (int) DB::table('billing_checkouts')->where('ulid', $order)->value('subscription_id')];
    expect($site?->status)->toBe('active');
    app(CancelSubscription::class)->atPeriodEnd($staff, (string) $site?->ulid);
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($subscription): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update subscriptions set current_period_start = now() - interval '1 month' - interval '1 minute', current_period_end = now() - interval '1 minute' where id = ?", [$subscription]);
    });

    app(RollPeriod::class)->handle($subscription);

    $within = $max >= 3;
    expect(DB::table('subscriptions')->where('id', $subscription)->value('status'))->toBe('cancelled')
        ->and(pwSite()?->status)->toBe($within ? 'active' : 'paused')
        ->and(pwSite()?->plan_id)->toBe($within ? $held : (int) DB::table('plans')->where('key', 'free')->value('id'))
        ->and(DB::table('sites')->whereIn('id', [1, 2])->pluck('status')->unique()->all())->toBe(['active']);
    if (! $within) {
        // signing in does not open it, and it is no website «never paid for»; paying for it again opens it
        expect(app(ResumeIdleSite::class)->handle((int) $site?->id))->toBeFalse()
            ->and(pwRefusal($this->owner, ['name' => 'Tên khác']))->toBe(PaidWebsiteRefused::ADDRESS_TAKEN);
        $again = app(OpenCheckout::class)->plan($this->owner, (string) $site?->ulid, 'plan.biz', 'monthly', 'https://a.test/admin');
        pwPay($staff, $again->ulid);
        expect(pwSite()?->status)->toBe('active');
    }
})->with(['past the limit' => 2, 'within it' => 3]);

describe('the job', function (): void {
    it('makes the website on the free plan whatever the customer pays for, and opens its order', function (): void {
        $free = (int) DB::table('plans')->where('key', 'free')->value('id');
        $run = pwPress($this->owner)->ulid;
        pwWork(pwJob($run));

        $told = pwRead($this->owner, $run);
        $site = pwSite();
        expect($told?->state)->toBe(PaidWebsiteRun::DONE)
            ->and($site?->plan_id)->toBe($free)
            ->and($site?->tenant_id)->toBe(1)
            ->and($site?->ulid)->toBe(pwJob($run)->site)
            ->and($site?->name)->toBe('Chi nhánh Đà Nẵng')
            // room for one more trial: it is open while it waits
            ->and($site?->status)->toBe('active')
            ->and(DB::table('tenants')->where('id', 1)->value('plan_id'))->not->toBe($free)
            ->and(DB::table('billing_accounts')->where('tenant_id', 1)->value('buyer_name'))->toBe('Công ty TNHH An Vinh');
        pwExpectOneOfEach((string) $told?->order);
    });

    it('leaves the website paused when the customer has no room for another free one', function (): void {
        pwPlan(2);
        $run = pwPress($this->owner)->ulid;
        pwWork(pwJob($run));

        expect(pwSite()?->status)->toBe('paused');
        pwExpectOneOfEach((string) pwRead($this->owner, $run)?->order);
    });

    it('leaves no website\'s context behind', function (): void {
        pwWork(pwJob(pwPress($this->owner)->ulid));

        expect(app(CurrentSite::class)->hasId())->toBeFalse()
            ->and(DB::transactionLevel())->toBe(0)
            ->and((string) DB::scalar("select current_setting('app.current_site_id', true)"))->toBe('');
    });

    it('makes one website when two jobs of the customer both run', function (): void {
        $run = pwPress($this->owner)->ulid;
        $job = pwJob($run);
        pwWork($job);
        $order = (string) pwRead($this->owner, $run)?->order;

        // delivered again, and again as if it had stopped just before it could say it was done
        pwWork($job);
        app(PaidWebsiteRuns::class)->move($run, PaidWebsiteRun::ORDERING);
        pwWork($job);

        expect(pwRead($this->owner, $run)?->order)->toBe($order);
        pwExpectOneOfEach($order);
    });

    it('opens no order for a plan that turned to be sold by quote only while its website was being made', function (): void {
        $run = pwPress($this->owner)->ulid;
        $turned = false;
        DB::listen(function ($query) use (&$turned): void {
            if (! $turned && str_contains($query->sql, 'insert into "sites"')) {
                $turned = true;
                DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_quote_only' => true]);
            }
        });
        pwWork(pwJob($run));

        expect($turned)->toBeTrue()
            ->and(app(PaidWebsiteRuns::class)->find($run)['reason'] ?? null)->toBe(PaidWebsiteRefused::PLAN_NOT_ON_SALE)
            ->and(DB::table('billing_checkouts')->count())->toBe(0);
    });

    it('asks again whether the one who pressed may still order', function (Closure $change, string $reason): void {
        $run = pwPress($this->owner)->ulid;
        $change($this->owner);
        pwWork(pwJob($run));

        expect(DB::table('sites')->count())->toBe(2)
            ->and(DB::table('billing_checkouts')->count())->toBe(0)
            ->and(app(PaidWebsiteRuns::class)->find($run)['reason'] ?? null)->toBe($reason);
    })->with([
        'the right taken away' => [fn (User $owner) => app(Tenancy::class)->enter(1, fn () => $owner->removeRole('owner')), PaidWebsiteRefused::NOT_ALLOWED],
        'another account owner' => [fn () => DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => User::factory()->create()->id]), PaidWebsiteRefused::NOT_ALLOWED],
        'checkout switched off' => [fn () => DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']), PaidWebsiteRefused::CHECKOUT_OFF],
        'checkout switched off, for an owner who is platform staff too' => [function (User $owner): void {
            app(PlatformAccess::class)->onPlatform(fn () => $owner->assignRole('billing'));
            app(PlatformAccess::class)->forgetMemo();
            DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);
        }, PaidWebsiteRefused::CHECKOUT_OFF],
        'the plan off sale' => [fn () => DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => false]), PaidWebsiteRefused::PLAN_NOT_ON_SALE],
        'the plan sold by quote only' => [fn () => DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_quote_only' => true]), PaidWebsiteRefused::PLAN_NOT_ON_SALE],
        'another price' => [fn () => pwRaisePrice(), PaidWebsiteRefused::TOTAL_CHANGED],
    ]);

    it('settles its own website before it gives way to a lost record or another run', function (string $needle, string $status, bool $superseded): void {
        $run = pwPress($this->owner)->ulid;
        pwOnce($needle, fn () => throw new RuntimeException('it breaks here'));
        pwWorkThrows(pwJob($run));
        expect(pwSite()?->status)->toBe('provisioning');

        if ($superseded) {
            $this->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
            pwPress($this->owner, ['hostname' => 'khac.platform.test']);
        } else {
            Cache::flush();
        }
        pwWork(pwJob($run));
        $this->travelBack();

        expect(pwSite()?->status)->toBe($status)
            ->and(pwSite('khac.platform.test'))->toBeNull()
            ->and(DB::table('sites')->count())->toBe(3)
            ->and(DB::table('billing_checkouts')->count())->toBe(0);
    })->with([
        'its setup not done' => ['insert into "site_profiles"', 'paused'],
        'its setup done' => ["set status = 'active'", 'active'],
    ])->with(['its record lost' => false, 'another run in its place' => true]);

    it('leaves the website to the run in its place for the same address, which finishes it', function (Closure $late): void {
        $run = pwPress($this->owner)->ulid;
        pwOnce('insert into "site_profiles"', fn () => throw new RuntimeException('it breaks here'));
        pwWorkThrows(pwJob($run));
        $this->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
        $again = pwPress($this->owner)->ulid;
        expect(pwJob($again)->site)->toBe(pwJob($run)->site);

        $late(pwJob($run));
        expect(pwSite()?->status)->toBe('provisioning')
            ->and(DB::table('audit_logs')->where('action', 'billing.site.paused_unpaid')->count())->toBe(0);

        $this->travelBack();
        pwWork(pwJob($again));
        expect(pwSite()?->status)->toBe('active');
        pwExpectOneOfEach((string) pwRead($this->owner, $again)?->order);
    })->with([
        'tried again' => [fn (MakePaidWebsite $job) => pwWork($job)],
        'its tries spent' => [fn (MakePaidWebsite $job) => $job->failed(new RuntimeException('it breaks here'))],
    ]);

    it('settles the website when the run in its place for the same address is lost too', function (): void {
        $run = pwPress($this->owner)->ulid;
        pwOnce('insert into "site_profiles"', fn () => throw new RuntimeException('it breaks here'));
        pwWorkThrows(pwJob($run));
        $this->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
        pwPress($this->owner);
        $this->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
        pwWork(pwJob($run));
        $this->travelBack();

        expect(pwSite()?->status)->toBe('paused');
    });

    it('stops where it is, ordering nothing, when another run for the same address takes its place meanwhile', function (): void {
        $run = pwPress($this->owner)->ulid;
        $job = pwJob($run);
        $other = (string) Str::ulid();
        pwOnce('insert into "site_profiles"', fn () => app(PaidWebsiteRuns::class)->start($other, $job->customer, $job->site, PW_HOST, 'pressed again'));
        pwWork($job);

        expect(pwSite()?->status)->toBe('provisioning')
            ->and(DB::table('billing_checkouts')->count())->toBe(0)
            ->and(app(PaidWebsiteRuns::class)->find($other)['state'] ?? null)->toBe(PaidWebsiteRun::WAITING);
    });

    it('settles no website but its own', function (): void {
        $run = pwPress($this->owner)->ulid;
        $admin = DB::connection('pgsql_admin');
        $admin->table('domains')->insert(['site_id' => 2, 'hostname' => PW_HOST, 'kind' => 'subdomain', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('sites')->where('id', 2)->update(['status' => 'provisioning']);
        Cache::flush();
        pwWork(pwJob($run));

        expect(DB::table('sites')->where('id', 2)->value('status'))->toBe('provisioning');
    });

    it('makes nothing at an address another website took meanwhile', function (): void {
        $run = pwPress($this->owner)->ulid;
        DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 2, 'hostname' => PW_HOST, 'kind' => 'subdomain', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        pwWork(pwJob($run));

        expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::ADDRESS_TAKEN)
            ->and(DB::table('sites')->count())->toBe(2)
            ->and(DB::table('sites')->where('id', 2)->value('status'))->toBe('active')
            ->and(DB::table('billing_checkouts')->count())->toBe(0);
    });

    it('orders nothing when the price changes once the website is made, and goes on with it at the new price', function (): void {
        $run = pwPress($this->owner)->ulid;
        pwOnce('INSERT INTO billing_accounts', fn () => pwRaisePrice());
        pwWork(pwJob($run));

        expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::TOTAL_CHANGED)
            ->and(pwSite()?->status)->toBe('active')
            ->and(DB::table('billing_checkouts')->count())->toBe(0)
            ->and(DB::table('subscriptions')->count())->toBe(0);

        $again = pwPress($this->owner)->ulid;
        pwWork(pwJob($again));
        expect($again)->not->toBe($run);
        pwExpectOneOfEach((string) pwRead($this->owner, $again)?->order);
    });

    it('goes on after a failure at any step, on a new try and on a new press', function (string $needle, bool $newPress): void {
        $run = pwPress($this->owner)->ulid;
        pwOnce($needle, fn () => throw new RuntimeException('it breaks here'));
        expect(pwWorkThrows(pwJob($run))->getMessage())->toContain('it breaks here');

        if ($newPress) {
            pwJob($run)->failed(new RuntimeException('it breaks here'));
            expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::ERROR)
                ->and(DB::table('sites')->where('status', 'provisioning')->count())->toBe(0);
            $run = pwPress($this->owner)->ulid;
        }
        pwWork(pwJob($run));

        expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)
            ->and(pwSite()?->status)->toBe('active');
        pwExpectOneOfEach((string) pwRead($this->owner, $run)?->order);
    })->with([
        'the website\'s rows' => 'insert into "domains"',
        'its setup' => 'insert into "site_profiles"',
        'opening it' => "set status = 'active'",
        'the invoice details' => 'INSERT INTO billing_accounts',
        'the order' => 'insert into billing_checkouts',
    ])->with(['a new try' => false, 'a new press' => true]);

    it('leaves a website whose setup never finished to the next press: staff cannot put it back on the customer\'s plan', function (): void {
        $run = pwPress($this->owner)->ulid;
        pwOnce('insert into "site_profiles"', fn () => throw new RuntimeException('it breaks here'));
        pwWorkThrows(pwJob($run));
        pwJob($run)->failed(new RuntimeException('it breaks here'));
        expect(pwSite()?->status)->toBe('paused');

        $staff = pwPlatformStaff();
        $back = fn (): bool => app(ReturnSiteToCustomerPlan::class)->handle($staff, (string) pwSite()?->ulid, 'Khách dùng chung gói');
        expect($back)->toThrow(SiteReturnRefused::class, SiteReturnRefused::NO_OWNER)
            ->and(pwSite()?->status)->toBe('paused');

        $again = pwPress($this->owner)->ulid;
        pwWork(pwJob($again));
        expect(pwRead($this->owner, $again)?->state)->toBe(PaidWebsiteRun::DONE)
            ->and(pwSite()?->status)->toBe('active');
    });

    it('pauses a website that cannot be judged, and orders for it once it can be', function (): void {
        $keys = config('billing.trial_claim_keys');
        config(['billing.trial_claim_keys.current.key' => 'base64:'.base64_encode('short')]);
        $run = pwPress($this->owner)->ulid;
        pwWorkThrows(pwJob($run));
        pwJob($run)->failed(null);
        expect(pwSite()?->status)->toBe('paused')
            ->and(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::ERROR);

        config(['billing.trial_claim_keys' => $keys]);
        $again = pwPress($this->owner)->ulid;
        pwWork(pwJob($again));
        expect(pwSite()?->status)->toBe('paused');
        pwExpectOneOfEach((string) pwRead($this->owner, $again)?->order);
    });

    it('tries again when the gateway does not answer for the invoice details', function (): void {
        $run = pwPress($this->owner)->ulid;
        $this->gateway->failNext(new GatewayUnavailable('down'));
        pwWorkThrows(pwJob($run));
        expect(DB::table('billing_checkouts')->count())->toBe(0)
            ->and(pwSite()?->status)->toBe('active');

        pwWork(pwJob($run));
        pwExpectOneOfEach((string) pwRead($this->owner, $run)?->order);
    });

    it('keeps the order the gateway did not answer for, and opens another for one it broke on', function (): void {
        $run = pwPress($this->owner)->ulid;
        $broken = new class($this->gateway) implements BillingGateway
        {
            public bool $breaks = true;

            public function __construct(private FakeBillingGateway $inner) {}

            public function key(): string
            {
                return $this->inner->key();
            }

            public function ensureCustomer(BillingCustomer $customer): string
            {
                return $this->inner->ensureCustomer($customer);
            }

            public function openCheckout(CheckoutRequest $request): CheckoutSession
            {
                throw $this->breaks ? new RuntimeException('the gateway breaks') : new GatewayUnavailable('down');
            }

            public function cancelCheckout(string $checkoutUlid): void
            {
                $this->inner->cancelCheckout($checkoutUlid);
            }
        };
        app()->instance(BillingGateway::class, $broken);
        pwWorkThrows(pwJob($run));
        expect(DB::table('billing_checkouts')->where('status', 'open')->count())->toBe(0)
            ->and(pwSite()?->status)->toBe('active');

        $broken->breaks = false;
        pwWork(pwJob($run));
        pwExpectOneOfEach((string) pwRead($this->owner, $run)?->order);
    });

    it('keeps the invoice details out of a database error', function (): void {
        $run = pwPress($this->owner)->ulid;
        pwOnce('INSERT INTO billing_accounts', fn (QueryExecuted $query) => DB::select('select ?::int', ['Công ty TNHH An Vinh']));

        $thrown = pwWorkThrows(pwJob($run));
        for ($e = $thrown; $e !== null; $e = $e->getPrevious()) {
            expect($e->getMessage())->not->toContain('An Vinh');
        }
    });

    it('ends with the order when one was opened before the tries were spent', function (): void {
        $run = pwPress($this->owner)->ulid;
        pwWork(pwJob($run));
        $order = pwRead($this->owner, $run)?->order;
        app(PaidWebsiteRuns::class)->move($run, PaidWebsiteRun::ORDERING);

        pwJob($run)->failed(new RuntimeException('killed'));
        expect(pwRead($this->owner, $run))->toEqual(new PaidWebsiteRun($run, PaidWebsiteRun::DONE, $order));
    });
});

describe('the limit', function (): void {
    /** @param  array<string, mixed>  $with */
    function pwProvision(User $owner, string $host, array $with = []): void
    {
        app(ProvisionSite::class)->handle(new ProvisionSiteData(...['tenantName' => 'T1', 'siteName' => $host, 'hostname' => $host,
            'ownerEmail' => $owner->email, 'ownerName' => $owner->name, 'tenantId' => 1, 'actorUserId' => $owner->id, ...$with]));
    }

    it('gives way for the one website that waits for its payment, and for no trial', function (): void {
        pwPlan(2);
        pwWork(pwJob(pwPress($this->owner)->ulid));

        expect(fn () => pwProvision($this->owner, 'thu.platform.test'))->toThrow(SiteLimitReachedException::class)
            ->and(fn () => pwProvision($this->owner, 'hai.platform.test', ['awaitsPayment' => true, 'deferActivation' => true]))->toThrow(SiteAwaitsPaymentException::class)
            ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3);
    });

    it('gives way once: a website whose order ran out unpaid keeps the place', function (): void {
        pwPlan(2);
        pwWork(pwJob(pwPress($this->owner)->ulid));
        pwEndUnpaid((int) pwSite()?->id);

        expect(pwRefusal($this->owner, ['hostname' => 'hai.platform.test']))->toBe(PaidWebsiteRefused::OVER_LIMIT)
            ->and(fn () => pwProvision($this->owner, 'hai.platform.test', ['awaitsPayment' => true, 'deferActivation' => true]))->toThrow(SiteLimitReachedException::class)
            ->and(fn () => pwProvision($this->owner, 'thu.platform.test'))->toThrow(SiteLimitReachedException::class);
    });

    it('is asked again by the job', function (): void {
        $run = pwPress($this->owner)->ulid;
        pwPlan(1);
        pwWork(pwJob($run));

        expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::OVER_LIMIT)
            ->and(DB::table('sites')->count())->toBe(2);
    });

    it('leaves every other new website on its customer\'s plan', function (): void {
        pwProvision($this->owner, 'thu.platform.test');

        expect(pwSite('thu.platform.test')?->plan_id)->toBe(DB::table('tenants')->where('id', 1)->value('plan_id'))
            ->and(fn () => pwProvision($this->owner, 'hai.platform.test', ['awaitsPayment' => true]))->toThrow(InvalidArgumentException::class);
    });
});

it('refuses an order at another total than the one shown, leaving nothing', function (): void {
    DB::table('billing_accounts')->insert(['tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => PW_CUSTOMER, 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test']);
    $open = fn (int $shown) => app(OpenCheckout::class)->plan($this->owner, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin', 'vi', $shown);

    expect(fn () => $open(pwTotal() + 1))->toThrow(CheckoutRefused::class, CheckoutRefused::TOTAL_CHANGED)
        ->and(DB::table('subscriptions')->count() + DB::table('billing_checkouts')->count())->toBe(0)
        ->and($open(pwTotal())->amountVnd)->toBe(pwTotal());
});

it('refuses the order of a plan put together at another total than the one shown, leaving nothing', function (): void {
    DB::table('billing_accounts')->insert(['tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => PW_CUSTOMER, 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test']);
    $open = fn (int $shown) => app(OpenCheckout::class)->composition($this->owner, 'SITEA000000000000000000001', PW_COMPOSED, null, 'monthly', 'https://a.test/admin', shownVnd: $shown);

    expect(fn () => $open(383_901))->toThrow(CheckoutRefused::class, CheckoutRefused::TOTAL_CHANGED)
        ->and(DB::table('subscriptions')->count() + DB::table('billing_checkouts')->count())->toBe(0)
        ->and($open(383_900)->amountVnd)->toBe(383_900);
});

it('compares the total of a plan put together with the price it is ordered at, not with the one first read', function (): void {
    DB::table('billing_accounts')->insert(['tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => PW_CUSTOMER, 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test']);
    pwOnce('"is_composition" = ? limit 1', fn () => pwRaiseNews());

    expect(fn () => app(OpenCheckout::class)->composition($this->owner, 'SITEA000000000000000000001', PW_COMPOSED, null, 'monthly', 'https://a.test/admin', shownVnd: 383_900))
        ->toThrow(CheckoutRefused::class, CheckoutRefused::TOTAL_CHANGED)
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
});

/** @return array{0: string, 1: array<string, mixed>} website A's ulid, and what a press that copies its look sends */
function pwLook(): array
{
    app(Tenancy::class)->enter(1, fn () => SiteSetting::query()->create(['group_name' => 'theme', 'key' => 'tokens', 'value' => ['color-accent' => '#123456']]));
    $ulid = (string) DB::table('sites')->where('id', 1)->value('ulid');

    return [$ulid, ['lookFrom' => $ulid]];
}

function pwTokens(): mixed
{
    return app(Tenancy::class)->enter((int) pwSite()?->id, fn (): mixed => SiteSetting::query()->where('group_name', 'theme')->where('key', 'tokens')->first()?->value);
}

it('gives the new website the look that was asked for before it opens', function (): void {
    [$ulid, $with] = pwLook();
    $run = pwPress($this->owner, $with)->ulid;
    expect(pwJob($run)->lookFrom)->toBe($ulid);
    pwWork(pwJob($run));
    $told = pwRead($this->owner, $run);
    expect($told?->state)->toBe(PaidWebsiteRun::DONE)->and($told?->lookMissed)->toBeNull()->and(pwTokens())->toBe(['color-accent' => '#123456'])
        ->and(pwSite()?->status)->toBe('active');
    pwExpectOneOfEach((string) $told?->order);
});

it('takes another choice of look as another ask', function (): void {
    [, $with] = pwLook();
    $run = pwPress($this->owner, $with)->ulid;
    expect(pwPress($this->owner, $with)->ulid)->toBe($run)->and(pwRefusal($this->owner))->toBe(PaidWebsiteRefused::RUNNING);
});

it('refuses the look of a website that is no live one of the customer, queuing nothing', function (Closure $source): void {
    pwOtherOwner();
    expect(pwRefusal($this->owner, ['lookFrom' => $source()]))->toBe(PaidWebsiteRefused::DETAILS);
    Queue::assertNothingPushed();
})->with([
    'another customer\'s' => [fn (): string => 'SITEC000000000000000000001'],
    'one in the trash' => [function (): string {
        DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);

        return (string) DB::table('sites')->where('id', 2)->value('ulid');
    }],
    'none' => [fn (): string => 'x'],
]);

it('makes the website and its order with the starter look when the other one is gone or another customer\'s by then', function (array $change): void {
    [, $with] = pwLook();
    pwOtherOwner();
    $ulid = (string) DB::table('sites')->where('id', 2)->value('ulid');
    $run = pwPress($this->owner, ['lookFrom' => $ulid])->ulid;
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update($change === [] ? ['deleted_at' => now()] : $change);
    pwWork(pwJob($run));
    $told = pwRead($this->owner, $run);
    expect($told?->state)->toBe(PaidWebsiteRun::DONE)->and($told?->lookMissed)->toBe('B')->and(pwTokens())->toBeNull()->and(pwSite()?->status)->toBe('active');
})->with(['in the trash' => [[]], 'another customer\'s' => [['tenant_id' => 2]]]);

it('makes the order when the look cannot be copied, and reports the fault without its values', function (): void {
    [, $with] = pwLook();
    Exceptions::fake();
    $run = pwPress($this->owner, $with)->ulid;
    $armed = true;
    DB::listen(function (QueryExecuted $query) use (&$armed): void {
        if ($armed && str_starts_with($query->sql, 'insert into "site_settings"') && str_contains(json_encode($query->bindings) ?: '', '#123456')) {
            $armed = false;
            throw new QueryException('pgsql', $query->sql, $query->bindings, new PDOException('refused #123456'));
        }
    });
    pwWork(pwJob($run));
    $told = pwRead($this->owner, $run);
    expect($armed)->toBeFalse()->and($told?->state)->toBe(PaidWebsiteRun::DONE)->and($told?->lookMissed)->toBe('A')->and(pwTokens())->toBeNull();
    pwExpectOneOfEach((string) $told?->order);
    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), QueryException::class) && ! str_contains((string) $e, '#123456'));
});

it('copies nothing again when a later try goes on with the website', function (): void {
    [, $with] = pwLook();
    $run = pwPress($this->owner, $with)->ulid;
    $this->gateway->failNext(new GatewayUnavailable('fault'));
    pwWorkThrows(pwJob($run));
    expect(pwSite()?->status)->toBe('active')->and(pwTokens())->toBe(['color-accent' => '#123456']);
    app(Tenancy::class)->enter((int) pwSite()?->id, fn () => SiteSetting::query()->where('key', 'tokens')->first()?->update(['value' => ['color-accent' => '#222222']]));
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $run)?->lookMissed)->toBeNull()->and(pwTokens())->toBe(['color-accent' => '#222222']);
});

it('runs a job queued before the look could be asked for', function (): void {
    $run = pwPress($this->owner)->ulid;
    $old = str_replace('s:8:"lookFrom";s:0:"";', '', serialize(pwJob($run)), $cut);
    $old = (string) preg_replace_callback('/\AO:(\d+):"([^"]+)":(\d+):/', fn (array $m): string => "O:{$m[1]}:\"{$m[2]}\":".((int) $m[3] - 1).':', $old);
    $job = unserialize($old);
    assert($job instanceof MakePaidWebsite);
    expect($cut)->toBe(1)->and($job->lookFrom)->toBe('');
    pwWork($job);
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $run)?->lookMissed)->toBeNull();
});

/** Every try of run $run breaks at $needle (null: at the payment gateway), so it ends failed. */
function pwFails(string $run, ?string $needle = null): void
{
    if ($needle === null) {
        test()->gateway->failNext(new GatewayUnavailable('fault'));
    } else {
        pwOnce($needle, fn () => throw new RuntimeException('it breaks here'));
    }
    pwJob($run)->failed(pwWorkThrows(pwJob($run)));
    expect(pwRead(test()->owner, $run)?->state)->toBe(PaidWebsiteRun::FAILED);
}

/** The copy of the look breaks once. */
function pwBreakLook(): void
{
    Exceptions::fake();
    $armed = true;
    DB::listen(function (QueryExecuted $query) use (&$armed): void {
        if ($armed && str_starts_with($query->sql, 'insert into "site_settings"') && str_contains(json_encode($query->bindings) ?: '', '#123456')) {
            $armed = false;
            throw new RuntimeException('fault');
        }
    });
}

it('goes on with the look an earlier run of the website was asked for, when the press names none', function (): void {
    [$ulid, $with] = pwLook();
    pwFails(pwPress($this->owner, $with)->ulid, 'insert into "site_profiles"');
    expect(pwSite()?->status)->toBe('paused');
    // another address tried in between is another website's run
    app(PaidWebsiteRuns::class)->fail(pwPress($this->owner, ['hostname' => 'khac.platform.test'])->ulid, PaidWebsiteRefused::ERROR);

    $run = pwPress($this->owner)->ulid;
    expect(pwJob($run)->lookFrom)->toBe($ulid);
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $run)?->lookMissed)->toBeNull()
        ->and(pwTokens())->toBe(['color-accent' => '#123456'])->and(pwWaiting($this->owner)?->lookMissed)->toBeNull();
});

it('keeps saying that the look is missing when the order came only with a later press', function (): void {
    [, $with] = pwLook();
    pwBreakLook();
    $run = pwPress($this->owner, $with)->ulid;
    pwFails($run);
    expect(pwSite()?->status)->toBe('active')->and(pwRead($this->owner, $run)?->lookMissed)->toBe('A');

    // the website has been open since: it is not written, and the owner is told
    $run = pwPress($this->owner)->ulid;
    expect(pwRead($this->owner, $run)?->lookMissed)->toBe('A');
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $run)?->lookMissed)->toBe('A')
        ->and(pwWaiting($this->owner)?->lookMissed)->toBe('A')->and(pwTokens())->toBeNull();
});

it('copies the look with a later press onto a website that was paused, never open', function (): void {
    [, $with] = pwLook();
    pwPlan(2);
    pwBreakLook();
    $run = pwPress($this->owner, $with)->ulid;
    pwFails($run);
    expect(pwSite()?->status)->toBe('paused')->and(pwRead($this->owner, $run)?->lookMissed)->toBe('A');

    $run = pwPress($this->owner)->ulid;
    pwWork(pwJob($run));
    expect(pwSite()?->status)->toBe('paused')->and(pwRead($this->owner, $run)?->lookMissed)->toBeNull()->and(pwTokens())->toBe(['color-accent' => '#123456']);
});

it('writes no website that is open, and says so when its look is asked for', function (): void {
    [, $with] = pwLook();
    pwFails(pwPress($this->owner)->ulid);
    expect(pwSite()?->status)->toBe('active');
    $run = pwPress($this->owner, $with)->ulid;
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $run)?->lookMissed)->toBe('A')->and(pwTokens())->toBeNull();
});

it('says that the look is missing when a run ends before it came to it', function (): void {
    [, $with] = pwLook();
    pwFails(pwPress($this->owner)->ulid);
    $run = pwPress($this->owner, $with)->ulid;
    pwRaisePrice();
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::TOTAL_CHANGED)->and(pwRead($this->owner, $run)?->lookMissed)->toBe('A');
});

it('says that the look is missing when the order is found made already', function (): void {
    [, $with] = pwLook();
    pwBreakLook();
    $run = pwPress($this->owner, $with)->ulid;
    pwWork(pwJob($run));
    // as if it had stopped before it could say either
    app(PaidWebsiteRuns::class)->look($run, false);
    app(PaidWebsiteRuns::class)->move($run, PaidWebsiteRun::ORDERING);
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $run)?->lookMissed)->toBe('A');
});

it('makes the order and says that the look is missing when its source is gone by the next press', function (): void {
    $b = (string) DB::table('sites')->where('id', 2)->value('ulid');
    pwFails(pwPress($this->owner, ['lookFrom' => $b])->ulid, 'insert into "site_profiles"');
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    $run = pwPress($this->owner)->ulid;
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $run)?->lookMissed)->toBe('B');
});

it('says nothing of a look that was copied when its source is gone by the next press', function (): void {
    $b = (string) DB::table('sites')->where('id', 2)->value('ulid');
    pwFails(pwPress($this->owner, ['lookFrom' => $b])->ulid);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    $run = pwPress($this->owner)->ulid;
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $run)?->lookMissed)->toBeNull();
});

it('takes a press that names no look for the same ask as the one whose look it goes on with', function (): void {
    [, $with] = pwLook();
    $run = pwPress($this->owner, $with)->ulid;
    pwWork(pwJob($run));
    expect(pwPress($this->owner)->ulid)->toBe($run)->and(pwPress($this->owner, $with)->ulid)->toBe($run);
    // and once it is paid for
    pwPay(pwPlatformStaff(), (string) pwRead($this->owner, $run)?->order);
    expect(pwPress($this->owner)->ulid)->toBe($run)->and(pwPress($this->owner, $with)->ulid)->toBe($run);
    Queue::assertPushed(MakePaidWebsite::class, 1);
});

it('goes on with the look of the last run that stands when a press was rolled back', function (): void {
    [$ulid, $with] = pwLook();
    pwFails(pwPress($this->owner, $with)->ulid, 'insert into "site_profiles"');
    $b = (string) DB::table('sites')->where('id', 2)->value('ulid');
    $website = pwWebsite(['lookFrom' => $b]);
    expect(fn () => app(Tenancy::class)->enter(1, function () use ($website): void {
        app(PaidWebsiteStarter::class)->start($this->owner, $website);

        throw new RuntimeException('the request fails');
    }))->toThrow(RuntimeException::class, 'the request fails');
    expect(pwJob(pwPress($this->owner)->ulid)->lookFrom)->toBe($ulid);
});

it('tells the name of the website whose look was missed to the account owner alone', function (): void {
    [, $with] = pwLook();
    $run = pwPress($this->owner, $with)->ulid;
    app(PaidWebsiteRuns::class)->look($run, true);
    $member = blockLibraryUser(1, 'payer', ['billing.manage']);
    expect(pwRead($this->owner, $run)?->lookMissed)->toBe('A')
        ->and(pwRead($member, $run)?->state)->toBe(PaidWebsiteRun::WAITING)->and(pwRead($member, $run)?->lookMissed)->toBeNull();
});

it('keeps the look a website has, and says nothing is missing, when a later press names another', function (): void {
    [, $with] = pwLook();
    $run = pwPress($this->owner, $with)->ulid;
    pwWork(pwJob($run));
    expect(pwTokens())->toBe(['color-accent' => '#123456']);
    pwEndUnpaid((int) pwSite()?->id);
    $b = (string) DB::table('sites')->where('id', 2)->value('ulid');
    $again = pwPress($this->owner, ['lookFrom' => $b])->ulid;
    pwWork(pwJob($again));
    expect(pwRead($this->owner, $again)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($this->owner, $again)?->lookMissed)->toBeNull()
        ->and(pwTokens())->toBe(['color-accent' => '#123456']);
});

it('takes no earlier look when the press says that none was chosen', function (): void {
    [$ulid, $with] = pwLook();
    pwFails(pwPress($this->owner, $with)->ulid, 'insert into "site_profiles"');
    $run = pwPress($this->owner, ['lookFrom' => PaidWebsite::NO_LOOK]);
    expect(pwJob($run->ulid)->lookFrom)->toBe('')
        ->and(pwPress($this->owner, ['lookFrom' => PaidWebsite::NO_LOOK])->ulid)->toBe($run->ulid);
    pwWork(pwJob($run->ulid));
    expect(pwRead($this->owner, $run->ulid)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwTokens())->toBeNull();
});

/** What a press asks for when it asks for the free trial. */
const PW_TRIAL = ['planCode' => '', 'cycle' => '', 'shownVnd' => 0, 'buyer' => [], 'trial' => true];

function pwClaimed(int $site = 1): void
{
    DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, test()->owner->email, $site, true));
}

/** What a page that leads to the order is told for $actor. */
function pwOrderRefusal(User $actor): ?string
{
    return app(Tenancy::class)->enter(1, static fn (): ?string => app(PaidWebsiteStarter::class)->orderRefusal($actor));
}

it('tells a page whether a further website may be ordered as a press for a new address answers', function (): void {
    $owner = pwOwner();
    $more = ['hostname' => 'mot-dia-chi-khac.platform.test'];
    expect(pwOrderRefusal($owner))->toBeNull();

    $run = pwPress($owner);
    expect(pwOrderRefusal($owner))->toBe(PaidWebsiteRefused::RUNNING)->toBe(pwRefusal($owner, $more));

    pwWork(pwJob($run->ulid));
    expect(pwOrderRefusal($owner))->toBe(PaidWebsiteRefused::WAITING)->toBe(pwRefusal($owner, $more));

    pwPay(pwPlatformStaff(), (string) pwRead($owner, $run->ulid)?->order);
    expect(pwOrderRefusal($owner))->toBeNull();

    DB::connection('pgsql_admin')->table('platform_settings')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);
    expect(pwOrderRefusal($owner))->toBe(PaidWebsiteRefused::CHECKOUT_OFF)->toBe(pwRefusal($owner, $more));
});

function pwTrialRefusal(User $actor, string $host = PW_HOST): ?string
{
    return app(Tenancy::class)->enter(1, fn (): ?string => app(PaidWebsiteStarter::class)->trialRefusal($actor, $host));
}

it('opens a trial without an order, and records it as the one of its owner', function (): void {
    expect(pwTrialRefusal($this->owner))->toBeNull()->and(DB::table('trial_claim_keys')->count())->toBe(0);
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    expect(pwPress($this->owner, PW_TRIAL)->ulid)->toBe($run);
    pwWork(pwJob($run));
    $site = pwSite();
    $told = pwRead($this->owner, $run);
    expect($site?->status)->toBe('active')->and((bool) DB::table('plans')->where('id', $site?->plan_id)->value('is_free'))->toBeTrue()
        ->and([$told?->state, $told?->order, $told?->name, $told?->address])->toBe([PaidWebsiteRun::DONE, null, 'Chi nhánh Đà Nẵng', PW_HOST])
        ->and(DB::table('billing_checkouts')->count())->toBe(0)->and(DB::table('subscriptions')->count())->toBe(0)
        ->and(DB::table('trial_claims')->where('verified', true)->pluck('site_id')->all())->toBe([$site?->id])
        ->and(pwTrialRefusal($this->owner))->toBe(PaidWebsiteRefused::TRIAL_USED)
        // the same press again: the same run while its website is open, and nothing more
        ->and(pwPress($this->owner, PW_TRIAL)->ulid)->toBe($run)
        ->and(pwRefusal($this->owner, [...PW_TRIAL, 'hostname' => 'khac.platform.test']))->toBe(PaidWebsiteRefused::TRIAL_USED);

    // named to the account owner alone
    $member = blockLibraryUser(1, 'payer', ['billing.manage']);
    expect(pwRead($member, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwRead($member, $run)?->name)->toBeNull()->and(pwRead($member, $run)?->address)->toBeNull()
        ->and(pwTrialRefusal($member))->toBe(PaidWebsiteRefused::OWNER_ONLY);

    // paused since: the run tells nothing, a press opens nothing
    DB::table('sites')->where('id', $site?->id)->update(['status' => 'paused']);
    expect(pwRead($this->owner, $run))->toBeNull()->and(pwRefusal($this->owner, PW_TRIAL))->toBe(PaidWebsiteRefused::TRIAL_USED)
        ->and(pwSite()?->status)->toBe('paused');
});

it('goes on with a trial\'s website when a plan is bought at its address', function (): void {
    pwWork(pwJob(pwPress($this->owner, PW_TRIAL)->ulid));
    $site = pwSite()?->ulid;
    $run = pwPress($this->owner)->ulid;
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->order)->not->toBeNull()->and(pwSite()?->ulid)->toBe($site)->and(pwWaiting($this->owner)?->website)->toBe($site);
});

it('refuses a trial mixed with anything of an order', function (array $with): void {
    expect(fn () => pwWebsite([...PW_TRIAL, ...$with]))->toThrow(PaidWebsiteRefused::class, PaidWebsiteRefused::PLAN_NOT_ON_SALE);
})->with([[['planCode' => 'plan.biz']], [['cycle' => 'monthly']], [['shownVnd' => 1]], [['buyer' => ['buyer_name' => 'x']]], [['composition' => ['feature.news' => 1]]]]);

it('refuses a trial at the press', function (Closure $given, string $reason): void {
    $given();
    expect(pwRefusal($this->owner, PW_TRIAL))->toBe($reason);
    Queue::assertNothingPushed();
})->with([
    'the owner\'s email was claimed for a website of this customer' => [fn () => pwClaimed(), PaidWebsiteRefused::TRIAL_USED],
    'claimed for no website any more' => [function (): void {
        pwClaimed();
        DB::connection('pgsql_admin')->table('trial_claims')->update(['site_id' => null]);
    }, PaidWebsiteRefused::TRIAL_USED],
    'another website is on the free plan, paused' => [fn () => DB::connection('pgsql_admin')->table('sites')->where('id', 2)
        ->update(['plan_id' => DB::table('plans')->where('key', 'free')->value('id'), 'status' => 'paused']), PaidWebsiteRefused::TRIAL_USED],
    'no place is left' => [fn () => pwPlan(2), PaidWebsiteRefused::OVER_LIMIT],
    'a claim is stored and no key is set' => [function (): void {
        pwClaimed();
        config(['billing.trial_claim_keys.current.key' => '']);
    }, PaidWebsiteRefused::TRIAL_UNCHECKED],
    'the key is not the one its version was used with' => [function (): void {
        pwClaimed();
        config(['billing.trial_claim_keys.current.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
    }, PaidWebsiteRefused::TRIAL_UNCHECKED],
    'ordering is off' => [fn () => DB::table('platform_settings')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']), PaidWebsiteRefused::CHECKOUT_OFF],
]);

it('takes a trial website in the trash for none, and one without a key while no claim is stored', function (): void {
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['plan_id' => DB::table('plans')->where('key', 'free')->value('id'), 'deleted_at' => now()]);
    config(['billing.trial_claim_keys.current.key' => '']);
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE);
});

it('asks for the trial again before anything is made', function (): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwClaimed();
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::TRIAL_USED)->and(pwSite())->toBeNull();
});

it('opens no trial that was taken while its website was made: paused, and a plan goes on with it', function (Closure $meanwhile, string $reason): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwOnce('insert into "site_profiles"', $meanwhile);
    pwWork(pwJob($run));
    $told = pwRead($this->owner, $run);
    expect($told?->state)->toBe(PaidWebsiteRun::FAILED)->and($told?->reason)->toBe($reason)->and(pwSite()?->status)->toBe('paused');
    // tried again by the queue, and pressed again: not opened here
    app(PaidWebsiteRuns::class)->move($run, PaidWebsiteRun::MAKING);
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->reason)->toBe($reason)->and(pwRefusal($this->owner, PW_TRIAL))->not->toBeNull()->and(pwSite()?->status)->toBe('paused');

    $paid = pwPress($this->owner)->ulid;
    pwWork(pwJob($paid));
    expect(pwRead($this->owner, $paid)?->order)->not->toBeNull();
})->with([
    'its owner\'s email, for this customer' => [fn () => pwClaimed(), PaidWebsiteRefused::TRIAL_USED],
    'the last place' => [fn () => pwPlan(2), PaidWebsiteRefused::OVER_LIMIT],
]);

it('goes on with the website an unfinished trial left, and makes no second one', function (string $breaksAt): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwFails($run, $breaksAt);
    expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::ERROR)->and(pwSite()?->status)->toBe('paused');
    $site = pwSite()?->ulid;
    $again = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($again));
    expect(pwRead($this->owner, $again)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwSite()?->ulid)->toBe($site)->and(pwSite()?->status)->toBe('active')
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3);
})->with(['insert into "site_profiles"', 'insert into "content_sections"']);

it('ends as done when the website was opened and the run could not say so', function (): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($run));
    app(PaidWebsiteRuns::class)->move($run, PaidWebsiteRun::MAKING);
    pwJob($run)->failed(new RuntimeException('lost'));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(DB::table('trial_claims')->where('verified', true)->count())->toBe(1);
});

it('pauses a trial that cannot be judged where it opens', function (): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwOnce('insert into "site_profiles"', function (): void {
        pwClaimed(2);
        config(['billing.trial_claim_keys.current.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
    });
    pwFails($run);
    expect(pwRead($this->owner, $run)?->reason)->toBe(PaidWebsiteRefused::TRIAL_UNCHECKED)->and(pwSite()?->status)->toBe('paused');
});

it('opens no trial at the address of a website that waits to be paid for', function (): void {
    pwWork(pwJob(pwPress($this->owner)->ulid));
    pwEndUnpaid((int) pwSite()?->id);
    expect(pwSite()?->status)->toBe('active')->and(pwRefusal($this->owner, PW_TRIAL))->toBe(PaidWebsiteRefused::TRIAL_USED);
});

it('gives one person one trial, whichever customer of theirs asks', function (): void {
    pwOtherOwner();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 2)->update(['owner_user_id' => $this->owner->id, 'plan_id' => pwPlan(3)]);
    app(Tenancy::class)->enter(3, fn () => grantRole($this->owner, 'owner', PermissionRegistry::TENANT_PERMISSIONS));
    app(TeamContext::class)->forget();
    $second = [...PW_TRIAL, 'hostname' => 'cua-hang.platform.test'];
    // both asked for before either was made
    $run = pwPress($this->owner, $second, 3)->ulid;
    pwWork(pwJob(pwPress($this->owner, PW_TRIAL)->ulid));
    expect(app(TrialSiteGuard::class)->askedFor(2))->toBe(TrialSiteGuard::CLAIMED);

    pwWork(pwJob($run));
    expect([pwRead($this->owner, $run, 3)?->state, pwRead($this->owner, $run, 3)?->reason])->toBe([PaidWebsiteRun::FAILED, PaidWebsiteRefused::TRIAL_USED])
        ->and(pwSite('cua-hang.platform.test'))->toBeNull()->and(pwSite()?->status)->toBe('active')
        ->and(fn () => pwPress($this->owner, $second, 3))->toThrow(PaidWebsiteRefused::class, PaidWebsiteRefused::TRIAL_USED);
});

/** The free plan is announced only. */
function pwAnnounced(): void
{
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.free')->update(['is_coming_soon' => true]);
    CatalogSettings::bumpVersion();
}

/** While what this gives is true, the price list changes each time it is read. */
function pwListChanges(): stdClass
{
    $armed = (object) ['on' => true];
    DB::listen(function (QueryExecuted $query) use ($armed): void {
        if ($armed->on && str_contains($query->sql, 'from "billing_plan_items"')) {
            CatalogSettings::bumpVersion();
        }
    });

    return $armed;
}

/** Run $run got no further, and nobody is at it any more. */
function pwLost(string $run): void
{
    app(PaidWebsiteRuns::class)->move($run, PaidWebsiteRun::MAKING);
    test()->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
    expect(pwRead(test()->owner, $run)?->state)->toBe(PaidWebsiteRun::FAILED);
}

it('makes no trial while the free plan is not on offer, asked at the press and again before anything is made', function (Closure $close): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    $close();
    CatalogSettings::bumpVersion();
    pwWork(pwJob($run));
    expect([pwRead($this->owner, $run)?->state, pwRead($this->owner, $run)?->reason])->toBe([PaidWebsiteRun::FAILED, PaidWebsiteRefused::PLAN_NOT_ON_SALE])
        ->and(pwSite())->toBeNull()->and(pwRefusal($this->owner, PW_TRIAL))->toBe(PaidWebsiteRefused::PLAN_NOT_ON_SALE);
    Queue::assertPushed(MakePaidWebsite::class, 1);
})->with([
    'announced only' => [fn () => pwAnnounced()],
    'not active' => [fn () => DB::connection('pgsql_admin')->table('plans')->where('key', 'free')->update(['is_active' => false])],
    'no plan is free' => [fn () => DB::connection('pgsql_admin')->table('plans')->where('key', 'free')->update(['is_free' => false])],
]);

it('opens no trial when the free plan went off offer while its website was made, and records no claim', function (): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwOnce('insert into "site_profiles"', fn () => pwAnnounced());
    pwWork(pwJob($run));
    expect([pwRead($this->owner, $run)?->state, pwRead($this->owner, $run)?->reason])->toBe([PaidWebsiteRun::FAILED, PaidWebsiteRefused::PLAN_NOT_ON_SALE])
        ->and(pwSite()?->status)->toBe('paused')->and(DB::table('trial_claims')->count())->toBe(0);

    $paid = pwPress($this->owner)->ulid;
    pwWork(pwJob($paid));
    expect(pwRead($this->owner, $paid)?->order)->not->toBeNull();
});

it('takes a price list that cannot be read now for no closed free plan: asked again', function (): void {
    $changes = pwListChanges();
    expect(pwRefusal($this->owner, PW_TRIAL))->toBe(PaidWebsiteRefused::ERROR);
    $changes->on = false;
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    $changes->on = true;
    expect(pwWorkThrows(pwJob($run)))->toBeInstanceOf(PaidWebsiteRefused::class)->and(pwSite())->toBeNull();
    // and where the website opens
    $changes->on = false;
    pwOnce('insert into "site_profiles"', function () use ($changes): void {
        $changes->on = true;
    });
    pwWorkThrows(pwJob($run));
    expect(pwSite()?->status)->toBe('provisioning')->and(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::MAKING);
    $changes->on = false;
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwSite()?->status)->toBe('active');
});

it('ends a new press as done for the trial website that a lost run had opened', function (Closure $since): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($run));
    $site = pwSite()?->ulid;
    pwLost($run);
    $since();
    $again = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($again));
    expect($again)->not->toBe($run)->and(pwRead($this->owner, $again)?->state)->toBe(PaidWebsiteRun::DONE)
        ->and(pwSite()?->ulid)->toBe($site)->and(pwSite()?->status)->toBe('active')
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3)->and(DB::table('trial_claims')->where('verified', true)->count())->toBe(1);
})->with([
    'nothing changed' => [fn () => null],
    'no place is left for another' => [fn () => pwPlan(2)],
    'the free plan is closed to others' => [fn () => pwAnnounced()],
]);

it('refuses a press for the trial website a lost run had opened when the claim is not its own', function (?int $site): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($run));
    pwLost($run);
    DB::connection('pgsql_admin')->table('trial_claims')->update(['site_id' => $site]);
    expect(pwRefusal($this->owner, PW_TRIAL))->toBe(PaidWebsiteRefused::TRIAL_USED);
})->with(['another website\'s' => [1], 'one that names no website' => [null]]);

it('goes on with a half made trial website after a press for it that came to nothing', function (bool $queued): void {
    pwFails(pwPress($this->owner, PW_TRIAL)->ulid, 'insert into "site_profiles"');
    $site = pwSite()?->ulid;
    expect(pwSite()?->status)->toBe('paused');
    if ($queued) {
        pwPress($this->owner, PW_TRIAL);
        $this->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
    } else {
        $queue = Queue::getFacadeRoot();
        $down = Mockery::mock(QueueFactory::class);
        $down->shouldReceive('connection')->once()->andThrow(new RuntimeException('the queue is down'));
        app()->instance('queue', $down);
        $second = pwPress($this->owner, PW_TRIAL)->ulid;
        app()->instance('queue', $queue);
        expect(pwRead($this->owner, $second)?->reason)->toBe(PaidWebsiteRefused::ERROR);
    }
    $third = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($third));
    expect(pwRead($this->owner, $third)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwSite()?->ulid)->toBe($site)->and(pwSite()?->status)->toBe('active')
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3);
})->with(['it could not be queued' => false, 'its run was lost before it began' => true]);

/** A trial's website, paused before its setup was done. */
function pwHalfMade(): string
{
    pwFails(pwPress(test()->owner, PW_TRIAL)->ulid, 'insert into "site_profiles"');
    expect(pwSite()?->status)->toBe('paused');

    return (string) pwSite()?->ulid;
}

/** Website B of the customer goes on the free plan. */
function pwOtherFree(): void
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['plan_id' => DB::table('plans')->where('key', 'free')->value('id')]);
}

it('tells a page the same for the address typed as the press', function (Closure $given, ?string $reason): void {
    $given();
    expect(pwTrialRefusal($this->owner))->toBe($reason)->and(pwRefusal($this->owner, PW_TRIAL))->toBe($reason);
})->with([
    'nothing is there' => [fn () => null, null],
    'half made' => [fn () => pwHalfMade(), null],
    'half made, and another website of the customer is on the free plan' => [function (): void {
        pwHalfMade();
        pwOtherFree();
    }, PaidWebsiteRefused::TRIAL_USED],
    'half made, and the trial was claimed for another website' => [function (): void {
        pwHalfMade();
        pwClaimed();
    }, PaidWebsiteRefused::TRIAL_USED],
    'half made, and nothing is kept of its run' => [function (): void {
        pwHalfMade();
        Cache::flush();
    }, null],
    'half made by a press with a plan' => [fn () => pwFails(pwPress(test()->owner)->ulid, 'insert into "site_profiles"'), PaidWebsiteRefused::TRIAL_USED],
    'nothing is there, and paused websites take the place a new one needs' => [function (): void {
        pwPlan(1);
        DB::connection('pgsql_admin')->table('sites')->whereIn('id', [1, 2])->update(['status' => 'paused']);
    }, PaidWebsiteRefused::OVER_LIMIT],
    'half made, and no place is left' => [function (): void {
        pwHalfMade();
        pwPlan(2);
    }, PaidWebsiteRefused::OVER_LIMIT],
    'opened by a lost run, and no place is left for another' => [function (): void {
        $run = pwPress(test()->owner, PW_TRIAL)->ulid;
        pwWork(pwJob($run));
        pwLost($run);
        pwPlan(2);
    }, null],
    'opened by a lost run, and paused since' => [function (): void {
        $run = pwPress(test()->owner, PW_TRIAL)->ulid;
        pwWork(pwJob($run));
        pwLost($run);
        DB::table('sites')->where('ulid', pwSite()?->ulid)->update(['status' => 'paused']);
    }, PaidWebsiteRefused::TRIAL_USED],
    'a website made to be paid for, on another plan' => [function (): void {
        pwWork(pwJob(pwPress(test()->owner)->ulid));
        pwEndUnpaid((int) pwSite()?->id);
        DB::connection('pgsql_admin')->table('sites')->where('ulid', pwSite()?->ulid)->update(['plan_id' => pwPlan(4)]);
        DB::connection('pgsql_admin')->table('trial_claims')->delete();
    }, PaidWebsiteRefused::ADDRESS_TAKEN],
]);

it('answers for the address of a finished website of another customer as for a free one', function (): void {
    $other = pwOtherOwner(); // its website is number 3
    DB::connection('pgsql_admin')->table('tenants')->where('id', 2)->update(['plan_id' => pwPlan(3)]);
    pwWork(pwJob(pwPress($other, ['hostname' => 'cua-ho.platform.test'], 3)->ulid));
    expect(pwSite('cua-ho.platform.test'))->not->toBeNull()->and(DB::table('sites')->where('tenant_id', 2)->count())->toBe(2)
        ->and(pwTrialRefusal($this->owner, 'cua-ho.platform.test'))->toBeNull();
});

it('tells a page nothing of an address that cannot be used or is not the customer\'s, and leaves out only the website there', function (): void {
    $other = pwOtherOwner(); // its website is number 3
    DB::connection('pgsql_admin')->table('tenants')->where('id', 2)->update(['plan_id' => pwPlan(3)]);
    foreach (['', '.platform.test', 'không hợp lệ', 'a.test', 'c.test'] as $host) {
        expect(pwTrialRefusal($this->owner, $host))->toBeNull();
    }
    pwHalfMade();
    // the half made one counts for every address but its own; it is told to nobody but its customer
    foreach (['', '.platform.test', 'khac.platform.test', 'c.test'] as $host) {
        expect(pwTrialRefusal($this->owner, $host))->toBe(PaidWebsiteRefused::TRIAL_USED);
    }
    expect(pwTrialRefusal($this->owner, strtoupper(PW_HOST)))->toBeNull();
    expect(app(Tenancy::class)->enter(3, fn (): ?string => app(PaidWebsiteStarter::class)->trialRefusal($other, PW_HOST)))->toBeNull();
});

it('reads what a trial left without leaving the website the page stands on', function (): void {
    pwHalfMade();
    [$refused, $site, $setting] = app(Tenancy::class)->enter(1, fn (): array => [
        app(PaidWebsiteStarter::class)->trialRefusal($this->owner, PW_HOST),
        app(CurrentSite::class)->id(), DB::scalar("select current_setting('app.current_site_id')"),
    ]);
    expect($refused)->toBeNull()->and($site)->toBe(1)->and($setting)->toBe('1');
});

it('goes on with the website a trial left half made though a late job, no longer the current one, paused it', function (): void {
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    $job = pwJob($run);
    pwOnce('insert into "site_profiles"', static fn () => throw new RuntimeException('it breaks here'));
    pwWorkThrows($job);
    expect(pwSite()?->status)->toBe('provisioning');

    $this->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
    $other = pwPress($this->owner, ['hostname' => 'khac.platform.test'])->ulid;
    pwWork($job);
    app(PaidWebsiteRuns::class)->fail($other, PaidWebsiteRefused::ERROR);

    expect(pwSite()?->status)->toBe('paused')->and(pwTrialRefusal($this->owner))->toBeNull();
    pwWork(pwJob(pwPress($this->owner, PW_TRIAL)->ulid));
    expect(pwSite()?->status)->toBe('active');
});

/** The website at PW_HOST, asked for with $first, is paid for, and its paid plan is over; its id. */
function pwPaidAndOver(array $first): int
{
    pwPlan(5);
    pwWork(pwJob(pwPress(test()->owner, $first)->ulid));
    $order = pwRead(test()->owner, $first === [] ? (string) app(PaidWebsiteRuns::class)->current((string) DB::table('tenants')->where('id', 1)->value('ulid'))['run'] : pwPressed())?->order;
    pwPay(pwPlatformStaff(), (string) $order);
    $site = (int) pwSite()?->id;
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($site): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('subscriptions')->where('site_id', $site)->update(['status' => 'cancelled']);
        $admin->table('sites')->where('id', $site)->update(['status' => 'active', 'plan_id' => DB::table('plans')->where('key', 'free')->value('id')]);
    });

    return $site;
}

/** A press with a plan for the website that is there, worked through; its run. */
function pwPressed(): string
{
    $run = pwPress(test()->owner)->ulid;
    pwWork(pwJob($run));

    return $run;
}

it('pauses a trial that was paid for and falls back while another website of the customer is open on the free plan', function (array $first, Closure $other, string $verdict): void {
    $site = pwPaidAndOver($first);
    $other();
    $guard = app(TrialSiteGuard::class);
    $trial = BillingLocks::run(static fn (BillingLocks $locks): ?array => $guard->fallBack($locks, $site, ['via' => 'test']));

    expect($trial['trial'] ?? null)->toBe($verdict)
        ->and(DB::table('sites')->where('id', $site)->value('status'))->toBe($verdict === TrialSiteGuard::OPEN ? 'active' : 'paused')
        // its owner signs in to it: the answer is the same
        ->and($verdict === TrialSiteGuard::OPEN ? $verdict : (DB::transaction(static fn (): ?array => $guard->judge($site, 'paused'))['trial'] ?? null))->toBe($verdict);
})->with([
    'a trial, another one open' => [PW_TRIAL, fn () => pwOtherFree(), TrialSiteGuard::CLAIMED],
    'a trial, no other one' => [PW_TRIAL, fn () => null, TrialSiteGuard::OPEN],
    'a trial, the other one paused' => [PW_TRIAL, function (): void {
        pwOtherFree();
        DB::table('sites')->where('id', 2)->update(['status' => 'paused']);
    }, TrialSiteGuard::OPEN],
    'made with a plan, another one open' => [[], fn () => pwOtherFree(), TrialSiteGuard::OPEN],
]);

it('answers the same at the real end of the paid period, for a customer who is on the free plan', function (array $first, int $places, bool $other, string $verdict): void {
    pwPlan(5);
    $staff = pwPlatformStaff();
    pwWork(pwJob(pwPress($this->owner, $first)->ulid));
    $order = (string) pwRead($this->owner, $first === [] ? (string) app(PaidWebsiteRuns::class)->current((string) DB::table('tenants')->where('id', 1)->value('ulid'))['run'] : pwPressed())?->order;
    pwPay($staff, $order);
    [$site, $subscription] = [pwSite(), (int) DB::table('billing_checkouts')->where('ulid', $order)->value('subscription_id')];
    $admin = DB::connection('pgsql_admin');
    $free = (int) $admin->table('plans')->where('key', 'free')->value('id');
    $admin->table('plan_features')->updateOrInsert(['plan_id' => $free, 'feature_key' => 'sites.max'], ['value' => json_encode($places)]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    // the customer's other websites: one open on the free plan, or none open at all
    $admin->table('sites')->whereIn('id', [1, 2])->update(['plan_id' => $free, 'status' => 'paused']);
    $admin->table('sites')->where('id', 2)->update(['status' => $other ? 'active' : 'paused']);
    app(CancelSubscription::class)->atPeriodEnd($staff, (string) $site?->ulid);
    $admin->transaction(function ($admin) use ($subscription): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update subscriptions set current_period_start = now() - interval '1 month' - interval '1 minute', current_period_end = now() - interval '1 minute' where id = ?", [$subscription]);
    });

    app(RollPeriod::class)->handle($subscription);

    $told = json_decode((string) $admin->table('audit_logs')->where('action', 'billing.subscription.ended')->orderByDesc('id')->value('meta'), true);
    expect($told['trial'] ?? null)->toBe($verdict)
        ->and(pwSite()?->plan_id)->toBe($free)
        ->and(pwSite()?->status)->toBe($verdict === TrialSiteGuard::OPEN ? 'active' : 'paused');
})->with([
    'a trial, one place and another one open' => [PW_TRIAL, 1, true, TrialSiteGuard::OVER_LIMIT],
    'a trial, room left but another one open' => [PW_TRIAL, 5, true, TrialSiteGuard::CLAIMED],
    'a trial, no other one open' => [PW_TRIAL, 1, false, TrialSiteGuard::OPEN],
    'made with a plan, room left and another one open' => [[], 5, true, TrialSiteGuard::OPEN],
]);

it('lets a trial never paid for stay open beside another free website, and not open again beside it', function (string $status, string $other, string $verdict, bool $otherEnded = false): void {
    pwPlan(5);
    pwWork(pwJob(pwPress($this->owner, PW_TRIAL)->ulid));
    $site = (int) pwSite()?->id;
    expect(pwSite()?->status)->toBe('active');
    pwOtherFree();
    DB::table('sites')->where('id', $site)->update(['status' => $status]);
    DB::table('sites')->where('id', 2)->update(['status' => $other]);
    if ($otherEnded) {
        $price = DB::table('billing_item_prices as p')->join('billing_items as i', 'i.id', '=', 'p.item_id')->where('i.code', 'plan.biz')->first(['p.id', 'p.item_id']);
        DB::connection('pgsql_admin')->table('subscriptions')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 2, 'item_id' => $price->item_id, 'kind' => 'plan',
            'quantity' => 1, 'cycle' => 'monthly', 'price_id' => $price->id, 'status' => 'cancelled', 'updated_at' => now()]);
    }

    expect(DB::transaction(static fn (): ?array => app(TrialSiteGuard::class)->judge($site, $status))['trial'] ?? null)->toBe($verdict);
})->with([
    'open' => ['active', 'active', TrialSiteGuard::OPEN],
    'paused' => ['paused', 'active', TrialSiteGuard::CLAIMED],
    'suspended by staff' => ['suspended', 'active', TrialSiteGuard::CLAIMED],
    'paused, the other suspended by staff, who may open it at any time' => ['paused', 'suspended', TrialSiteGuard::CLAIMED],
    'paused, the other paused too' => ['paused', 'paused', TrialSiteGuard::OPEN],
    'suspended by staff, the other too, and judged itself before it opens' => ['suspended', 'suspended', TrialSiteGuard::OPEN, true],
]);

it('tells a paused trial that another open website takes the only place, before its trial is named', function (): void {
    pwPlan(5);
    pwWork(pwJob(pwPress($this->owner, PW_TRIAL)->ulid));
    pwPlan(1);
    pwOtherFree();
    DB::table('sites')->where('id', pwSite()?->id)->update(['status' => 'paused']);

    expect(app(ResumeIdleSite::class)->attempt((int) pwSite()?->id))->toBe(ResumeOutcome::OverLimit);
});

it('takes a trial website put back on its customer\'s plan for the trial no longer', function (): void {
    $held = pwPlan(5);
    pwWork(pwJob(pwPress($this->owner, PW_TRIAL)->ulid));
    $site = (int) pwSite()?->id;
    app(SetSitePlan::class)->backToCustomer($site, 'Dùng chung gói');
    expect(pwSite()?->plan_id)->toBe($held);
    // that plan is a free one later: both websites follow it
    DB::connection('pgsql_admin')->table('plans')->where('id', $held)->update(['is_free' => true]);
    DB::table('sites')->where('id', $site)->update(['status' => 'paused']);

    expect(DB::table('sites')->where('id', 2)->value('status'))->toBe('active')
        ->and(app(ResumeIdleSite::class)->attempt($site))->toBe(ResumeOutcome::Opened);
});

it('promises no opening of a paused trial once the other paused website is open', function (): void {
    pwPlan(5);
    pwWork(pwJob(pwPress($this->owner, PW_TRIAL)->ulid));
    $site = (int) pwSite()?->id;
    $resume = app(ResumeIdleSite::class);
    DB::table('sites')->where('id', $site)->update(['status' => 'paused']);
    expect($resume->opensWithTheOthers($site))->toBeTrue();

    pwOtherFree();
    DB::table('sites')->where('id', 2)->update(['status' => 'paused']);
    expect($resume->opensWithTheOthers($site))->toBeFalse()
        // the other was not asked for as the trial: there is room for both
        ->and($resume->opensWithTheOthers(2))->toBeTrue()
        ->and($resume->handle(2))->toBeTrue()
        ->and($resume->handle($site))->toBeFalse();
});

it('goes on with a half made trial website after a press with a plan that set nothing up', function (Closure $paid): void {
    $site = pwHalfMade();
    $paid();
    expect(pwTrialRefusal($this->owner))->toBeNull();
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE)->and(pwSite()?->ulid)->toBe($site)->and(pwSite()?->status)->toBe('active')
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3)
        ->and(DB::table('trial_claims')->where('verified', true)->pluck('site_id')->all())->toBe([pwSite()?->id]);
})->with([
    'its run was lost before it began' => [function (): void {
        pwPress(test()->owner);
        test()->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
    }],
    'its total changed' => [function (): void {
        $run = pwPress(test()->owner)->ulid;
        pwRaisePrice();
        pwWork(pwJob($run));
        expect(pwRead(test()->owner, $run)?->reason)->toBe(PaidWebsiteRefused::TOTAL_CHANGED);
    }],
    'its setup broke too' => [fn () => pwFails(pwPress(test()->owner)->ulid, 'insert into "site_profiles"')],
    'two of them' => [function (): void {
        pwFails(pwPress(test()->owner)->ulid, 'insert into "site_profiles"');
        pwPress(test()->owner);
        test()->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
    }],
]);

it('takes a half made trial website for one no longer once a press with a plan set it up', function (Closure $paid): void {
    pwHalfMade();
    $paid();
    expect(pwTrialRefusal($this->owner))->toBe(PaidWebsiteRefused::TRIAL_USED)->and(pwRefusal($this->owner, PW_TRIAL))->toBe(PaidWebsiteRefused::TRIAL_USED);
})->with([
    'its order could not be opened' => [fn () => pwFails(pwPress(test()->owner)->ulid)],
    'its run was lost before the order' => [function (): void {
        $run = pwPress(test()->owner)->ulid;
        test()->gateway->failNext(new GatewayUnavailable('fault'));
        pwWorkThrows(pwJob($run));
        pwLost($run);
    }],
    'its order ran out' => [function (): void {
        pwWork(pwJob(pwPress(test()->owner)->ulid));
        pwEndUnpaid((int) pwSite()?->id);
    }],
    'the run ended before it could say so' => [function (): void {
        $run = pwPress(test()->owner)->ulid;
        $runs = app(PaidWebsiteRuns::class);
        pwFails($run);
        $runs->fail($run, PaidWebsiteRefused::ERROR);
        $runs->move($run, PaidWebsiteRun::MAKING);
        pwJob($run)->failed(new RuntimeException('it breaks here'));
        expect(pwRead(test()->owner, $run)?->state)->toBe(PaidWebsiteRun::FAILED);
    }],
]);

it('takes a trial website for half made no longer once its setup is done', function (): void {
    pwFails(pwPress($this->owner, PW_TRIAL)->ulid, 'insert into "site_profiles"');
    $second = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($second));
    pwLost($second);
    // it was open, and is paused since: only signing in to it opens it
    DB::table('sites')->where('ulid', pwSite()?->ulid)->update(['status' => 'paused']);
    expect(pwRefusal($this->owner, PW_TRIAL))->toBe(PaidWebsiteRefused::TRIAL_USED)->and(pwSite()?->status)->toBe('paused');
});

it('opens no trial beside another website of the customer that went on the free plan meanwhile, where no claim tells it', function (Closure $given): void {
    $given();
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwOnce('insert into "site_profiles"', fn () => DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['plan_id' => DB::table('plans')->where('key', 'free')->value('id')]));
    pwWork(pwJob($run));
    expect([pwRead($this->owner, $run)?->state, pwRead($this->owner, $run)?->reason])->toBe([PaidWebsiteRun::FAILED, PaidWebsiteRefused::TRIAL_USED])
        ->and(pwSite()?->status)->toBe('paused');
})->with([
    'the owner\'s email is not verified' => [fn () => DB::table('users')->where('id', test()->owner->id)->update(['email_verified_at' => null])],
    'no key is set' => [fn () => config(['billing.trial_claim_keys.current.key' => ''])],
]);

it('takes a trial website staff stopped for the trial that was had, and leaves it stopped', function (): void {
    DB::table('users')->where('id', $this->owner->id)->update(['email_verified_at' => null]); // no verified claim tells it
    $run = pwPress($this->owner, PW_TRIAL)->ulid;
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::DONE);
    DB::connection('pgsql_admin')->table('sites')->where('ulid', pwSite()?->ulid)->update(['status' => 'suspended']);
    expect(pwRead($this->owner, $run))->toBeNull()->and(pwRefusal($this->owner, PW_TRIAL))->toBe(PaidWebsiteRefused::TRIAL_USED)
        ->and(pwRefusal($this->owner, [...PW_TRIAL, 'hostname' => 'khac.platform.test']))->toBe(PaidWebsiteRefused::TRIAL_USED);
    // a try of the run that comes late
    app(PaidWebsiteRuns::class)->move($run, PaidWebsiteRun::MAKING);
    pwWork(pwJob($run));
    expect(pwRead($this->owner, $run)?->state)->toBe(PaidWebsiteRun::FAILED)->and(pwSite()?->status)->toBe('suspended');
});

it('reads back a job queued before a trial could be asked for as a paid one', function (): void {
    $job = pwJob(pwPress($this->owner)->ulid);
    $old = preg_replace('/s:5:"trial";b:0;/', '', serialize($job), 1, $gone);
    $old = (string) preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)/', static fn (array $m): string => $m[1].((int) $m[2] - 1), (string) $old);
    $read = unserialize($old);
    expect($gone)->toBe(1)->and($read)->toBeInstanceOf(MakePaidWebsite::class)->and($read->trial)->toBeFalse();
    pwWork($read);
    expect(pwRead($this->owner, $read->run)?->order)->not->toBeNull();
});
