<?php

use App\Modules\Admin\Livewire\Settings\Billing;
use App\Modules\Admin\Livewire\Settings\BillingOrder;
use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Jobs\SaveCustomerBuyer;
use App\Modules\Billing\Support\BuyerSave;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Plan;
use Carbon\CarbonImmutable;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Thanh toán & hóa đơn» of a website's admin: its orders, one order and how to pay it, the customer's invoice
 * details and its e-invoices. Only `billing.manage` on the website reads any of it; only the customer's account
 * owner changes the details, through a queued save that answers with one word and never keeps what was typed.
 */

const CBS_URL = 'http://a.test/admin/settings/billing';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_accounts, billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
});

afterEach(function (): void {
    Carbon::setTestNow();
    $admin = DB::connection('pgsql_admin');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
    $admin->statement('truncate billing_accounts, billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
});

/** The owner of website 1, who is its customer's account owner too. */
function cbsOwner(): User
{
    $user = blockLibraryUser(1, 'owner');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $user->getKey()]);

    return $user;
}

function cbsSwitchOn(): void
{
    DB::connection('pgsql_admin')->table('platform_settings')->insert(['group_name' => 'billing', 'key' => 'checkout_enabled', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
}

/**
 * An order of website $site with one line; its code.
 *
 * @param  array<string, mixed>  $with
 */
function cbsOrder(array $with = [], int $site = 1, int $tenant = 1, string $label = 'Nhập nội dung', bool $plan = false): string
{
    $item = $plan ? cbsPlanItem() : (int) DB::table('billing_items')->insertGetId(['code' => 'cbs.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    if (! $plan) {
        DB::table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'vi', 'name' => $label, 'status' => 'source']);
    }
    $code = Str::upper(Str::random(10));

    // an order is born open: what became of it is written after
    $became = array_intersect_key($with, array_flip(['status', 'gateway_ref', 'received_vnd', 'paid_at', 'applied_at', 'attention']));
    $with = array_diff_key($with, $became);
    $id = DB::transaction(function () use ($with, $site, $tenant, $label, $item, $code): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([...[
            'ulid' => (string) Str::ulid(), 'code' => $code, 'tenant_id' => $tenant, 'site_id' => $site, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 8_000, 'amount_vnd' => 108_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => now()->addDays(5),
        ], ...$with]);
        DB::table('billing_checkout_lines')->insert(['checkout_id' => $id, 'item_id' => $item, 'label' => $label, 'quantity' => 1,
            'unit_price_vnd' => 100_000, 'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 800]);

        return $id;
    });
    if ($became !== []) {
        DB::table('billing_checkouts')->where('id', $id)->update([...$became, 'updated_at' => now()]);
    }

    return $code;
}

/** The catalog item of the plan «Cơ bản», made once. */
function cbsPlanItem(): int
{
    $known = DB::table('billing_items')->where('code', 'plan.cbs')->value('id');
    if (is_numeric($known)) {
        return (int) $known;
    }
    $plan = Plan::query()->create(['key' => 'cbs-'.Str::lower((string) Str::ulid()), 'name' => 'Cơ bản', 'is_active' => true, 'sort_order' => 1, 'is_free' => false])->getKey();
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'plan.cbs', 'kind' => 'plan', 'recurrence' => 'monthly', 'scope' => 'site', 'plan_id' => $plan]);
    DB::table('billing_item_translations')->insert(['item_id' => $item, 'locale' => 'vi', 'name' => 'Cơ bản', 'status' => 'source']);

    return $item;
}

/** A plan of website 1 that waits for its first payment; its id. */
function cbsPlan(): int
{
    $price = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => cbsPlanItem(), 'effective_from' => DB::raw("clock_timestamp() - interval '1 day'"), 'price_vnd' => 100_000, 'yearly_months' => 10, 'apply_to' => 'renewal',
    ]);

    return (int) DB::table('subscriptions')->insertGetId(['ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => cbsPlanItem(), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'yearly', 'price_id' => $price, 'status' => 'pending']);
}

/** @return array<string, mixed> the columns of a paid order that received $received */
function cbsPaid(int $received = 108_000): array
{
    return ['status' => 'paid', 'gateway_ref' => 'FT'.Str::upper(Str::random(10)), 'received_vnd' => $received, 'paid_at' => now(), 'applied_at' => now(),
        'attention' => $received > 108_000 ? 'overpaid' : null];
}

/** An e-invoice of the order $code, as staff left it; its ulid. */
function cbsInvoice(string $code, array $issued = []): string
{
    $ulid = (string) Str::ulid();
    DB::table('einvoices')->insert(['ulid' => $ulid, 'checkout_id' => DB::table('billing_checkouts')->where('code', $code)->value('id'), 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
        'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => 'An', 'tax_code' => null, 'address' => null, 'invoice_email' => 'an@example.test'])]);
    if ($issued !== []) {
        DB::table('einvoices')->where('ulid', $ulid)->update(['status' => 'issued', 'issued_at' => now(), ...$issued]);
    }

    return $ulid;
}

/** @param Closure(Testable): mixed $use */
function cbsPage(User $user, Closure $use, array $query = []): mixed
{
    return app(Tenancy::class)->enter(1, fn (): mixed => $use(Livewire::withQueryParams($query)->actingAs($user->fresh() ?? $user)->test(Billing::class)));
}

function cbsShown(User $user, string $code): string
{
    return app(Tenancy::class)->enter(1, fn (): string => Livewire::actingAs($user->fresh() ?? $user)->test(BillingOrder::class, ['code' => $code])->html());
}

const CBS_COMPANY = ['buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567', 'address' => 'Hà Nội', 'invoice_email' => 'ketoan@anvinh.test'];

it('tells a member without the right whom to ask, and nothing about the orders', function (): void {
    $code = cbsOrder();
    $admin = blockLibraryUser(1, 'admin');

    foreach ([CBS_URL, CBS_URL.'?tab=buyer', CBS_URL.'/orders/'.$code, CBS_URL.'/orders/NOSUCHCODE'] as $url) {
        $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
        expect($html)->toContain('data-bl-locked')->toContain('Nhờ chủ website cấp quyền')->not->toContain('108.000')->not->toContain('role="tabpanel"');
    }
    foreach (['more', 'save', 'answer'] as $method) {
        cbsPage($admin, fn (Testable $page) => $page->call($method)->assertForbidden());
    }
    foreach (['tab' => 'buyer', 'form.buyer_name' => 'X'] as $property => $value) {
        cbsPage($admin, fn (Testable $page) => $page->set($property, $value)->assertForbidden());
    }
});

it('lists the website\'s own orders newest first, 20 at a time, with where each stands', function (): void {
    $owner = cbsOwner();
    $other = cbsOrder(site: 3, tenant: 2);
    $sister = cbsOrder(site: 2);
    $first = cbsOrder(['status' => 'cancelled']);
    for ($i = 0; $i < 18; $i++) {
        cbsOrder(cbsPaid());
    }
    $lapsed = cbsOrder(['expires_at' => now()->addMinute()]);
    $open = cbsOrder(label: '<b>Nhập</b> nội dung');
    $this->travel(2)->minutes();

    cbsPage($owner, function (Testable $page) use ($first, $lapsed, $open, $other, $sister): void {
        $html = $page->html();
        expect($html)->not->toContain($first)->not->toContain($other)->not->toContain($sister)
            ->toContain('Mua thêm 1 &lt;b&gt;Nhập&lt;/b&gt; nội dung')->not->toContain('<b>Nhập</b>')
            ->toContain('Trả tiền đơn '.$open)->toContain('Xem đơn '.$lapsed)->toContain('Chờ thanh toán')->toContain('Hết hạn ')->toContain('Đã trả ')
            ->toContain('108.000 ₫')->toContain('/admin/settings/billing/orders/'.$open)
            ->and(strpos($html, $open))->toBeLessThan(strpos($html, $lapsed));
        $page->call('more')->assertDispatched('bl-more', row: 20)->assertSee($first)->assertSee('Đã hủy')->assertDontSee('Xem thêm đơn');
    });
});

it('says so when there is no order, no invoice, and when a list cannot be read', function (): void {
    $owner = cbsOwner();
    cbsPage($owner, fn (Testable $page) => $page->assertSee('Chưa có đơn hàng nào')->assertDontSee('Chọn gói')->set('tab', 'invoices')->assertSee('Chưa có hóa đơn nào')
        ->set('tab', 'nowhere')->assertSet('tab', 'orders'));

    Exceptions::fake();
    $down = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$down): void {
        if ($down && str_contains($sql, 'einvoices')) {
            throw new RuntimeException('the invoices cannot be read');
        }
    });
    cbsPage($owner, fn (Testable $page) => $page->assertSeeHtml('data-bl-failed')->assertSee('Thử lại')->assertSee('Đơn hàng'), ['tab' => 'invoices']);
    $down = false;
});

it('shows how to pay a waiting order, from the receiving account and the order\'s own VAT rate', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $code = cbsOrder();
    $content = TransferAccount::current()?->contentFor($code);

    $html = cbsShown($owner, Str::lower($code));
    expect($html)->toContain('data-bl-standing="waiting"')->toContain('Vietcombank (VCB)')->toContain('0123 4567 89')->toContain('CONG TY BAO SON')
        ->toContain((string) $content)->toContain('data:image/svg+xml;base64,')->toContain('Thuế GTGT 8%')->toContain('108.000 ₫')->toContain('hạn trả ')
        ->toContain('Mã QR chuyển khoản 108.000 ₫ cho đơn '.$code)->toContain('Chi tiết đơn');
    preg_match_all('/writeText\(([^)]*)\)/', html_entity_decode($html), $copied);
    expect(implode(' ', $copied[1]))->toContain('0123456789')->toContain('108000');
});

it('has the state of an order in the place of the transfer once it no longer waits', function (Closure $with, string $look, string $standing, array $says, bool $pays): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $due = CarbonImmutable::now('Asia/Ho_Chi_Minh')->addDays(5)->setTime(15, 30)->utc();
    $code = cbsOrder(['expires_at' => $due, ...$with()]);
    Carbon::setTestNow($due->modify($look));

    $html = html_entity_decode(cbsShown(cbsOwner(), $code));
    expect($html)->toContain('data-bl-standing="'.$standing.'"')->not->toContain('Chọn lại gói')
        ->and(str_contains($html, '0123 4567 89'))->toBe($pays);
    foreach ($says as $text) {
        expect($html)->toContain(str_replace(':due', $due->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y'), $text));
    }
})->with([
    'due today' => [fn (): array => [], '-5 hours', 'today', ['Hạn trả là hôm nay (:due).', 'trước 15:30'], true],
    'a service past its time' => [fn (): array => [], '+2 days', 'late_open', ['Đơn đã quá hạn ngày :due.'], true],
    'paid' => [cbsPaid(...), '-1 day', 'paid', ['Đã thanh toán.', 'Chúng tôi đã nhận 108.000 ₫'], false],
    'paid too much' => [fn (): array => cbsPaid(120_000), '-1 day', 'overpaid', ['Đã thanh toán, chuyển thừa 12.000 ₫.', 'phần thừa sẽ được hoàn lại cho bạn'], false],
    'cancelled' => [fn (): array => ['status' => 'cancelled'], '-1 day', 'cancelled', ['Đơn đã hủy.', 'Không chuyển khoản cho đơn này nữa.'], false],
    'another gateway' => [fn (): array => ['gateway' => 'whmcs'], '-1 day', 'expired', ['Đơn đã hết hạn.'], false],
]);

it('tells until when a late transfer for a first plan still counts, without the account', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $due = CarbonImmutable::now('Asia/Ho_Chi_Minh')->addDays(7)->utc();
    $code = cbsOrder(['purpose' => 'new', 'cycle' => 'yearly', 'subscription_id' => cbsPlan(), 'expires_at' => $due], plan: true);

    Carbon::setTestNow($due->addDays(2));
    $html = html_entity_decode(cbsShown($owner, $code));
    $late = $due->addDays(7)->setTimezone('Asia/Ho_Chi_Minh');
    expect($html)->toContain('data-bl-standing="late"')->toContain('Đơn đã quá hạn ngày '.$due->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y').'.')->toContain('đến '.$late->format('H:i').' ngày '.$late->format('d/m/Y'))
        ->toContain('Mua gói Cơ bản · trả theo năm')->not->toContain('0123 4567 89');

    Carbon::setTestNow($due->addDays(8));
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="expired"');
});

it('takes a plan change past its time to pay as over, with no late days and no account', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $end = CarbonImmutable::now()->addDays(20)->startOfSecond();
    $plan = cbsPlan();
    DB::table('subscriptions')->where('id', $plan)->update(['status' => 'active', 'current_period_start' => $end->subYear(), 'current_period_end' => $end]);
    $from = DB::table('subscriptions')->where('id', $plan)->first(['item_id', 'price_id']);
    $due = CarbonImmutable::now()->addDays(3);
    $code = cbsOrder(['purpose' => 'upgrade', 'cycle' => 'yearly', 'subscription_id' => $plan, 'expires_at' => $due,
        'composition' => json_encode(['kind' => 'change', 'from' => ['item' => $from?->item_id, 'price' => $from?->price_id, 'set' => null], 'period' => ['end' => $end->toIso8601String()]])], plan: true);

    expect(cbsShown($owner, $code))->toContain('data-bl-standing="waiting"')->toContain('0123 4567 89');

    Carbon::setTestNow($due->addMinute());
    expect(html_entity_decode(cbsShown($owner, $code)))->toContain('data-bl-standing="expired"')->toContain('Không chuyển khoản cho đơn này nữa.')
        ->not->toContain('nhận tiền về muộn')->not->toContain('0123 4567 89');
});

it('does not find another website\'s order, and says when no receiving account is set', function (): void {
    $owner = cbsOwner();
    foreach ([cbsOrder(site: 3, tenant: 2), cbsOrder(site: 2), 'NOSUCHCODE'] as $code) {
        $this->actingAs($owner)->get(CBS_URL.'/orders/'.$code)->assertNotFound();
    }
    expect(cbsShown($owner, cbsOrder()))->toContain('data-bl-no-account')->not->toContain('data:image/svg+xml');
});

it('lists the e-invoices with their look-up, a failed one as still waiting', function (): void {
    $owner = cbsOwner();
    $looked = cbsOrder(cbsPaid());
    cbsInvoice($looked, ['series' => '1C26TBS', 'number' => 1234, 'lookup_code' => 'BK7Q2M9XZ', 'lookup_url' => 'https://tracuu.example.test/x']);
    $bare = cbsOrder(cbsPaid());
    cbsInvoice($bare, ['series' => '1C26TBS', 'number' => 1290]);
    $failed = cbsOrder(cbsPaid());
    DB::table('einvoices')->where('ulid', cbsInvoice($failed))->update(['status' => 'failed']);
    $other = cbsOrder(cbsPaid(), site: 3, tenant: 2);
    cbsInvoice($other);

    cbsPage($owner, fn (Testable $page) => $page->assertSee('1C26TBS · 00001234')->assertSeeHtml('href="https://tracuu.example.test/x"')->assertSee('BK7Q2M9XZ')
        ->assertSee('Chúng tôi sẽ gửi thông tin tra cứu ngay')->assertSee($failed)->assertSee('Đang chờ xuất')->assertSee('Hóa đơn gốc')->assertDontSee($other), ['tab' => 'invoices']);

    // page by page, one invoice at a time, the list is the same
    $seen = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $seen = [];
        $after = null;
        do {
            $page = app(CustomerBilling::class)->invoiceList($owner->fresh(), $after, 1);
            array_push($seen, ...array_column($page['rows'], 'order_code'));
            $after = $page['next'];
        } while ($after !== null);

        return $seen;
    });
    expect($seen)->toBe([$failed, $bare, $looked]);
});

it('says each refused field under it, and queues nothing', function (): void {
    Queue::fake();
    cbsSwitchOn();
    cbsPage(cbsOwner(), function (Testable $page): void {
        $page->assertSee('Vui lòng nhập thông tin xuất hóa đơn')->assertDontSee('Mã số thuế')
            ->set('form.buyer_kind', 'company')->assertSee('Mã số thuế')->assertHasNoErrors()
            ->set('form.tax_code', '0101234567-01')->assertHasErrors('form.tax_code')->assertHasNoErrors(['form.address', 'form.buyer_name'])
            ->call('save')->assertHasErrors(['form.buyer_name', 'form.tax_code', 'form.address', 'form.invoice_email'])->assertDispatched('bl-focus', id: 'bl-buyer_name')
            ->assertSee(__('billing.account.address_required'))->assertSet('saving', null);
    }, ['tab' => 'buyer']);
    Queue::assertNothingPushed();
});

it('saves the details through a job, outside the page\'s transaction, and keeps only how it ended', function (): void {
    Queue::fake();
    cbsSwitchOn();
    $owner = cbsOwner();

    $save = cbsPage($owner, function (Testable $page): string {
        $page->set('form', CBS_COMPANY)->call('save')->assertHasNoErrors()->assertSee('Đang lưu…');
        $save = $page->get('saving');
        // a second press while it is under way starts nothing, on this page or another
        $page->call('save')->assertSet('saving', $save)->call('answer')->assertSet('saving', $save);

        return $save;
    }, ['tab' => 'buyer']);
    cbsPage($owner, fn (Testable $page) => $page->set('form', CBS_COMPANY)->call('save')->assertSet('saving', null)->assertSee('hãy thử lại sau ít phút'), ['tab' => 'buyer']);

    $jobs = Queue::pushed(SaveCustomerBuyer::class);
    expect($jobs)->toHaveCount(1);
    $job = $jobs->first();
    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->customer)->toBe($job->uniqueId())->and(array_keys($job->buyer))->toEqualCanonicalizing(SaveBillingAccount::FIELDS);
    app()->call([$job, 'handle']);

    expect(DB::table('billing_accounts')->value('buyer_name'))->toBe('Công ty TNHH An Vinh');
    $site = DB::table('sites')->where('id', 1)->value('ulid');
    expect(Cache::get("billing-buyer:save:{$site}:{$owner->id}:{$save}"))->toBe('saved');

    // readable by that member on that website alone
    $saves = app(BuyerSave::class);
    expect(app(Tenancy::class)->enter(1, fn () => $saves->outcome($owner, $save)))->toBe('saved')
        ->and(app(Tenancy::class)->enter(2, fn () => $saves->outcome($owner, $save)))->toBeNull()
        ->and(app(Tenancy::class)->enter(1, fn () => $saves->outcome(User::factory()->create(), $save)))->toBeNull();
});

it('tells how a save ended, with what was typed still in the form unless it was saved', function (string $outcome, string $says, bool $kept): void {
    Queue::fake();
    cbsSwitchOn();
    $page = cbsPage(cbsOwner(), fn (Testable $page): Testable => $page->set('form', CBS_COMPANY)->call('save'), ['tab' => 'buyer']);
    app(BuyerSave::class)->end(Queue::pushed(SaveCustomerBuyer::class)->first(), $outcome);
    app(Tenancy::class)->enter(1, function () use ($page, $says, $kept): void {
        $page->call('answer')->assertSet('saving', null)->assertSee($says)->assertSet('form.buyer_name', $kept ? 'Công ty TNHH An Vinh' : '');
        // and it can be pressed again at once
        $page->set('form', CBS_COMPANY)->call('save')->assertNotSet('saving', null);
    });
})->with([
    'saved' => [BuyerSave::SAVED, 'Đã lưu thông tin xuất hóa đơn.', false],
    'failed' => [BuyerSave::FAILED, 'do lỗi từ phía chúng tôi', true],
    'not allowed any more' => [BuyerSave::NOT_ALLOWED, 'do lỗi từ phía chúng tôi', true],
    'no answer from the gateway' => [BillingAccountRefused::GATEWAY_UNAVAILABLE, 'hãy thử lại sau ít phút', true],
    'a conflict at the gateway' => [BillingAccountRefused::GATEWAY_CONFLICT, 'liên hệ bộ phận hỗ trợ', true],
    'refused by the database' => [BillingAccountRefused::INVALID, 'có giá trị không hợp lệ', true],
]);

it('gives up a save never answered, and a job that comes later than that saves nothing', function (): void {
    Queue::fake();
    cbsSwitchOn();
    cbsPage(cbsOwner(), function (Testable $page): void {
        $page->set('tab', 'buyer')->set('form', CBS_COMPANY)->call('save');
        $this->travel(BuyerSave::ANSWER_WITHIN)->seconds();
        $page->call('answer')->assertNotSet('saving', null);
        $this->travel(1)->seconds();
        $page->call('answer')->assertSet('saving', null)->assertSee('Chưa có gì thay đổi')->assertSet('form.address', 'Hà Nội');
    });
    app()->call([Queue::pushed(SaveCustomerBuyer::class)->first(), 'handle']);
    expect(DB::table('billing_accounts')->count())->toBe(0);
});

it('reports a save that broke without the details, and leaves no failed job', function (): void {
    Queue::fake();
    Exceptions::fake();
    cbsSwitchOn();
    $owner = cbsOwner();
    cbsPage($owner, fn (Testable $page) => $page->set('form', CBS_COMPANY)->call('save'));
    $broken = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$broken): void {
        if ($broken && str_contains($sql, 'INSERT INTO billing_accounts')) {
            throw new RuntimeException('refused: '.implode(', ', array_map(strval(...), $bindings)));
        }
    });
    $job = Queue::pushed(SaveCustomerBuyer::class)->first();
    app()->call([$job, 'handle']);
    $broken = false;

    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), 'could not be saved') && ! str_contains((string) $e, 'An Vinh') && $e->getPrevious() === null);
    Exceptions::assertReportedCount(1);
    expect(app(Tenancy::class)->enter(1, fn () => app(BuyerSave::class)->outcome($owner, $job->save)))->toBe('failed');
});

it('lets only the account owner change the details, outside a support session, while customers may pay', function (): void {
    Queue::fake();
    $owner = cbsOwner();
    $payer = blockLibraryUser(1, 'owner');
    DB::table('billing_accounts')->insert(['tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'ref-1', 'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn An', 'invoice_email' => 'an@anvinh.test']);
    $readsOnly = fn (User $user) => cbsPage($user, function (Testable $page): void {
        $page->assertSet('form.buyer_name', 'Nguyễn An')->assertSeeHtml('readonly')->assertDontSee('Lưu thông tin')->assertDontSeeHtml('wire:poll');
        $page->call('save')->assertForbidden();
    }, ['tab' => 'buyer']);

    $readsOnly($owner);   // the switch is off
    cbsSwitchOn();
    $readsOnly($payer);
    cbsPage($owner, fn (Testable $page) => $page->assertSee('Lưu thông tin'), ['tab' => 'buyer']);

    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($owner);
    app(SupportSession::class)->start(User::factory()->create(), $owner, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    $readsOnly($owner);
    Queue::assertNothingPushed();
});

it('is in the settings menu once there is something to pay, for who may read it', function (): void {
    $owner = cbsOwner();
    $admin = blockLibraryUser(1, 'admin');
    $listed = fn (User $user): bool => app(Tenancy::class)->enter(1, function () use ($user): bool {
        $this->actingAs($user->fresh());

        return in_array('billing', array_column(SettingsMenu::sections(), 'key'), true);
    });

    expect($listed($owner))->toBeFalse();
    cbsOrder(site: 2);
    expect($listed($owner))->toBeFalse();
    cbsOrder();
    expect($listed($owner))->toBeTrue()->and($listed($admin))->toBeFalse();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts cascade');
    cbsSwitchOn();
    expect($listed($owner))->toBeTrue()->and($listed($admin))->toBeFalse();

    // the console has no website, so none to pay for
    expect(app(PlatformAccess::class)->onPlatform(function (): array {
        $operator = User::factory()->create();
        $operator->assignRole('super_admin');
        $this->actingAs($operator);

        return array_column(SettingsMenu::sections(), 'key');
    }))->not->toContain('billing');
});

it('leads each page with one trail and lights the settings in the main menu', function (): void {
    $owner = cbsOwner();
    // the main menu carries the settings of a website that has them
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore(['site_id' => 1, 'module_key' => 'settings', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $code = cbsOrder();

    foreach ([CBS_URL, CBS_URL.'/orders/'.$code] as $url) {
        $dom = HTMLDocument::createFromString((string) $this->actingAs($owner)->get($url)->assertOk()->getContent(), LIBXML_NOERROR);
        $lit = array_map(static fn (Element $link): string => (string) $link->getAttribute('aria-label'), iterator_to_array($dom->querySelectorAll('aside a[aria-current="page"]')));

        expect($dom->querySelectorAll('nav[aria-label="'.__('admin.breadcrumb').'"]'))->toHaveCount(1)
            ->and($lit)->toContain(__('admin.settings'));
    }
});

it('reads a list in as many queries for twenty orders as for one', function (): void {
    $owner = cbsOwner();
    cbsInvoice(cbsOrder(cbsPaid()));
    $count = fn (string $tab): int => countQueries(fn () => cbsPage($owner, fn (Testable $page) => $page->assertOk(), ['tab' => $tab]));
    $count('orders');
    $before = [$count('orders'), $count('invoices')];
    for ($i = 0; $i < 19; $i++) {
        cbsInvoice(cbsOrder(cbsPaid()));
    }
    expect([$count('orders'), $count('invoices')])->toBe($before)->and(max($before))->toBeLessThanOrEqual(30);
});
