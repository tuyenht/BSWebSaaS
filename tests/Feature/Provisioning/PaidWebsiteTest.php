<?php

use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\SiteAwaitsPaymentException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Jobs\MakePaidWebsite;
use App\Modules\Provisioning\Support\PaidWebsiteRuns;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Billing\GatewayUnavailable;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

const PW_CUSTOMER = 'TENANT0000000000000000001';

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
        'cycle' => 'monthly', 'shownVnd' => pwTotal(), 'buyer' => pwBuyer(), ...$with]);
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

/** Every order and plan subscription of website $site ended unpaid. */
function pwEndUnpaid(int $site): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($site): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('subscriptions')->where('site_id', $site)->update(['status' => 'cancelled']);
        $admin->table('billing_checkouts')->where('site_id', $site)->update(['status' => 'cancelled']);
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
        $session = app('session')->driver();
        request()->setLaravelSession($session);
        auth()->login($this->owner);
        app(SupportSession::class)->start(User::factory()->create(), $this->owner, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
        app()->rebinding('request', function ($app, Request $request) use ($session): void {
            if (! $request->hasSession()) {
                $request->setLaravelSession($session);
            }
        });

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

describe('the run', function (): void {
    it('is told only to those who may read what its customer pays', function (): void {
        $admin = DB::connection('pgsql_admin');
        $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $other = pwOwner(2, 3);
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
        'the plan off sale' => [fn () => DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => false]), PaidWebsiteRefused::PLAN_NOT_ON_SALE],
        'another price' => [fn () => pwRaisePrice(), PaidWebsiteRefused::TOTAL_CHANGED],
    ]);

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
