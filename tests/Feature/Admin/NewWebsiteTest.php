<?php

use App\Modules\Admin\Livewire\Websites\Create;
use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Admin\Support\PricePageContent;
use App\Modules\Admin\Support\Sites\NewWebsiteAddress;
use App\Modules\Admin\Support\Sites\NewWebsitePlans;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutCancellation;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Provisioning\Jobs\MakePaidWebsite;
use App\Modules\Provisioning\Support\PaidWebsiteRuns;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Tenancy\Context\Tenancy;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Fixtures\FakeBillingGateway;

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
        ->set('name', 'Chi nhánh')->call('next')->call('press')->call('discard')->call('again')->call('another')->call('reload')->call('editBuyer')->call('back')->call('look')->assertSet('step', 1)->assertSet('editing', false));
    Queue::assertNothingPushed();
})->with(['member', 'delegate']);

it('refuses staff in a support session, in the words they are told elsewhere', function (): void {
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
        ->set('name', 'Chi nhánh')->assertSet('address', '')->call('next')->call('press')->call('again')->call('another')->call('reload')->assertSet('step', 1)->assertSet('order', ''));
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
    [PaidWebsiteRefused::CHECKOUT_OFF, 3], [PaidWebsiteRefused::WAITING, 3], [PaidWebsiteRefused::OVER_LIMIT, 3], [PaidWebsiteRefused::RUNNING, 3],
    [PaidWebsiteRefused::DETAILS, 1], [PaidWebsiteRefused::ADDRESS_INVALID, 1], [PaidWebsiteRefused::ADDRESS_TAKEN, 1], [PaidWebsiteRefused::PLAN_NOT_ON_SALE, 2],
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
    [PaidWebsiteRefused::UNAVAILABLE, 3], [PaidWebsiteRefused::ERROR, 3], [PaidWebsiteRefused::TOTAL_CHANGED, 3],
]);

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
})->with([['step', 3], ['quote', ['amount' => 1]], ['quote.amount', 1], ['order', 'x'], ['refusal', 'error'], ['made', true], ['companyKnown', true], ['editing', true],
    ['state', 'done'], ['buyerUnread', false], ['buyerSeen', 'x'], ['buyerSent', 'x'], ['orderUnread', false], ['addressTyped', true], ['website', 'x'], ['pressed', 'x'], ['ran', 'x'], ['plansOpen', true]])->throws(CannotUpdateLockedPropertyException::class);

it('puts anything forged back in shape', function (): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', ['x'])->assertSet('name', '')->set('industry', 'nope')->assertSet('industry', 'fdi')->set('industry', ['x'])->assertSet('industry', 'fdi')
        ->set('cycle', 'weekly')->assertSet('cycle', 'monthly')->set('companyTax', ['x' => 1])->assertSet('companyTax', '')->set('company', 'yes')->assertSet('company', false)
        ->set('address', 5)->assertSet('address', '')->set('run', ['x'])->assertSet('run', '')
        ->set('name', 'Chi nhánh')->set('address', 'chi-nhanh')->set('planCode', 'plan.free')->call('next')->assertSet('planCode', 'plan.biz')->call('next')->assertSet('quote.plan', 'plan.biz')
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
    expect(array_keys($page->get('quote')))->toBe(['plan', 'cycle', 'name', 'net', 'vat', 'amount', 'rate'])
        ->and($page->html())->toContain('document.hidden')->toContain('navigator.onLine');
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
    $order = $page->get('order');
    $row = DB::table('billing_checkouts')->where('ulid', $order)->sole();
    $staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    app(ConfirmPayment::class)->handle($staff->fresh() ?? $staff, $order, (int) $row->amount_vnd, 'FTNW00000001', now());
    nwIn(fn () => $page->call('look')->assertSeeHtml('data-nw-end="paid"')->assertSee('Đã nhận thanh toán, cảm ơn bạn')->assertSee('Đơn của website «Chi nhánh Đà Nẵng» đã được thanh toán.')
        ->assertSeeHtml('://chi-nhanh-da-nang.platform.test/admin')->assertDontSee('đã bị hủy'));
});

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
})->with(['another', 'discard', 'again']);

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
