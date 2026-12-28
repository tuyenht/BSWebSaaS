<?php

use App\Modules\Admin\Livewire\Settings\Billing;
use App\Modules\Admin\Livewire\Settings\BillingOrder;
use App\Modules\Admin\Navigation\AdminNav;
use App\Modules\Admin\Navigation\SettingsMenu;
use App\Modules\Admin\Support\Billing\OrderText;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\BillingAccountRefused;
use App\Modules\Billing\Jobs\SaveCustomerBuyer;
use App\Modules\Billing\Support\BuyerSave;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\OrderStanding;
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
        expect($html)->toContain('data-bl-locked')->toContain('Nhờ chủ website cấp quyền')->not->toContain('108.000')->not->toContain('id="bl-view"');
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
    $lapsed = cbsOrder(['expires_at' => now()->addMinute(), 'gateway' => 'whmcs']);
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
    preg_match_all('/x-on:click="copy\(\'([^\']*)\'\)"/', html_entity_decode($html), $copied);
    expect($copied[1])->toBe(['Vietcombank (VCB)', '0123456789', 'CONG TY BAO SON', '108000', $content]);
});

it('has the state of an order in the place of the transfer once it no longer waits', function (Closure $with, string $look, string $standing, array $says, bool $pays): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $due = CarbonImmutable::now('Asia/Ho_Chi_Minh')->addDays(5)->setTime(15, 30)->utc();
    $code = cbsOrder(['expires_at' => $due, ...$with()]);
    Carbon::setTestNow($due->modify($look));

    $owner = cbsOwner();
    $html = html_entity_decode(cbsShown($owner, $code));
    expect($html)->toContain('data-bl-standing="'.$standing.'"')->not->toContain('Chọn lại gói')->not->toContain('Gói đã được áp dụng')
        ->and(str_contains($html, '0123 4567 89'))->toBe($pays)
        // it asks again by itself while it shows where to send money, and only then
        ->and(str_contains($html, 'data-bl-ask'))->toBe($pays);
    // the list says the same of it, and leads to it with the same word
    $list = html_entity_decode((string) cbsPage($owner, fn (Testable $page): string => $page->html()));
    $chip = ['paid' => 'Đã thanh toán', 'overpaid' => 'Đã thanh toán', 'cancelled' => 'Đã hủy', 'late' => 'Hết hạn', 'checking' => 'Hết hạn', 'expired' => 'Hết hạn'][$standing] ?? 'Chờ thanh toán';
    $chips = fn (string $page): array => array_values(array_unique(array_filter(array_map(trim(...), array_map(static fn (Element $e): string => (string) $e->textContent,
        iterator_to_array(HTMLDocument::createFromString($page, LIBXML_NOERROR)->querySelectorAll('span')))), static fn (string $t): bool => in_array($t, ['Chờ thanh toán', 'Đã thanh toán', 'Hết hạn', 'Đã hủy'], true))));
    expect($chips($html))->toBe([$chip])->and($chips($list))->toBe([$chip])
        ->and(str_contains($list, 'Trả tiền đơn '.$code))->toBe($pays)->and(str_contains($list, 'Xem đơn '.$code))->toBe(! $pays);
    foreach ($says as $text) {
        expect($html)->toContain(str_replace(':due', $due->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y'), $text));
    }
})->with([
    'due today' => [fn (): array => [], '-5 hours', 'today', ['Hạn trả là hôm nay (:due).', 'trước 15:30'], true],
    'a service past its time' => [fn (): array => [], '+2 days', 'late', ['Đơn đã quá hạn ngày :due.', 'vẫn nhận tiền về muộn đến hết ngày ', 'Đơn được xác nhận sau khi chúng tôi thấy tiền về.'], false],
    'a service on the last evening of its late days' => [fn (): array => [], '+7 days 8 hours', 'late', ['vẫn nhận tiền về muộn đến hết ngày '], false],
    'a service the day after, while staff still confirm' => [fn (): array => [], '+7 days 9 hours', 'checking', ['Đơn đã quá hạn ngày :due.', 'chúng tôi đang kiểm tra và sẽ báo cho bạn.'], false],
    'a service on the last evening staff confirm' => [fn (): array => [], '+10 days 8 hours', 'checking', ['chúng tôi đang kiểm tra và sẽ báo cho bạn.'], false],
    'a service once that is over' => [fn (): array => [], '+10 days 9 hours', 'expired', ['Đơn đã hết hạn.'], false],
    'another gateway, its late days over' => [fn (): array => ['gateway' => 'whmcs'], '+8 days', 'expired', ['Đơn đã hết hạn.'], false],
    'paid' => [cbsPaid(...), '-1 day', 'paid', ['Đã thanh toán.', 'Chúng tôi đã nhận 108.000 ₫'], false],
    'paid too much' => [fn (): array => cbsPaid(120_000), '-1 day', 'overpaid', ['Đã thanh toán, chuyển thừa 12.000 ₫.', 'phần thừa sẽ được hoàn lại cho bạn'], false],
    'cancelled' => [fn (): array => ['status' => 'cancelled'], '-1 day', 'cancelled', ['Đơn đã hủy.', 'Không chuyển khoản cho đơn này nữa.'], false],
    'another gateway' => [fn (): array => ['gateway' => 'whmcs'], '-1 day', 'expired', ['Đơn đã hết hạn.'], false],
]);

it('tells until when a late transfer for a first plan still counts, without the account', function (): void {
    cbsSwitchOn();
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $due = CarbonImmutable::now('Asia/Ho_Chi_Minh')->addDays(7)->utc();
    $code = cbsOrder(['purpose' => 'new', 'cycle' => 'yearly', 'subscription_id' => cbsPlan(), 'expires_at' => $due], plan: true);

    Carbon::setTestNow($due->addDays(2));
    $html = html_entity_decode(cbsShown($owner, $code));
    $late = $due->setTimezone('Asia/Ho_Chi_Minh')->addDays(7)->endOfDay();
    expect($html)->toContain('data-bl-standing="late"')->toContain('Đơn đã quá hạn ngày '.$due->setTimezone('Asia/Ho_Chi_Minh')->format('d/m/Y').'.')->toContain('đến hết ngày '.$late->format('d/m/Y'))
        ->toContain('Mua gói Cơ bản · trả theo năm')->not->toContain('0123 4567 89');

    Carbon::setTestNow($late);
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="late"');
    Carbon::setTestNow($late->addSecond());
    expect(html_entity_decode(cbsShown($owner, $code)))->toContain('data-bl-standing="checking"')->toContain('Nếu bạn đã chuyển khoản trước ngày '.$late->addDay()->format('d/m/Y').', chúng tôi đang kiểm tra')
        // a new one is taken now: no day to wait for
        ->not->toContain('0123 4567 89')->not->toContain('hãy tạo đơn mới')->not->toContain('bạn đặt được đơn mới');
    Carbon::setTestNow($late->addDays(3));
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="checking"');
    Carbon::setTestNow($late->addDays(3)->addSecond());
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="expired"');
});

it('tells the hour late money ends where the last days of a first plan begin during that day, then that it is checked', function (): void {
    cbsSwitchOn();
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $plan = cbsPlan();
    // ordered again and again: the plan takes money for 25 days, over before the late days of its last order
    $given = CarbonImmutable::parse((string) DB::table('subscriptions')->where('id', $plan)->value('created_at'))->addDays(25);
    $code = cbsOrder(['purpose' => 'new', 'cycle' => 'yearly', 'subscription_id' => $plan, 'expires_at' => $given->subDays(3)], plan: true);

    Carbon::setTestNow($given->subDay());
    $told = $given->setTimezone('Asia/Ho_Chi_Minh');
    expect(html_entity_decode(cbsShown($owner, $code)))->toContain('data-bl-standing="late"')->toContain('đến '.$told->format('H:i').' ngày '.$told->format('d/m/Y'))->not->toContain('đến hết ngày')
        ->toContain('Chưa chuyển thì hãy tạo đơn mới.');
    // a day is not left to pay a new one: nobody is led to it
    Carbon::setTestNow($given->subDay()->addSecond());
    expect(html_entity_decode(cbsShown($owner, $code)))->toContain('data-bl-standing="late"')->toContain('đến '.$told->format('H:i').' ngày '.$told->format('d/m/Y'))
        ->toContain('Chưa chuyển thì đừng chuyển cho đơn này nữa. Sau ngày '.OrderText::day($given->addDays(3)->addHour()).' bạn đặt được đơn mới.')->not->toContain('hãy tạo đơn mới');

    // staff still have their three days
    foreach ([$given->addSecond(), $given->addDays(3)] as $now) {
        Carbon::setTestNow($now);
        expect(cbsShown($owner, $code))->toContain('data-bl-standing="checking"')->not->toContain('0123 4567 89')
            // to the hour: money sent later that day starts nothing
            ->toContain('trước '.OrderText::time($given).' ngày '.OrderText::day($given).', chúng tôi đang kiểm tra và sẽ báo cho bạn. Sau ngày '.OrderText::day($given->addDays(3)->addHour()).' bạn đặt được đơn mới.');
    }
    Carbon::setTestNow($given->addDays(3)->addSecond());
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="expired"');
});

it('tells the hour a last order is due wherever its due day is told, and no new order while customers may place none', function (int $hours): void {
    cbsSwitchOn();
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $plan = cbsPlan();
    // at noon: an hour before is the same day
    $made = CarbonImmutable::now('Asia/Ho_Chi_Minh')->subDay()->setTime(12, 0)->utc();
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($plan, $made): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('subscriptions')->where('id', $plan)->update(['created_at' => $made]);
    });
    $given = $made->addDays(25);
    // ordered again two days before its plan stops taking money
    $code = cbsOrder(['purpose' => 'new', 'cycle' => 'yearly', 'subscription_id' => $plan, 'expires_at' => $given->addHours($hours)], plan: true);
    $due = $hours > 0 ? $given : $given->addHours($hours);
    $at = OrderText::time($due).' ngày '.OrderText::day($due);

    Carbon::setTestNow($given->subDays(2));
    expect(html_entity_decode(cbsShown($owner, $code)))->toContain('data-bl-standing="waiting"')->toContain('hạn trả '.$at);
    $row = app(Tenancy::class)->enter(1, fn (): array => app(CustomerBilling::class)->orders($owner)['rows'][0]);
    expect(OrderText::date($row))->toBe('Hạn '.$at);

    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);
    if ($hours < 0) {
        Carbon::setTestNow($given->subMinutes(30));
        expect(html_entity_decode(cbsShown($owner, $code)))->toContain('data-bl-standing="late"')->toContain('đừng chuyển cho đơn này nữa')->not->toContain('đơn mới');
    }
    Carbon::setTestNow($given->addSecond());
    expect(html_entity_decode(cbsShown($owner, $code)))->toContain('data-bl-standing="checking"')->toContain('sẽ báo cho bạn.')->not->toContain('đặt được đơn mới');
})->with(['its plan stops first' => 120, 'its plan stops later that day' => -1]);

it('shows no account for a first plan\'s order once its plan runs already', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $plan = cbsPlan();
    $due = CarbonImmutable::now('Asia/Ho_Chi_Minh')->addDays(7)->utc();
    $code = cbsOrder(['purpose' => 'new', 'cycle' => 'yearly', 'subscription_id' => $plan, 'expires_at' => $due], plan: true);
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="waiting"')->toContain('0123 4567 89');

    DB::table('subscriptions')->where('id', $plan)->update(['status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addYear()]);
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="expired"')->not->toContain('0123 4567 89');

    // nor is a transfer still looked for once its late days are over
    Carbon::setTestNow($due->setTimezone('Asia/Ho_Chi_Minh')->addDays(7)->endOfDay()->addSecond());
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="expired"');
});

it('says a transfer is being checked until the plan it is for is given up', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $plan = cbsPlan();
    // ordered again near the end: its late days are cut short, the days staff confirm in are whole
    $given = CarbonImmutable::parse((string) DB::table('subscriptions')->where('id', $plan)->value('created_at'))->addDays(28);
    $code = cbsOrder(['purpose' => 'new', 'cycle' => 'yearly', 'subscription_id' => $plan, 'expires_at' => $given->subDays(9)], plan: true);

    Carbon::setTestNow($given->subMinute());
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="checking"');
    // giving the plan up cancels its orders
    DB::table('billing_checkouts')->where('code', $code)->update(['status' => 'cancelled']);
    expect(cbsShown($owner, $code))->toContain('data-bl-standing="cancelled"');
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
    $listed = fn (): array => app(Tenancy::class)->enter(1, fn (): array => app(CustomerBilling::class)->invoiceList($owner->fresh())['rows']);
    $looked = cbsOrder(cbsPaid());
    cbsInvoice($looked, ['series' => '1C26TBS', 'number' => 1234, 'lookup_code' => 'BK7Q2M9XZ', 'lookup_url' => 'https://tracuu.example.test/x']);
    $bare = cbsOrder(cbsPaid());
    cbsInvoice($bare, ['series' => '1C26TBS', 'number' => 1290]);
    $failed = cbsOrder(cbsPaid());
    DB::table('einvoices')->where('ulid', cbsInvoice($failed))->update(['status' => 'failed']);
    // one staff asked for in the place of another and withdrew is never issued: it is not told of
    foreach (['replacement' => $looked, 'adjustment' => $bare] as $kind => $code) {
        $original = DB::table('einvoices as e')->join('billing_checkouts as c', 'c.id', '=', 'e.checkout_id')->where('c.code', $code)->first(['e.id', 'e.checkout_id', 'e.buyer_snapshot']);
        $withdrawn = DB::table('einvoices')->insertGetId(['ulid' => (string) Str::ulid(), 'checkout_id' => $original->checkout_id, 'kind' => $kind, 'replaces_id' => $original->id, 'provider' => 'bkav',
            'status' => 'requested', 'buyer_snapshot' => $original->buyer_snapshot, ...($kind === 'adjustment' ? ['adjust_net_vnd' => -1_000, 'adjust_vat_vnd' => -80] : [])]);
        expect($listed())->toHaveCount(4);
        DB::table('einvoices')->where('id', $withdrawn)->update(['status' => 'failed']);
        expect($listed())->toHaveCount(3);
    }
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
        $page->set('form', CBS_COMPANY)->call('save')->assertHasNoErrors()->assertSee('Đang lưu…')
            // the poll is an element of its own: put on one that stays, each save would add another beside it
            ->assertSeeHtml('<span hidden wire:key="bl-save-poll" wire:poll.2s.keep-alive="answer"></span>');
        expect(substr_count($page->html(), 'wire:poll'))->toBe(1);
        $save = $page->get('saving');
        // a second press while it is under way starts nothing, on this page or another
        $page->call('save')->assertSet('saving', $save)->call('answer')->assertSet('saving', $save);

        return $save;
    }, ['tab' => 'buyer']);
    cbsPage($owner, fn (Testable $page) => $page->set('form', CBS_COMPANY)->call('save')->assertSet('saving', null)->assertSee('hãy thử lại sau ít phút')->assertDispatched('bl-focus', id: 'bl-result'), ['tab' => 'buyer']);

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
        $page->call('answer')->assertSet('saving', null)->assertSee($says)->assertSeeHtml('id="bl-result" tabindex="-1"')->assertDispatched('bl-focus', id: 'bl-result')->assertDontSeeHtml('wire:poll')->assertSet('form.buyer_name', $kept ? 'Công ty TNHH An Vinh' : '');
        // and it can be pressed again at once
        $page->set('form', CBS_COMPANY)->call('save')->assertNotSet('saving', null);
    });
    // and is really queued, although the lock of the first job still stands
    Queue::assertPushed(SaveCustomerBuyer::class, 2);
})->with([
    'saved' => [BuyerSave::SAVED, 'Đã lưu thông tin xuất hóa đơn.', false],
    'failed' => [BuyerSave::FAILED, 'do lỗi từ phía chúng tôi', true],
    'not allowed any more' => [BuyerSave::NOT_ALLOWED, 'do lỗi từ phía chúng tôi', true],
    'no answer from the gateway' => [BillingAccountRefused::GATEWAY_UNAVAILABLE, 'hãy thử lại sau ít phút', true],
    'a conflict at the gateway' => [BillingAccountRefused::GATEWAY_CONFLICT, 'liên hệ bộ phận hỗ trợ', true],
    'refused by the database' => [BillingAccountRefused::INVALID, 'có giá trị không hợp lệ', true],
]);

it('saves nothing for who stopped being the account owner, or lost the right, before the job ran', function (Closure $changed): void {
    Queue::fake();
    cbsSwitchOn();
    $owner = cbsOwner();
    $page = cbsPage($owner, fn (Testable $page): Testable => $page->set('form', CBS_COMPANY)->call('save'), ['tab' => 'buyer']);
    $changed($owner);
    $job = Queue::pushed(SaveCustomerBuyer::class)->sole();
    app()->call([$job, 'handle']);

    expect(DB::table('billing_accounts')->count())->toBe(0)
        ->and(app(Tenancy::class)->enter(1, fn () => app(BuyerSave::class)->outcome($owner, $job->save)))->toBe(BuyerSave::NOT_ALLOWED);
})->with([
    'another owner' => [function (User $owner): void {
        DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => blockLibraryUser(1, 'owner')->getKey()]);
    }],
    'the right taken away' => [function (User $owner): void {
        app(Tenancy::class)->enter(1, fn () => $owner->fresh()?->syncRoles([]));
        app(TeamContext::class)->forget();
    }],
]);

it('says of a save never answered, or answered too long ago, only what the stored details tell', function (?array $stored, bool $later, ?string $says, int $after): void {
    Queue::fake();
    $this->freezeSecond(); // the waits below are counted to the second
    cbsSwitchOn();
    $owner = cbsOwner();
    $row = ['tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'ref-1', 'updated_at' => now()->subDay()];
    if ($stored !== null && ! $later) {
        DB::table('billing_accounts')->insert([...$row, ...$stored]);
    }
    $page = cbsPage($owner, fn (Testable $page): Testable => $page->set('form', CBS_COMPANY)->call('save'), ['tab' => 'buyer']);
    if ($stored !== null && $later) {
        DB::table('billing_accounts')->insert([...$row, ...$stored, 'updated_at' => now()->addSeconds(5)]);
    }
    $this->travel($after)->seconds();
    // while an answer would still be kept, one that never came is a failure unless the details are those typed
    $says ??= $after < BuyerSave::ANSWER_KEPT ? BuyerSave::FAILED : null;

    app(Tenancy::class)->enter(1, function () use ($page, $stored, $says): void {
        $page->call('answer')->assertSet('saving', null)->assertSet('saved', $says)
            // what was typed stays only when it is certain that it was not saved
            ->assertSet('form.buyer_name', $says === BuyerSave::FAILED ? CBS_COMPANY['buyer_name'] : $stored['buyer_name'])
            ->assertDispatched('bl-focus', id: $says === null ? 'bl-buyer_name' : 'bl-result');
        expect(str_contains($page->html(), 'data-bl-saved'))->toBe($says === BuyerSave::SAVED)
            ->and(str_contains($page->html(), 'data-bl-not-saved'))->toBe($says === BuyerSave::FAILED);
    });
})->with([
    'stored as typed' => [CBS_COMPANY, true, BuyerSave::SAVED],
    'nothing stored' => [null, false, BuyerSave::FAILED],
    'not changed since the press' => [[...CBS_COMPANY, 'buyer_name' => 'Tên cũ'], false, BuyerSave::FAILED],
    'changed to something else since' => [[...CBS_COMPANY, 'buyer_name' => 'Tên khác'], true, null],
])->with(['no answer came' => [BuyerSave::ANSWER_WITHIN + 1], 'not kept any more' => [BuyerSave::ANSWER_KEPT]]);

it('tells a save that broke once the details were stored as saved', function (): void {
    Queue::fake();
    cbsSwitchOn();
    $page = cbsPage(cbsOwner(), fn (Testable $page): Testable => $page->set('form', CBS_COMPANY)->call('save'), ['tab' => 'buyer']);
    DB::table('billing_accounts')->insert(['tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'ref-1', ...CBS_COMPANY, 'updated_at' => now()]);
    Queue::pushed(SaveCustomerBuyer::class)->sole()->failed(null);

    app(Tenancy::class)->enter(1, fn () => $page->call('answer')->assertSet('saved', BuyerSave::SAVED)->assertSee('Đã lưu thông tin xuất hóa đơn.'));
});

it('gives up a save never answered, and a job that comes later than that saves nothing', function (): void {
    Queue::fake();
    $this->freezeSecond(); // the waits below are counted to the second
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
    // told whom to ask, once that person may
    $readsOnly = fn (User $user, bool $told = true) => cbsPage($user, function (Testable $page) use ($told): void {
        expect(str_contains($page->html(), 'Chỉ chủ tài khoản của khách hàng sửa được'))->toBe($told);
        $page->assertSet('form.buyer_name', 'Nguyễn An')->assertSeeHtml('readonly')->assertDontSee('Lưu thông tin')->assertDontSeeHtml('wire:poll');
        $page->call('save')->assertForbidden();
    }, ['tab' => 'buyer']);

    $readsOnly($owner, false);   // the switch is off
    $readsOnly($payer, false);
    cbsSwitchOn();
    $readsOnly($payer);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => null]);
    $readsOnly($payer, false);   // nobody to ask
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->getKey()]);
    cbsPage($owner, fn (Testable $page) => $page->assertSee('Lưu thông tin')->assertDontSee('Chỉ chủ tài khoản'), ['tab' => 'buyer']);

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
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore(['site_id' => 1, 'module_key' => 'settings', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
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

    // «Cài đặt» leads there for who has no other section, exactly while it is listed
    $payer = blockLibraryUser(1, 'accountant', ['billing.manage']);
    $member = blockLibraryUser(1, 'editor');
    $leads = function (User $user): array {
        [$entry, $menu] = app(Tenancy::class)->enter(1, function () use ($user): array {
            $this->actingAs($user->fresh());

            return [SettingsMenu::entryUrlForMember(), collect(app(AdminNav::class)->items($user->fresh()))->firstWhere('key', 'settings')?->url];
        });
        expect($menu)->toBe($entry);

        return [str_contains($entry, '/admin/settings/billing'), str_contains($entry, 'tab=security')];
    };
    expect($leads($payer))->toBe([true, false])->and($leads($member))->toBe([false, true])->and($leads($owner))->toBe([false, false]);
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->delete();
    expect($leads($payer))->toBe([false, true]);
    cbsOrder();
    expect($leads($payer))->toBe([true, false]);

    // the menu is drawn on every settings page: two queries for who may pay, none for who may not
    $asked = fn (User $user): int => app(Tenancy::class)->enter(1, function () use ($user): int {
        $this->actingAs($user->fresh());
        DB::flushQueryLog();
        DB::enableQueryLog();
        SettingsMenu::sections();
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return count(array_filter($log, fn (array $q): bool => str_contains($q['query'], 'billing_checkouts') || in_array('billing.manage', $q['bindings'], true)));
    });
    expect($asked($owner))->toBe(2)->and($asked($payer))->toBe(2)->and($asked($admin))->toBe(0)->and($asked($member))->toBe(0);

    // the console has no website, so none to pay for
    expect(app(PlatformAccess::class)->onPlatform(function (): array {
        $operator = User::factory()->create();
        $operator->assignRole('super_admin');
        $this->actingAs($operator);

        return array_column(SettingsMenu::sections(), 'key');
    }))->not->toContain('billing');
});

it('leads each page with one trail and marks the settings in the main menu and the payments in the settings column', function (): void {
    $owner = cbsOwner();
    // who may only pay: «Cài đặt» leads them here, so on the list it is this very page
    $payer = blockLibraryUser(1, 'accountant', ['billing.manage']);
    // the main menu carries the settings of a website that has them
    DB::connection('pgsql_admin')->table('site_modules')->insertOrIgnore(['site_id' => 1, 'module_key' => 'settings', 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    $code = cbsOrder();

    $order = CBS_URL.'/orders/'.$code;
    // «page» is the open page itself, «true» the place it belongs to, still a link that leads there
    foreach ([[$owner, CBS_URL, 'true', 'page'], [$owner, $order, 'true', 'true'], [$payer, CBS_URL, 'page', 'page'], [$payer, $order, 'true', 'true']] as [$user, $url, $menu, $column]) {
        $dom = HTMLDocument::createFromString((string) $this->actingAs($user->fresh())->get($url)->assertOk()->getContent(), LIBXML_NOERROR);
        $settings = array_filter(iterator_to_array($dom->querySelectorAll('aside a[aria-current]')), static fn (Element $link): bool => $link->getAttribute('aria-label') === __('admin.settings'));
        $marked = iterator_to_array($dom->querySelectorAll('nav[data-set-nav] a[aria-current]'));

        expect($dom->querySelectorAll('nav[aria-label="'.__('admin.breadcrumb').'"]'))->toHaveCount(1)
            ->and($settings)->not->toBeEmpty()
            ->and(array_unique(array_map(static fn (Element $link): string => (string) $link->getAttribute('aria-current'), array_values($settings))))->toBe([$menu])
            ->and($marked)->toHaveCount(1)
            ->and($marked[0]->getAttribute('href'))->toBe(route('admin.billing.index'))
            ->and($marked[0]->getAttribute('aria-current'))->toBe($column);
    }
});

it('stops showing the account by itself once the money would not count, or staff confirmed it', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $code = cbsOrder();
    app(Tenancy::class)->enter(1, function () use ($owner, $code): void {
        $page = Livewire::actingAs($owner->fresh() ?? $owner)->test(BillingOrder::class, ['code' => $code])->assertSee('0123 4567 89')->assertSeeHtml('data-bl-ask');
        DB::table('billing_checkouts')->where('code', $code)->update([...cbsPaid(), 'updated_at' => now()]);
        $page->call('$refresh')->assertSeeHtml('data-bl-standing="paid"')->assertDontSee('0123 4567 89')->assertDontSeeHtml('data:image/svg+xml')->assertDontSeeHtml('data-bl-ask');
    });
});

it('tells the same of renewals and plan changes in the list as on their pages, in as many queries for many as for one', function (): void {
    TransferAccount::tidy('970436', '0123456789', 'CONG TY BAO SON')->save();
    $owner = cbsOwner();
    $end = CarbonImmutable::now()->addDays(20)->startOfSecond();
    $plan = cbsPlan();
    DB::table('subscriptions')->where('id', $plan)->update(['status' => 'active', 'current_period_start' => $end->subYear(), 'current_period_end' => $end]);
    $from = DB::table('subscriptions')->where('id', $plan)->first(['item_id', 'price_id']);
    // a subscription has one order of a kind waiting at a time; those over are written past the guards
    $add = function (string $purpose, array $composition, array $with = []) use ($plan): string {
        $code = Str::upper(Str::random(10));
        DB::connection('pgsql_admin')->transaction(function ($admin) use ($purpose, $composition, $with, $plan, $code): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->table('billing_checkouts')->insert(['ulid' => (string) Str::ulid(), 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $plan, 'purpose' => $purpose, 'cycle' => 'yearly',
                'net_vnd' => 100_000, 'vat_vnd' => 8_000, 'amount_vnd' => 108_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(5),
                'opened_xact' => DB::raw("'1'::xid8"), 'composition' => json_encode($composition), ...$with]);
        });

        return $code;
    };
    $renewal = fn (CarbonImmutable $at): array => ['renewal' => ['from' => $at->toIso8601String(), 'item' => $from?->item_id, 'cycle' => 'yearly', 'set' => null]];
    $change = fn (?int $item): array => ['kind' => 'change', 'from' => ['item' => $item, 'price' => $from?->price_id, 'set' => null], 'period' => ['end' => $end->toIso8601String()]];
    $over = ['status' => 'expired', 'created_at' => now()->subDays(9), 'expires_at' => now()->subDay()];

    $orders = [
        $add('renew', $renewal($end), $over) => 'late_open',
        $add('renew', $renewal($end->subYear()), $over) => 'expired',
        $add('upgrade', $change((int) $from?->item_id)) => 'waiting',
        $add('addon', $change((int) $from?->item_id), $over) => 'expired',
    ];
    $rows = fn (): array => app(Tenancy::class)->enter(1, fn (): array => app(CustomerBilling::class)->orders($owner->fresh())['rows']);
    $told = array_map(static fn (OrderStanding $s): string => $s->value, array_column($rows(), 'standing', 'code'));
    ksort($told);
    ksort($orders);
    expect($told)->toBe($orders);
    foreach ($orders as $code => $standing) {
        expect(cbsShown($owner, (string) $code))->toContain('data-bl-standing="'.$standing.'"');
    }

    $few = countQueries($rows);
    for ($i = 0; $i < 6; $i++) {
        $add('renew', $renewal($end->subYears($i + 2)), $over);
        $add('upgrade', $change(0), $over);
    }
    expect(countQueries($rows))->toBe($few);

    // the next period paid already: neither its other renewal nor a change is asked for any more
    $add('renew', $renewal($end), cbsPaid());
    expect(array_filter($rows(), static fn (array $o): bool => $o['standing']->asksTransfer()))->toBe([]);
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

it('reads the third page of a list in as many queries as the second, every row shown again in one read', function (string $tab): void {
    $owner = cbsOwner();
    for ($i = 0; $i < 61; $i++) {
        cbsInvoice(cbsOrder(cbsPaid()));
    }
    [$queries, $reads, $shown] = cbsPage($owner, function (Testable $page): array {
        $queries = [];
        $reads = [];
        for ($n = 2; $n <= 3; $n++) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page->call('more')->assertSet('pages', $n);
            $log = array_column(DB::getQueryLog(), 'query');
            DB::disableQueryLog();
            $queries[] = count($log);
            $reads[] = count(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'order by "c"."created_at" desc')));
        }

        return [$queries, $reads, substr_count($page->html(), 'data-bl-row="')];
    }, ['tab' => $tab]);

    // each row stands in the table and in the cards
    expect($queries[1])->toBe($queries[0])->toBeLessThanOrEqual(30)->and($reads)->toBe([1, 1])->and($shown)->toBe(120);
})->with([['orders'], ['invoices']]);
