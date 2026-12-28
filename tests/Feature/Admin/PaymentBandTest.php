<?php

use App\Modules\Admin\Livewire\PaymentBand;
use App\Modules\Admin\Support\Billing\PaymentBand as Words;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\FirstPayment;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Dom\HTMLDocument;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * The payment band under the top bar of a website's admin: every sentence it says is true at that minute, an
 * amount, a code or a date reaches only a member holding `billing.manage`, and a page is never broken by it.
 * Orders are written in the state a test needs, by the privileged role with the write guards off; the table's
 * own checks still hold.
 */

const PBD_URL = 'http://a.test/admin/settings/billing';

beforeEach(function (): void {
    pbandReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    TransferAccount::tidy('970436', '0123456789', 'CONG TY DEMO', 'BSW')->save();
    DB::table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);

    $admin = DB::connection('pgsql_admin');
    $free = $admin->table('plans')->insertGetId(['key' => 'pbd-free', 'name' => 'Dùng thử', 'is_active' => true, 'is_free' => true, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);
    $plan = $admin->table('plans')->insertGetId(['key' => 'pbd-plan', 'name' => 'Website', 'is_active' => true, 'is_free' => false, 'sort_order' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $free]);
    $this->item = (int) $admin->table('billing_items')->insertGetId(['code' => 'plan.pbd', 'kind' => 'plan', 'recurrence' => 'monthly', 'scope' => 'site', 'plan_id' => $plan]);
    $admin->table('billing_item_translations')->insert([
        ['item_id' => $this->item, 'locale' => 'vi', 'name' => 'Website doanh nghiệp', 'status' => 'source'],
        ['item_id' => $this->item, 'locale' => 'en', 'name' => 'Business website', 'status' => 'approved'],
        ['item_id' => $this->item, 'locale' => 'ja', 'name' => 'Not approved', 'status' => 'ai_draft'],
    ]);
});

afterEach(function (): void {
    pbandReset();
});

function pbandReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, subscriptions, billing_accounts, billing_items restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
    deleteAllPlans();
}

/**
 * An order of 548 900 ₫ with the plan subscription $plan describes (null: none); its code.
 *
 * @param  array<string, mixed>  $order
 * @param  array<string, mixed>|null  $plan
 */
function pbandOrder(array $order = [], ?array $plan = [], int $site = 1): string
{
    $code = Str::upper(Str::random(8));
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($order, $plan, $site, $code): void {
        $admin->statement('set local session_replication_role = replica');
        // a website runs one plan: a new one takes the place of the one before
        $admin->table('subscriptions')->where('site_id', $plan === null ? 0 : $site)->whereIn('status', ['pending', 'active', 'past_due'])->update(['status' => 'cancelled']);
        $subscription = $plan === null ? null : $admin->table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => $site, 'item_id' => test()->item, 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'status' => 'pending', 'created_at' => $order['created_at'] ?? now()->subDay(), ...$plan,
        ]);
        $admin->table('billing_checkouts')->insert([
            'ulid' => (string) Str::ulid(), 'code' => $code, 'tenant_id' => 1, 'site_id' => $site, 'subscription_id' => $subscription,
            'purpose' => $plan === null ? 'service' : 'new', 'cycle' => $plan === null ? null : 'monthly',
            'net_vnd' => 499_000, 'vat_vnd' => 49_900, 'amount_vnd' => 548_900, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'created_at' => now()->subDay(), 'expires_at' => now()->addDays(6), 'opened_xact' => DB::raw("'1'::xid8"), ...$order,
        ]);
    });

    return $code;
}

/** @return array{array<string, mixed>, array<string, mixed>} an order paid now, and its plan running for a month */
function pbandPaid(array $order = []): array
{
    $at = now()->subHour()->startOfSecond();

    return [
        ['status' => 'paid', 'gateway_ref' => 'FT'.Str::upper(Str::random(10)), 'received_vnd' => 548_900, 'paid_at' => $at, 'applied_at' => $at, ...$order],
        ['status' => 'active', 'current_period_start' => $at, 'current_period_end' => '2027-04-10 08:00:00+07'],
    ];
}

/** The e-invoice of every order so far. */
function pbandInvoice(): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        foreach ($admin->table('billing_checkouts')->pluck('id') as $checkout) {
            $admin->table('einvoices')->insert(['ulid' => (string) Str::ulid(), 'checkout_id' => $checkout, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
                'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => 'An', 'tax_code' => null, 'address' => null, 'invoice_email' => 'an@example.test'])]);
        }
    });
}

/** The band of an admin page as $user opens it: its kind and its text, or null. */
function pbandBand(User $user, string $url = PBD_URL): ?array
{
    test()->flushSession();
    $html = (string) test()->actingAs($user->fresh() ?? $user)->get($url)->assertOk()->getContent();
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    expect($page->querySelectorAll('.admin-topbar + [data-payment-band]')->length)->toBe(1);
    $band = $page->querySelector('[data-payment-state]');
    if ($band === null) {
        return null;
    }
    expect($band->getAttribute('role'))->toBe('status');

    return [$band->getAttribute('data-payment-state'), trim((string) preg_replace('/\s+/u', ' ', $band->querySelector('span')->textContent)),
        $band->querySelector('a')?->getAttribute('href') ?? trim((string) $band->querySelector('button')?->textContent)];
}

/** Staff signed in as $member of website 1, for the requests that follow. */
function pbandSupport(User $member): void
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

it('says how a first plan waits for its money, by the minute', function (string $now, ?string $kind, string $text): void {
    $code = pbandOrder(['created_at' => '2027-03-03 15:00:00+07', 'expires_at' => '2027-03-10 15:00:00+07']);
    $owner = blockLibraryUser(1, 'owner');
    $this->travelTo(CarbonImmutable::parse($now));

    $band = pbandBand($owner);
    expect($band[0] ?? null)->toBe($kind);
    if ($kind !== null) {
        expect($band[1])->toBe(str_replace('CODE', $code, $text))
            ->and($band[2])->toBe($kind === 'late' ? '' : PBD_URL.'/orders/'.$code);
    }
})->with(function (): array {
    $wait = 'Đang chờ thanh toán 548.900 ₫ (đã gồm VAT), nội dung chuyển khoản BSW CODE. ';
    $start = 'Gói bắt đầu khi chúng tôi xác nhận đã nhận tiền, thường dưới 30 phút trong giờ làm việc. Trong lúc chờ, website chạy ở gói Dùng thử. ';
    $first = $wait.$start.'Quá hạn 10/03/2027 mà chưa trả thì đơn hết hạn; dữ liệu giữ nguyên. Đã chuyển khoản thì không cần làm gì thêm.';
    $tomorrow = $wait.$start.'Hạn cuối là ngày mai, 10/03/2027. Quá hạn thì đơn hết hạn; dữ liệu giữ nguyên. Đã chuyển khoản thì không cần làm gì thêm.';
    $today = $wait.'Hôm nay (10/03/2027) là hạn cuối. Chuyển khoản trước 15:00 để giữ đơn; đã chuyển thì không cần làm gì thêm.';
    $late = 'Đơn CODE đã quá hạn ngày 10/03/2027. Nếu bạn đã chuyển khoản, chúng tôi vẫn nhận tiền về muộn đến hết ngày 17/03/2027. Đơn được xác nhận sau khi chúng tôi thấy tiền về. Chưa chuyển thì hãy tạo đơn mới.';

    return [
        'two days before, its last minute' => ['2027-03-08 23:59:59+07', 'waiting', $first],
        'the day before, its first minute' => ['2027-03-09 00:00:00+07', 'tomorrow', $tomorrow],
        'the day before, its last minute' => ['2027-03-09 23:59:59+07', 'tomorrow', $tomorrow],
        'the day, its first minute' => ['2027-03-10 00:00:00+07', 'today', $today],
        'the last second to pay' => ['2027-03-10 14:59:59+07', 'today', $today],
        'the hour it is due' => ['2027-03-10 15:00:00+07', 'late', $late],
        'the last second late money counts' => ['2027-03-17 23:59:59+07', 'late', $late],
        'late money counts no more, before the nightly pass' => ['2027-03-18 00:00:00+07', null, ''],
    ];
});

it('counts the days and prints the dates as the order\'s own page does, whatever the website\'s time zone', function (): void {
    pbandOrder(['created_at' => '2027-03-03 23:30:00+07', 'expires_at' => '2027-03-10 23:30:00+07']);
    DB::connection('pgsql_admin')->table('site_settings')->insert(['site_id' => 1, 'group_name' => 'general', 'key' => 'timezone', 'value' => '{"tz":"Asia/Tokyo"}', 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');
    $this->travelTo(CarbonImmutable::parse('2027-03-09 23:00:00+07'));   // already the 10th in Tokyo, where it is due on the 11th

    expect(pbandBand($owner)[0])->toBe('tomorrow')
        ->and(pbandBand($owner)[1])->toContain('Hạn cuối là ngày mai, 10/03/2027.');
    $this->travelTo(CarbonImmutable::parse('2027-03-10 21:00:00+07'));
    expect(pbandBand($owner)[0])->toBe('today');
    $this->travelTo(CarbonImmutable::parse('2027-03-12 09:00:00+07'));
    expect(pbandBand($owner)[1])->toContain('đã quá hạn ngày 10/03/2027.', 'đến hết ngày 17/03/2027');
});

it('gives the hour late money stops when the last days of the plan, kept for staff to confirm, begin during its last day', function (): void {
    pbandOrder(['created_at' => '2027-03-17 15:00:00+07', 'expires_at' => '2027-03-24 15:00:00+07'], ['created_at' => '2027-03-01 15:00:00+07']);
    $owner = blockLibraryUser(1, 'owner');

    $late = 'nhận tiền về muộn đến 15:00 ngày 26/03/2027. Đơn được xác nhận sau khi chúng tôi thấy tiền về. ';
    // a new order is led to only while a day is left to pay it
    foreach (['25 15:00:00' => 'Chưa chuyển thì hãy tạo đơn mới.', '25 15:00:01' => 'Chưa chuyển thì đừng chuyển cho đơn này nữa. Sau ngày 29/03/2027 bạn đặt được đơn mới.', '26 14:59:59' => 'Chưa chuyển thì đừng chuyển cho đơn này nữa. Sau ngày 29/03/2027 bạn đặt được đơn mới.'] as $now => $then) {
        $this->travelTo(CarbonImmutable::parse("2027-03-{$now}+07"));
        expect(pbandBand($owner)[1])->toEndWith($late.$then);
    }
    $this->travelTo(CarbonImmutable::parse('2027-03-26 15:00:00+07'));
    expect(pbandBand($owner))->toBeNull();
});

it('speaks of no new order while customers may place none', function (string $now): void {
    pbandOrder(['created_at' => '2027-03-17 15:00:00+07', 'expires_at' => '2027-03-24 15:00:00+07'], ['created_at' => '2027-03-01 15:00:00+07']);
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);
    $owner = blockLibraryUser(1, 'owner');
    $this->travelTo(CarbonImmutable::parse($now));

    expect(pbandBand($owner)[1])->toContain('đến 15:00 ngày 26/03/2027')->toEndWith('Chưa chuyển thì đừng chuyển cho đơn này nữa.');
})->with(['a new one could be paid' => '2027-03-25 15:00:00+07', 'too little time is left for one' => '2027-03-25 15:00:01+07']);

it('gives the hour, from the first day, of an order that takes nothing after it', function (): void {
    pbandOrder(['created_at' => '2027-03-24 15:00:00+07', 'expires_at' => '2027-03-31 15:00:00+07'], ['created_at' => '2027-03-01 15:00:00+07']);
    $owner = blockLibraryUser(1, 'owner');
    // nor is «nothing more to do» said the days before: a transfer the bank credits after that hour does not count
    foreach (['24 16:00', '25 09:00'] as $day) {
        $this->travelTo(CarbonImmutable::parse("2027-03-{$day}:00+07"));
        expect(pbandBand($owner)[1])->toEndWith('dữ liệu giữ nguyên. Chuyển khoản trước 15:00 ngày 26/03/2027 để giữ đơn.');
    }
    $this->travelTo(CarbonImmutable::parse('2027-03-26 09:00:00+07'));

    expect(pbandBand($owner)[1])->toEndWith('Hôm nay (26/03/2027) là hạn cuối. Chuyển khoản trước 15:00 để giữ đơn.');
    $this->travelTo(CarbonImmutable::parse('2027-03-26 15:00:00+07'));
    expect(pbandBand($owner))->toBeNull();
});

it('gives the hour too where late money stops counting later on the due day', function (): void {
    pbandOrder(['created_at' => '2027-03-19 09:00:00+07', 'expires_at' => '2027-03-26 09:00:00+07'], ['created_at' => '2027-03-01 15:00:00+07']);
    $owner = blockLibraryUser(1, 'owner');
    $this->travelTo(CarbonImmutable::parse('2027-03-20 09:00:00+07'));
    expect(pbandBand($owner)[1])->toEndWith('dữ liệu giữ nguyên. Chuyển khoản trước 09:00 ngày 26/03/2027 để giữ đơn.');
    $this->travelTo(CarbonImmutable::parse('2027-03-26 08:00:00+07'));
    expect(pbandBand($owner)[1])->toEndWith('Chuyển khoản trước 09:00 để giữ đơn.');
    $this->travelTo(CarbonImmutable::parse('2027-03-26 10:00:00+07'));
    expect(pbandBand($owner)[1])->toContain('đến 15:00 ngày 26/03/2027');
});

it('says nothing of the free plan to a website on another one, nor what to write while there is no account', function (): void {
    pbandOrder(['created_at' => '2027-03-03 15:00:00+07', 'expires_at' => '2027-03-10 15:00:00+07']);
    $owner = blockLibraryUser(1, 'owner');
    $this->travelTo(CarbonImmutable::parse('2027-03-05 09:00:00+07'));
    DB::table('platform_settings')->where('group_name', 'billing')->delete();
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => DB::table('plans')->where('is_free', false)->value('id')]);

    expect(pbandBand($owner)[1])->toBe('Đang chờ thanh toán 548.900 ₫ (đã gồm VAT). Gói bắt đầu khi chúng tôi xác nhận đã nhận tiền, thường dưới 30 phút trong giờ làm việc. Quá hạn 10/03/2027 mà chưa trả thì đơn hết hạn; dữ liệu giữ nguyên. Đã chuyển khoản thì không cần làm gì thêm.');
    $this->travelTo(CarbonImmutable::parse('2027-03-09 09:00:00+07'));
    expect(pbandBand($owner)[1])->toEndWith('trong giờ làm việc. Hạn cuối là ngày mai, 10/03/2027. Quá hạn thì đơn hết hạn; dữ liệu giữ nguyên. Đã chuyển khoản thì không cần làm gì thêm.');
});

it('says once per member and order that the money is received', function (): void {
    $code = pbandOrder(...pbandPaid());
    pbandInvoice();
    $owner = blockLibraryUser(1, 'owner');
    $accountant = blockLibraryUser(1, 'accountant', ['billing.manage', 'settings.manage']);
    expect(pbandBand($owner))->toBe(['paid', "Đã nhận tiền. Chúng tôi đã nhận 548.900 ₫ cho đơn {$code}. Gói «Website doanh nghiệp» đang chạy tới 10/04/2027. Hóa đơn điện tử gửi tới email nhận hóa đơn.", 'Đã hiểu']);

    $mark = app(Tenancy::class)->enter(1, fn (): string => (string) app(FirstPayment::class)->state()['mark']);
    app(Tenancy::class)->enter(1, function () use ($owner, $mark): void {
        $band = Livewire::actingAs($owner->fresh())->test(PaymentBand::class)->assertSeeHtml('data-payment-state="paid"')
            // the focus goes to the page once the band is put away, and the page stops being a stop when it leaves
            ->assertSeeHtml(['x-on:payment-put-away.window=', "document.querySelector('main')", "page.removeAttribute('tabindex')"]);
        expect($band->snapshot['data'])->toBe([]);
        // the mark of another order changes nothing
        $band->call('seen', str_repeat('0', 32))->assertSeeHtml('data-payment-state="paid"');
        $band->call('seen', $mark)->assertDontSeeHtml('data-payment-state=')->assertDispatched('payment-put-away');
    });
    expect(pbandBand($owner))->toBeNull()
        ->and($owner->fresh()->preferences['payment_seen'])->toBe(['s1' => $mark])
        ->and(pbandBand($accountant)[0])->toBe('paid');

    // the next order it pays is told again
    [$order, $plan] = pbandPaid();
    pbandOrder([...$order, 'purpose' => 'upgrade', 'created_at' => now()], $plan);
    expect(pbandBand($owner)[0])->toBe('paid');
});

it('does not promise an e-invoice while none is asked for', function (): void {
    pbandOrder(...pbandPaid());

    expect(pbandBand(blockLibraryUser(1, 'owner'))[1])->toEndWith('đang chạy tới 10/04/2027.');
});

it('tells the order to a member who holds the right to pay themselves, on this website only', function (): void {
    $code = pbandOrder();
    $here = blockLibraryUser(1, 'admin');
    $elsewhere = blockLibraryUser(1, 'admin');
    $give = fn (User $user, int $site) => app(Tenancy::class)->enter($site, function () use ($user): void {
        $user->givePermissionTo('billing.manage');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
    expect(pbandBand($here)[0])->toBe('state');

    $give($here, 1);
    $give($elsewhere, 2);
    expect(pbandBand($here)[1])->toContain($code)
        ->and(pbandBand($elsewhere)[0])->toBe('state');
});

it('names the plan in the reader\'s language, approved, and a plan put together from features by no name', function (): void {
    pbandOrder(...pbandPaid());
    $owner = blockLibraryUser(1, 'owner');
    $plan = fn (string $locale): ?string => app(Tenancy::class)->enter(1, function () use ($owner, $locale): ?string {
        app()->setLocale($locale);

        return app(FirstPayment::class)->figures($owner->fresh())['order']['plan'];
    });
    expect([$plan('vi'), $plan('en'), $plan('ja')])->toBe(['Website doanh nghiệp', 'Business website', 'Website doanh nghiệp']);

    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_items')->where('id', $this->item)->update(['is_composition' => true]);
    });
    app()->setLocale('vi');
    expect(pbandBand($owner)[1])->toContain('Gói tùy chỉnh đang chạy tới 10/04/2027.');
});

it('says what was paid too much until staff settle it or the member puts it away', function (): void {
    [$order, $plan] = pbandPaid(['received_vnd' => 600_000, 'attention' => 'overpaid']);
    pbandOrder($order, $plan);
    $owner = blockLibraryUser(1, 'owner');
    $told = ['overpaid', 'Đã nhận tiền. Gói đã chạy. Bạn chuyển thừa 51.100 ₫; phần thừa sẽ được hoàn lại cho bạn.', 'Đã hiểu'];
    $set = fn (string $table, array $values) => DB::connection('pgsql_admin')->transaction(function ($admin) use ($table, $values): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table($table)->update($values);
    });
    expect(pbandBand($owner))->toBe($told);

    // the plan renewed meanwhile: still owed
    $set('subscriptions', ['current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
    expect(pbandBand($owner))->toBe($told);
    $set('billing_checkouts', ['attention_resolved_at' => now()]);
    expect(pbandBand($owner))->toBeNull();
    $set('subscriptions', ['current_period_start' => now()->subHours(2)]);
    expect(pbandBand($owner)[0])->toBe('paid');
});

it('says that an order ran out while the website is on the free plan, unless its money came after all', function (): void {
    $code = pbandOrder(['status' => 'cancelled', 'created_at' => now()->subDays(20), 'expires_at' => now()->subDays(13)], ['status' => 'expired']);
    $owner = blockLibraryUser(1, 'owner');
    expect(pbandBand($owner))->toBe(['over', "Website đang dùng gói Dùng thử vì đơn {$code} hết hạn mà chưa nhận được tiền. Dữ liệu giữ nguyên. Muốn dùng gói trả phí, hãy chọn lại gói.", 'Đã hiểu']);
    // nobody is sent to choose a plan while customers may order none
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);
    expect(pbandBand($owner)[1])->toContain('Dữ liệu giữ nguyên.')->not->toContain('chọn lại gói');
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'true']);

    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_attention_items')->insert(['ulid' => (string) Str::ulid(), 'checkout_id' => $admin->table('billing_checkouts')->value('id'), 'kind' => 'transfer',
            'gateway' => 'self', 'bank_ref' => 'FT26000009', 'received_vnd' => 548_900]);
        $admin->table('billing_checkouts')->update(['attention' => 'paid_cancelled']);
    });
    expect(pbandBand($owner))->toBeNull();

    // written on this order by mistake, and settled as such: no money came for it
    DB::connection('pgsql_admin')->transaction(function ($admin): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->table('billing_attention_items')->update(['resolution' => 'dismissed', 'resolution_note' => 'Ghi nhầm đơn', 'resolved_at' => now()]);
        $admin->table('billing_checkouts')->update(['attention_resolved_at' => now()]);
    });
    expect(pbandBand($owner)[0] ?? null)->toBe('over');
});

it('says that an order ran out until the member puts it away, and tells the next one that does', function (): void {
    pbandOrder(['status' => 'cancelled', 'created_at' => now()->subDays(40), 'expires_at' => now()->subDays(33)], ['status' => 'expired']);
    $owner = blockLibraryUser(1, 'owner');
    $accountant = blockLibraryUser(1, 'accountant', ['billing.manage', 'settings.manage']);
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $mark = (string) app(FirstPayment::class)->state()['mark'];
        expect($mark)->toMatch('/\A[0-9a-f]{32}\z/');
        Livewire::actingAs($owner->fresh())->test(PaymentBand::class)->assertSeeHtml('data-payment-state="over"')
            ->call('seen', str_repeat('0', 32))->assertSeeHtml('data-payment-state="over"')
            ->call('seen', $mark)->assertDontSeeHtml('data-payment-state=')->assertDispatched('payment-put-away');
    });
    expect(pbandBand($owner))->toBeNull()->and(pbandBand($accountant)[0])->toBe('over');

    pbandOrder(['status' => 'cancelled', 'created_at' => now()->subDays(20), 'expires_at' => now()->subDays(13)], ['status' => 'expired']);
    expect(pbandBand($owner)[0])->toBe('over');
});

it('speaks of a purpose only when a sentence is true of it', function (string $purpose, ?string $paid): void {
    $owner = blockLibraryUser(1, 'owner');
    $with = $purpose === 'service' ? [] : ['purpose' => $purpose];
    $running = ['status' => 'active', 'current_period_start' => now()->subDays(3), 'current_period_end' => now()->addDays(20)];
    $plan = fn (array $columns): ?array => $purpose === 'service' ? null : $columns;

    pbandOrder($with, $plan($running));
    expect(pbandBand($owner))->toBeNull();
    pbandOrder([...$with, 'status' => 'expired', 'created_at' => now()->subDays(8), 'expires_at' => now()->subDay()], $plan($running));
    expect(pbandBand($owner))->toBeNull();
    [$order, $period] = pbandPaid($with);
    pbandOrder([...$order, 'created_at' => now()], $plan($period));
    expect(pbandBand($owner)[0] ?? null)->toBe($paid);
})->with([
    'a renewal' => ['renew', null], 'a service' => ['service', null],
    'a move up' => ['upgrade', 'paid'], 'an add-on' => ['addon', 'paid'],
]);

it('puts an open first plan before an older order, and never speaks for another website', function (): void {
    pbandOrder(['created_at' => now()->subDays(20), 'status' => 'cancelled', 'expires_at' => now()->subDays(13)], ['status' => 'expired']);
    $code = pbandOrder();
    $owner = blockLibraryUser(1, 'owner');
    expect(pbandBand($owner)[1])->toContain($code);

    pbandReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    $this->item = 1;
    $other = pbandOrder(site: 2);
    $owner = blockLibraryUser(1, 'owner');
    expect(pbandBand($owner))->toBeNull();
    $this->actingAs($owner)->get(PBD_URL)->assertDontSee($other);
});

it('tells a member who may not pay only that the website waits, and nothing of the order', function (array $order, ?array $plan, bool $told): void {
    $code = pbandOrder([...$order, 'created_at' => '2027-03-03 15:00:00+07', 'expires_at' => '2027-03-10 15:00:00+07'], $plan);
    $this->travelTo(CarbonImmutable::parse($order['now'] ?? '2027-03-10 09:00:00+07'));
    $admin = blockLibraryUser(1, 'admin');

    $band = pbandBand($admin, 'http://a.test/admin');
    expect($band)->toBe($told ? ['state', 'Website đang chờ thanh toán. Chủ website hoặc người có quyền thanh toán xử lý việc này. Bạn vẫn soạn nội dung bình thường.', ''] : null);
    // a page that prints no date of its own (the dashboard's page views name today)
    $page = $this->actingAs($admin)->get('http://a.test/admin/search')->assertOk();
    $told ? $page->assertSee('data-payment-state="state"', false) : $page->assertSee('data-payment-band', false)->assertDontSee('data-payment-state', false);
    foreach ([$code, '548.900', '548900', '10/03/2027', '2027-03-10', '51.100'] as $secret) {
        $page->assertDontSee($secret, false);
    }
    // the address of an order's page says nothing either, whether or not the code is right
    foreach ([$code, 'NOSUCH99'] as $try) {
        expect(pbandBand($admin, PBD_URL.'/orders/'.$try))->toBeNull();
    }
})->with([
    'due today' => [[], [], true],
    'past due' => [['status' => 'expired'], [], true],
    'paid too much' => [['status' => 'paid', 'gateway_ref' => 'FT1', 'received_vnd' => 600_000, 'attention' => 'overpaid', 'paid_at' => '2027-03-04', 'applied_at' => '2027-03-04'],
        ['status' => 'active', 'current_period_start' => '2027-03-04', 'current_period_end' => '2027-04-04'], false],
    'run out' => [['status' => 'cancelled'], ['status' => 'expired'], false],
]);

it('refuses «Đã hiểu» to a member who may not pay, and to a support session', function (): void {
    pbandOrder(...pbandPaid());
    $owner = blockLibraryUser(1, 'owner');
    $admin = blockLibraryUser(1, 'admin');
    app(Tenancy::class)->enter(1, function () use ($owner, $admin): void {
        $mark = (string) app(FirstPayment::class)->state()['mark'];
        Livewire::actingAs($admin)->test(PaymentBand::class)->assertDontSeeHtml('data-payment-state=')->call('seen', $mark)->assertForbidden();

        pbandSupport($owner);
        Livewire::test(PaymentBand::class)->assertDontSeeHtml('data-payment-state=')->call('seen', $mark)->assertForbidden();
    });
    expect($owner->fresh()->preferences['payment_seen'] ?? null)->toBeNull();
});

it('answers a page left open with nothing of the order once the website is not open, and writes nothing', function (string $status): void {
    $code = pbandOrder(...pbandPaid());
    $owner = blockLibraryUser(1, 'owner');
    $mark = app(Tenancy::class)->enter(1, fn (): string => (string) app(FirstPayment::class)->state()['mark']);
    $html = (string) $this->actingAs($owner)->get(PBD_URL)->assertOk()->getContent();
    preg_match_all('/wire:snapshot="([^"]*)"/', $html, $found);
    $name = app('livewire.finder')->normalizeName(PaymentBand::class);
    $band = array_values(array_filter(array_map(fn (string $raw): string => html_entity_decode($raw, ENT_QUOTES), $found[1]),
        fn (string $snapshot): bool => json_decode($snapshot, true)['memo']['name'] === $name));
    expect($band)->toHaveCount(1);
    $press = function () use ($band, $mark): TestResponse {
        Livewire::flushState(); // each request of a worker starts so

        return $this->postJson('http://a.test/livewire/update', ['components' => [[
            'snapshot' => $band[0], 'updates' => [], 'calls' => [['method' => 'seen', 'params' => [$mark], 'metadata' => []]],
        ]]], ['X-Livewire' => '1']);
    };

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => $status]);
    $answer = $press()->assertForbidden();
    foreach ([$code, $mark, '548.900', '548900', '10/04/2027', '2027-04-10'] as $secret) {
        $answer->assertDontSee($secret, false);
    }
    expect($owner->fresh()->preferences['payment_seen'] ?? null)->toBeNull();

    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'active']);
    $press()->assertOk();
    expect($owner->fresh()->preferences['payment_seen'])->toBe(['s1' => $mark]);
})->with(['paused', 'suspended']);

it('tells a support session the state alone', function (): void {
    $code = pbandOrder();
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(1, function () use ($owner, $code): void {
        pbandSupport($owner);
        Livewire::test(PaymentBand::class)->assertSeeHtml('data-payment-state="state"')->assertDontSee($code)->assertDontSee('548.900');
    });
});

it('stays away from the order\'s own page, not from the others', function (): void {
    $code = pbandOrder();
    $service = pbandOrder(['created_at' => now()->subDays(2)], null);
    $owner = blockLibraryUser(1, 'owner');

    expect(pbandBand($owner, PBD_URL.'/orders/'.$code))->toBeNull()
        ->and(pbandBand($owner, PBD_URL.'/orders/'.strtolower($code)))->toBeNull()
        ->and(pbandBand($owner, PBD_URL.'/orders/'.$service)[0])->toBe('waiting');
});

it('shows no band and keeps the page when the read fails', function (): void {
    pbandOrder();
    $owner = blockLibraryUser(1, 'owner');
    Exceptions::fake();
    DB::connection()->beforeExecuting(function (string $sql, array $bindings, Connection $connection): void {
        if (str_contains($sql, 'money_came')) {
            $connection->statement('select 1 / 0');
        }
    });

    expect(pbandBand($owner))->toBeNull();
    Exceptions::assertReported(QueryException::class);
});

it('adds one query to a page with nothing to say, and two when it says something', function (): void {
    $owner = blockLibraryUser(1, 'owner');
    $admin = blockLibraryUser(1, 'admin');
    $count = fn (User $user): int => app(Tenancy::class)->enter(1, function () use ($user): int {
        $user = $user->fresh();
        // what the menu of every page has read already: the platform's roles and the catalog of permissions
        app(PlatformAccess::class)->isSuperAdmin($user);
        $user->can('settings.manage');
        DB::flushQueryLog();
        DB::enableQueryLog();
        Words::of(app(FirstPayment::class)->forPage($user, Words::seen($user, 1)));
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return count($log);
    });
    expect([$count($owner), $count($admin)])->toBe([1, 1]);

    // late: whether customers may place a new order is read with it
    pbandOrder(['created_at' => now()->subDays(8), 'expires_at' => now()->subDay()], ['created_at' => now()->subDays(8)]);
    expect([$count($owner), $count($admin)])->toBe([2, 2]);
    pbandOrder();
    expect([$count($owner), $count($admin)])->toBe([2, 2]);
    pbandOrder(...pbandPaid());
    expect([$count($owner), $count($admin)])->toBe([2, 2]);
});
