<?php

use App\Modules\Admin\Livewire\Websites\Create;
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
    expect($page->html())->toContain($order->code)->toContain(number_format((int) $order->amount_vnd, 0, ',', '.').' ₫')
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
        ->set('name', 'Chi nhánh')->call('next')->call('press')->call('discard')->call('again')->call('look')->assertSet('step', 1));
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
    nwIn(fn () => $page->assertSee(__('provisioning.paid_website.support_session'))->assertDontSee('Lĩnh vực'));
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
})->with([['step', 3], ['quote', ['amount' => 1]], ['quote.amount', 1], ['order', 'x'], ['refusal', 'error'], ['made', true]])->throws(CannotUpdateLockedPropertyException::class);

it('puts anything forged back in shape', function (): void {
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->set('name', ['x'])->assertSet('name', '')->set('industry', 'nope')->assertSet('industry', 'fdi')->set('industry', ['x'])->assertSet('industry', 'fdi')
        ->set('cycle', 'weekly')->assertSet('cycle', 'monthly')->set('companyTax', ['x' => 1])->assertSet('companyTax', '')->set('company', 'yes')->assertSet('company', false)
        ->set('address', 5)->assertSet('address', '')->set('run', ['x'])->assertSet('run', '')
        ->set('name', 'Chi nhánh')->set('address', 'chi-nhanh')->set('planCode', 'plan.free')->call('next')->call('next')->assertSet('quote.plan', 'plan.biz')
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
    nwIn(fn () => $page->assertSet('made', false)->assertSee(__('provisioning.paid_website.waiting'))->assertSee('Website «Chi nhánh Đà Nẵng» đang chờ thanh toán')
        ->assertSee('0123 4567 89')->assertDontSee('Lĩnh vực')->call('again')->assertSet('step', 1)->assertSee('đang chờ thanh toán'));

    CheckoutCancellation::run(null, $page->get('order'), 'billing.checkout.cancelled');
    nwIn(fn () => $page->call('look')->assertSee('Đơn này không còn chờ thanh toán')->call('discard')->assertSee('Lĩnh vực'));
});

it('orders again for the same website once its order takes no money any more', function (): void {
    nwOrdered($this->owner);
    $this->travel(30)->days();
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSee('không nhận chuyển khoản nữa')->assertDontSeeHtml('data:image/svg+xml;base64,')->call('again')
        ->assertSet('name', 'Chi nhánh Đà Nẵng')->assertSet('address', 'chi-nhanh-da-nang')->assertSee('Dùng được')->call('next')->assertSet('step', 2));
});

it('says so where no account receives the money', function (): void {
    nwOrdered($this->owner);
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', TransferAccount::KEY)->delete();
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSeeHtml('data-nw-no-account')->assertDontSeeHtml('data:image/svg+xml;base64,'));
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

it('stays usable when the plans or the stored invoice details cannot be read, and reads them again on asking', function (string $table): void {
    $broken = true;
    DB::listen(function ($query) use (&$broken, $table): void {
        if ($broken && str_contains($query->sql, $table)) {
            throw new RuntimeException('The plans cannot be read.');
        }
    });
    $page = nwOpen($this->owner);
    nwIn(fn () => $page->assertSee('Chưa tải được các gói')->assertSee('Thử lại'));
    $broken = false;
    nwIn(fn () => $page->call('reload')->assertSee('Lĩnh vực'));
})->with(['billing_item_translations', 'billing_accounts']);
