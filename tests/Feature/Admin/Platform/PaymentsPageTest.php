<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Payments\Index;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Xác nhận tiền đã về» on the console: who may see and record, that each refusal stands where the screen shows
 * it, that a press repeated or made by two people records once, and that what waits for staff can be settled.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    Notification::fake();
    payReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 'BSW')->save();
    // 24/12/2026 10:00 in Vietnam
    $this->travelTo(CarbonImmutable::parse('2026-12-24 03:00:00', 'UTC'));
});

afterEach(function (): void {
    payReset();
});

function payReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin->statement('truncate billing_items, billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function payStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** The days left the page counts for an order made an hour ago: it is due in seven days, one fewer by date in the first hour after midnight. */
function payDaysLeft(): int
{
    $now = CarbonImmutable::now(Index::ZONE);

    return (int) $now->startOfDay()->diffInDays($now->subHour()->addDays(7)->startOfDay());
}

/** An order of services of customer 1 (website 1, 110.000 ₫) made $daysOld days ago, to be paid within 7 days of it. */
function payOrder(string $code, int $daysOld = 0): string
{
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'pay.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $ulid = (string) Str::ulid();
    $made = CarbonImmutable::now()->subDays($daysOld)->subHour();
    DB::transaction(function () use ($item, $ulid, $code): void {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => DB::raw("now() + interval '7 days'"),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000, 'net_vnd' => 100_000,
            'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });
    backdateCheckout($ulid, $made, $made->addDays(7));

    return $ulid;
}

/** The dialog open for $ulid with the three fields filled. */
function payTyped(User $staff, string $ulid, string $amount = '110.000 ₫', string $reference = 'FT26358K2Q9X', string $at = '2026-12-24T09:42'): Testable
{
    return Livewire::actingAs($staff)->test(Index::class)->call('openRecord', $ulid)->assertSet('recording', true)
        ->set('receivedAt', $at)->set('amount', $amount)->set('reference', $reference);
}

function payStatus(string $ulid): string
{
    return (string) DB::table('billing_checkouts')->where('ulid', $ulid)->value('status');
}

/** Customer 1's invoice details, sent to $email. */
function payAccount(string $email = 'an@anvinh.test'): void
{
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => $email,
    ]);
}

/** What an order of a plan needs: the starting catalog with the plans biz and ind open, and customer 1's invoice details. */
function payPlans(): void
{
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['biz', 'ind'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    payAccount();
}

/** Website 1's plan biz, running a month from $start to $end (SQL); its subscription id. */
function payRunning(string $start, string $end): int
{
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $item, 'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly',
        'price_id' => DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->orderByDesc('id')->value('id'),
        'status' => 'active', 'current_period_start' => DB::raw($start), 'current_period_end' => DB::raw($end),
    ]);
}

/**
 * Website 1's running plan, its renewal opened 5 days before its period ends (to be paid within 7 days), and
 * its period now over, unpaid: the plan past due. By the real clock, the database's.
 *
 * @return array{plan: int, ulid: string, amount: int}
 */
function payRenewal(): array
{
    payPlans();
    DB::table('platform_settings')->upsert(
        [['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]],
        ['group_name', 'key'], ['value', 'updated_at'],
    );
    $plan = payRunning("now() - interval '26 days'", "now() + interval '5 days'");
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => DB::table('billing_items')->where('code', 'plan.biz')->value('plan_id')]);
    $opened = app(OpenRenewal::class)->handle($plan) ?? throw new LogicException('The renewal is due.');
    payPass($plan, '5 days 1 minute');

    return ['plan' => $plan, 'ulid' => $opened->ulid, 'amount' => $opened->amountVnd];
}

/** $interval passes for subscription $plan, then the daily runs: its period, the day it was told and its orders lie that much further back. */
function payPass(int $plan, string $interval): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($plan, $interval): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update(<<<'SQL'
            update subscriptions
            set current_period_start = current_period_start - ?::interval, current_period_end = current_period_end - ?::interval,
                ends_unpaid_at = ends_unpaid_at - ?::interval, ending_reminded_at = ending_reminded_at - ?::interval
            where id = ?
            SQL, [$interval, $interval, $interval, $interval, $plan]);
        $admin->update(<<<'SQL'
            update billing_checkouts c
            set created_at = c.created_at - ?::interval, expires_at = c.expires_at - ?::interval,
                composition = jsonb_set(c.composition, '{renewal,from}', to_jsonb(to_char(s.current_period_end at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')))
            from subscriptions s
            where s.id = c.subscription_id and s.id = ?
            SQL, [$interval, $interval, $plan]);
    });
    test()->artisan('billing:expire')->assertSuccessful();
    test()->artisan('billing:roll')->assertSuccessful();
}

/** From here on $staff is signed in on a session in which support staff act as them. */
function payUnderSupport(User $staff): void
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($staff);
    app(SupportSession::class)->start(User::factory()->create(), $staff, 1, 'Hỗ trợ kiểm tra thanh toán', now()->addMinutes(30));
    // Livewire's test requests skip the middleware, so nothing starts the session on them
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
}

/**
 * Website 1 on a ready plan, and its order to move up to a bigger one: opened 10 days ago, its time to pay over
 * $overdue days ago. By the real clock, the database's: a plan change is held against the period it runs in.
 *
 * @return array{ulid: string, amount: int}
 */
function payChange(User $staff, int $overdue): array
{
    payPlans();
    payRunning("now() - interval '15 days'", "now() + interval '15 days'");
    $opened = app(ChangeSitePlan::class)->plan($staff, 'SITEA000000000000000000001', 'plan.ind', 'https://a.test/admin/thanh-toan');
    backdateCheckout($opened->ulid, now()->subDays(10), now()->subDays($overdue));

    return ['ulid' => $opened->ulid, 'amount' => $opened->amountVnd];
}

/** $days days ago as the date field gives it. */
function payDaysAgo(int $days): string
{
    return CarbonImmutable::now(Index::ZONE)->subDays($days)->format('Y-m-d\TH:i');
}

it('shows the queue on the console to staff who may view payments, by code, never by a database id', function (): void {
    $ulid = payOrder('K7M2QX9P');
    $id = (int) DB::table('billing_checkouts')->where('ulid', $ulid)->value('id');
    $host = (string) config('tenancy.platform_host');

    $html = (string) $this->actingAs(payStaff())->get("http://{$host}/payments")->assertOk()
        ->assertSee(['K7M2QX9P', '110.000 ₫', __('admin.payments.record'), __('admin.payments.due_left', ['n' => payDaysLeft()])])
        ->assertDontSee(__('admin.payments.read_only'))->getContent();
    expect($html)->toContain($ulid)->not->toContain("openRecord('{$id}')");

    $this->flushSession();
    $this->actingAs(payStaff('support'))->get("http://{$host}/payments")->assertOk()
        ->assertSee('K7M2QX9P')->assertSee(__('admin.payments.read_only'))->assertDontSee('openRecord(', false);
});

it('lets nobody without the right read or write through any method', function (): void {
    $ulid = payOrder('K7M2QX9P');
    $reader = payStaff('support');
    foreach ([['openRecord', $ulid], ['record'], ['openSettle', 'order:'.$ulid], ['settle'], ['openBuyer', 'order:'.$ulid], ['saveBuyer']] as $call) {
        Livewire::actingAs($reader)->test(Index::class)->call(...$call)->assertForbidden();
    }

    // an operator with neither right: the words, no row, and every method refused
    $other = payStaff('support');
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName('support', PermissionRegistry::GUARD)->revokePermissionTo('platform.billing.view'));
    app(PlatformAccess::class)->forgetMemo();
    Livewire::actingAs($other)->test(Index::class)->assertSee(__('admin.payments.no_right'))->assertDontSee('K7M2QX9P');
    foreach ([['setTab', 'paid'], ['loadMore'], ['retry'], ['openRecord', $ulid], ['record'], ['openSettle', 'x'], ['settle'], ['openBuyer', 'x'], ['closeBuyer'], ['saveBuyer']] as $call) {
        Livewire::actingAs($other)->test(Index::class)->call(...$call)->assertForbidden();
    }
    expect(payStatus($ulid))->toBe('open');
});

it('answers nobody who is not an operator', function (): void {
    Livewire::actingAs(User::factory()->create())->test(Index::class)->assertForbidden();
});

it('records the amount due as Vietnam time, and a repeated press changes nothing', function (): void {
    $ulid = payOrder('K7M2QX9P');
    $page = payTyped(payStaff(), $ulid)->call('record')
        ->assertSet('recording', false)->assertHasNoErrors()
        ->assertSee(__('admin.payments.result_full_no_mail', ['amount' => '110.000 ₫', 'code' => 'K7M2QX9P']))
        ->assertDispatched('payments-focus', id: 'pay-result');
    expect(payStatus($ulid))->toBe('paid')
        ->and(CarbonImmutable::parse((string) DB::table('billing_checkouts')->where('ulid', $ulid)->value('paid_at'))->utc()->format('Y-m-d H:i'))->toBe('2026-12-24 02:42');

    $page->call('record')->assertSee(__('admin.payments.result_full_no_mail', ['amount' => '110.000 ₫', 'code' => 'K7M2QX9P']));
    expect(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(0);
});

it('says the customer gets a mail only when one is sent', function (?string $email): void {
    if ($email !== null) {
        payAccount($email);
    }
    $with = ['amount' => '110.000 ₫', 'code' => 'K7M2QX9P'];
    $page = payTyped(payStaff(), payOrder('K7M2QX9P'))->call('record');
    if ($email === null) {
        $page->assertSee(__('admin.payments.result_full_no_mail', $with))->assertDontSee(__('admin.payments.result_full', $with));
        Notification::assertNothingSent();
    } else {
        $page->assertSee(__('admin.payments.result_full', $with))->assertDontSee(__('admin.payments.result_full_no_mail', $with));
        Notification::assertSentOnDemand(PaymentReceived::class);
    }
})->with(['an address for invoices' => ['an@anvinh.test'], 'no invoice details' => [null]]);

it('says nothing of a mail when sending it failed: the payment stands', function (): void {
    payAccount();
    Notification::swap(new class extends NotificationFake
    {
        #[Override]
        public function send($notifiables, $notification): void
        {
            throw new RuntimeException('the queue is down');
        }
    });
    $ulid = payOrder('K7M2QX9P');
    $with = ['amount' => '110.000 ₫', 'code' => 'K7M2QX9P'];
    payTyped(payStaff(), $ulid)->call('record')->assertSet('recording', false)
        ->assertSee(__('admin.payments.result_full_no_mail', $with))->assertDontSee(__('admin.payments.result_full', $with));
    expect(payStatus($ulid))->toBe('paid');
});

it('offers no button in a support session, where every recording and settling is refused', function (): void {
    $staff = payStaff();
    $gone = payOrder('Q2WN6HTA');
    app(CancelCheckout::class)->handle($staff, $gone);
    app(ConfirmPayment::class)->handle($staff, $gone, 110_000, 'FTGONE', now());
    $key = 'item:'.DB::table('billing_attention_items')->value('ulid');
    $ulid = payOrder('K7M2QX9P');
    Livewire::actingAs($staff)->test(Index::class)->assertSeeHtml('openRecord(')->call('setTab', Index::REVIEW)->assertSeeHtml('openSettle(');

    payUnderSupport($staff);
    // told that the session is in the way, not that they lack the right
    Livewire::actingAs($staff)->test(Index::class)->assertSee(['K7M2QX9P', __('admin.payments.support_only_view')])->assertDontSeeHtml('openRecord(')
        ->assertDontSee(__('admin.payments.read_only'))
        ->call('setTab', Index::REVIEW)->assertSee('FTGONE')->assertDontSeeHtml('openSettle(')
        ->call('setTab', Index::INVOICES)->assertSee(__('admin.payments.support_only_view'))->assertDontSee(__('admin.payments.inv_read_only'));
    payTyped($staff, $ulid)->call('record')->assertForbidden();
    Livewire::actingAs($staff)->test(Index::class)->call('openSettle', $key)->call('settle')->assertForbidden();
    expect(payStatus($ulid))->toBe('open')
        ->and(DB::table('billing_attention_items')->value('resolution'))->toBeNull();
});

it('starts a first plan paid through the screen', function (): void {
    $this->travelBack();
    payPlans();
    $staff = payStaff();
    $opened = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
    payTyped($staff, $opened->ulid, (string) $opened->amountVnd, at: payDaysAgo(0))->call('record')->assertSet('recording', false)
        ->assertSee(__('admin.payments.result_full', ['amount' => PaymentReceived::vnd($opened->amountVnd), 'code' => $opened->code]));
    expect(payStatus($opened->ulid))->toBe('paid')
        ->and(DB::table('subscriptions')->value('status'))->toBe('active');
});

it('keeps a renewal among those waiting, overdue, after its late days, and its money renews the plan past due', function (): void {
    $this->travelBack();
    $staff = payStaff();
    $renewal = payRenewal();
    // its time to pay was over 10 days ago, its period 12 days ago
    payPass($renewal['plan'], '12 days');
    $desk = app(PaymentDesk::class);
    $row = $desk->order($staff, $renewal['ulid']);
    expect(DB::table('subscriptions')->value('status'))->toBe('past_due')
        ->and($row['late_until'])->toEqual($row['pay_until'])
        // overdue from its first day on: no last day is named, for it is paid as long as the plan waits
        ->and(Index::due($row, PaymentDesk::WAITING, $row['pay_until']->addDay()))
        ->toMatchArray(['badge' => __('admin.payments.badge_overdue'), 'note' => __('admin.payments.due_over')])
        ->and(array_column($desk->orders($staff, PaymentDesk::WAITING)['rows'], 'ulid'))->toBe([$renewal['ulid']])
        ->and($desk->orders($staff, PaymentDesk::CLOSED)['rows'])->toBe([])
        ->and($desk->counts($staff)['waiting'])->toBe(1)
        ->and(Index::due($row, PaymentDesk::WAITING, CarbonImmutable::now()))
        ->toMatchArray(['color' => 'warning', 'badge' => __('admin.payments.badge_overdue'), 'note' => __('admin.payments.due_over')]);
    Livewire::actingAs($staff)->test(Index::class)->assertSee([$row['code'], __('admin.payments.badge_overdue')])
        ->assertDontSee(__('admin.payments.badge_late'))->assertDontSee(Str::before(__('admin.payments.due_late'), ':date'));

    payTyped($staff, $renewal['ulid'], (string) $renewal['amount'], at: payDaysAgo(0))->call('record')->assertSet('recording', false)
        ->assertSee(__('admin.payments.result_full', ['amount' => PaymentReceived::vnd($renewal['amount']), 'code' => $row['code']]));
    expect(payStatus($renewal['ulid']))->toBe('paid');
    $this->artisan('billing:roll')->assertSuccessful();
    expect(DB::table('subscriptions')->value('status'))->toBe('active');
});

it('lists a renewal as cancelled once its plan ended unpaid', function (): void {
    $this->travelBack();
    $staff = payStaff();
    $renewal = payRenewal();
    payPass($renewal['plan'], '11 days');   // reminded, 3 days before the day it was told
    $desk = app(PaymentDesk::class);
    expect(array_column($desk->orders($staff, PaymentDesk::WAITING)['rows'], 'ulid'))->toBe([$renewal['ulid']]);

    payPass($renewal['plan'], '10 days');   // the 7 days staff have after that day are over
    $closed = $desk->orders($staff, PaymentDesk::CLOSED)['rows'];
    expect(DB::table('subscriptions')->value('status'))->toBe('expired')
        ->and($desk->orders($staff, PaymentDesk::WAITING)['rows'])->toBe([])
        ->and(array_column($closed, 'ulid'))->toBe([$renewal['ulid']])
        ->and(Index::due($closed[0], PaymentDesk::CLOSED, CarbonImmutable::now())['badge'])->toBe(__('admin.payments.badge_cancelled'));
});

it('reads the amount by one pattern in the browser and on the server, and never a part of a đồng as more money', function (): void {
    $ulid = payOrder('K7M2QX9P');
    $page = payTyped(payStaff(), $ulid, '110000.5')
        ->assertSeeHtml('new RegExp('.Js::from(PaymentDesk::AMOUNT).", 'iu')")->assertSeeHtml('n <= '.ConfirmPayment::RECEIVED_MAX)
        ->call('record')->assertHasErrors('amount')->assertSee(__('billing.refusal.amount_invalid'));

    // 100.000 ₫ as a statement prints it is less than the 110.000 ₫ due
    $page->set('amount', '100,000.00')->call('record')->assertHasNoErrors()->assertSet('failure.reason', 'underpaid');
    expect(payStatus($ulid))->toBe('open');

    $page->set('amount', '110,000.00 VND')->call('record')->assertSet('recording', false);
    expect((int) DB::table('billing_checkouts')->where('ulid', $ulid)->value('received_vnd'))->toBe(110_000);
});

it('tells the second of two people that the same transfer was just recorded', function (): void {
    $ulid = payOrder('K7M2QX9P');
    $first = payTyped(payStaff(), $ulid);
    $second = payTyped(payStaff(), $ulid);
    $first->call('record');
    $second->call('record')->assertSet('recording', false)->assertSee([__('admin.payments.result_already_lead'), __('admin.payments.result_already')]);
    expect(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(0);
});

it('names every field that cannot be read at once, and records nothing', function (): void {
    $ulid = payOrder('K7M2QX9P');
    payTyped(payStaff(), $ulid, '0 ₫', 'FT 2635 / ghi chú', '')->call('record')
        ->assertSet('recording', true)
        ->assertHasErrors(['receivedAt', 'amount', 'reference'])
        ->assertSee([__('billing.refusal.amount_invalid'), __('billing.refusal.reference_invalid'), __('catalog.ed.sale_when_invalid')])
        ->assertDispatched('payments-focus', id: 'pay-received');
    expect(payStatus($ulid))->toBe('open');
});

it('puts a time that cannot be under the date field', function (string $at, string $reason): void {
    payTyped(payStaff(), payOrder('K7M2QX9P'), at: $at)->call('record')
        ->assertHasErrors('receivedAt')->assertSee(__('billing.refusal.'.$reason));
})->with([
    'later than now' => ['2026-12-25T08:00', 'received_in_future'],
    'before the order' => ['2026-12-24T08:00', 'received_before_order'],
]);

it('keeps the order waiting and the dialog open when less than the amount due came in', function (): void {
    $ulid = payOrder('K7M2QX9P');
    // staff ask for one transfer of the whole amount: two cannot be added up for one order
    $under = __('admin.payments.result_under', ['amount' => '110.000 ₫']);
    expect($under)->toContain('110.000 ₫');
    payTyped(payStaff(), $ulid, '100000')->call('record')
        ->assertSet('recording', true)->assertSet('amount', '100000')
        ->assertSee([__('admin.payments.result_under_lead'), __('billing.refusal.underpaid'), $under])
        ->assertSeeHtml('aria-describedby="pay-failure pay-amount-h"')->assertDontSeeHtml('aria-describedby="pay-failure pay-reference-h"')
        ->assertDispatched('payments-focus', id: 'pay-failure');
    expect(payStatus($ulid))->toBe('open');
});

it('keeps the dialog as typed when the payment was not applied, and the next press records it', function (): void {
    $staff = payStaff();
    $gone = payOrder('Q2WN6HTA');
    app(CancelCheckout::class)->handle($staff, $gone);
    $ulid = payOrder('K7M2QX9P');
    $page = payTyped($staff, $ulid);
    // the first read is made outside the transaction: the same transfer is recorded on the cancelled order right after it
    $raced = false;
    DB::listen(function ($query) use (&$raced, $gone, $staff): void {
        if (! $raced && str_contains($query->sql, 'left join subscriptions s on s.id = c.subscription_id')) {
            $raced = true;
            $admin = DB::connection('pgsql_admin');
            $admin->table('billing_checkouts')->where('ulid', $gone)->update(['attention' => 'paid_cancelled']);
            $admin->table('billing_attention_items')->insert([
                'ulid' => (string) Str::ulid(), 'checkout_id' => $admin->table('billing_checkouts')->where('ulid', $gone)->value('id'),
                'kind' => 'transfer', 'gateway' => 'self', 'received_vnd' => 110_000, 'bank_ref' => 'FT26358K2Q9X', 'created_by' => $staff->id,
            ]);
        }
    });

    $page->call('record')->assertSet('recording', true)->assertSet('failure.reason', 'not_applied')
        ->assertSet('amount', '110.000 ₫')->assertSet('reference', 'FT26358K2Q9X')
        ->assertSee(__('billing.refusal.not_applied'))->assertDispatched('payments-focus', id: 'pay-failure');
    expect($raced)->toBeTrue()->and(payStatus($ulid))->toBe('open');

    $page->call('record')->assertSet('recording', false);
    expect(payStatus($ulid))->toBe('paid');
});

it('says which order a bank reference already paid', function (): void {
    $staff = payStaff();
    app(ConfirmPayment::class)->handle($staff, payOrder('P9ZD3KEV'), 110_000, 'FT26358K2Q9X', now());
    payTyped($staff, payOrder('K7M2QX9P'))->call('record')
        ->assertSet('recording', true)->assertSee(__('billing.refusal.reference_used', ['code' => 'P9ZD3KEV']))
        ->assertSeeHtml('aria-describedby="pay-failure pay-reference-h"');
});

it('asks why before a reference once dismissed is used again', function (): void {
    $staff = payStaff();
    $gone = payOrder('Q2WN6HTA');
    app(CancelCheckout::class)->handle($staff, $gone);
    app(ConfirmPayment::class)->handle($staff, $gone, 110_000, 'FT26358K2Q9X', now());
    app(ResolveAttentionItem::class)->dismiss($staff, (string) DB::table('billing_attention_items')->value('ulid'), 'Ghi nhầm đơn');

    $ulid = payOrder('K7M2QX9P');
    $page = payTyped($staff, $ulid)->assertDontSee(__('admin.payments.f_why'))->call('record')
        ->assertSet('needsNote', true)->assertSee([__('billing.refusal.reference_dismissed'), __('admin.payments.f_why')]);
    $page->set('note', 'Đúng đơn này')->call('record')->assertSet('recording', false);
    expect(payStatus($ulid))->toBe('paid');
});

it('says what an excess and a late transfer did', function (): void {
    $staff = payStaff();
    payTyped($staff, payOrder('K7M2QX9P'), '170.000')->call('record')
        ->assertSee(__('admin.payments.result_over_no_mail', ['amount' => '170.000 ₫', 'code' => 'K7M2QX9P', 'excess' => '60.000 ₫']))
        ->call('setTab', Index::REVIEW)->assertSee([__('admin.payments.kind_overpaid'), '60.000 ₫']);

    // made 11 days ago, to be paid by 20/12, the money came on 24/12
    payTyped($staff, payOrder('P9ZD3KEV', 11), reference: 'FTLATE')->call('record')
        ->assertSee(__('admin.payments.result_late_no_mail', ['code' => 'P9ZD3KEV', 'due' => '20/12', 'received' => '24/12']));
});

it('takes a late transfer up to the last minute of the last day it names, and sends a later one to «Cần xem lại»', function (string $at, bool $taken): void {
    // made 15 days and an hour ago, to be paid by 16/12 09:00 in Vietnam, still taken all of 23/12
    $ulid = payOrder('K7M2QX9P', 15);
    $page = payTyped(payStaff(), $ulid, at: $at)->call('record')->assertSet('recording', false);
    if ($taken) {
        $page->assertSee(__('admin.payments.result_late_no_mail', ['code' => 'K7M2QX9P', 'due' => '16/12', 'received' => '23/12']));
    } else {
        $page->assertSee([__('admin.payments.result_review_lead'), __('admin.payments.result_review')])
            ->call('setTab', Index::REVIEW)->assertSee([__('admin.payments.kind_transfer_other'), 'FT26358K2Q9X']);
    }
    expect(payStatus($ulid))->toBe($taken ? 'paid' : 'open');
})->with(['the last minute' => ['2026-12-23T23:59', true], 'a minute later' => ['2026-12-24T00:00', false]]);

it('names no wrong reason for a second transfer on a paid order, however late it came', function (): void {
    $staff = payStaff();
    $ulid = payOrder('K7M2QX9P', 15);
    app(ConfirmPayment::class)->handle($staff, $ulid, 110_000, 'FTFIRST', now()->subDays(3));
    payTyped($staff, $ulid)->call('record')->assertSet('recording', false)
        ->assertSee(__('admin.payments.result_review'))->assertDontSee(__('admin.payments.result_review_lead'));
    expect(DB::table('billing_attention_items')->where('kind', 'transfer')->value('bank_ref'))->toBe('FT26358K2Q9X');
});

it('promises no late transfer for a change of a running plan once its time to pay is over', function (): void {
    $this->travelBack();
    $staff = payStaff();
    $change = payChange($staff, 3);
    $desk = app(PaymentDesk::class);
    $row = $desk->order($staff, $change['ulid']);

    // it stays among those waiting: money received in time may be confirmed later
    expect($row['late_until'])->toEqual($row['pay_until'])
        ->and($desk->counts($staff)['waiting'])->toBe(1)->and($desk->orders($staff, PaymentDesk::CLOSED)['rows'])->toBe([]);
    Livewire::actingAs($staff)->test(Index::class)->assertSee($row['code'])
        ->assertSee([__('admin.payments.badge_overdue'), __('admin.payments.due_over')])
        ->assertDontSee(__('admin.payments.badge_late'))->assertDontSee(Str::before(__('admin.payments.due_late'), ':date'));

    // just over, on its last day: overdue at once
    backdateCheckout($change['ulid'], now()->subDays(10), now()->subMinute());
    $over = Index::due($desk->order($staff, $change['ulid']) ?? [], PaymentDesk::WAITING, CarbonImmutable::now());
    expect($over['badge'])->toBe(__('admin.payments.badge_overdue'));

    // money received in its time, confirmed after it
    backdateCheckout($change['ulid'], now()->subDays(10), now()->subDays(3));
    payTyped($staff, $change['ulid'], (string) $change['amount'], at: payDaysAgo(4))->call('record')->assertSet('recording', false)
        ->assertDontSee(__('admin.payments.result_review'));
    expect(payStatus($change['ulid']))->toBe('paid');
});

it('sends money received late for a change of a running plan to «Cần xem lại», saying that the plan does not change', function (): void {
    $this->travelBack();
    $staff = payStaff();
    $change = payChange($staff, 3);
    $until = app(PaymentDesk::class)->order($staff, $change['ulid'])['pay_until']->setTimezone(Index::ZONE);
    // the dialog gives the minute, for the transfer has to be in by then
    payTyped($staff, $change['ulid'], (string) $change['amount'], at: payDaysAgo(1))->assertSee($until->format('H:i d/m/Y'))
        ->call('record')->assertSet('recording', false)
        ->assertSee([__('admin.payments.result_change_late_lead'), __('admin.payments.result_review')])->assertDontSee(__('admin.payments.result_review_lead'))
        ->call('setTab', Index::REVIEW)->assertSee(__('admin.payments.kind_transfer_other'));
    expect(payStatus($change['ulid']))->not->toBe('paid');
});

it('blames no late day for money it cannot apply when that is not why', function (string $which): void {
    $this->travelBack();
    $staff = payStaff();
    if ($which === 'change') {
        // paid in its time, but the plan runs in another period by now
        $order = payChange($staff, 3);
        DB::connection('pgsql_admin')->transaction(function ($admin): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->statement("update subscriptions set current_period_end = current_period_end + interval '1 day'");
        });
        $at = payDaysAgo(4);
    } else {
        // past its time, and the plan now stops at the end of its period
        $order = payRenewal();
        payPass($order['plan'], '12 days');
        DB::connection('pgsql_admin')->transaction(function ($admin): void {
            $admin->statement('set local session_replication_role = replica');
            $admin->statement('update subscriptions set cancel_at_period_end = true');
        });
        $at = payDaysAgo(0);
    }
    payTyped($staff, $order['ulid'], (string) $order['amount'], at: $at)->call('record')->assertSet('recording', false)
        ->assertSee(__('admin.payments.result_review'))
        ->assertDontSee(__('admin.payments.result_change_late_lead'))->assertDontSee(__('admin.payments.result_review_lead'));
    expect(payStatus($order['ulid']))->not->toBe('paid');
})->with(['a change paid in time' => 'change', 'a late renewal' => 'renewal']);

it('lists a change of a running plan as closed after the same 7 days', function (): void {
    $this->travelBack();
    $staff = payStaff();
    $change = payChange($staff, 8);
    $desk = app(PaymentDesk::class);
    expect($desk->counts($staff)['waiting'])->toBe(0)->and($desk->orders($staff, PaymentDesk::WAITING)['rows'])->toBe([])
        ->and(array_column($desk->orders($staff, PaymentDesk::CLOSED)['rows'], 'ulid'))->toBe([$change['ulid']]);
    Livewire::actingAs($staff)->test(Index::class)->call('setTab', PaymentDesk::CLOSED)
        ->assertSee([__('admin.payments.badge_expired'), __('admin.payments.due_over')]);
});

it('keeps for staff the money of an order another transfer paid while the dialog was open', function (): void {
    $staff = payStaff();
    $ulid = payOrder('K7M2QX9P');
    $page = payTyped($staff, $ulid);
    app(ConfirmPayment::class)->handle($staff, $ulid, 110_000, 'FTFIRST', now());

    $page->call('record')->assertSet('recording', false)
        ->assertSee(__('admin.payments.result_review'))->assertDontSee(__('admin.payments.result_review_lead'))
        ->call('setTab', Index::REVIEW)->assertSee([__('admin.payments.kind_transfer_other'), 'FT26358K2Q9X']);
    expect(DB::table('billing_checkouts')->where('ulid', $ulid)->value('gateway_ref'))->toBe('FTFIRST');
});

it('keeps the same transfer for a cancelled order once, however often it is recorded', function (): void {
    $staff = payStaff();
    $gone = payOrder('Q2WN6HTA');
    app(CancelCheckout::class)->handle($staff, $gone);
    $second = payTyped(payStaff(), $gone);
    payTyped($staff, $gone)->call('record')->assertSee(__('admin.payments.result_review_lead'));
    // it may have been recorded long ago: nothing says «just»
    $second->call('record')->assertSet('recording', false)->assertSet('results.0.lead', '')
        ->assertSee(__('admin.payments.result_already_waiting'))->assertDontSee(__('admin.payments.result_already_lead'));
    expect(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(1);
});

it('takes no order, thing to settle or page count from the browser', function (string $property, mixed $value): void {
    $page = Livewire::actingAs(payStaff())->test(Index::class);
    expect(fn () => $page->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([['order', '01JFX0000000000000000000AA'], ['settling', 'order:x'], ['pages', 9], ['needsNote', true], ['unreadable', true]]);

it('says where the list stops, and how to find an older order', function (): void {
    $most = PaymentDesk::PAGE * PaymentDesk::PAGES_MAX;
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($most): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->statement(<<<'SQL'
            insert into billing_checkouts (ulid, code, tenant_id, site_id, purpose, net_vnd, vat_vnd, amount_vnd, pricing_version, status, gateway, created_at, expires_at, opened_xact)
            select '01JFX' || lpad(n::text, 21, '0'), 'CUT' || lpad(n::text, 5, '0'), 1, 1, 'service', 100000, 10000, 110000, 1, 'open', 'self', ?::timestamptz, ?::timestamptz, pg_current_xact_id()
            from generate_series(1, ?) n
            SQL, [now(), now()->addDays(7), $most]);
    });
    $staff = payStaff();
    app()->setLocale('vi');
    $cut = __('admin.payments.list_cut', ['n' => '1.000']);
    Livewire::actingAs($staff)->test(Index::class, ['pages' => PaymentDesk::PAGES_MAX])->assertSee('CUT00001')->assertDontSee($cut);

    payOrder('K7M2QX9P');
    Livewire::actingAs($staff)->test(Index::class, ['pages' => PaymentDesk::PAGES_MAX])->assertDontSee('CUT00001')
        ->assertDontSee(__('admin.payments.scroll_more'))->assertSee([$cut, __('admin.payments.list_cut_search')])
        ->set('search', 'CUT00001')->assertSee('CUT00001')->assertDontSee($cut);
});

it('sends the money of a cancelled order to «Cần xem lại», where it is settled once', function (): void {
    $staff = payStaff();
    $gone = payOrder('Q2WN6HTA');
    app(CancelCheckout::class)->handle($staff, $gone);
    $page = payTyped($staff, $gone)->call('record')
        ->assertSee([__('admin.payments.result_review_lead'), __('admin.payments.result_review')])
        ->call('setTab', Index::REVIEW)->assertSee([__('admin.payments.kind_transfer'), 'FT26358K2Q9X']);
    $key = 'item:'.DB::table('billing_attention_items')->value('ulid');
    $recorded = CarbonImmutable::parse((string) DB::table('billing_attention_items')->value('created_at'));

    $page->call('openSettle', $key)->assertSet('settleOpen', true)
        ->assertSeeHtml('<dt>'.__('admin.payments.col_at').'</dt><dd class="tabular-nums">'.$recorded->setTimezone(Index::ZONE)->format('d/m/Y H:i'))
        ->set('way', 'dismiss')->call('settle')
        ->assertHasErrors('note')->assertSee(__('billing.refusal.note_required'))->assertDispatched('payments-focus', id: 'pay-settle-note');
    $late = Livewire::actingAs($staff)->test(Index::class)->call('openSettle', $key);
    $page->set('way', 'refund')->call('settle')->assertSet('settleOpen', false)->assertSee(__('admin.payments.none_review'));
    expect(DB::table('billing_attention_items')->value('resolution'))->toBe('refunded');

    // someone else had the same dialog open
    $late->set('way', 'dismiss')->set('note', 'Ghi nhầm')->call('settle')
        ->assertSet('settleOpen', false)->assertSee(__('billing.refusal.already_resolved'));
    expect(DB::table('billing_attention_items')->value('resolution'))->toBe('refunded');
});

it('settles an excess given back', function (): void {
    $staff = payStaff();
    $ulid = payOrder('K7M2QX9P');
    app(ConfirmPayment::class)->handle($staff, $ulid, 170_000, 'FTOVER', now());
    Livewire::actingAs($staff)->test(Index::class)->call('openSettle', 'order:'.$ulid)
        ->assertSee(__('admin.payments.todo_overpaid'))->assertDontSee(__('admin.payments.way_dismiss'))
        ->call('settle')->assertSet('settleOpen', false);
    expect(DB::table('billing_checkouts')->where('ulid', $ulid)->value('attention_resolved_at'))->not->toBeNull();
});

it('reads the time to pay by the calendar day in Vietnam', function (int $daysOld, string $badge, string $note): void {
    payOrder('K7M2QX9P', $daysOld);
    Livewire::actingAs(payStaff())->test(Index::class)->assertSee([__('admin.payments.'.$badge), $note]);
})->with([
    'today' => [7, 'badge_today', fn (): string => __('admin.payments.due_today')],
    'past, still taken' => [11, 'badge_late', fn (): string => __('admin.payments.due_late', ['date' => '27/12'])],
    'its last day, past the hour it was due' => [14, 'badge_late', fn (): string => __('admin.payments.due_late', ['date' => '24/12'])],
]);

it('names the last day of late money by Vietnam\'s calendar, with the hour only where a plan is given up during it', function (string $lateUntil, string $said): void {
    $order = ['status' => 'open', 'pay_until' => CarbonImmutable::parse('2026-12-17 02:00', 'Asia/Ho_Chi_Minh'), 'late_until' => CarbonImmutable::parse($lateUntil)->utc()];
    expect(Index::due($order, PaymentDesk::WAITING, CarbonImmutable::parse('2026-12-20 08:00', 'UTC'))['note'])
        ->toBe(__('admin.payments.due_late', ['date' => $said]));
})->with([
    'all of the day' => ['2026-12-24T23:59:59.999999+07:00', '24/12'],
    'to an hour' => ['2026-12-24T09:30:00+07:00', '09:30 24/12'],
]);

it('counts the late days of an order due early in the morning in Vietnam from that day, not from UTC\'s', function (): void {
    expect(PaymentDesk::lateUntil('2026-12-16 19:00:00+00')->equalTo(CarbonImmutable::parse('2026-12-24T23:59:59.999999+07:00')))->toBeTrue()
        ->and(PaymentDesk::lateUntil('2026-12-17 16:59:59+00')->equalTo(CarbonImmutable::parse('2026-12-24T23:59:59.999999+07:00')))->toBeTrue()
        ->and(PaymentDesk::lateUntil('2026-12-17 17:00:00+00')->equalTo(CarbonImmutable::parse('2026-12-25T23:59:59.999999+07:00')))->toBeTrue();
});

it('finds nothing in plain words, and prints what was typed and what a customer is called as text', function (): void {
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['name' => '<script>alert(1)</script>']);
    payOrder('K7M2QX9P');
    Livewire::actingAs(payStaff())->withQueryParams(['tab' => 'nonsense'])->test(Index::class)
        ->assertSet('tab', PaymentDesk::WAITING)
        ->assertDontSee('<script>alert(1)</script>', false)->assertSee('<script>alert(1)</script>')
        ->set('search', '2.650.000')->assertSee(__('admin.payments.none_found', ['q' => '2.650.000']))
        ->set('search', '<b>x</b>')->assertDontSee('<b>x</b>', false);
});

it('does not depend on whether customers may open orders themselves', function (): void {
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->where('key', 'checkout_enabled')->delete();
    $ulid = payOrder('K7M2QX9P');
    payTyped(payStaff(), $ulid)->call('record')->assertSet('recording', false);
    expect(payStatus($ulid))->toBe('paid');
});

it('loads twenty more orders, on as many queries as a short list', function (): void {
    $staff = payStaff();
    payOrder('PAGE2222');
    Livewire::actingAs($staff)->test(Index::class);
    $short = countQueries(fn () => Livewire::actingAs($staff)->test(Index::class));
    foreach (range(1, 21) as $i) {
        payOrder('PAGE3'.str_pad((string) $i, 3, '0', STR_PAD_LEFT));
    }
    expect(countQueries(fn () => Livewire::actingAs($staff)->test(Index::class)))->toBeLessThanOrEqual($short);

    Livewire::actingAs($staff)->test(Index::class)->assertDontSee('PAGE2222')->assertSee(__('admin.payments.scroll_more'))
        ->call('loadMore')->assertSee('PAGE2222')->assertDontSee(__('admin.payments.scroll_more'));
});
