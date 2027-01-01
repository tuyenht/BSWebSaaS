<?php

use App\Modules\Admin\Livewire\Websites\Create;
use App\Modules\Admin\Notifications\NewWebsiteRequestedNotification;
use App\Modules\Admin\Notifications\ServiceQuoteRequestedNotification;
use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Admin\Support\PricePageContent;
use App\Modules\Admin\Support\Sites\AskForNewWebsite;
use App\Modules\Admin\Support\Sites\NewWebsiteAddress;
use App\Modules\Admin\Support\Sites\NewWebsitePlans;
use App\Modules\Admin\Support\Sites\NewWebsiteServices;
use App\Modules\Admin\Support\Sites\SiteWizard;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomPlanOffer;
use App\Modules\Billing\Support\Seller;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Provisioning\Jobs\MakePaidWebsite;
use App\Modules\Provisioning\Support\PaidWebsiteRuns;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\FakeBillingGateway;
use Tests\Fixtures\LastPlaceTaken;
use Tests\Fixtures\WindowOver;

/*
 * «Tạo website mới» (Livewire\Websites\Create): the account owner orders a further website on a ready paid plan.
 * Customer 1 has the websites A and B and a paid plan of the test's own; the catalog is the seeder's, with plan.biz
 * on sale. The run's job is queued by the press and worked by hand.
 */

const NW_URL = 'http://a.test/admin/websites/new';

beforeEach(function (): void {
    Cache::flush();
    nwReset();
    config(['billing.trial_claim_keys' => [
        'current' => ['version' => 1, 'key' => 'base64:'.base64_encode(str_repeat('w', 32))],
        'previous' => ['version' => 0, 'key' => ''],
    ]]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    (new BillingCatalogSeeder)->run();
    nwOnSale('biz', 'free');
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    nwSwitch(true);
    FakeBillingGateway::install();
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->updateOrInsert(['key' => 'nw-held'], ['name' => 'Gói đang dùng', 'is_active' => false, 'is_free' => false, 'sort_order' => 99, 'created_at' => now(), 'updated_at' => now()]);
    $plan = (int) $admin->table('plans')->where('key', 'nw-held')->value('id');
    $admin->table('plan_features')->updateOrInsert(['plan_id' => $plan, 'feature_key' => 'sites.max'], ['value' => json_encode(3)]);
    $this->owner = blockLibraryUser(1, 'owner');
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan, 'owner_user_id' => $this->owner->id]);
    Queue::fake();
});

afterEach(function (): void {
    nwReset();
    Cache::flush();
});

function nwReset(): void
{
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys, tenant_history, billing_discount_groups, audit_logs restart identity cascade');
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->delete();
}

function nwOnSale(string ...$plans): void
{
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', $plans)->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
}

function nwSwitch(bool $on): void
{
    DB::table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => $on ? 'true' : 'false', 'created_at' => now(), 'updated_at' => now()]);
}

/** @param  array<string, string>  $query */
function nwOpen(User $user, array $query = []): Testable
{
    return nwIn(fn (): Testable => Livewire::withQueryParams($query)->actingAs($user->fresh() ?? $user)->test(Create::class));
}

/** What $use gives inside a request of website A. */
function nwIn(Closure $use): mixed
{
    return app(Tenancy::class)->enter(1, $use);
}

/** The page on its last step, with a company's invoice details typed. */
function nwAtConfirm(User $user, string $name = 'Chi nhánh Đà Nẵng'): Testable
{
    $page = nwOpen($user);

    return nwIn(fn (): Testable => $page->set('name', $name)->call('next')->assertSet('step', 2)->call('next')->assertSet('step', 3)
        ->set('company', true)->set('companyName', 'Công ty TNHH An Vinh')->set('companyTax', '0101234567')
        ->set('companyAddress', 'Số 1 Tràng Tiền, Hà Nội')->set('companyEmail', 'ketoan@anvinh.test'));
}

function nwWork(string $run): void
{
    $job = Queue::pushed(MakePaidWebsite::class, fn (MakePaidWebsite $job): bool => $job->run === $run)->last();
    assert($job instanceof MakePaidWebsite);
    app()->call([$job, 'handle']);
}

/** The page once its order is made. */
function nwOrdered(User $user): Testable
{
    $page = nwAtConfirm($user);
    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    nwWork($page->get('run'));

    return nwIn(fn (): Testable => $page->call('look'));
}

/** The order made just now is $days days old, by the database's clock too (it is to be paid within 7); $status as the hourly pass left it. */
function nwAged(int $days, string $status): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($days, $status): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update('update billing_checkouts set status = ?, created_at = created_at - make_interval(days => ?), expires_at = expires_at - make_interval(days => ?)', [$status, $days, $days]);
        $admin->update('update subscriptions set created_at = created_at - make_interval(days => ?)', [$days]);
    });
}

/** A new price of plan.biz, $more đồng dearer, in force now. */
function nwPrice(int $more, ?int $yearlyMonths = 10): string
{
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $price = $more + (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('price_vnd');
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => $price, 'yearly_months' => $yearlyMonths, 'apply_to' => 'renewal',
    ]);
    CatalogSettings::bumpVersion();

    return number_format($price, 0, ',', '.').' ₫';
}

it('goes from the details to the order to pay, with its QR code and what to copy', function (): void {
    $page = nwOpen($this->owner);
    nwIn(function () use ($page): void {
        $page->assertSee('Website mới dùng cho việc gì?')->set('name', 'Chi nhánh Đà Nẵng')->assertSet('address', 'chi-nhanh-da-nang')->assertSee('Dùng được')
            ->call('next')->assertSet('step', 2)->assertSee('Chọn gói cho «Chi nhánh Đà Nẵng»')->assertSeeHtml('data-nw-plan="plan.biz"')
            ->call('next')->assertSet('step', 3)->assertSee('Thanh toán bằng chuyển khoản')->assertSee('0123 4567 89')
            ->call('press')->assertSet('refusal', '')->assertSee('Đang tạo website «Chi nhánh Đà Nẵng»')->assertSee('chi-nhanh-da-nang.platform.test');
    });
    $run = $page->get('run');
    expect($run)->toMatch('/\A[0-9A-Za-z]{26}\z/');
    Queue::assertPushed(MakePaidWebsite::class, 1);

    nwWork($run);
    nwIn(fn () => $page->call('look')->assertSee('Đã tạo website «Chi nhánh Đà Nẵng»')->assertSeeHtml('data:image/svg+xml;base64,')
        ->assertSeeHtml('data-nw-ask="30000"')->assertSee('0123 4567 89')
        ->assertSeeHtml('chi-nhanh-da-nang.platform.test/admin/settings/billing'));
    $order = DB::table('billing_checkouts')->sole();
    expect($page->html())->toContain($order->code)->toContain(OrderText::inline((int) $order->amount_vnd))->not->toContain('data-nw-amount')
        ->and($page->get('order'))->toBe($order->ulid);
});

it('opens at its own address inside the admin', function (): void {
    $this->actingAs($this->owner)->get(NW_URL)->assertOk()->assertSee('Tạo website mới')->assertSee('Lĩnh vực');
});

it('tells a member who may not order whom to ask, and does nothing for them', function (string $who): void {
    $member = blockLibraryUser(1, $who === 'delegate' ? 'owner' : 'editor');
    $this->owner->forceFill(['name' => 'Nguyễn Văn Hòa'])->save();
    $page = nwOpen($member);
    nwIn(fn () => $page->assertSee('Bạn chưa được tạo website mới')->assertSee('Nguyễn Văn Hòa')->assertDontSee('Lĩnh vực')
        ->set('name', 'Chi nhánh')->call('next')->call('press')->call('discard')->call('again')->call('another')->call('reload')->call('editBuyer')->call('back')->call('look')->set('choice', ['feature:news' => 1])->call('takeTip')->call('asPlan')
        ->assertSet('step', 1)->assertSet('editing', false)->assertSet('own', false));
    Queue::assertNothingPushed();
})->with(['member', 'delegate']);

it('refuses staff in a support session, in the words they are told elsewhere', function (): void {
    // a page that stands at the features already, with a ready plan to take in their place
    $open = nwAtPlans($this->owner);
    nwIn(fn () => $open->set('choice.feature:proj', 0)->assertSet('own', true)->assertSeeHtml('data-nw-tip'));
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($this->owner);
    app(SupportSession::class)->start(User::factory()->create(), $this->owner, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSee(__('provisioning.paid_website.support_session'))->assertDontSee('Lĩnh vực')
        ->set('name', 'Chi nhánh')->assertSet('address', '')->call('next')->call('press')->call('again')->call('another')->call('reload')->assertSet('step', 1)->assertSet('order', '')
        ->set('choice', ['feature:intro' => 1])->assertSet('own', false)->call('takeTip')->call('asPlan')->assertDispatched('nw-focus', at: '[data-nw-gate]')->assertDontSeeHtml('data-nw-block'));
    nwIn(fn () => $open->call('takeTip')->assertSet('own', true)->assertSet('choice.feature:proj', 0)->call('asPlan')->assertSet('own', true)->assertSet('choice.feature:proj', 0));
    Queue::assertNothingPushed();
});

it('says ordering is not open while the switch is off or no plan is on sale', function (string $why): void {
    if ($why === 'off') {
        nwSwitch(false);
    } else {
        DB::connection('pgsql_admin')->table('plans')->update(['is_active' => false]);
        CatalogSettings::bumpVersion();
    }
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSee('Chưa đặt mua được.')->assertSee('Về Tổng quan')->assertDontSee('Lĩnh vực')->call('press'));
    Queue::assertNothingPushed();
})->with(['off', 'none on sale']);

it('makes nothing when ordering is switched off between the last step and the press', function (): void {
    $page = nwAtConfirm($this->owner);
    nwSwitch(false);
    nwIn(fn () => $page->call('press')->assertSee('Chưa đặt mua được.'));
    Queue::assertNothingPushed();
});

it('asks for a name and a usable address before the plans', function (string $field, string $value, string $words): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->set($field, $value)->call('next')->assertSet('step', 1)->assertSee($words)
        ->assertSeeHtml('aria-invalid="true"')->assertDispatched('nw-focus', at: '[aria-invalid=true]'));
})->with([
    ['name', 'x', 'Nhập tên website, ít nhất 2 ký tự.'],
    ['address', '', 'Nhập địa chỉ, chỉ chữ không dấu, số và dấu gạch ngang.'],
    ['address', 'có dấu', 'Chỉ dùng chữ thường không dấu'],
    ['address', 'www', 'Địa chỉ này đã có website khác dùng.'],
]);

it('suggests the address from the name until it is typed', function (): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'An Vinh Export')->assertSet('address', 'an-vinh-export')->set('address', 'anvinh')->set('name', 'Tên khác')->assertSet('address', 'anvinh'));
});

it('chooses the plan suited to the field of business when it is on sale, else the first on sale', function (): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->set('industry', 'fdi')->call('next')->call('next')->assertSet('quote.plan', 'plan.biz'));

    nwOnSale('ind');
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->set('industry', 'fdi')->call('next')->assertSee('Hợp lĩnh vực bạn chọn')->call('next')->assertSet('quote.plan', 'plan.ind')
        ->call('back')->set('planCode', 'plan.biz')->call('next')->assertSet('quote.plan', 'plan.biz'));
});

it('tells each refusal at the press and keeps what was entered', function (string $reason, int $step): void {
    $page = nwAtConfirm($this->owner);
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->allows('start')->andThrow(new PaidWebsiteRefused($reason));
    $starter->allows('waiting')->andReturnNull();
    app()->instance(PaidWebsiteStarter::class, $starter);
    nwIn(fn () => $page->call('press')->assertSet('refusal', $reason)->assertSet('step', $step)->assertSeeHtml('data-nw-refusal="'.$reason.'"')
        ->assertSet('name', 'Chi nhánh Đà Nẵng')->assertSet('companyTax', '0101234567')->assertDontSee('provisioning.paid_website'));
})->with([
    [PaidWebsiteRefused::SUPPORT_SESSION, 3], [PaidWebsiteRefused::NOT_ALLOWED, 3], [PaidWebsiteRefused::OWNER_ONLY, 3], [PaidWebsiteRefused::NO_OWNER, 3],
    [PaidWebsiteRefused::CHECKOUT_OFF, 3], [PaidWebsiteRefused::WAITING, 3], [PaidWebsiteRefused::LAST_DAYS, 3], [PaidWebsiteRefused::OVER_LIMIT, 3], [PaidWebsiteRefused::RUNNING, 3],
    [PaidWebsiteRefused::DETAILS, 1], [PaidWebsiteRefused::ADDRESS_INVALID, 1], [PaidWebsiteRefused::ADDRESS_TAKEN, 1], [PaidWebsiteRefused::PLAN_NOT_ON_SALE, 2], [PaidWebsiteRefused::COMPOSITION, 2],
    [PaidWebsiteRefused::TOTAL_CHANGED, 3], [PaidWebsiteRefused::BUYER, 3], [PaidWebsiteRefused::UNAVAILABLE, 3], [PaidWebsiteRefused::ERROR, 3],
]);

it('tells why a run failed and keeps what was entered', function (string $reason, int $step): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    app(PaidWebsiteRuns::class)->fail($page->get('run'), $reason);
    nwIn(fn () => $page->call('look')->assertSet('run', '')->assertSet('refusal', $reason)->assertSet('step', $step)
        ->assertSet('name', 'Chi nhánh Đà Nẵng')->assertSet('companyName', 'Công ty TNHH An Vinh'));
})->with([
    [PaidWebsiteRefused::ADDRESS_TAKEN, 1], [PaidWebsiteRefused::PLAN_NOT_ON_SALE, 2], [PaidWebsiteRefused::OVER_LIMIT, 3],
    [PaidWebsiteRefused::UNAVAILABLE, 3], [PaidWebsiteRefused::ERROR, 3], [PaidWebsiteRefused::TOTAL_CHANGED, 3], [PaidWebsiteRefused::LAST_DAYS, 3],
]);

/** The starter as one that refuses every press for $reason, and knows of no order. */
function nwRefuses(string $reason): void
{
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->allows('start')->andThrow(new PaidWebsiteRefused($reason));
    $starter->allows('waiting')->andReturnNull();
    $starter->allows('trialRefusal')->andReturnNull();
    app()->instance(PaidWebsiteStarter::class, $starter);
}

it('names the day after which an order can be placed again while an earlier one is being checked, and none when none is known', function (): void {
    nwRefuses(PaidWebsiteRefused::LAST_DAYS);
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press')->assertSee('đang được đối chiếu tiền. Hãy thử lại sau, hoặc liên hệ bộ phận hỗ trợ.')->assertDontSee('Sau ngày'));

    app()->forgetInstance(PaidWebsiteStarter::class);
    nwOrdered($this->owner);
    nwAged(26, 'expired');
    $after = CarbonImmutable::parse((string) DB::table('subscriptions')->value('created_at'))->addDays(28)->addHour();
    nwRefuses(PaidWebsiteRefused::LAST_DAYS);
    $page = nwAtConfirm($this->owner, 'Chi nhánh Huế');
    nwIn(fn () => $page->call('press')->assertSet('refusal', PaidWebsiteRefused::LAST_DAYS)->assertSee('Chưa đặt mua được.')
        ->assertSee('đang được đối chiếu tiền. Sau ngày '.OrderText::day($after).' bạn làm lại được;'));
});

it('shows the new price when it changed, makes nothing, and orders at it on the next press', function (): void {
    $page = nwAtConfirm($this->owner);
    $seen = $page->get('quote')['amount'];
    $new = nwPrice(50_000);
    nwIn(fn () => $page->call('press')->assertSet('refusal', PaidWebsiteRefused::TOTAL_CHANGED)->assertSee('Giá vừa thay đổi.')->assertSee($new));
    Queue::assertNothingPushed();
    expect($page->get('quote')['amount'])->not->toBe($seen);

    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    Queue::assertPushed(MakePaidWebsite::class, 1);
});

it('goes back to the address when another website took it before the press', function (): void {
    $page = nwAtConfirm($this->owner);
    DB::connection('pgsql_admin')->table('domains')->insert(['site_id' => 2, 'hostname' => 'chi-nhanh-da-nang.platform.test', 'kind' => 'subdomain', 'is_primary' => false, 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    nwIn(fn () => $page->call('press')->assertSet('step', 1)->assertSee('Địa chỉ này đã có website khác dùng.')->assertDispatched('nw-focus')
        ->assertSet('name', 'Chi nhánh Đà Nẵng')->assertSet('companyAddress', 'Số 1 Tràng Tiền, Hà Nội'));
    Queue::assertNothingPushed();
});

it('refuses each company detail at its own field', function (string $field, string $value, string $words): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->set($field, $value)->call('press')->assertHasErrors([$field])->assertSee(__($words))
        ->assertSeeHtml('aria-invalid="true"')->assertDispatched('nw-focus', at: '[aria-invalid=true]')->assertSet('step', 3));
    expect(array_keys($page->errors()->toArray()))->toBe([$field]);
    Queue::assertNothingPushed();
})->with([
    ['companyName', ' ', 'billing.account.name_required'],
    ['companyTax', '123', 'billing.account.tax_code_shape'],
    ['companyAddress', '', 'billing.account.address_required'],
    ['companyEmail', 'ketoan', 'billing.account.email_shape'],
]);

it('starts from the invoice details stored: a company stays one until the owner says otherwise', function (): void {
    DB::table('billing_accounts')->insert(['tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'nw-1', 'buyer_kind' => 'company', 'buyer_name' => 'Công ty Đã Lưu',
        'tax_code' => '0101234567', 'address' => 'Hà Nội', 'invoice_email' => 'luu@anvinh.test']);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSet('company', true)->set('name', 'Chi nhánh')->call('next')->call('next')->assertSee('Công ty Đã Lưu')
        ->assertDontSeeHtml('id="nw-company"')->call('editBuyer')->assertSeeHtml('id="nw-company"')
        ->set('company', false)->assertSee($this->owner->email)->set('company', true)->assertSet('companyName', 'Công ty Đã Lưu'));
});

it('keeps the browser from writing the step, the price or the order', function (string $property, mixed $value): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set($property, $value));
})->with([['step', 3], ['quote', ['amount' => 1]], ['quote.amount', 1], ['order', 'x'], ['refusal', 'error'], ['made', true], ['sheet', true], ['companyKnown', true], ['editing', true],
    ['state', 'done'], ['buyerUnread', false], ['buyerSeen', 'x'], ['buyerSent', 'x'], ['orderUnread', false], ['addressTyped', true], ['website', 'x'], ['pressed', 'x'], ['ran', 'x'], ['trialRefused', true], ['plansOpen', true], ['own', true], ['quote.features', ['feature.news' => 1]]])->throws(CannotUpdateLockedPropertyException::class);

it('puts anything forged back in shape', function (): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', ['x'])->assertSet('name', '')->set('industry', 'nope')->assertSet('industry', 'fdi')->set('industry', ['x'])->assertSet('industry', 'fdi')
        ->set('cycle', 'weekly')->assertSet('cycle', 'monthly')->set('companyTax', ['x' => 1])->assertSet('companyTax', '')->set('company', 'yes')->assertSet('company', false)
        ->set('address', 5)->assertSet('address', '')->set('run', ['x'])->assertSet('run', '')
        ->set('name', 'Chi nhánh')->set('address', 'chi-nhanh')->set('planCode', 'plan.nope')->call('next')->assertSet('planCode', 'plan.biz')->call('next')->assertSet('quote.plan', 'plan.biz')
        ->set('planCode', 'plan.ind')->call('press')->assertSet('refusal', ''));
    Queue::assertPushed(MakePaidWebsite::class, fn (MakePaidWebsite $job): bool => $job->planCode === 'plan.biz' && $job->cycle === 'monthly');
});

it('says nothing of another customer’s run, or of one that does not exist', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    $run = $page->get('run');
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $other = blockLibraryUser(3, 'owner');
    $admin->table('tenants')->where('id', 2)->update(['owner_user_id' => $other->id]);
    app(Tenancy::class)->enter(3, fn () => Livewire::withQueryParams(['run' => $run])->actingAs($other)->test(Create::class)->assertSet('run', '')->assertSet('order', '')->assertDontSee('Chi nhánh Đà Nẵng'));

    $page = nwOpen($this->owner, ['run' => (string) Str::ulid()]);
    nwIn(fn () => $page->assertSet('run', '')->assertSet('refusal', '')->assertSee('Lĩnh vực'));
});

it('goes on with the run after a reload, with nothing personal in the address', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    $run = $page->get('run');
    // the run's reference is all the address holds
    $inAddress = array_filter((new ReflectionClass(Create::class))->getProperties(ReflectionProperty::IS_PUBLIC), fn (ReflectionProperty $p): bool => $p->getAttributes(Url::class) !== []);
    expect(array_values(array_map(fn (ReflectionProperty $p): string => $p->getName(), $inAddress)))->toBe(['run']);

    $again = nwOpen($this->owner, ['run' => $run]);
    nwIn(fn () => $again->assertSet('run', $run)->assertSeeHtml('data-nw-ask="2500"')->assertSee('Đang tạo website'));
    nwWork($run);
    $again = nwOpen($this->owner, ['run' => $run]);
    nwIn(fn () => $again->assertSee('Đã tạo website «Chi nhánh Đà Nẵng»'));
});

it('shows the order that waits when the page is opened, with how to pay it', function (): void {
    nwOrdered($this->owner);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSet('made', false)->assertSeeHtml('data-nw-found')->assertDontSee('Chưa mở được đơn')->assertSee('Website «Chi nhánh Đà Nẵng» đang chờ thanh toán')
        ->assertSee('0123 4567 89')->assertDontSee('Lĩnh vực')->call('again')->assertSet('step', 1)->assertSee('đang chờ thanh toán'));

    CheckoutCancellation::run(null, $page->get('order'), 'billing.checkout.cancelled');
    nwIn(fn () => $page->call('look')->assertSee('Đơn này đã bị hủy')->call('discard')->assertSee('Lĩnh vực'));
});

it('orders again for the same website once its order takes no money any more', function (): void {
    nwOrdered($this->owner);
    nwAged(19, 'expired');
    $page = nwOpen($this->owner);
    // it ran out by itself: nobody pressed anything, and nothing changes it any more
    nwIn(fn () => $page->assertSee('Đơn đã hết hạn.')->assertSee('còn một đơn chưa thanh toán')->assertDontSee('Chưa mở được đơn')->assertDontSee('Hãy thanh toán website đó')
        ->assertDontSeeHtml('data:image/svg+xml;base64,')->assertDontSeeHtml('data-nw-ask')->call('again')
        ->assertSet('name', 'Chi nhánh Đà Nẵng')->assertSet('address', 'chi-nhanh-da-nang')->assertSee('Dùng được')
        ->assertSeeHtml('data-nw-kept')->assertDontSeeHtml('id="nw-name"')->set('name', 'Tên khác')->call('next')->assertSet('step', 2)
        ->assertSee('Chọn gói cho «Chi nhánh Đà Nẵng»')->call('next')->call('press')->assertSet('refusal', '')->assertSee('Đang tạo website «Chi nhánh Đà Nẵng»'));
    $first = DB::table('billing_checkouts')->sole();
    nwWork($page->get('run'));
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-standing="waiting"'));
    $second = DB::table('billing_checkouts')->where('ulid', $page->get('order'))->sole();
    expect($second->id)->not->toBe($first->id)->and($second->site_id)->toBe($first->site_id)
        ->and(DB::table('sites')->where('id', $first->site_id)->value('name'))->toBe('Chi nhánh Đà Nẵng');
});

it('says so where no account receives the money', function (): void {
    nwOrdered($this->owner);
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', TransferAccount::KEY)->delete();
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSeeHtml('data-nw-no-account')->assertDontSeeHtml('data:image/svg+xml;base64,')
        ->assertDontSee('theo thông tin dưới đây')->assertSeeHtml('data-nw-amount'));
});

it('offers the year only where the plan has one, and tells its exact total', function (): void {
    $page = nwOpen($this->owner);
    $months = (int) DB::table('billing_item_prices')->where('item_id', DB::table('billing_items')->where('code', 'plan.biz')->value('id'))->value('yearly_months');
    expect($months)->toBeGreaterThan(0);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->assertSee('Trả năm · tính '.$months.' tháng')->set('cycle', 'yearly')->call('next')
        ->assertSet('quote.cycle', 'yearly')->assertSee('Phải trả cho 12 tháng (đã cộng VAT)')->assertSee('Trả trước 12 tháng, chỉ tính '.$months.' tháng'));

    nwPrice(0, null);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->assertDontSee('Trả năm')->set('cycle', 'yearly')->call('next')->assertSet('quote.cycle', 'monthly'));
});

it('asks the same number of queries whatever the number of plans on sale', function (): void {
    $count = function (): int {
        $page = nwOpen($this->owner);
        nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next'));

        return nwIn(function () use ($page): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $page->set('cycle', 'monthly');
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        });
    };
    $one = $count();
    nwOnSale('ind', 'lpk', 'shop');
    expect($count())->toBe($one);
});

it('stays usable when something it needs cannot be read, names it, and reads it again on asking', function (string $table, string $words): void {
    $mend = nwBreak($table);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSee($words)->assertSee('Thử lại')->call('press'));
    $mend();
    nwIn(fn () => $page->call('reload')->assertSee('Lĩnh vực'));
})->with([['billing_item_translations', 'Chưa tải được các gói'], ['billing_accounts', 'Chưa đọc được thông tin xuất hóa đơn đã lưu'], ['subscriptions', 'Chưa đọc được đơn đang chờ thanh toán']]);

/** Every read of $table fails in the database itself, spoiling the transaction it is in, until the closure returned is called. */
function nwBreak(string $table): Closure
{
    $broken = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$broken, $table): void {
        if ($broken && str_contains($sql, $table)) {
            DB::select('select 1 / 0');
        }
    });

    return function () use (&$broken): void {
        $broken = false;
    };
}

/** @param  array<string, string|null>  $with */
function nwStored(array $with): void
{
    DB::connection('pgsql_admin')->table('billing_accounts')->updateOrInsert(['tenant_id' => 1], ['gateway' => 'self', 'gateway_client_ref' => 'nw-1', 'updated_at' => now(), ...$with]);
}

const NW_COMPANY = ['buyer_kind' => 'company', 'buyer_name' => 'Công ty Đã Lưu', 'tax_code' => '0101234567', 'address' => 'Hà Nội', 'invoice_email' => 'luu@anvinh.test'];

const NW_PERSON = ['buyer_kind' => 'person', 'buyer_name' => 'Trần Thị Lan', 'tax_code' => '012345678901', 'address' => 'Số 5 Lê Lợi, Huế', 'invoice_email' => 'lan@anvinh.test'];

function nwJob(): MakePaidWebsite
{
    $job = Queue::pushed(MakePaidWebsite::class)->last();
    assert($job instanceof MakePaidWebsite);

    return $job;
}

it('sends the company, the plan, the term, the address and the total on the screen', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('back')->set('cycle', 'yearly')->call('next')->assertSet('step', 3));
    $quote = $page->get('quote');
    $net = 10 * (int) DB::table('billing_item_prices')->where('item_id', DB::table('billing_items')->where('code', 'plan.biz')->value('id'))->value('price_vnd');
    expect($quote['net'])->toBe($net)->and($quote['amount'])->toBe($net + $quote['vat'])
        ->and($quote['vat'])->toBe(intdiv($net * $quote['rate'] + 5000, 10_000))->and($quote['vat'])->toBeGreaterThan(0);
    nwIn(fn () => $page->assertSeeHtml('+'.OrderText::vnd($quote['vat']))->assertSeeHtml('data-nw-total>'.OrderText::vnd($quote['amount']))->call('press')->assertSet('refusal', ''));

    $job = nwJob();
    expect($job->buyer)->toEqual(['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Số 1 Tràng Tiền, Hà Nội', 'invoice_email' => 'ketoan@anvinh.test'])
        ->and([$job->shownVnd, $job->cycle, $job->planCode, $job->hostname, $job->name])
        ->toBe([$quote['amount'], 'yearly', 'plan.biz', 'chi-nhanh-da-nang.platform.test', 'Chi nhánh Đà Nẵng']);
});

it('sends a person with the tax code and address stored, which the page does not show', function (): void {
    nwStored(NW_PERSON);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->call('next')->assertSee('Trần Thị Lan')->set('personEmail', 'moi@anvinh.test')->call('press')->assertSet('refusal', ''));
    $job = nwJob();
    expect($job->buyer)->toEqual([...NW_PERSON, 'invoice_email' => 'moi@anvinh.test'])
        ->and([$job->shownVnd, $job->cycle])->toBe([$page->get('quote')['amount'], 'monthly']);
});

it('sends nothing when the stored invoice details were changed since the page showed them, and shows the new ones', function (?array $before, array $now, array $shown): void {
    if ($before !== null) {
        nwStored($before);
    }
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->call('next')->assertSet('step', 3));
    nwStored($now);
    nwIn(fn () => $page->call('press')->assertSet('refusal', Create::BUYER_CHANGED)->assertSet('step', 3)->assertSee('Thông tin xuất hóa đơn vừa được thay đổi')
        ->assertSee($now['buyer_name'])->assertDispatched('nw-focus', at: '[data-nw-notice]'));
    foreach ($shown as $property => $value) {
        expect($page->get($property))->toBe($value);
    }
    Queue::assertNothingPushed();

    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    expect(nwJob()->buyer)->toEqual($now);
})->with([
    'a company stored meanwhile' => [null, NW_COMPANY, ['company' => true, 'companyName' => 'Công ty Đã Lưu']],
    'a newer address of the company' => [NW_COMPANY, [...NW_COMPANY, 'address' => 'Đà Nẵng'], ['company' => true, 'companyAddress' => 'Đà Nẵng']],
    'a person in place of the company' => [NW_COMPANY, NW_PERSON, ['company' => false, 'personName' => 'Trần Thị Lan']],
]);

it('takes the details its own failed run stored for its own, not for a change made elsewhere', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    nwStored(nwJob()->buyer);
    app(PaidWebsiteRuns::class)->fail($page->get('run'), PaidWebsiteRefused::ERROR);
    nwIn(fn () => $page->call('look')->set('companyAddress', 'Số 2 Tràng Tiền, Hà Nội')->call('press')->assertSet('refusal', ''));
    expect(nwJob()->buyer['address'])->toBe('Số 2 Tràng Tiền, Hà Nội');
});

it('says that the stored company is replaced when the order goes to a person', function (): void {
    nwStored(NW_COMPANY);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->call('next')->assertDontSeeHtml('data-nw-replaces')->set('company', false)->assertSeeHtml('data-nw-replaces')->call('editBuyer'));
    expect($page->html())->toMatch('/id="nw-person"[^>]*\srequired/')->toMatch('/id="nw-person-email"[^>]*\srequired/');
    nwIn(fn () => $page->set('company', true)->call('editBuyer'));
    foreach (['nw-company', 'nw-tax', 'nw-company-address', 'nw-company-email'] as $field) {
        expect($page->html())->toMatch('/id="'.$field.'"[^>]*\srequired/');
    }
});

it('sends nothing when the stored invoice details cannot be read at the press, and keeps what was typed', function (): void {
    $page = nwAtConfirm($this->owner);
    $mend = nwBreak('billing_accounts');
    nwIn(fn () => $page->call('press')->assertSet('buyerUnread', true)->assertSee('Chưa đọc được thông tin xuất hóa đơn đã lưu')->call('press'));
    Queue::assertNothingPushed();
    $mend();
    nwIn(fn () => $page->call('reload')->assertSet('step', 3)->assertSet('companyName', 'Công ty TNHH An Vinh')->call('press')->assertSet('refusal', ''));
});

it('says so when the receiving account cannot be read on the last step', function (): void {
    $page = nwAtConfirm($this->owner);
    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && in_array(TransferAccount::KEY, $query->bindings, true)) {
            throw new RuntimeException('It cannot be read.');
        }
    });
    nwIn(fn () => $page->set('companyTax', '0101234567')->assertSee('Chưa đọc được tài khoản nhận tiền'));
    $broken = false;
    nwIn(fn () => $page->call('reload')->assertSet('step', 3)->assertSee('0123 4567 89'));
});

it('tells the order of a website that is paused on this page only', function (): void {
    DB::connection('pgsql_admin')->table('plan_features')->where('feature_key', 'sites.max')->update(['value' => json_encode(2)]);
    Cache::flush();
    $page = nwOrdered($this->owner);
    expect(DB::table('sites')->where('name', 'Chi nhánh Đà Nẵng')->value('status'))->toBe('paused');
    nwIn(fn () => $page->assertSee('tới lúc đó website tạm dừng')->assertSee('Xem lại đơn này bất cứ lúc nào ở trang này.')->assertSeeHtml('data:image/svg+xml;base64,')
        ->assertDontSee('Mở trang quản trị website mới')->assertDontSeeHtml('/admin/settings/billing'));
});

it('tells an order past its time to pay as its own page does: the last day, no account, a new order once one is taken', function (): void {
    nwOrdered($this->owner);
    nwAged(8, 'open');
    $page = nwOpen($this->owner);
    $lateUntil = OrderText::day(nwIn(fn () => app(PaidWebsiteStarter::class)->waiting($this->owner)->lateUntil));
    nwIn(fn () => $page->assertSeeHtml('data-nw-standing="late"')->assertSee($lateUntil)->assertDontSee('0123 4567 89')->assertDontSeeHtml('data:image/svg+xml;base64,')
        ->assertDontSee('vẫn được tính cho đơn')->assertDontSee('Đặt lại đơn')->assertDontSeeHtml('data-nw-ask')->call('again')->assertSeeHtml('data-nw-standing="late"'));

    nwAged(0, 'expired');
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-standing="late"')->assertSee('Đặt lại đơn')->call('again')->assertSee('Lĩnh vực'));
});

it('offers no new order in the last days of a plan ordered again and again, and tells the hour before which its money counts', function (): void {
    nwOrdered($this->owner);
    // a plan made 26 days ago takes money for 25; its last order was due the day before that
    nwAged(26, 'expired');
    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update billing_checkouts set created_at = created_at + interval '17 days', expires_at = expires_at + interval '17 days'");
    });
    $order = nwIn(fn () => app(PaidWebsiteStarter::class)->waiting($this->owner));
    expect($order?->standing)->toBe('checking')->and($order?->renewable)->toBeFalse();
    $told = OrderText::time($order->lateUntil).' ngày '.OrderText::day($order->lateUntil);

    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSeeHtml('data-nw-standing="checking"')->assertSee("trước {$told}, chúng tôi đang kiểm tra và sẽ báo cho bạn. Sau ngày ".OrderText::day($order->againAfter).' bạn đặt được đơn mới.')
        ->assertDontSee('Đặt lại đơn')->assertDontSee('0123 4567 89')->assertSeeHtml('data-nw-contact')
        ->call('again')->assertSeeHtml('data-nw-standing="checking"')->assertDontSee('Lĩnh vực'));
});

it('says after which day to order again as soon as no new order is taken, before the last days begin', function (): void {
    nwOrdered($this->owner);
    // a plan made 24 and a half days ago leaves 12 hours to pay; its last order was due two days ago
    nwAged(24, 'expired');
    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update("update subscriptions set created_at = created_at - interval '12 hours'");
        $admin->update("update billing_checkouts set expires_at = now() - interval '2 days'");
    });
    $order = nwIn(fn () => app(PaidWebsiteStarter::class)->waiting($this->owner));
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSeeHtml('data-nw-standing="late"')->assertSee('Chưa chuyển thì đừng chuyển cho đơn này nữa. Sau ngày '.OrderText::day($order->againAfter).' bạn đặt được đơn mới.')
        ->assertDontSee('Đặt lại đơn'));
});

it('does not take a missing receiving account for an order that ran out', function (): void {
    nwOrdered($this->owner);
    nwAged(8, 'expired');
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', TransferAccount::KEY)->delete();
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSeeHtml('data-nw-standing="late"')->assertDontSee('Đơn đã hết hạn.')->assertDontSeeHtml('data-nw-no-account'));
});

it('rounds a year told by the month up, as the public price page does', function (): void {
    $card = collect(nwIn(fn (): array => NewWebsitePlans::read('svc', 'vi')))->firstWhere('code', 'plan.biz');
    $year = $card['monthly'] * $card['months'];
    expect($card['priceYear'])->toBe(OrderText::vnd(PricePageContent::monthOfYear($year)))
        ->and((int) preg_replace('/\D/', '', $card['priceYear']) * 12)->toBeGreaterThanOrEqual($year);
});

it('says which address goes on with the website after a run that failed', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    $run = $page->get('run');
    app(PaidWebsiteRuns::class)->fail($run, PaidWebsiteRefused::ERROR);
    nwIn(fn () => $page->call('look')->assertSet('refusal', PaidWebsiteRefused::ERROR)->assertSee('đúng địa chỉ chi-nhanh-da-nang.platform.test')->assertDontSee('bạn sẽ không bị tạo hai website')
        ->call('back')->call('back')->assertDontSeeHtml('data-nw-address-note')
        ->set('address', 'cho-khac')->assertSeeHtml('data-nw-address-note')->assertSee('Lần trước có thể đã tạo website ở địa chỉ chi-nhanh-da-nang.platform.test')
        ->set('address', 'chi-nhanh-da-nang')->assertDontSeeHtml('data-nw-address-note'));

    $again = nwOpen($this->owner, ['run' => $run]);
    nwIn(fn () => $again->assertSet('step', 1)->assertSee('Hãy nhập lại đúng địa chỉ đã dùng lần đó')->assertSeeHtml('data-nw-address-note')->assertDontSee('Bấm lại'));
});

it('does not tell the words of an earlier run for a press that failed since', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    app(PaidWebsiteRuns::class)->fail($page->get('run'), PaidWebsiteRefused::ERROR);
    nwIn(fn () => $page->call('look')->assertSee('Chưa tạo xong website')->call('back')->call('back')->set('address', 'cho-khac')->call('next')->call('next')->assertSet('step', 3));
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->allows('start')->andThrow(new PaidWebsiteRefused(PaidWebsiteRefused::ERROR));
    app()->instance(PaidWebsiteStarter::class, $starter);
    nwIn(fn () => $page->call('press')->assertSee('nên chưa gửi gì')->assertDontSee('Chưa tạo xong website')->assertDontSee('đúng địa chỉ chi-nhanh-da-nang.platform.test')
        ->call('back')->call('back')->assertSeeHtml('data-nw-address-note'));
});

it('still tells which address goes on when the new price cannot be read after the run', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    app(PaidWebsiteRuns::class)->fail($page->get('run'), PaidWebsiteRefused::TOTAL_CHANGED);
    $mend = nwBreak('billing_items');
    nwIn(fn () => $page->call('look')->assertSet('refusal', PaidWebsiteRefused::ERROR)->assertSet('unfinished', true));
    $mend();
});

it('notes the earlier address too when the run ended because another order waits', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    app(PaidWebsiteRuns::class)->fail($page->get('run'), PaidWebsiteRefused::WAITING);
    nwIn(fn () => $page->call('look')->call('back')->call('back')->set('address', 'cho-khac')
        ->assertSee('Lần trước có thể đã tạo website ở địa chỉ chi-nhanh-da-nang.platform.test'));
});

it('keeps following the run when it cannot be read once', function (): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    $run = $page->get('run');
    $starter = app(PaidWebsiteStarter::class);
    $broken = Mockery::mock(PaidWebsiteStarter::class);
    $broken->allows('run')->andThrow(new RuntimeException('It cannot be read.'));
    app()->instance(PaidWebsiteStarter::class, $broken);
    nwIn(fn () => $page->call('look')->assertSet('run', $run)->assertSet('refusal', ''));
    app()->instance(PaidWebsiteStarter::class, $starter);
    nwWork($run);
    nwIn(fn () => $page->call('look')->assertSee('Đã tạo website «Chi nhánh Đà Nẵng»'));
});

it('says nothing was sent when the press itself failed', function (): void {
    $page = nwAtConfirm($this->owner);
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->allows('start')->andThrow(new PaidWebsiteRefused(PaidWebsiteRefused::ERROR));
    app()->instance(PaidWebsiteStarter::class, $starter);
    nwIn(fn () => $page->call('press')->assertSee('nên chưa gửi gì')->assertDontSeeHtml('data-nw-address-note'));
});

it('stays on the plans and says so when the plan picked left the sale', function (): void {
    nwOnSale('ind');
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->set('industry', 'fdi')->call('next')->assertSet('planCode', 'plan.ind'));
    DB::connection('pgsql_admin')->table('plans')->where('key', 'ind')->update(['is_active' => false]);
    CatalogSettings::bumpVersion();
    nwIn(fn () => $page->call('next')->assertSet('step', 2)->assertSet('refusal', PaidWebsiteRefused::PLAN_NOT_ON_SALE)->assertSet('planCode', 'plan.biz')
        ->call('next')->assertSet('step', 3)->assertSet('refusal', '')->assertSet('quote.plan', 'plan.biz'));
});

it('gives back what was typed once the order that stood in the way is over', function (): void {
    nwStored(['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Số 1 Tràng Tiền, Hà Nội', 'invoice_email' => 'ketoan@anvinh.test']);
    $page = nwAtConfirm($this->owner, 'Website thứ hai');
    $order = nwOrdered($this->owner)->get('order');
    nwIn(fn () => $page->call('press')->assertSet('refusal', PaidWebsiteRefused::WAITING)->assertSet('order', $order)->assertSee('Chưa mở được đơn')->assertSee('Chi nhánh Đà Nẵng'));
    CheckoutCancellation::run(null, $order, 'billing.checkout.cancelled');
    nwIn(fn () => $page->call('look')->assertSee('Đơn này đã bị hủy')->assertSeeHtml('wire:click="another"')->call('another')->assertSet('step', 3)->assertSet('refusal', '')
        ->assertSet('name', 'Website thứ hai')->assertSet('companyName', 'Công ty TNHH An Vinh')->assertSee('Thanh toán bằng chuyển khoản'));
});

it('says an address is taken when its website was stopped by staff', function (): void {
    nwOrdered($this->owner);
    $look = fn (): array => nwIn(fn (): array => app(NewWebsiteAddress::class)->check('chi-nhanh-da-nang'));
    expect($look())->toBe(['website' => 'Chi nhánh Đà Nẵng', 'error' => null]);
    DB::connection('pgsql_admin')->table('sites')->where('name', 'Chi nhánh Đà Nẵng')->update(['status' => 'suspended']);
    expect($look())->toBe(['website' => null, 'error' => 'Địa chỉ này đã có website khác dùng.']);
});

it('does not read the price list for the keys of the first step', function (): void {
    $page = nwOpen($this->owner);
    $read = [];
    DB::listen(function ($query) use (&$read): void {
        if (str_contains($query->sql, 'billing_item')) {
            $read[] = $query->sql;
        }
    });
    nwIn(fn () => $page->set('name', 'Chi nhánh')->set('address', 'chi-nhanh')->set('industry', 'svc'));
    expect($read)->toBe([]);
    nwIn(fn () => $page->call('next')->assertSet('step', 2)->assertSeeHtml('data-nw-plan="plan.biz"'));
    expect($read)->not->toBe([]);
});

it('does nothing for the one who ordered once the right to is lost, not even telling of the run', function (): void {
    $page = nwAtConfirm($this->owner);
    $done = nwOrdered($this->owner)->get('run');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => blockLibraryUser(1, 'owner')->id]);
    Queue::fake();
    nwIn(fn () => $page->call('press')->assertSee('Bạn chưa được tạo website mới')->set('run', $done)->assertSet('state', '')->assertSet('order', ''));
    Queue::assertNothingPushed();
});

it('moves the focus to the new step', function (): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->assertDispatched('nw-focus', at: '[data-nw-focus]')->assertSeeHtml('data-nw-focus'));
    nwIn(fn () => $page->call('back')->assertDispatched('nw-focus', at: '[data-nw-focus]'));
});

it('holds no row number, and asks only while the page is looked at', function (): void {
    $page = nwOrdered($this->owner);
    $site = DB::table('sites')->where('name', 'Chi nhánh Đà Nẵng')->value('id');
    foreach ((new ReflectionClass(Create::class))->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
        // the step and the price are the only numbers the page keeps
        if ($p->getDeclaringClass()->getName() === Create::class && ! in_array($p->getName(), ['step', 'quote'], true)) {
            expect($page->get($p->getName()))->not->toBeInt()->not->toBe((string) $site);
        }
    }
    expect(array_keys($page->get('quote')))->toBe(['plan', 'features', 'cycle', 'name', 'lines', 'net', 'vat', 'amount', 'rate'])
        ->and($page->html())->toContain('document.hidden')->toContain('bsNetOff');
});

it('keeps an amount and its unit on one line, brings the picked card into view and draws no empty box', function (): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->assertSeeHtml('reveal(true)')->assertSeeHtml('whitespace-nowrap text-lead')->assertSeeHtml('wire:model.live="planCode"'));
    expect(preg_match('/border-y border-border py-1\.5">\s*<\/span>/', $page->html()))->toBe(0);
    nwIn(fn () => $page->call('next')->assertSeeHtml('shrink-0 whitespace-nowrap text-end'));
});

it('tells on the last step the plan and the term that are ordered, whatever is marked since', function (): void {
    nwOnSale('ind');
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->set('planCode', 'plan.biz')->call('next')->assertSet('quote.plan', 'plan.biz'));
    $foot = $page->viewData('foot');
    expect($foot)->toContain($page->get('quote')['name'])->toContain(OrderText::vnd($page->get('quote')['net']));

    nwIn(fn () => $page->set('planCode', 'plan.ind')->set('cycle', 'yearly')->assertSet('step', 3));
    expect($page->viewData('foot'))->toBe($foot);
});

it('tells whom to ask when an order takes no money and no new one can be made', function (): void {
    config(['support.email' => 'hotro@baoson.test']);
    nwOrdered($this->owner);
    nwAged(19, 'expired');
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSeeHtml('wire:click="again"')->assertDontSeeHtml('data-nw-contact'));
    nwSwitch(false);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSee('Đơn đã hết hạn.')->assertDontSeeHtml('wire:click="again"')->assertSeeHtml('data-nw-contact'));
});

it('thanks the customer once the order is paid and leads to the new website; a cancelled one is told apart', function (): void {
    $page = nwOrdered($this->owner);
    nwPay($page->get('order'));
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-end="paid"')->assertSee('Đã nhận thanh toán, cảm ơn bạn')->assertSee('Đơn của website «Chi nhánh Đà Nẵng» đã được thanh toán.')
        ->assertSeeHtml('://chi-nhanh-da-nang.platform.test/admin')->assertDontSee('đã bị hủy'));
});

/** Staff confirm that the money of order $order has come. */
function nwPay(string $order): void
{
    $row = DB::table('billing_checkouts')->where('ulid', $order)->sole();
    $staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    app(ConfirmPayment::class)->handle($staff->fresh() ?? $staff, $order, (int) $row->amount_vnd, 'FTNW00000001', now());
}

it('asks again for the way into a paid website only while that website is still to open', function (string $status, bool $asks): void {
    $page = nwOrdered($this->owner);
    $order = $page->get('order');
    nwPay($order);
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($order, $status): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('sites')->where('id', DB::table('billing_checkouts')->where('ulid', $order)->value('site_id'))->update(['status' => $status]);
    });
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-end="paid"')->assertDontSee('Mở trang quản trị website mới'));
    // a website that stays paused is not asked for without end
    expect(str_contains($page->html(), 'data-nw-ask="30000" data-nw-ask-most="20"'))->toBe($asks);
})->with([['paused', true], ['suspended', false]]);

it('says that the order was cancelled, with no way into its website', function (): void {
    $page = nwOrdered($this->owner);
    CheckoutCancellation::run(null, $page->get('order'), 'billing.checkout.cancelled');
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-end="cancelled"')->assertSee('Đơn này đã bị hủy')->assertDontSee('cảm ơn bạn')->assertDontSee('Mở trang quản trị website mới'));
});

it('sells a year that costs twelve months too, without telling of months given', function (): void {
    nwPrice(0, 12);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh')->call('next')->assertSee('Trả năm')->assertDontSee('Trả năm · tính')->set('cycle', 'yearly')->call('next')
        ->assertSet('quote.cycle', 'yearly')->assertSee('Trả trước 12 tháng')->assertDontSee('chỉ tính')->assertSee('Phải trả cho 12 tháng (đã cộng VAT)'));
    $month = (int) $page->viewData('plan')['monthly'];
    expect($page->get('quote')['net'])->toBe($month * 12);
});

it('promises no days and no new website when it goes on with one already made', function (): void {
    $page = nwAtConfirm($this->owner, 'Website mới tinh');
    nwIn(fn () => $page->assertSee('Đơn giữ 7 ngày.')->assertSee('Website được tạo ngay'));

    nwOrdered($this->owner);
    nwAged(19, 'expired');
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->call('again')->call('next')->call('next')->assertSet('step', 3)->assertSee('Hạn trả ghi trên đơn.')->assertSee('giữ nguyên cho tới khi trả xong')
        ->assertDontSee('Đơn giữ 7 ngày')->assertDontSee('Website được tạo ngay'));
});

it('keeps the order on the screen when a button that is not there is called', function (string $method): void {
    $page = nwOrdered($this->owner);
    $order = $page->get('order');
    nwIn(fn () => $page->call($method)->assertSet('order', $order)->assertSeeHtml('data-nw-standing="waiting"'));
})->with(['another', 'discard', 'again', 'openSheet', 'closeSheet']);

it('keeps following its run when a button that is not there is called', function (string $method): void {
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press'));
    $run = $page->get('run');
    nwIn(fn () => $page->call($method)->assertSet('run', $run)->assertSet('name', 'Chi nhánh Đà Nẵng'));
})->with(['another', 'discard', 'again']);

it('keeps the order on the screen when a run that is not there is named', function (): void {
    $page = nwOrdered($this->owner);
    $order = $page->get('order');
    nwIn(fn () => $page->set('run', (string) Str::ulid())->assertSet('order', $order)->assertSeeHtml('data-nw-standing="waiting"'));
});

/** The page on the plans, plan.biz picked. */
function nwAtPlans(User $user): Testable
{
    $page = nwOpen($user);

    return nwIn(fn (): Testable => $page->set('name', 'Chi nhánh Đà Nẵng')->call('next')->set('planCode', 'plan.biz')->assertSet('step', 2));
}

/** plan.biz without its projects: what the page asks for, and what that costs. */
const NW_OWN = ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1];

function nwOwnTotal(): int
{
    return app(QuoteSiteComposition::class)->composition(NW_OWN)->totals['amount'];
}

/** The page on its last step with NW_OWN in place of plan.biz. */
function nwOwnAtConfirm(User $user): Testable
{
    $page = nwAtPlans($user);

    return nwIn(fn (): Testable => $page->set('choice.feature:proj', 0)->assertSet('own', true)->call('next')->assertSet('step', 3)
        ->set('company', true)->set('companyName', 'Công ty TNHH An Vinh')->set('companyTax', '0101234567')
        ->set('companyAddress', 'Số 1 Tràng Tiền, Hà Nội')->set('companyEmail', 'ketoan@anvinh.test'));
}

it('starts from the features of the plan picked, and of the next one picked', function (): void {
    nwOnSale('ind', 'lpk');
    $page = nwAtPlans($this->owner);
    $of = fn (string $plan): array => array_filter($page->get('choice'));
    $offer = nwIn(fn (): CustomPlanOffer => CustomPlanOffer::read('vi'));
    $form = fn (string $plan): array => collect($offer->startFrom($plan))->mapWithKeys(fn (int $n, string $code): array => [str_replace('.', ':', $code) => $n])->all();

    expect($of('plan.biz'))->toEqualCanonicalizing($form('plan.biz'))->and($page->get('own'))->toBeFalse();
    nwIn(fn () => $page->assertSee('Tùy chỉnh gói')->assertSee('Đúng gói «Website doanh nghiệp, tổ chức»')->assertSee('từ ngôn ngữ thứ hai')->assertDontSee('Về đúng gói'));

    // a plan picked together with a tick, whichever comes first, starts from that plan
    nwIn(fn () => $page->update(updates: ['choice.feature:lang' => 2, 'planCode' => 'plan.ind'])->assertSet('own', false));
    expect($of('plan.ind'))->toEqual($form('plan.ind'));
    nwIn(fn () => $page->update(updates: ['planCode' => 'plan.biz', 'choice.feature:lang' => 2])->assertSet('own', false));
    expect($of('plan.biz'))->toEqual($form('plan.biz'));
});

it('takes the focus to what stands when the right to order is lost, whatever is pressed', function (string $press): void {
    $page = nwAtPlans($this->owner);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => User::factory()->create()->id]);
    nwIn(fn () => $page->call($press)->assertDispatched('nw-focus', at: '[data-nw-gate]')->assertSeeHtml('data-nw-gate'));
})->with(['next', 'back', 'press', 'takeTip', 'asPlan', 'editBuyer', 'reload', 'another', 'discard']);

it('takes the focus to the order that stands when another website cannot be started yet', function (): void {
    $page = nwOrdered($this->owner);
    nwIn(fn () => $page->call('another')->assertDispatched('nw-focus', at: '[data-nw-focus]')->assertSeeHtml('data-nw-mode="order"'));
});

it('prices what is added or left out, and goes back to the plan', function (): void {
    $page = nwAtPlans($this->owner);
    $quote = nwIn(fn (): array => CustomPlanOffer::read('vi')->quote(NW_OWN));
    nwIn(fn () => $page->set('choice.feature:proj', 0)->assertSet('own', true)->assertSee('Giá gói tùy chỉnh')
        ->assertSee(OrderText::inline($quote['figures']['price']))->assertSee(OrderText::inline($quote['figures']['retail']))->assertSee('−'.OrderText::inline($quote['figures']['saved']))
        ->assertSee('Đang giảm 5% vì bạn chọn 2 việc.')->assertSee('Chọn thêm 1 việc nữa để được giảm 8%.')
        ->assertSee('Rẻ hơn '.OrderText::inline($quote['tip']['saved']).' mà còn có thêm'));
    expect($page->viewData('foot'))->toBe('Gói tùy chỉnh · '.OrderText::inline($quote['figures']['price']).'/tháng');

    nwIn(fn () => $page->call('asPlan')->assertSet('own', false)->assertSet('choice.feature:proj', 1)->assertDontSee('Về đúng gói')->assertDispatched('nw-focus', at: '[data-nw-custom]'));
    expect($page->viewData('foot'))->toContain('Website doanh nghiệp, tổ chức');
});

it('takes the features of the tip, and is then the ready plan that has them', function (): void {
    nwOnSale('ind');
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.ind')->set('choice', ['feature:intro' => 1, 'feature:news' => 1, 'feature:svc' => 1])->assertSet('own', true)
        ->call('takeTip')->assertSet('own', false)->assertSet('planCode', 'plan.biz')->assertDontSee('Lấy thêm các việc này')
        ->call('next')->assertSet('quote.plan', 'plan.biz')->assertSet('quote.features', []));
});

it('takes no year with a plan of the customer’s own, says that it changed it, and offers it again with the plan', function (): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('cycle', 'yearly')->assertSee('Trả năm · tính')->set('choice.feature:proj', 0)
        ->assertSet('cycle', 'monthly')->assertSee('đã chuyển từ trả năm sang trả hằng tháng')->assertDontSee('Trả năm · tính')
        ->set('cycle', 'yearly')->assertSet('cycle', 'monthly')->call('next')->assertSet('quote.cycle', 'monthly')
        ->call('back')->call('asPlan')->assertSee('Trả năm · tính'));
});

it('turns a one-page plan into a website of several pages when a feature needs them', function (): void {
    nwOnSale('lpk');
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.lpk')->assertSee('Gói một trang.')->assertSee('cần website nhiều trang')->assertDontSeeHtml('data-nw-feature="feature:pg10"')
        ->set('choice.feature:news', 1)->assertSee('đã chuyển loại website')->assertDontSee('Gói một trang.')->assertSeeHtml('data-nw-feature="feature:pg10"'));
    expect(array_filter($page->get('choice')))->toEqual(['feature:intro' => 1, 'feature:news' => 1]);
});

it('orders the plan put together at the total shown, and names it until it is paid', function (): void {
    $page = nwOwnAtConfirm($this->owner);
    $quote = $page->get('quote');
    expect($quote['amount'])->toBe(nwOwnTotal())->and($quote['name'])->toBe('Gói tùy chỉnh')->and($quote['plan'])->toBe('');
    // the features one by one, less the reduction, are the price before tax
    $sum = array_sum(array_map(fn (array $line): int => (str_starts_with($line[1], '−') ? -1 : 1) * (int) preg_replace('/\D/', '', $line[1]), $quote['lines']));
    expect($sum)->toBe($quote['net']);
    nwIn(fn () => $page->assertSee('Gói tùy chỉnh, bắt đầu từ «Website doanh nghiệp, tổ chức»')->assertSee('Tin tức')->assertSee('Giảm 5% khi chọn 2 việc')
        ->assertSeeHtml('data-nw-total>'.OrderText::vnd($quote['amount']))->call('press')->assertSet('refusal', ''));

    $job = nwJob();
    expect($job->composition)->toBe(NW_OWN)->and($job->planCode)->toBe('')->and($job->cycle)->toBe('monthly')->and($job->shownVnd)->toBe($quote['amount']);
    nwWork($page->get('run'));
    nwIn(fn () => $page->call('look')->assertSee('Mua gói tùy chỉnh')->assertSee('Tin tức'));
    expect((int) DB::table('billing_checkouts')->sole()->amount_vnd)->toBe($quote['amount']);
});

it('names no other plan as the one a choice was started from when that one is on sale no more', function (Closure $end): void {
    nwOnSale('ind');
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.biz')->set('choice.feature:proj', 0)->assertSet('own', true));
    $end();
    CatalogSettings::bumpVersion();
    nwIn(fn () => $page->call('next')->assertSet('step', 3)->assertSee('Gói tùy chỉnh')->assertDontSee('bắt đầu từ'));
})->with([
    'off sale' => [fn () => DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => false])],
    'coming soon' => [fn () => DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_coming_soon' => true])],
]);

it('names the plan a choice was started from after a step back, while the page has another one in its place', function (): void {
    nwOnSale('ind');
    $sell = function (bool $biz): void {
        DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => $biz]);
        CatalogSettings::bumpVersion();
    };
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.biz')->set('choice.feature:proj', 0)->assertSet('own', true));
    $sell(false);
    // back to the first step, and on again: another plan is the page's now, the choice stands
    nwIn(fn () => $page->call('back')->assertSet('step', 1)->call('next')->assertSet('step', 2)->assertSet('planCode', 'plan.ind')->assertSet('own', true)
        ->call('next')->assertSet('step', 3)->assertDontSee('bắt đầu từ')->call('back'));
    $sell(true);
    nwIn(fn () => $page->call('next')->assertSet('step', 3)->assertSee('bắt đầu từ «Website doanh nghiệp, tổ chức»'));
});

it('starts a choice from the plan the page showed, gone or not when it is changed', function (bool $shown, string $from, bool $named): void {
    nwOnSale('ind');
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.ind'));
    DB::connection('pgsql_admin')->table('plans')->where('key', 'ind')->update(['is_active' => false]);
    CatalogSettings::bumpVersion();
    if ($shown) {
        nwIn(fn () => $page->call('$refresh'));
    }
    nwIn(fn () => $page->set('choice.feature:proj', 0)->assertSet('own', true)->assertSet('startedFrom', $from)->call('next')->assertSet('step', 3));
    expect(str_contains($page->html(), 'bắt đầu từ «Website doanh nghiệp, tổ chức»'))->toBe($named)->and(substr_count($page->html(), 'bắt đầu từ'))->toBe($named ? 1 : 0);
})->with(['changed before the page knows' => [false, 'plan.ind', false], 'shown again, with another plan' => [true, 'plan.biz', true]]);

it('calls a plan the best price only while it is', function (): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->assertSee('Đúng gói «Website doanh nghiệp, tổ chức», đã là giá tốt nhất'));
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => DB::table('billing_items')->where('code', 'plan.biz')->value('id'),
        'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 420_000, 'yearly_months' => 10, 'apply_to' => 'renewal']);
    CatalogSettings::bumpVersion();
    nwIn(fn () => $page->call('$refresh')->assertSee('Đúng gói «Website doanh nghiệp, tổ chức».')->assertDontSee('đã là giá tốt nhất'));
});

it('reads the price list again when it changed between the two reads of one price', function (): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('choice.feature:proj', 0));
    $raised = false;
    DB::listen(function ($query) use (&$raised): void {
        if (! $raised && str_contains($query->sql, 't.fit from billing_items')) {
            $raised = true;
            DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => (int) DB::table('billing_items')->where('code', 'feature.news')->value('id'),
                'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 139_000, 'apply_to' => 'renewal']);
        }
    });
    nwIn(fn () => $page->call('next')->assertSet('step', 3)->assertSet('refusal', ''));
    expect($raised)->toBeTrue()->and($page->get('quote')['amount'])->toBe(nwOwnTotal());
});

it('orders what the last step shows, whatever is ticked since', function (): void {
    $page = nwOwnAtConfirm($this->owner);
    nwIn(fn () => $page->set('choice', ['feature:intro' => 1, 'feature:lang' => 9])->set('planCode', 'plan.ind')->call('press')->assertSet('refusal', ''));
    expect(nwJob()->composition)->toBe(NW_OWN)->and(nwJob()->shownVnd)->toBe($page->get('quote')['amount']);
});

it('shows the new price of a plan put together when it changed, and orders at it on the next press', function (): void {
    $page = nwOwnAtConfirm($this->owner);
    $seen = $page->get('quote')['amount'];
    $news = DB::table('billing_items')->where('code', 'feature.news')->value('id');
    DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => $news, 'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 300_000, 'apply_to' => 'renewal']);
    CatalogSettings::bumpVersion();
    nwIn(fn () => $page->call('press')->assertSet('refusal', PaidWebsiteRefused::TOTAL_CHANGED)->assertSet('step', 3)->assertSee('Giá vừa thay đổi.'));
    Queue::assertNothingPushed();
    expect($page->get('quote')['amount'])->toBe(nwOwnTotal())->not->toBe($seen);

    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    expect(nwJob()->shownVnd)->toBe(nwOwnTotal());
});

it('puts forged features and numbers back in shape', function (mixed $choice, array $kept): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('choice', $choice));
    expect(array_filter($page->get('choice')))->toEqual($kept);
})->with([
    'more than the most' => [['feature:intro' => 1, 'feature:lang' => 999, 'feature:news' => 7], ['feature:intro' => 1, 'feature:lang' => 20, 'feature:news' => 1]],
    'no such feature, no such number' => [['feature:intro' => 1, 'feature:news' => 1, 'x' => 1, 'plan:biz' => 1, 'feature:svc' => '1', 'feature:lang' => -3, 'feature:gb' => 1.5, 'feature:jobs' => ['x']], ['feature:intro' => 1, 'feature:news' => 1]],
    'nothing of it' => ['x', ['feature:intro' => 1, 'feature:news' => 1, 'feature:proj' => 1, 'feature:svc' => 1]],
]);

it('refuses what cannot be bought at the features, in words, and goes no further', function (): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('choice', ['feature:news' => 1])->assertSee('Mỗi gói website có đúng một nền website')->assertDontSee('Giá gói tùy chỉnh')
        ->call('next')->assertSet('step', 2)->assertSet('quote', [])->assertDispatched('nw-focus', at: '[data-nw-notice]')->assertSeeHtml('data-nw-refusal="composition"'));
    expect(substr_count($page->html(), 'data-nw-refusal='))->toBe(1);
    nwIn(fn () => $page->call('asPlan')->assertSet('refusal', '')->call('next')->assertSet('step', 3));
});

it('comes back to the features when the plan put together was refused at the press', function (): void {
    $page = nwOwnAtConfirm($this->owner);
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'feature.news')->update(['is_sold' => false]);
    CatalogSettings::bumpVersion();
    nwIn(fn () => $page->call('press')->assertSet('step', 2)->assertSet('refusal', PaidWebsiteRefused::COMPOSITION)->assertSet('own', true)
        ->assertSee(__('provisioning.paid_website.composition'))->assertSet('companyTax', '0101234567')->assertDispatched('nw-focus', at: '[data-nw-notice]'));
    Queue::assertNothingPushed();
});

it('is as without the features while no custom plan can be sold, and names no setting of the platform', function (Closure $without): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('choice.feature:proj', 0)->assertSet('own', true));
    $without();
    CatalogSettings::bumpVersion();
    nwIn(fn () => $page->call('next')->assertSet('step', 2)->assertSet('own', false)->assertSet('refusal', PaidWebsiteRefused::COMPOSITION)
        ->assertSeeHtml('data-nw-notice')->assertDontSeeHtml('data-nw-block')->assertDontSee('chi phí')
        ->call('next')->assertSet('quote.plan', 'plan.biz'));
})->with([
    'no custom plan' => [fn () => DB::connection('pgsql_admin')->table('billing_items')->where('is_composition', true)->delete()],
    'no AI costing' => [fn () => DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', 'ai_costing')->delete()],
]);

it('says so of a plan on sale that cannot be customized', function (): void {
    $item = DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    DB::connection('pgsql_admin')->table('billing_plan_items')->where('plan_item_id', $item)->delete();
    CatalogSettings::bumpVersion();
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->assertSeeHtml('data-nw-fixed')->assertDontSeeHtml('data-nw-feature=')->set('choice.feature:news', 1)->assertSet('own', false));
});

it('keeps no cost and no catalog in what the browser holds, and asks no more queries for more features', function (): void {
    $count = function (): int {
        $page = nwAtPlans($this->owner);
        nwIn(fn () => $page->set('choice.feature:proj', 0));

        return nwIn(function () use ($page): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $page->set('choice.feature:lang', 1);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();
            expect(json_encode($page->snapshot))->not->toContain('cost')->not->toContain('floor')
                ->and(strip_tags($page->html()))->not->toContain('feature.')->not->toContain('feature:');

            return $n;
        });
    };
    $few = $count();
    DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'feature')->update(['is_coming_soon' => false, 'is_sold' => true]);
    CatalogSettings::bumpVersion();
    expect($count())->toBe($few);
});

it('waits for the price before going on, and keeps the keyboard on a button at its limit', function (): void {
    $page = nwAtPlans($this->owner);
    $html = $page->html();
    // the script that sends what is ticked is tests/js/admin-new-plan.test.mjs; nothing can be ticked before it is there
    expect($html)->toContain('x-bind:disabled="waits"')->toContain('x-ignore wire:ignore.self wire:key="nw-own" data-bs-lazy="bsNewPlan" data-bs-lazy-keep')->toContain('inert x-bind:inert="false"')
        ->and(preg_match('/<button[^>]*aria-label="Bớt: Thêm ngôn ngữ"[^>]*>/u', $html, $less))->toBe(1)
        ->and($less[0])->toContain('aria-disabled="true"')->not->toMatch('/\sdisabled[\s>=]/');
});

it('gives every feature in every answer, in the same order, so that one ticked meanwhile is kept', function (): void {
    nwOnSale('lpk');
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.lpk'));
    $keys = array_keys($page->get('choice'));
    expect($keys)->toContain('feature:lp', 'feature:intro');
    nwIn(fn () => $page->set('choice.feature:news', 1));
    expect(array_keys($page->get('choice')))->toBe($keys)->and($page->get('choice')['feature:lp'])->toBe(0);
    nwIn(fn () => $page->set('choice.feature:prod', 1));
    expect(array_filter($page->get('choice')))->toEqual(['feature:intro' => 1, 'feature:news' => 1, 'feature:prod' => 1]);
});

it('keeps the first tick when the page goes back, or cannot read the prices, before its price is there', function (): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->update(calls: [['method' => 'back', 'params' => [], 'path' => '']], updates: ['choice.feature:proj' => 0])->assertSet('step', 1)
        ->call('next')->assertSet('own', true)->assertSet('choice.feature:proj', 0));

    $page = nwAtPlans($this->owner);
    $mend = nwBreak('billing_item_translations');
    nwIn(fn () => $page->set('choice.feature:proj', 0)->assertSee('Chưa tải được các gói'));
    $mend();
    nwIn(fn () => $page->call('reload')->assertSet('own', true)->assertSet('choice.feature:proj', 0)->assertSee('Về đúng gói'));
});

it('asks for the price again when another plan, term or the plan as it is follows one that could not be worked out', function (): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('choice.feature:proj', 0));
    expect($page->html())->toContain("['planCode', 'cycle'].forEach(of => \$watch('\$wire.' + of, () => mend()))")
        ->toMatch('/<button[^>]*wire:click="asPlan"[^>]*x-on:click="mend\(\)"/');
});

it('says so of a plan holding a feature no longer sold alone, sells it whole and drops nothing in silence', function (): void {
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'feature.news')->update(['is_sold' => false]);
    CatalogSettings::bumpVersion();
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->assertSeeHtml('data-nw-fixed')->assertDontSeeHtml('data-nw-feature=')->assertDontSee('Chưa đặt mua được')
        ->set('choice.feature:lang', 1)->assertSet('own', false)->call('next')->assertSet('step', 3)->assertSet('quote.plan', 'plan.biz')->assertSet('quote.features', []));
});

it('names no tax rate when the features have several', function (): void {
    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_item_prices')->where('item_id', DB::table('billing_items')->where('code', 'feature.news')->value('id'))->update(['vat_rate_bp' => 800]);
    });
    CatalogSettings::bumpVersion();
    $page = nwOwnAtConfirm($this->owner);
    nwIn(fn () => $page->assertSet('quote.rate', null)->assertDontSee('VAT 10%')->assertDontSee('VAT 8%'));
});

it('names a feature without its detail', function (): void {
    nwOnSale('lpk');
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('choice.feature:svc', 0)->assertSee('Dự án')->assertDontSee('Dự án · công trình')
        ->call('next')->assertSet('step', 3)->assertSee('Dự án')->assertDontSee('Dự án · công trình')->call('back')
        ->set('choice.feature:svc', 1)->set('choice.feature:proj', 0)->assertSeeHtml('data-nw-tip')->assertDontSee('Dự án · công trình')
        ->set('planCode', 'plan.lpk')->assertSee('Gói một trang.')->assertDontSee('nhiều trang · '));
});

it('tells what the tip added and which plan the choice now is, and brings that plan into view', function (): void {
    nwOnSale('ind');
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.ind')->set('choice', ['feature:intro' => 1, 'feature:news' => 1, 'feature:svc' => 1])->assertNotDispatched('nw-reveal')
        ->call('takeTip')->assertSee('Đã thêm các việc được tặng kèm, giá không tăng.')->assertSet('refusal', '')
        ->assertSee('Các việc đang chọn đúng bằng gói «Website doanh nghiệp, tổ chức», đã chuyển sang gói đó.')->assertDispatched('nw-reveal'));
    nwIn(fn () => $page->set('choice.feature:proj', 0)->set('choice.feature:proj', 1)->assertSet('own', false)->assertDontSee('đã chuyển sang gói đó')->assertNotDispatched('nw-reveal'));
});

it('asks who is writing once, however many features are sent together', function (): void {
    $count = function (array $updates): int {
        $page = nwAtPlans($this->owner);

        return nwIn(function () use ($page, $updates): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $page->update(updates: $updates);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        });
    };
    expect($count(['choice.feature:lang' => 1, 'choice.feature:jobs' => 1, 'choice.feature:gb' => 2, 'choice.feature:proj' => 0, 'choice.feature:docs' => 1]))
        ->toBe($count(['choice.feature:lang' => 1]));
});

it('neither offers nor orders a plan sold by quote only', function (): void {
    nwOnSale('ind');
    DB::connection('pgsql_admin')->table('billing_items')->where('code', 'plan.biz')->update(['is_quote_only' => true]);
    CatalogSettings::bumpVersion();
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.ind')->set('choice', ['feature:intro' => 1, 'feature:news' => 1, 'feature:svc' => 1])->assertDontSeeHtml('data-nw-tip')
        ->set('choice.feature:proj', 1)->assertSet('own', true)->assertSet('planCode', 'plan.ind')->assertDontSee('Đúng gói')
        ->call('next')->assertSet('step', 3)->assertSee('Gói tùy chỉnh'));
});

it('reads out one line for the count and the price, and not the tip', function (): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('choice', ['feature:intro' => 1, 'feature:news' => 1, 'feature:svc' => 1, 'feature:lang' => 2])->assertSeeHtml('aria-label="Thêm ngôn ngữ: 2"')
        ->set('choice.feature:lang', 0)->assertSeeHtml('data-nw-tip'));
    preg_match('/<div[^>]*data-nw-tip[^>]*>/', $page->html(), $tip);
    expect($tip[0])->toContain('role="note"')->and(substr_count($page->html(), 'x-ref="say"'))->toBe(1)
        ->and(Str::between($page->html(), 'data-nw-block', 'data-nw-next'))->not->toContain('x-ref="count"');
});

it('says the second unit in plain Chinese', function (): void {
    expect(__('admin.nw.own_per_second', ['unit' => __('admin.pricing_unit_lang', [], 'zh'), 'price' => '1'], 'zh'))->toBe('；从第二种语言起 1');
});

it('goes no further when the price list keeps changing between the features and their order', function (): void {
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->set('choice.feature:proj', 0));
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        // the names of what can be chosen are read last, before the order is priced: another price from then on, every time
        if (str_contains($query->sql, 't.fit from billing_items')) {
            $reads++;
            DB::connection('pgsql_admin')->table('billing_item_prices')->insert(['item_id' => DB::table('billing_items')->where('code', 'feature.news')->value('id'),
                'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'price_vnd' => 200_000 + 50_000 * $reads, 'apply_to' => 'renewal']);
        }
    });
    nwIn(fn () => $page->call('next')->assertSet('step', 2)->assertSet('quote', [])->assertSet('refusal', PaidWebsiteRefused::ERROR));
    expect($reads)->toBeGreaterThanOrEqual(2);
});

it('tells a choice under the lowest price in words that name no cost', function (): void {
    $page = nwAtPlans($this->owner);
    $jobs = DB::table('billing_items')->where('code', 'feature.jobs')->value('id');
    DB::connection('pgsql_admin')->table('billing_item_costs')->insert(['item_id' => $jobs, 'effective_from' => DB::raw("clock_timestamp() - interval '1 minute'"), 'cost_vnd' => 900_000]);
    CatalogSettings::bumpVersion();
    nwIn(fn () => $page->set('choice.feature:jobs', 1)->assertSee('Vui lòng liên hệ để được báo giá')->assertDontSee('chi phí')->assertDontSee('Giá gói tùy chỉnh')
        ->call('next')->assertSet('step', 2)->assertSet('quote', []));
});

const NW_SERVICES = ['service.write', 'service.domain'];

/** The page on its last step with these services ticked. */
function nwWithServices(User $user, array $codes = NW_SERVICES): Testable
{
    $page = nwOpen($user);

    return nwIn(fn (): Testable => $page->set('name', 'Chi nhánh Đà Nẵng')->call('next')->set('services', $codes)->call('next')->assertSet('step', 3)
        ->set('company', true)->set('companyName', 'Công ty TNHH An Vinh')->set('companyTax', '0101234567')
        ->set('companyAddress', 'Số 1 Tràng Tiền, Hà Nội')->set('companyEmail', 'ketoan@anvinh.test'));
}

/** @return list<list<string>> the services named by each request mailed */
function nwQuoteMails(): array
{
    return Notification::sent(new AnonymousNotifiable, ServiceQuoteRequestedNotification::class)->map(fn (ServiceQuoteRequestedNotification $n): array => $n->services)->values()->all();
}

/** @return list<array<string, mixed>> the audit rows of action $action */
function nwAudited(string $action): array
{
    return nwIn(fn (): array => AuditLog::query()->where('action', $action)->orderBy('id')->get()->map(fn (AuditLog $row): array => ['site' => $row->site_id, 'meta' => $row->meta])->all());
}

it('offers the services of the price list under the features, each with its price as that list says it', function (): void {
    config(['billing.price_page.enabled' => true]);
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->assertSee('Dịch vụ thêm')->assertSee('không cộng vào tiền gói')->assertSee('Chi tiết từng dịch vụ xem ở Bảng giá.')->assertSeeHtml('target="_blank"')
        ->assertSeeHtml('data-nw-service="service.write"')->assertSee('Viết 10 bài giới thiệu ban đầu')->assertSee('1.490.000 ₫ · một lần')
        ->assertSee('Tên miền')->assertSee('Báo giá theo yêu cầu')
        // a price by the piece is not told as a fee per month
        ->assertSee('Từ ')->assertDontSee('₫ · hằng tháng'));
    // one not sold yet tells no price
    preg_match('~data-nw-service="service\.adsetup".*?</label>~s', $page->html(), $soon);
    expect($soon[0] ?? '')->toContain('sắp có')->not->toContain('₫');
});

it('links to no price list while the public price page is off', function (): void {
    config(['billing.price_page.enabled' => false]);
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->assertSee('Dịch vụ thêm')->assertDontSee('xem ở Bảng giá'));
});

it('draws no services block when the catalog offers none', function (): void {
    DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'service')->update(['is_sold' => false, 'is_coming_soon' => false]);
    CatalogSettings::bumpVersion();
    $page = nwAtPlans($this->owner);
    nwIn(fn () => $page->assertDontSee('Dịch vụ thêm')->assertDontSeeHtml('data-nw-services'));
});

it('keeps the ticks across the steps, names them on the last one and adds nothing to the total', function (): void {
    $plain = nwAtConfirm($this->owner);
    $total = $plain->get('quote')['amount'];
    nwIn(fn () => $plain->assertDontSee('Dịch vụ cần báo giá'));

    $page = nwWithServices($this->owner);
    nwIn(fn () => $page->assertSee('Dịch vụ cần báo giá: Viết 10 bài giới thiệu ban đầu, Tên miền')->assertSee('Báo giá riêng')
        ->assertSet('quote.amount', $total)->assertSeeHtml('data-nw-total>'.OrderText::vnd($total))
        ->call('back')->assertSet('services', NW_SERVICES)->call('back')->assertSet('services', NW_SERVICES)->call('next')->call('next')
        ->assertSee('Dịch vụ cần báo giá')->assertSet('quote.amount', $total));
});

it('drops what the browser names that the page does not offer, and stands a wrong type', function (): void {
    $page = nwWithServices($this->owner, ['service.write', 'service.nowhere', 'service.write']);
    nwIn(fn () => $page->assertSee('Dịch vụ cần báo giá: Viết 10 bài giới thiệu ban đầu')->assertDontSee('service.nowhere')
        ->set('services', 'service.write')->assertSet('services', [])->assertDontSee('Dịch vụ cần báo giá')
        ->set('services', [['service.write'], 7, null, str_repeat('x', 500)])->assertSet('services', [])->assertSet('step', 3));
});

it('mails the help mailbox once for a run: who asks, the new website and the services ticked', function (): void {
    Notification::fake();
    $page = nwWithServices($this->owner, [...NW_SERVICES, 'service.nowhere']);
    $second = nwWithServices($this->owner, [...NW_SERVICES, 'service.nowhere']);
    nwIn(fn () => $page->call('press')->assertSet('refusal', '')->call('press'));
    // the same press from another copy of the page gets the same run
    nwIn(fn () => $second->call('press')->assertSet('refusal', ''));
    $run = $page->get('run');
    expect($second->get('run'))->toBe($run);
    $reloaded = nwOpen($this->owner, ['run' => $run]);
    nwIn(fn () => $reloaded->call('look'));

    expect(nwQuoteMails())->toBe([['Viết 10 bài giới thiệu ban đầu', 'Tên miền']]);
    Notification::assertSentOnDemand(ServiceQuoteRequestedNotification::class, fn (ServiceQuoteRequestedNotification $n, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === app(PlatformBrand::class)->helpMailbox()
        && $n->memberName === $this->owner->name && $n->memberEmail === $this->owner->email
        && $n->website === 'Chi nhánh Đà Nẵng' && $n->address === 'chi-nhanh-da-nang.platform.test');
    expect(nwAudited(NewWebsiteServices::ACTION))->toBe([['site' => 1, 'meta' => ['services' => NW_SERVICES]]]);

    nwWork($run);
    nwIn(fn () => $page->call('look')->assertSee('Đã gửi đề nghị báo giá dịch vụ thêm.'));
    $after = nwOpen($this->owner, ['run' => $run]);
    nwIn(fn () => $after->assertSee('Đã gửi đề nghị báo giá dịch vụ thêm.'));
});

it('sends no second request when the run failed and the same is pressed again', function (): void {
    Notification::fake();
    $page = nwWithServices($this->owner);
    nwIn(fn () => $page->call('press'));
    $first = $page->get('run');
    app(PaidWebsiteRuns::class)->fail($first, PaidWebsiteRefused::UNAVAILABLE);
    nwIn(fn () => $page->call('look')->call('press')->assertSet('refusal', ''));
    expect($page->get('run'))->not->toBe($first)->and(nwQuoteMails())->toHaveCount(1);
    nwWork($page->get('run'));
    nwIn(fn () => $page->call('look')->assertSee('Đã gửi đề nghị báo giá'));
});

it('says nothing was requested on an order made without a tick', function (): void {
    Notification::fake();
    $page = nwOrdered($this->owner);
    nwIn(fn () => $page->assertDontSeeHtml('data-nw-services-sent'));
    Notification::assertNothingSent();
});

it('sends no request when the press is refused', function (): void {
    Notification::fake();
    $page = nwWithServices($this->owner);
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->allows('start')->andThrow(new PaidWebsiteRefused(PaidWebsiteRefused::ADDRESS_TAKEN));
    $starter->allows('waiting')->andReturnNull();
    app()->instance(PaidWebsiteStarter::class, $starter);
    nwIn(fn () => $page->call('press')->assertSet('refusal', PaidWebsiteRefused::ADDRESS_TAKEN));
    Notification::assertNothingSent();
    expect(nwAudited(NewWebsiteServices::ACTION))->toBe([]);
});

it('sends the request once the press is saved, and none of a press that was undone', function (): void {
    Notification::fake();
    $page = nwWithServices($this->owner);
    $undone = null;
    try {
        nwIn(function () use ($page, &$undone): never {
            $page->call('press')->assertSet('refusal', '');
            $undone = $page->get('run');
            expect(nwQuoteMails())->toBe([]);
            throw new RuntimeException('the request ended in a fault');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('the request ended in a fault');
    }
    expect(nwQuoteMails())->toBe([])->and(NewWebsiteServices::sent($undone))->toBeNull()->and(nwAudited(NewWebsiteServices::ACTION))->toBe([]);

    $again = nwWithServices($this->owner);
    nwIn(fn () => $again->call('press')->assertSet('refusal', ''));
    expect(nwQuoteMails())->toHaveCount(1)->and(nwAudited(NewWebsiteServices::ACTION))->toHaveCount(1);
});

it('sends what another copy of the page ticked too, up to the hourly limit of the website', function (): void {
    Notification::fake();
    config(['support.help_requests_per_hour' => 2]);
    $pages = array_map(fn (array $codes): Testable => nwWithServices($this->owner, $codes), [['service.write'], ['service.domain'], NW_SERVICES]);
    foreach ($pages as $page) {
        nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    }
    expect(nwQuoteMails())->toBe([['Viết 10 bài giới thiệu ban đầu'], ['Tên miền']])->and(nwAudited(NewWebsiteServices::ACTION))->toHaveCount(2);
    // the last one found the limit: the order page says so, until the same is asked for after all
    $run = $pages[2]->get('run');
    nwWork($run);
    nwIn(fn () => $pages[2]->call('look')->assertSet('made', true)->assertSeeHtml('data-nw-services-unsent')->assertDontSeeHtml('data-nw-services-sent'));
    RateLimiter::clear('new-website-services:1');
    nwIn(fn () => app(NewWebsiteServices::class)->ask($this->owner, $run, 'Chi nhánh Đà Nẵng', 'chi-nhanh-da-nang.platform.test', NW_SERVICES));
    expect(nwQuoteMails())->toHaveCount(3)->and(NewWebsiteServices::sent($run))->toBeTrue();
});

it('keeps the order when the request cannot be queued, says nothing was sent and logs no personal data', function (): void {
    $this->mock(Dispatcher::class)->shouldReceive('send')->andThrow(new RuntimeException('no queue for '.$this->owner->email));
    Log::spy();
    $page = nwWithServices($this->owner);
    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    Queue::assertPushed(MakePaidWebsite::class, 1);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $words, array $context): bool => $context === ['exception' => RuntimeException::class]);
    expect(nwAudited(NewWebsiteServices::ACTION))->toBe([])
        // nothing went out, so the website keeps its place of the hour
        ->and(RateLimiter::attempts('new-website-services:1'))->toBe(0);
    nwWork($page->get('run'));
    nwIn(fn () => $page->call('look')->assertSet('made', true)->assertDontSeeHtml('data-nw-services-sent')->assertSee('Chưa gửi được hết đề nghị báo giá dịch vụ thêm.'));
});

it('takes nothing off a new hour when a request counted in the one before cannot be queued', function (): void {
    $tried = false;
    $this->mock(Dispatcher::class)->shouldReceive('send')->andReturnUsing(function () use (&$tried): never {
        $tried = true;
        WindowOver::now('new-website-services:1');
        throw new RuntimeException('no queue');
    });
    nwIn(fn () => app(NewWebsiteServices::class)->ask($this->owner, 'run-late', 'Chi nhánh Đà Nẵng', 'chi-nhanh-da-nang.platform.test', NW_SERVICES));

    expect($tried)->toBeTrue()->and((int) RateLimiter::attempts('new-website-services:1'))->toBe(1);
});

it('keeps the order and the request when the audit row cannot be written', function (): void {
    Notification::fake();
    AuditLog::creating(function (AuditLog $row): void {
        if ($row->action === NewWebsiteServices::ACTION) {
            throw new RuntimeException('no audit');
        }
    });
    $page = nwWithServices($this->owner);
    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    Queue::assertPushed(MakePaidWebsite::class, 1);
    expect(nwQuoteMails())->toHaveCount(1);
});

it('asks the same number of queries whatever the number of services', function (): void {
    $count = function (): int {
        $page = nwAtPlans($this->owner);

        return nwIn(function () use ($page): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $page->set('services', ['service.write']);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        });
    };
    $many = $count();
    DB::connection('pgsql_admin')->table('billing_items')->where('kind', 'service')->where('code', '<>', 'service.write')->update(['is_sold' => false, 'is_coming_soon' => false]);
    CatalogSettings::bumpVersion();
    expect($count())->toBe($many);
});

/** A member of website A who may not order, and an owner with a name. */
function nwRefused(): User
{
    test()->owner->forceFill(['name' => 'Nguyễn Văn Hòa'])->save();

    return blockLibraryUser(1, 'editor');
}

/** @return int how many times the account owner was mailed */
function nwOwnerMails(): int
{
    return Notification::sent(test()->owner, NewWebsiteRequestedNotification::class)->count();
}

it('lets a member who may not order send the account owner a request, once in seven days', function (): void {
    Notification::fake();
    $member = nwRefused();
    $page = nwOpen($member);
    nwIn(fn () => $page->assertSee('Gửi đề nghị cho Nguyễn Văn Hòa')->assertDontSee($this->owner->email)->call('askOwner')
        ->assertDispatched('bs-toast', text: 'Đã gửi đề nghị tạo website mới cho Nguyễn Văn Hòa.')
        ->assertSee('Đã gửi đề nghị ngày')->assertDontSeeHtml('data-nw-ask>')->assertDontSee('Gửi đề nghị cho')
        ->call('askOwner')->assertNotDispatched('bs-toast'));
    expect(nwOwnerMails())->toBe(1)->and(nwAudited(AskForNewWebsite::ACTION))->toBe([['site' => 1, 'meta' => []]]);
    Notification::assertSentTo($this->owner, NewWebsiteRequestedNotification::class, fn (NewWebsiteRequestedNotification $n): bool => $n->website !== ''
        && $n->asker === ['actor' => $member->name, 'by_platform' => false] && str_ends_with((string) $n->url, '/admin/websites/new') && $n->tenantSiteId === null);

    $next = nwOpen($member);
    nwIn(fn () => $next->assertSee('Đã gửi đề nghị ngày')->call('askOwner'));
    expect(nwOwnerMails())->toBe(1);

    $this->travel(AskForNewWebsite::EVERY_DAYS)->days();
    $later = nwOpen($member);
    nwIn(fn () => $later->assertSee('Gửi đề nghị cho Nguyễn Văn Hòa')->call('askOwner'));
    expect(nwOwnerMails())->toBe(2);
});

it('offers the request to the holder of the billing right who is not the owner too', function (): void {
    Notification::fake();
    $delegate = blockLibraryUser(1, 'owner');
    $page = nwOpen($delegate);
    nwIn(fn () => $page->call('askOwner'));
    expect(nwOwnerMails())->toBe(1);
});

it('counts each member and each website on its own', function (): void {
    Notification::fake();
    $first = nwRefused();
    $second = blockLibraryUser(1, 'editor');
    app(Tenancy::class)->enter(2, fn () => grantRole($first, 'editor', []));
    app(TeamContext::class)->forget();
    foreach ([$first, $second] as $member) {
        $page = nwOpen($member);
        nwIn(fn () => $page->call('askOwner'));
    }
    expect(nwOwnerMails())->toBe(2);
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['tenant_id' => 1]);
    app(Tenancy::class)->enter(2, fn () => expect(app(AskForNewWebsite::class)->ask($first->fresh(), $this->owner->id))->toBeTrue()
        ->and(app(AskForNewWebsite::class)->ask($first->fresh(), $this->owner->id))->toBeFalse());
    expect(nwOwnerMails())->toBe(3);
    // the owner has no role on the second website: that mail leads nowhere there
    expect(Notification::sent($this->owner, NewWebsiteRequestedNotification::class)->last()->url)->toBeNull();
});

it('gives no button, and sends nothing for a forged call, where no request belongs', function (string $why): void {
    Notification::fake();
    $member = nwRefused();
    match ($why) {
        'ordering off' => nwSwitch(false),
        'owner without an address' => $this->owner->forceFill(['email' => User::unreachableEmail()])->save(),
        'no owner' => DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => null]),
        'the owner without the right' => $member = tap($this->owner, function (User $owner): void {
            truncateRbac();
            $this->artisan('rbac:sync')->assertSuccessful();
            app(Tenancy::class)->enter(1, fn () => grantRole($owner, 'editor', []));
            app(TeamContext::class)->forget();
        }),
        'platform staff without a role here' => $member = tap(User::factory()->withAuthenticatorApp()->create(), function (User $staff): void {
            app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('support'));
            app(PlatformAccess::class)->forgetMemo();
        }),
    };
    $page = nwOpen($member);
    nwIn(fn () => $page->assertDontSee('Gửi đề nghị cho')->assertDontSeeHtml('wire:click="askOwner"')->call('askOwner')
        // the button may have been drawn before this changed: the press is answered in words
        ->assertDispatched('bs-toast', text: 'Hiện chưa gửi được đề nghị.', tone: 'warn')->assertDispatched('nw-focus', at: '[data-nw-gate]')->assertSeeHtml('data-nw-gate'));
    Notification::assertNotSentTo($this->owner, NewWebsiteRequestedNotification::class);
    expect(nwAudited(AskForNewWebsite::ACTION))->toBe([]);
})->with(['ordering off', 'owner without an address', 'no owner', 'the owner without the right', 'platform staff without a role here']);

it('answers a press on a button that belonged a moment ago', function (string $now, string $focus): void {
    Notification::fake();
    $member = blockLibraryUser(1, 'owner');
    $page = nwOpen($member);
    nwIn(fn () => $page->assertSeeHtml('wire:click="askOwner"'));
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $now === 'no owner' ? null : $member->id]);
    nwIn(fn () => $page->call('askOwner')->assertDispatched('bs-toast', text: 'Hiện chưa gửi được đề nghị.', tone: 'warn')
        ->assertDispatched('nw-focus', at: $focus)->assertSeeHtml(trim($focus, '[]')));
    Notification::assertNothingSent();
})->with([['no owner', '[data-nw-gate]'], ['the member is the owner now', '[data-nw-focus]']]);

it('tells a monthly price as a fee per month only when it is one', function (?int $minimum, string $price): void {
    $service = ['code' => 'service.x', 'name' => 'Chăm sóc', 'fit' => null, 'benefits' => [], 'state' => 'sale', 'recurrence' => 'monthly', 'price' => 500000, 'from' => false,
        'tiers' => [], 'minimum' => $minimum, 'quantity_steps' => [], 'commitment_steps' => []];
    expect((new ReflectionMethod(NewWebsiteServices::class, 'price'))->invoke(null, $service))->toBe($price);
})->with([[null, '500.000 ₫ · hằng tháng'], [10, '500.000 ₫']]);

it('sends the owner no request in a support session, nor from the owner who may order', function (): void {
    Notification::fake();
    $own = nwOpen($this->owner);
    nwIn(fn () => $own->call('askOwner'));
    $member = nwRefused();
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($member);
    app(SupportSession::class)->start(User::factory()->create(), $member, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    $page = nwOpen($member);
    nwIn(fn () => $page->assertDontSee('Gửi đề nghị cho')->call('askOwner'));
    Notification::assertNothingSent();
});

it('writes the owner in their language, in the website’s own when they chose none', function (?string $saved, string $locale): void {
    Notification::fake();
    $member = nwRefused();
    if ($saved !== null) {
        UserPreferences::set($this->owner, ['locale'], $saved);
    }
    DB::connection('pgsql_admin')->table('site_locales')->where('site_id', 1)->update(['is_default' => false]);
    DB::connection('pgsql_admin')->table('site_locales')->updateOrInsert(['site_id' => 1, 'locale' => 'en'], ['is_default' => true, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $page = nwOpen($member);
    nwIn(fn () => $page->call('askOwner'));
    Notification::assertSentTo($this->owner, NewWebsiteRequestedNotification::class, fn (NewWebsiteRequestedNotification $n): bool => $n->locale === $locale);
})->with([[null, 'en'], ['ja', 'ja']]);

it('takes the lock of the person on the website before it reads whether they asked', function (): void {
    Notification::fake();
    $member = nwRefused();
    $page = nwOpen($member);
    $order = nwIn(function () use ($page): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $page->call('askOwner');
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        $lock = array_key_first(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')));
        $write = array_key_first(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'insert into "audit_logs"')));
        $reads = array_keys(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'from "audit_logs"')));

        return [$lock, $write, array_values(array_filter($reads, static fn (int $at): bool => $at > $lock && $at < $write))];
    });
    expect($order[0])->toBeInt()->and($order[2])->not->toBe([]);
});

it('mails the owner the member’s name and the website, as text, with the way there only when it opens to them', function (): void {
    $mail = fn (?string $url): string => (string) nwIn(fn () => (new NewWebsiteRequestedNotification(
        ['actor' => '<b>Lan</b> [bấm](https://khac.test)', 'by_platform' => false], '![x](https://khac.test/a.png)', $url,
    ))->toMail(test()->owner)->render());

    expect($mail('http://a.test/admin/websites/new'))->toContain('Lan')->toContain('href="http://a.test/admin/websites/new"')->toContain('Tạo website mới')
        ->not->toContain('href="https://khac.test')->not->toContain('<img src="https://khac.test')->not->toContain('<b>Lan')
        ->and($mail(null))->toContain('trang quản trị một website của bạn')->not->toContain('/admin/websites/new');
});

it('shows the typed names of a quote request as text', function (): void {
    $mail = (string) (new ServiceQuoteRequestedNotification('<b>Lan</b>', 'lan@anvinh.test', '[bấm](https://khac.test)', 'a.platform.test', ['Tên miền']))
        ->toMail(new AnonymousNotifiable)->render();

    expect($mail)->toContain('Lan')->toContain('Tên miền')->not->toContain('href="https://khac.test')->not->toContain('<b>Lan');
});

it('offers the look of each website of the customer after the field of business, the starter look picked', function (): void {
    nwOtherCustomersSite();
    $page = nwOpen($this->owner);
    [$a, $b] = nwSiteUlids();
    nwIn(fn () => $page->assertSet('lookFrom', '')->assertSeeInOrder(['Lĩnh vực', 'Lấy giao diện từ', 'Mẫu mới theo lĩnh vực', 'Giống website «A»', 'Giống website «B»', 'Chỉ chép giao diện, menu và màu sắc; không chép bài viết.', 'Tên miền'])
        ->assertDontSee('Của khách khác')
        ->set('lookFrom', $b)->assertSet('lookFrom', $b)
        // neither another customer's, nor a shape that is no reference, stays picked
        ->set('lookFrom', 'SITEC000000000000000000001')->assertSet('lookFrom', '')
        ->set('lookFrom', ['x'])->assertSet('lookFrom', '')->set('lookFrom', $a."'")->assertSet('lookFrom', ''));
});

it('sends the look picked, and refuses in words one that is gone by the press', function (): void {
    [, $b] = nwSiteUlids();
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->set('lookFrom', $b)->call('press')->assertSet('refusal', ''));
    expect(nwJob()->lookFrom)->toBe($b);

    Cache::flush();
    $page = nwAtConfirm($this->owner, 'Chi nhánh Huế');
    $page = nwIn(fn (): Testable => $page->set('lookFrom', $b));
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    nwIn(fn () => $page->call('press')->assertSet('step', 1)->assertSet('lookFrom', '')->assertSee('Tên, ngôn ngữ hoặc website lấy giao diện chưa đúng. Hãy kiểm tra lại.')->assertDontSee('Giống website «B»'));
    Queue::assertPushed(MakePaidWebsite::class, 1);
});

it('says on the order page that the look could not be copied, also after a reload', function (): void {
    [, $b] = nwSiteUlids();
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->set('lookFrom', $b)->call('press')->assertSet('refusal', ''));
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    $run = $page->get('run');
    nwWork($run);
    $words = 'Chưa chép được giao diện từ «B». Website đang dùng mẫu mới.';
    nwIn(fn () => $page->call('look')->assertSet('made', true)->assertSee($words));
    nwOpen($this->owner, ['run' => $run])->assertSee($words);
});

it('tells nothing of a look that was copied, and offers none for a website that is there already', function (): void {
    [$a] = nwSiteUlids();
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->set('lookFrom', $a)->call('press'));
    nwWork($page->get('run'));
    nwIn(fn () => $page->call('look')->assertSet('made', true)->assertDontSeeHtml('data-nw-look-missed'));

    // its order ran out: ordering at its address goes on with it as it is
    nwAged(20, 'expired');
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->call('again')->assertSet('step', 1)->assertSet('website', 'Chi nhánh Đà Nẵng')->assertDontSeeHtml('id="nw-look"')
        ->set('lookFrom', $a)->call('next')->call('next')->call('press')->assertSet('refusal', ''));
    // the look it was asked for before goes on with it, and is there
    expect(nwJob()->lookFrom)->toBe($a);
    nwWork($page->get('run'));
    nwIn(fn () => $page->call('look')->assertSet('made', true)->assertDontSeeHtml('data-nw-look-missed'));
});

it('keeps the look picked when the run fails and the page is loaded again before the next press', function (bool $gone): void {
    [, $b] = nwSiteUlids();
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->set('lookFrom', $b)->call('press'));
    $broken = false;
    DB::listen(function (QueryExecuted $query) use (&$broken): void {
        if (! $broken && str_starts_with($query->sql, 'insert into "site_profiles"')) {
            $broken = true;
            throw new RuntimeException('it breaks here');
        }
    });
    expect(fn () => nwWork($page->get('run')))->toThrow(RuntimeException::class);
    nwJob()->failed(new RuntimeException('it breaks here'));
    nwIn(fn () => $page->call('look')->assertSet('refusal', PaidWebsiteRefused::ERROR)->assertSet('website', 'Chi nhánh Đà Nẵng'));
    if ($gone) {
        DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
    }

    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->assertSet('lookFrom', '')->call('press')->assertSet('refusal', ''));
    expect(nwJob()->lookFrom)->toBe($b);
    nwWork($page->get('run'));
    $words = 'Chưa chép được giao diện từ «B». Website đang dùng mẫu mới.';
    nwIn(fn () => $page->call('look')->assertSet('made', true)->{$gone ? 'assertSee' : 'assertDontSee'}($words));
    // and with the order found waiting, the run not in the address
    nwOpen($this->owner)->assertSet('run', '')->assertSeeHtml('data-nw-mode="order"')->{$gone ? 'assertSee' : 'assertDontSee'}($words);
})->with(['the website it is taken from still there' => false, 'gone since' => true]);

it('tells nothing of the look one website is missing on the page of the order of another', function (): void {
    [, $b] = nwSiteUlids();
    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->set('lookFrom', $b)->call('press'));
    app(PaidWebsiteRuns::class)->look($page->get('run'), true);
    app(PaidWebsiteRuns::class)->fail($page->get('run'), PaidWebsiteRefused::UNAVAILABLE);
    nwIn(fn () => $page->call('look')->assertSet('lookMissed', 'B'));

    $other = nwAtConfirm($this->owner, 'Chi nhánh Huế');
    nwIn(fn () => $other->call('press'));
    nwWork($other->get('run'));
    nwIn(fn () => $page->call('press')->assertSet('refusal', PaidWebsiteRefused::WAITING)->assertSee('Chi nhánh Huế')->assertSeeHtml('data-nw-mode="order"')->assertDontSeeHtml('data-nw-look-missed'));
});

it('shows a member who may not order none of the customer\'s websites', function (): void {
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['name' => 'Tên kín của khách']);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $page = nwOpen(nwRefused());
    nwIn(fn () => $page->assertDontSee('Tên kín của khách')->assertDontSeeHtml('id="nw-look"')->set('lookFrom', nwSiteUlids()[1])->assertDontSee('Tên kín của khách'));
    expect(array_filter($queries, fn (string $sql): bool => str_contains($sql, '(id = ?) desc')))->toBe([]);
});

/** @return list<string> the references of websites A and B */
function nwSiteUlids(): array
{
    return DB::table('sites')->whereIn('id', [1, 2])->orderBy('id')->pluck('ulid')->map(strval(...))->all();
}

/** A website of another customer. */
function nwOtherCustomersSite(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'Của khách khác', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
}

it('neither sends again nor tells as sent what is only being sent', function (): void {
    Notification::fake();
    $claim = (new ReflectionMethod(NewWebsiteServices::class, 'claim'))->invoke(null, 1, 'chi-nhanh-da-nang.platform.test', NW_SERVICES);
    Cache::put($claim, 'going', 60);
    $page = nwWithServices($this->owner);
    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    expect(nwQuoteMails())->toBe([])->and(NewWebsiteServices::sent($page->get('run')))->toBeNull()->and(nwAudited(NewWebsiteServices::ACTION))->toBe([]);
});

it('logs that the hourly limit stopped a request', function (): void {
    Notification::fake();
    config(['support.help_requests_per_hour' => 1]);
    RateLimiter::hit('new-website-services:1', 3600);
    Log::spy();
    $page = nwWithServices($this->owner);
    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    Log::shouldHaveReceived('warning')->once()->with('A request for a quote of services was not sent: the website reached its hourly limit.', ['site_id' => 1]);
    expect(nwQuoteMails())->toBe([])->and(NewWebsiteServices::sent($page->get('run')))->toBeFalse();
});

it('sends none when another request at the same moment took the last of the hour', function (): void {
    Notification::fake();
    config(['support.help_requests_per_hour' => 2]);
    $page = nwWithServices($this->owner);
    LastPlaceTaken::on('new-website-services:1', 2);
    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    expect(nwQuoteMails())->toBe([])->and(NewWebsiteServices::sent($page->get('run')))->toBeFalse();
});

it('sends a request it cannot count only once it can, and tells it as sent then, once', function (): void {
    Notification::fake();
    $page = nwWithServices($this->owner);
    $real = RateLimiter::getFacadeRoot();
    RateLimiter::shouldReceive('tooManyAttempts')->once()->andThrow(new RuntimeException('cache gone'));
    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    $run = $page->get('run');
    expect(nwQuoteMails())->toBe([])->and(NewWebsiteServices::sent($run))->toBeFalse();

    RateLimiter::swap($real);
    foreach ([1, 2] as $ignored) {
        nwIn(fn () => app(NewWebsiteServices::class)->ask($this->owner, $run, 'Chi nhánh Đà Nẵng', 'chi-nhanh-da-nang.platform.test', NW_SERVICES));
    }
    expect(nwQuoteMails())->toHaveCount(1)->and(NewWebsiteServices::sent($run))->toBeTrue()->and(nwAudited(NewWebsiteServices::ACTION))->toHaveCount(1);
});

/** The platform shows its ad on trial websites, from $days days on. */
function nwAds(bool $shown = true, int $days = 15): void
{
    DB::connection('pgsql_admin')->table('plan_features')->updateOrInsert(
        ['plan_id' => DB::table('plans')->where('key', 'free')->value('id'), 'feature_key' => 'trial.ads_after_days'], ['value' => json_encode($days)]);
    CatalogSettings::bumpVersion();
    config(['signup.trial_ad.enabled' => $shown, 'signup.trial_ad.url' => 'https://platform.example/bat-dau']);
}

/** The page on its last step with the free plan picked. */
function nwAtTrial(User $user, bool $ads = true, int $days = 15): Testable
{
    nwAds($ads, $days);
    $page = nwOpen($user);

    return nwIn(fn (): Testable => $page->set('name', 'Chi nhánh Đà Nẵng')->call('next')->set('planCode', 'plan.free')->call('next')->assertSet('step', 3));
}

function nwTrialTaken(): void
{
    DB::transaction(fn (): bool => app(TrialClaims::class)->claim(TrialClaimKind::Email, test()->owner->email, 1, true));
}

it('offers the free plan first, never picked by itself, and with no term, no features to change', function (): void {
    nwAds();
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh Đà Nẵng')->call('next')->assertSet('planCode', 'plan.biz')
        ->assertSeeHtmlInOrder(['data-nw-plan="plan.free"', 'data-nw-plan="plan.biz"'])
        ->assertSee('Dùng ngay ở tên miền con miễn phí; 15 ngày đầu không quảng cáo')->assertDontSeeHtml('data-nw-off=')
        ->set('cycle', 'yearly')->set('planCode', 'plan.free')
        ->assertSee('Gói Dùng thử miễn phí không tùy chỉnh được. Chọn một gói trả phí ở trên để thêm hoặc bỏ việc.')
        ->assertSee('Trả năm')->assertSee('Dịch vụ thêm')->assertSee('Dùng thử miễn phí · 0 ₫')->assertDontSee('· miễn phí'));
});

it('makes a trial website without an invoice, a transfer or an order, and tells it is open', function (): void {
    Notification::fake();
    $page = nwAtTrial($this->owner);
    expect($page->html(true))->not->toMatch('/\bVAT\b/');   // as a word: a random id of the page may hold the three letters
    nwIn(fn () => $page->assertSee('Không cần thanh toán')->assertSee('từ ngày 16 website hiện quảng cáo của nền tảng')->assertDontSeeHtml('data-nw-buyer')
        ->assertDontSee('Chuyển khoản')->assertSeeHtml('data-nw-total>0 ₫')->assertSee('Dùng thử miễn phí · 0 ₫')->assertSeeHtml('>Miễn phí<')->assertSee('Tạo website')->assertDontSee('chờ thanh toán')
        ->set('services', ['service.write'])->assertSee('Báo giá riêng')->call('press')->assertSet('refusal', ''));
    $job = nwJob();
    expect($job->trial)->toBeTrue()->and($job->planCode)->toBe('')->and($job->buyer)->toBe([]);
    expect(nwQuoteMails())->toHaveCount(1);
    nwWork($page->get('run'));
    $host = 'chi-nhanh-da-nang.'.SiteWizard::base();
    $done = fn (Testable $page): Testable => $page->assertSeeHtml('data-nw-mode="opened"')->assertSee('Đã tạo website «Chi nhánh Đà Nẵng»')
        ->assertSeeHtml('://'.$host.'/admin')->assertSee('Mở trang quản trị website mới')->assertDontSee('Mã đơn');
    nwIn(fn () => $done($page->call('look')));
    // after a reload too
    $done(nwOpen($this->owner, ['run' => $page->get('run')]));
    // and the next website has none
    $next = nwOpen($this->owner);
    nwIn(fn () => $next->set('name', 'Chi nhánh Huế')->call('next')->assertSee('Đã dùng thử'));
});

it('tells that the trial is used, answers a press on it, and picks a paid plan instead', function (): void {
    nwTrialTaken();
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh Đà Nẵng')->call('next')->assertSee('Đã dùng thử')->assertSee('Bạn đã dùng lượt dùng thử')
        ->assertSeeHtml('data-nw-off="trial_used"')->assertSeeHtml('aria-disabled="true"')->assertDontSeeHtml('value="plan.free"')
        // a value the page does not offer
        ->set('planCode', 'plan.free')->call('next')->assertSet('step', 2)->assertSet('refusal', PaidWebsiteRefused::TRIAL_USED)->assertSet('planCode', 'plan.biz')
        ->assertSee('Mỗi người chỉ có một website dùng thử. Hãy chọn một gói trả phí.')->call('next')->assertSet('step', 3)->assertSeeHtml('data-nw-buyer'));
});

it('goes back to the plans when the trial is taken before the press, or before the website opens', function (bool $pressed): void {
    $page = nwAtTrial($this->owner);
    if ($pressed) {
        nwIn(fn () => $page->call('press'));
    }
    nwTrialTaken();
    if ($pressed) {
        nwWork($page->get('run'));
    }
    nwIn(fn () => $page->call($pressed ? 'look' : 'press')->assertSet('refusal', PaidWebsiteRefused::TRIAL_USED)->assertSet('step', 2)
        ->assertSet('planCode', 'plan.biz')->assertSet('run', '')->assertSee('Gói Dùng thử không chọn được.')->assertDispatched('nw-focus', at: '[data-nw-notice]'));
})->with(['before the press' => false, 'before it opens' => true]);

it('does not say of a free trial refused that nothing could be bought', function (string $reason): void {
    nwRefuses($reason);
    $page = nwAtTrial($this->owner);
    nwIn(fn () => $page->call('press')->assertSet('refusal', $reason)->assertSee('Chưa tạo được website.')->assertDontSee('Chưa đặt mua được.'));

    $page = nwAtConfirm($this->owner);
    nwIn(fn () => $page->call('press')->assertSet('refusal', $reason)->assertSee('Chưa đặt mua được.')->assertDontSee('Chưa tạo được website.'));
})->with([PaidWebsiteRefused::LAST_DAYS, PaidWebsiteRefused::UNAVAILABLE, PaidWebsiteRefused::OWNER_ONLY]);

it('does not say of a free trial held by an unpaid website that its order was not opened', function (): void {
    nwRefuses(PaidWebsiteRefused::WAITING);
    $page = nwAtTrial($this->owner);
    nwIn(fn () => $page->call('press')->assertSet('refusal', PaidWebsiteRefused::WAITING)->assertSee('Chưa tạo được website.')->assertDontSee('Chưa mở được đơn.'));

    // the same with the order that waits on the page
    app()->forgetInstance(PaidWebsiteStarter::class);
    $page = nwAtTrial($this->owner);
    $order = nwOrdered($this->owner)->get('order');
    nwIn(fn () => $page->call('press')->assertSet('refusal', PaidWebsiteRefused::WAITING)->assertSet('order', $order)->assertSee('Chưa tạo được website.')->assertDontSee('Chưa mở được đơn.'));
});

it('goes back to the plans, the free one gone from them, when it is taken off offer before the press or before anything is made', function (bool $pressed, bool $announced): void {
    $page = nwAtTrial($this->owner);
    if ($pressed) {
        nwIn(fn () => $page->call('press'));
    }
    $admin = DB::connection('pgsql_admin');
    $announced ? $admin->table('billing_items')->where('code', 'plan.free')->update(['is_coming_soon' => true]) : $admin->table('plans')->where('key', 'free')->update(['is_active' => false]);
    CatalogSettings::bumpVersion();
    if ($pressed) {
        nwWork($page->get('run'));
    }
    nwIn(fn () => $page->call($pressed ? 'look' : 'press')->assertSet('refusal', PaidWebsiteRefused::PLAN_NOT_ON_SALE)->assertSet('step', 2)->assertSet('run', '')
        ->assertSet('planCode', 'plan.biz')->assertDontSeeHtml('data-nw-plan="plan.free"')->assertSeeHtml('data-nw-notice')->assertSee('Gói Dùng thử không chọn được.')->assertSee('Gói này hiện không chọn được. Hãy tải lại bảng giá và chọn lại.')->assertDispatched('nw-focus', at: '[data-nw-notice]')
        ->call('next')->assertSet('step', 3)->assertSet('quote.plan', 'plan.biz')->assertSeeHtml('data-nw-buyer'));
    Queue::assertPushed(MakePaidWebsite::class, $pressed ? 1 : 0);
})->with(['before the press' => false, 'before anything is made' => true])->with(['announced only' => true, 'not active' => false]);

it('offers no trial it cannot check, and sells the plans all the same', function (): void {
    nwTrialTaken();
    config(['billing.trial_claim_keys.current.key' => 'base64:'.base64_encode(str_repeat('z', 32))]);
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh Đà Nẵng')->call('next')->assertSeeHtml('data-nw-off="trial_unchecked"')->assertDontSee('Đã dùng thử')
        ->call('next')->assertSet('step', 3));
});

it('stays closed while only the free plan is there to choose', function (): void {
    DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => false]);
    CatalogSettings::bumpVersion();
    nwOpen($this->owner)->assertSeeHtml('data-nw-mode="closed"');
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('planCode', 'plan.free')->call('next')->assertSeeHtml('data-nw-mode="closed"'));
});

it('says of ads only what is set', function (int $days, bool $shown, string $said, string $not): void {
    $page = nwAtTrial($this->owner, $shown, $days);
    nwIn(fn () => $page->assertSee($said)->assertDontSee($not));
})->with([
    'seven days' => [7, true, 'từ ngày 8 website', '15 ngày'],
    'at once' => [0, true, 'ngay từ đầu', 'ngày đầu'],
    'never on this plan' => [FeatureRegistry::LIMIT_MAX, true, 'để gắn tên miền riêng.', 'quảng cáo'],
    'no ads on the platform' => [15, false, 'để gắn tên miền riêng.', 'quảng cáo'],
]);

it('asks whether the trial was had on the step of the plans alone', function (): void {
    $asked = 0;
    DB::listen(function (QueryExecuted $query) use (&$asked): void {
        $asked += (int) (str_contains($query->sql, 'trial_claim') || str_contains($query->sql, 'p.is_free'));
    });
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', 'Chi nhánh Đà')->set('name', 'Chi nhánh Đà Nẵng')->set('address', 'chi-nhanh-da-nang'));
    expect($asked)->toBe(0);
    nwIn(fn () => $page->call('next'));
    expect($asked)->toBeGreaterThan(0)->toBeLessThan(5);
    nwIn(fn () => $page->call('next')->assertSet('step', 3));
    $asked = 0;
    nwIn(fn () => $page->set('company', true));
    expect($asked)->toBe(0);
});

it('says to the starter whether the choice of a look was on the screen when none was made', function (bool $offered): void {
    if (! $offered) {
        // the websites to choose from cannot be read, so the first step shows no choice
        DB::listen(fn (QueryExecuted $query) => str_contains($query->sql, 'order by (id = ') ? throw new RuntimeException('fault') : null);
    }
    $page = nwAtConfirm($this->owner);
    $page->assertSet('looksOffered', $offered);
    $asked = null;
    $starter = Mockery::mock(PaidWebsiteStarter::class);
    $starter->allows('waiting')->andReturnNull();
    $starter->allows('trialRefusal')->andReturnNull();
    $starter->shouldReceive('start')->once()->andReturnUsing(function (User $user, PaidWebsite $website) use (&$asked): never {
        $asked = $website->lookFrom;
        throw new PaidWebsiteRefused(PaidWebsiteRefused::RUNNING);
    });
    app()->instance(PaidWebsiteStarter::class, $starter);
    nwIn(fn () => $page->call('press'));
    expect($asked)->toBe($offered ? PaidWebsite::NO_LOOK : '');
})->with(['it was' => true, 'it was not' => false]);

/** The page after a trial's run that failed: its website is half made, or ($opened) open with nobody told. */
function nwTrialFailed(User $user, bool $opened): Testable
{
    $page = nwAtTrial($user);
    nwIn(fn () => $page->call('press')->assertSet('refusal', ''));
    nwTrialEndsBadly($page, $opened);

    return $page;
}

function nwTrialEndsBadly(Testable $page, bool $opened): void
{
    $run = $page->get('run');
    if ($opened) {
        nwWork($run);
        app(PaidWebsiteRuns::class)->move($run, PaidWebsiteRun::MAKING);
        test()->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
    } else {
        $broken = false;
        DB::listen(function (QueryExecuted $query) use (&$broken): void {
            if (! $broken && str_starts_with($query->sql, 'insert into "site_profiles"')) {
                $broken = true;
                throw new RuntimeException('it breaks here');
            }
        });
        expect(fn () => nwWork($run))->toThrow(RuntimeException::class);
        Queue::pushed(MakePaidWebsite::class, fn (MakePaidWebsite $job): bool => $job->run === $run)->last()->failed(new RuntimeException('it breaks here'));
    }
    nwIn(fn () => $page->call('look')->assertSet('refusal', PaidWebsiteRefused::ERROR)->assertSet('run', ''));
    expect(DB::table('sites')->where('name', 'Chi nhánh Đà Nẵng')->pluck('status')->all())->toBe([$opened ? 'active' : 'paused']);
}

/** From the step of the plans to the website that is open: the one that was there, and one trial. */
function nwTrialToTheEnd(Testable $page): void
{
    $site = DB::table('sites')->where('name', 'Chi nhánh Đà Nẵng')->value('ulid');
    nwIn(fn () => $page->assertSet('step', 2)->assertSeeHtml('data-nw-plan="plan.free"')->assertDontSeeHtml('data-nw-off=')->set('planCode', 'plan.free')
        ->call('next')->assertSet('refusal', '')->assertSet('step', 3)->assertSeeHtml('data-nw-free')->call('press')->assertSet('refusal', ''));
    nwWork($page->get('run'));
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-mode="opened"')->assertSee('Đã tạo website «Chi nhánh Đà Nẵng»'));
    expect(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3)
        ->and(DB::table('sites')->where('name', 'Chi nhánh Đà Nẵng')->get(['ulid', 'status'])->map(fn (stdClass $row): array => (array) $row)->all())->toBe([['ulid' => $site, 'status' => 'active']])
        ->and(DB::table('trial_claims')->where('verified', true)->count())->toBe(1);
}

it('leads back to the trial website an earlier run left, after a step back or a reload', function (bool $opened, string $way): void {
    $page = nwAtTrial($this->owner);
    nwIn(fn () => $page->call('press'));
    $run = $page->get('run');
    nwTrialEndsBadly($page, $opened);
    if ($way === 'reload') {
        $page = nwOpen($this->owner, ['run' => $run]);
        nwIn(fn () => $page->assertSet('step', 1)->assertSee('Hãy nhập lại đúng địa chỉ đã dùng lần đó')->set('address', 'chi-nhanh-da-nang')->call('next'));
    } else {
        nwIn(fn () => $page->assertSet('step', 3)->call('back')->assertSet('planCode', 'plan.free'));
        if ($way === 'to the start') {
            nwIn(fn () => $page->call('back')->assertSet('step', 1)->call('next'));
        }
    }
    nwTrialToTheEnd($page);
})->with(['half made' => false, 'open already' => true])->with(['back', 'to the start', 'reload']);

it('leads back to a half made trial website after another run for it that failed', function (bool $lost): void {
    $page = nwTrialFailed($this->owner, false);
    nwIn(fn () => $page->assertSet('step', 3)->call('press')->assertSet('refusal', ''));
    if ($lost) {
        $this->travel(PaidWebsiteRuns::STALE_MINUTES + 1)->minutes();
        nwIn(fn () => $page->call('look')->assertSet('refusal', PaidWebsiteRefused::ERROR));
    } else {
        nwTrialEndsBadly($page, false);
    }
    nwIn(fn () => $page->call('back'));
    nwTrialToTheEnd($page);
})->with(['lost before it began' => true, 'broken again' => false]);

it('still counts the trial website of an earlier run for another address, and another free website for its own', function (bool $opened): void {
    $page = nwTrialFailed($this->owner, $opened);
    nwIn(fn () => $page->call('back')->assertDontSeeHtml('data-nw-off=')->call('back')->set('name', 'Chi nhánh Huế')->set('address', 'chi-nhanh-hue')->call('next')->assertSet('step', 2)
        ->assertSeeHtml('data-nw-off="trial_used"')->set('planCode', 'plan.free')->call('next')->assertSet('step', 2)->assertSet('refusal', PaidWebsiteRefused::TRIAL_USED));
    DB::connection('pgsql_admin')->table('sites')->where('id', 2)->update(['plan_id' => DB::table('plans')->where('key', 'free')->value('id')]);
    nwIn(fn () => $page->call('back')->set('address', 'chi-nhanh-da-nang')->call('next')->assertSet('step', 2)->assertSeeHtml('data-nw-off="trial_used"'));
})->with(['half made' => false, 'open already' => true]);

function nwSeller(): void
{
    Seller::tidy('Công ty Bán Hàng Thử', '0109999999', 'Số 9 Phố Thử, Hà Nội')->save();
}

/** $more further lines of 10.000 đồng on the one order, its totals moved with them. */
function nwMoreLines(int $more): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($more): void {
        $admin->statement('set local session_replication_role = replica');
        $order = (int) $admin->table('billing_checkouts')->sole()->id;
        $items = $admin->table('billing_items')->whereNotIn('id', $admin->table('billing_checkout_lines')->select('item_id'))->orderBy('id')->limit($more)->pluck('id');
        expect($items)->toHaveCount($more);
        foreach ($items as $n => $item) {
            $admin->table('billing_checkout_lines')->insert(['checkout_id' => $order, 'item_id' => $item, 'label' => 'Việc làm thêm '.($n + 1), 'quantity' => 1, 'unit_price_vnd' => 10_000, 'net_vnd' => 10_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000]);
        }
        $admin->update('update billing_checkouts set net_vnd = net_vnd + ?, vat_vnd = vat_vnd + ?, amount_vnd = amount_vnd + ?', [$more * 10_000, $more * 1_000, $more * 11_000]);
    });
}

/** The amounts printed on the sheet, line by line, then its total. @return array{lines: list<int>, total: int} */
function nwSheetAmounts(Testable $page): array
{
    $html = Str::before(Str::after($page->html(), 'data-nw-sheet-lines'), '</dl>');
    preg_match_all('/<dd[^>]*>\s*([−+]?)([\d.]+) ₫/u', $html, $m, PREG_SET_ORDER);
    $amounts = array_map(static fn (array $one): int => ($one[1] === '−' ? -1 : 1) * (int) str_replace('.', '', $one[2]), $m);

    return ['total' => (int) array_pop($amounts), 'lines' => $amounts];
}

it('opens the payment request in the order’s place and goes back to its button', function (): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    $order = DB::table('billing_checkouts')->sole();
    nwIn(fn () => $page->assertSeeHtml('data-nw-sheet-open')->assertDontSeeHtml('data-print-sheet')
        ->call('openSheet')->assertSet('sheet', true)->assertDispatched('nw-focus', at: '[data-nw-focus]')
        ->assertSee('Đề nghị thanh toán '.$order->code)->assertSee('Không thay cho hóa đơn VAT')
        ->assertSee('Ngày '.OrderText::day(CarbonImmutable::parse($order->created_at)).' · Hạn thanh toán')
        ->assertSee('Công ty Bán Hàng Thử')->assertSee('0109999999')->assertSee('Số 9 Phố Thử, Hà Nội')->assertSee('Chi nhánh Đà Nẵng')
        ->assertSee('0123 4567 89')->assertSeeHtml('data:image/svg+xml;base64,')->assertSeeHtml('data-nw-ask="30000"')
        // the buyer the invoice would name now, without the address its invoices are mailed to
        ->assertSee('Bên mua')->assertSee('Công ty TNHH An Vinh')->assertSee('0101234567')->assertSee('Số 1 Tràng Tiền, Hà Nội')->assertDontSee('ketoan@anvinh.test')
        ->assertDontSeeHtml('data-nw-standing'));
    $told = nwSheetAmounts($page);
    expect($told['total'])->toBe((int) $order->amount_vnd)->and(array_sum($told['lines']))->toBe($told['total']);

    nwIn(fn () => $page->call('closeSheet')->assertSet('sheet', false)->assertDispatched('nw-focus', at: '[data-nw-sheet-open]')->assertSeeHtml('data-nw-standing="waiting"'));
});

it('offers no payment request without a seller, without an account, or once the order takes no new transfer', function (Closure $without): void {
    nwSeller();
    nwOrdered($this->owner);
    $without();
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSeeHtml('data-nw-standing')->assertDontSeeHtml('data-nw-sheet-open')->assertDontSee('đề nghị thanh toán')
        ->call('openSheet')->assertSet('sheet', false)->assertDontSeeHtml('data-print-sheet'));
})->with([
    'no seller' => [fn () => DB::table('platform_settings')->where('key', Seller::KEY)->delete()],
    'no account' => [fn () => DB::table('platform_settings')->where('key', TransferAccount::KEY)->delete()],
    'late' => [fn () => nwAged(8, 'expired')],
]);

it('leaves out of the payment request what the buyer has not given, and the whole buyer when none is kept', function (): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    $rows = fn (): int => substr_count(nwIn(fn () => $page->call('look')->assertSeeHtml('data-print-sheet'))->html(), 'data-nw-sheet-buyer');
    nwIn(fn () => $page->call('openSheet'));
    expect($rows())->toBe(3);

    $accounts = DB::connection('pgsql_admin')->table('billing_accounts')->where('tenant_id', 1);
    (clone $accounts)->update(['buyer_kind' => 'person', 'buyer_name' => 'Lê Thị Thử', 'tax_code' => null, 'address' => null]);
    expect($rows())->toBe(1);
    $page->assertSee('Lê Thị Thử')->assertDontSee('Công ty TNHH An Vinh');

    (clone $accounts)->delete();
    expect($rows())->toBe(0);
    $page->assertDontSee('Bên mua')->assertSee('Bên bán');
});

it('offers no payment request with a trial website', function (): void {
    nwSeller();
    $page = nwAtTrial($this->owner);
    nwIn(fn () => $page->call('press'));
    nwWork($page->get('run'));
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-opened')->assertDontSeeHtml('data-nw-sheet-open')->call('openSheet')->assertSet('sheet', false));
});

it('leaves the payment request for the order’s own state when that changes meanwhile', function (Closure $change, string $shows): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    nwIn(fn () => $page->call('openSheet')->assertSeeHtml('data-print-sheet'));
    $change($page->get('order'));
    nwIn(fn () => $page->call('look')->assertSet('sheet', false)->assertDontSeeHtml('data-print-sheet')->assertDispatched('nw-focus', at: '[data-nw-focus]')->assertSeeHtml($shows));
})->with([
    'paid' => [fn (string $order) => nwPay($order), 'data-nw-end="paid"'],
    'cancelled' => [fn (string $order) => CheckoutCancellation::run(null, $order, 'billing.checkout.cancelled'), 'data-nw-end="cancelled"'],
    'late' => [fn () => nwAged(8, 'expired'), 'data-nw-standing="late"'],
]);

it('opens no payment request for one who lost the right to order, and shows an open one no more', function (): void {
    nwSeller();
    [$page, $open] = [nwOrdered($this->owner), nwOpen($this->owner)];
    nwIn(fn () => $open->call('openSheet')->assertSet('sheet', true));
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => blockLibraryUser(1, 'owner')->id]);
    nwIn(fn () => $page->call('openSheet')->assertSet('sheet', false)->assertDontSee('Bán Hàng Thử'));
    nwIn(fn () => $open->call('look')->assertSeeHtml('data-nw-gate')->assertDontSee('Bán Hàng Thử'));
});

it('answers a press on a button whose order has changed since, with the focus on what stands there now', function (string $press, Closure $change, string $focus, string $shows): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    if ($press === 'closeSheet') {
        nwIn(fn () => $page->call('openSheet')->assertSet('sheet', true));
    }
    $change($page->get('order'));
    nwIn(fn () => $page->call($press)->assertSet('sheet', false)->assertDispatched('nw-focus', at: $focus)->assertNotDispatched('nw-focus', at: '[data-nw-sheet-open]')
        ->assertSeeHtml($shows)->assertSeeHtml(trim($focus, '[]'))->assertDontSeeHtml('data-print-sheet'));
})->with(['openSheet', 'closeSheet'])->with([
    'paid' => [fn (string $order) => nwPay($order), '[data-nw-focus]', 'data-nw-end="paid"'],
    'cancelled' => [fn (string $order) => CheckoutCancellation::run(null, $order, 'billing.checkout.cancelled'), '[data-nw-focus]', 'data-nw-end="cancelled"'],
    'late' => [fn () => nwAged(8, 'expired'), '[data-nw-focus]', 'data-nw-standing="late"'],
    'no seller any more' => [fn () => DB::table('platform_settings')->where('key', Seller::KEY)->delete(), '[data-nw-focus]', 'data-nw-standing="waiting"'],
    'the right to order lost' => [fn () => DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => blockLibraryUser(1, 'owner')->id]), '[data-nw-gate]', 'data-nw-mode="gate"'],
]);

it('answers «Đặt lại đơn» pressed for an order that is over by now, with the focus on what stands there', function (): void {
    $page = nwOrdered($this->owner);
    nwAged(8, 'expired');
    nwIn(fn () => $page->call('look')->assertSeeHtml('wire:click="again"'));
    nwAged(0, 'cancelled');
    nwIn(fn () => $page->call('again')->assertSeeHtml('data-nw-mode="over"')->assertDispatched('nw-focus', at: '[data-nw-focus]'));
});

it('keeps the payment request open over a look at the order that failed', function (): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    nwIn(fn () => $page->call('openSheet'));
    $mend = nwBreak('billing_checkouts');
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-mode="error"')->assertSet('sheet', true)->assertDontSeeHtml('data-print-sheet')->assertDontSeeHtml('data-nw-sheet-open'));
    $mend();
    nwIn(fn () => $page->call('reload')->assertSeeHtml('data-print-sheet')->assertDispatched('nw-focus', at: '[data-nw-focus]'));
});

it('shows another order with its payment request closed', function (): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    nwIn(fn () => $page->call('openSheet')->assertSet('sheet', true));
    $first = $page->get('order');
    CheckoutCancellation::run(null, $first, 'billing.checkout.cancelled');
    $next = nwOrdered($this->owner);
    expect($next->get('order'))->not->toBe('')->not->toBe($first);
    nwIn(fn () => $page->set('run', $next->get('run'))->assertSet('order', $next->get('order'))->assertSet('sheet', false)
        ->assertSeeHtml('data-nw-sheet-open')->assertDontSeeHtml('data-print-sheet'));
});

it('turns the print button on only once its script and the look of the paper are there, and offers a lost one again', function (): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    $html = nwIn(fn () => $page->call('openSheet'))->html();
    // what the browser then does is tests/js/admin-lazy.test.mjs and tests/js/admin-print-sheet.test.mjs
    $part = Str::before(Str::after($html, 'wire:key="nw-print"'), 'data-print-sheet');
    expect($part)->toContain('data-bs-lazy="bsPrintSheet"')
        ->and(preg_match('/<button[^>]*data-nw-print[^>]*>/', $part, $print))->toBe(1)
        ->and($print[0])->toContain('data-bs-lazy-wait')->toMatch('/\sdisabled[\s>=]/')->toContain('x-bind:disabled="false"')->toContain('aria-busy="true"')->toContain('x-bind:aria-busy="null"')
        ->and(Str::between($part, 'data-bs-lazy-error', 'data-nw-print'))->toContain('Mạng chậm hoặc máy chủ đang bận')->toContain('data-bs-lazy-retry')->toContain('Thử lại');
});

it('prints the seller, the website and the buyer in that order, and keeps the transfer in one piece', function (): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    $sheet = Str::after(nwIn(fn () => $page->call('openSheet'))->html(), 'data-print-sheet');
    $told = static fn (string ...$one): string => '/'.implode('.*', array_map(static fn (string $word): string => preg_quote($word, '/'), $one)).'/su';
    expect($sheet)->toMatch($told('Bên bán', 'Công ty Bán Hàng Thử', '0109999999', 'Số 9 Phố Thử, Hà Nội', 'Website', 'Chi nhánh Đà Nẵng', 'Bên mua', 'Công ty TNHH An Vinh', '0101234567', 'data-nw-sheet-lines'))
        ->and(Str::after($sheet, 'data-nw-sheet-total'))->toMatch($told('data-print-whole', '<figure', 'Số tiền', 'Nội dung', '0123 4567 89'))
        ->and(Str::before($sheet, 'data-nw-sheet-total'))->not->toContain('data-print-whole');
});

it('prints every line of the order, adding up to its total, with no more queries for more lines', function (): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    nwIn(fn () => $page->call('openSheet'));
    $count = fn (): int => nwIn(function () use ($page): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $page->call('look');
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    });
    $few = $count();
    nwMoreLines(11);
    expect($count())->toBe($few);
    $told = nwSheetAmounts($page);
    expect($told['lines'])->toHaveCount(13)->and(array_sum($told['lines']))->toBe($told['total'])
        ->and($told['total'])->toBe((int) DB::table('billing_checkouts')->sole()->amount_vnd);
});

it('prints what a promotion took off on a line of its own, and still adds up', function (): void {
    nwSeller();
    $page = nwOrdered($this->owner);
    $before = (int) DB::table('billing_checkouts')->sole()->amount_vnd;
    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update('update billing_checkout_lines set discount_vnd = discount_vnd + 50000, promotion_discount_vnd = 50000, net_vnd = net_vnd - 50000');
        $admin->update('update billing_checkouts set net_vnd = net_vnd - 50000, vat_vnd = vat_vnd - 5000, amount_vnd = amount_vnd - 55000');
    });
    nwIn(fn () => $page->call('openSheet')->assertSee('Khuyến mãi')->assertSee('−50.000 ₫'));
    $told = nwSheetAmounts($page);
    expect($told['lines'])->toContain(-50_000)->and($told['total'])->toBe($before - 55_000)->and(array_sum($told['lines']))->toBe($told['total']);
});

it('tells the payment request in each language of the admin', function (): void {
    $keys = array_values(array_filter(array_keys(json_decode((string) file_get_contents(lang_path('vi.json')), true)), static fn (string $key): bool => str_starts_with($key, 'admin.nw.sheet_')));
    expect($keys)->toHaveCount(13)->and(__('admin.nw.sheet_no_invoice', locale: 'vi'))->toBe('Không thay cho hóa đơn VAT');
    foreach (['en', 'ja', 'zh'] as $locale) {
        $texts = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);
        foreach ($keys as $key) {
            expect($texts[$key] ?? '')->not->toBe('', "{$locale}: {$key}");
        }
    }
});
