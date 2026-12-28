<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Payments\Index;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\RequestOriginalAfterAccountFix;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Notifications\PaymentReceived;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Contracts\BillingGateway;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * What waits for staff on «Xác nhận tiền đã về»: money moved to another order of the same customer, an excess given
 * back, a customer's invoice details put right, and a second transfer on a paid order. Each refusal stands where the
 * screen shows it, and nothing is written twice.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    Notification::fake();
    pyrReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 'BSW')->save();
});

afterEach(function (): void {
    pyrReset();
});

function pyrReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin->statement('truncate billing_items, billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function pyrStaff(string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** Another customer with a website of its own: their ids. @return array{int, int} */
function pyrOther(): array
{
    $admin = DB::connection('pgsql_admin');
    $tenant = (int) $admin->table('tenants')->insertGetId(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    return [$tenant, (int) $admin->table('sites')->insertGetId([
        'ulid' => 'SITEC000000000000000000001', 'tenant_id' => $tenant, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ])];
}

/** The days left the page counts for an order made an hour ago: it is due in seven days, one fewer by date in the first hour after midnight. */
function pyrDaysLeft(): int
{
    $now = CarbonImmutable::now(Index::ZONE);

    return (int) $now->startOfDay()->diffInDays($now->subHour()->addDays(7)->startOfDay());
}

/** An order of services of customer 1 (of another when $other), made $daysOld days and an hour ago, to be paid within 7 days of it. */
function pyrOrder(string $code, int $amount = 110_000, bool $other = false, int $daysOld = 0): string
{
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'pyr.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $ulid = (string) Str::ulid();
    $net = intdiv($amount * 10, 11);
    [$customer, $site] = $other ? pyrOther() : [1, 1];
    DB::transaction(function () use ($item, $ulid, $code, $amount, $net, $customer, $site): void {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => $code, 'tenant_id' => $customer, 'site_id' => $site, 'purpose' => 'service',
            'net_vnd' => $net, 'vat_vnd' => $amount - $net, 'amount_vnd' => $amount, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => DB::raw("now() + interval '7 days'"),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => $net, 'net_vnd' => $net,
            'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });
    $made = CarbonImmutable::now()->subDays($daysOld)->subHour();
    backdateCheckout($ulid, $made, $made->addDays(7));

    return $ulid;
}

/** 110.000 ₫ that came for customer 1's cancelled order $code, waiting for staff: the key of that thing. */
function pyrWaiting(User $staff, string $code = 'Q2WN6HTA'): string
{
    $gone = pyrOrder($code);
    app(CancelCheckout::class)->handle($staff, $gone);
    app(ConfirmPayment::class)->handle($staff, $gone, 110_000, 'FT'.$code, now());

    return 'item:'.DB::table('billing_attention_items')->where('bank_ref', 'FT'.$code)->value('ulid');
}

/** Customer 1's paid order $code, with no invoice as the customer gave no invoice details: the key of that thing. */
function pyrNoInvoice(User $staff, string $code = 'M3XF7Q2B'): string
{
    $ulid = pyrOrder($code);
    app(ConfirmPayment::class)->handle($staff, $ulid, 110_000, 'FT'.$code, now());

    return 'item:'.DB::table('billing_attention_items as i')->join('billing_checkouts as c', 'c.id', '=', 'i.checkout_id')
        ->where('c.ulid', $ulid)->where('i.kind', 'buyer_details')->value('i.ulid');
}

function pyrAccount(): void
{
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
}

/** $fault is thrown at every statement that starts with $sql. */
function pyrFaultAt(string $sql, Throwable $fault): void
{
    DB::listen(function ($query) use ($sql, $fault): void {
        if (str_starts_with($query->sql, $sql)) {
            throw $fault;
        }
    });
}

/** A database rule's refusal, the refused row quoted on its second line as PostgreSQL does. */
function pyrRule(): QueryException
{
    $rule = new PDOException('ERROR:  new row violates check constraint "einvoices_rule"'."\n".'DETAIL:  Failing row contains (Nguyễn Văn Bình)');
    $rule->errorInfo = ['23514', 7, ''];

    return new QueryException('pgsql', 'insert', [], $rule);
}

/** «Chuyển sang đơn khác» chosen for the thing $key, received $minutes minutes ago. */
function pyrMove(User $staff, string $key, string $target = '', int $minutes = 5): Testable
{
    $page = Livewire::actingAs($staff)->test(Index::class)->call('openSettle', $key)->assertSet('settleOpen', true)
        ->set('way', 'move')->set('receivedAt', CarbonImmutable::now(Index::ZONE)->subMinutes($minutes)->format('Y-m-d\TH:i'));

    return $target === '' ? $page : $page->set('target', $target);
}

function pyrStatus(string $ulid): string
{
    return (string) DB::table('billing_checkouts')->where('ulid', $ulid)->value('status');
}

/** From here on $staff is signed in on a session in which support staff act as them. */
function pyrUnderSupport(User $staff): void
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

it('moves the money to the other order of the same customer due exactly that, and says of the mail only what is so', function (bool $mailed): void {
    if ($mailed) {
        pyrAccount();
    }
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    $target = pyrOrder('R5KT8MWD');
    pyrOrder('Z3PQ7HNC', 264_000);
    pyrOrder('X4THER22', other: true);

    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', Index::REVIEW)->call('openSettle', $key)
        // the one order that fits is chosen; the time the bank received the money is not kept, so staff type it
        ->assertSet('target', $target)->assertSet('receivedAt', '')
        ->assertSee([__('admin.payments.way_move'), 'R5KT8MWD', __('admin.payments.due_left', ['n' => pyrDaysLeft()]), __('admin.payments.targets_note')])
        ->assertDontSee('Z3PQ7HNC')->assertDontSee('X4THER22')->assertDontSee(__('admin.payments.no_target', ['amount' => '110.000 ₫']))
        ->set('way', 'move')->set('note', 'Khách báo nhầm đơn')->call('settle')
        ->assertSet('settleOpen', true)->assertHasErrors('receivedAt')->assertDispatched('payments-focus', id: 'pay-moved-received');
    expect(pyrStatus($target))->toBe('open');

    $with = ['amount' => '110.000 ₫', 'code' => 'R5KT8MWD'];
    $page->set('receivedAt', CarbonImmutable::now(Index::ZONE)->subMinutes(5)->format('Y-m-d\TH:i'))->call('settle')
        ->assertSet('settleOpen', false)->assertHasNoErrors()->assertDispatched('payments-focus', id: 'pay-result')
        ->assertSee(__('admin.payments.result_full'.($mailed ? '' : '_no_mail'), $with))
        ->assertDontSee(__('admin.payments.result_full'.($mailed ? '_no_mail' : ''), $with));
    expect(pyrStatus($target))->toBe('paid')
        ->and((array) DB::table('billing_attention_items')->where('kind', 'transfer')->sole(['resolution', 'resolution_note']))->toBe(['resolution' => 'moved', 'resolution_note' => 'Khách báo nhầm đơn'])
        ->and(DB::table('billing_checkouts')->where('code', 'Q2WN6HTA')->value('attention_resolved_at'))->not->toBeNull();
    $mailed ? Notification::assertSentOnDemandTimes(PaymentReceived::class, 1) : Notification::assertNothingSent();

    // a repeated press finds nothing open
    $page->call('settle');
    expect(DB::table('audit_logs')->where('action', 'billing.checkout.paid')->count())->toBe(1);
})->with(['with a mail' => [true], 'without' => [false]]);

it('asks which order when several fit', function (): void {
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    $first = pyrOrder('R5KT8MWD');
    $second = pyrOrder('K7M2QX9P');
    $page = pyrMove($staff, $key)->assertSet('target', '')->call('settle')
        ->assertHasErrors('target')->assertSee(__('admin.payments.target_required'))
        ->assertSeeHtml('aria-describedby="pay-target-e"')->assertDispatched('payments-focus', id: 'pay-target');
    $page->set('target', $first)->call('settle')->assertSet('settleOpen', false);
    expect([pyrStatus($first), pyrStatus($second)])->toBe(['paid', 'open']);
});

it('refuses under the orders one the money cannot be moved to, whatever the browser sends', function (Closure $make, string $reason): void {
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    $ulid = $make($staff);
    $before = pyrStatus($ulid);
    pyrMove($staff, $key, $ulid)->call('settle')->assertSet('settleOpen', true)->assertHasErrors('target')
        ->assertSee(__('billing.refusal.'.$reason, ['code' => 'Q2WN6HTA']))->assertDispatched('payments-focus', id: 'pay-target');
    expect(pyrStatus($ulid))->toBe($before)
        ->and(DB::table('billing_attention_items')->where('bank_ref', 'FTQ2WN6HTA')->value('resolution'))->toBeNull()
        ->and(DB::table('billing_checkouts')->where('gateway_ref', 'FTQ2WN6HTA')->exists())->toBeFalse();
})->with([
    'of another customer' => [fn (User $staff): string => pyrOrder('X4THER22', other: true), 'reference_waiting'],
    'of a larger amount' => [fn (User $staff): string => pyrOrder('Z3PQ7HNC', 264_000), 'reference_waiting'],
    'of a smaller amount' => [fn (User $staff): string => pyrOrder('Z3PQ7HNC', 60_000), 'reference_waiting'],
    'paid' => [function (User $staff): string {
        $ulid = pyrOrder('P9ZD3KEV');
        app(ConfirmPayment::class)->handle($staff, $ulid, 110_000, 'FTPAID', now());

        return $ulid;
    }, 'reference_waiting'],
    'cancelled' => [function (User $staff): string {
        $ulid = pyrOrder('P9ZD3KEV');
        app(CancelCheckout::class)->handle($staff, $ulid);

        return $ulid;
    }, 'reference_waiting'],
    'the order it waits on' => [fn (User $staff): string => (string) DB::table('billing_checkouts')->where('code', 'Q2WN6HTA')->value('ulid'), 'move_same_order'],
    'unknown' => [fn (User $staff): string => '01JFX0000000000000000000AA', 'checkout_not_found'],
]);

it('puts a time the money cannot have come under the date field of a move', function (int $minutes, string $reason): void {
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    $target = pyrOrder('R5KT8MWD');
    pyrMove($staff, $key, $target, $minutes)->call('settle')->assertHasErrors('receivedAt')
        ->assertSee(__('billing.refusal.'.$reason))->assertDispatched('payments-focus', id: 'pay-moved-received');
    expect(pyrStatus($target))->toBe('open');
})->with(['still to come' => [-30, 'received_in_future'], 'before both orders' => [90, 'received_before_order']]);

it('greys the move and says why when the customer has no order for that amount', function (): void {
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    pyrOrder('Z3PQ7HNC', 264_000);
    $html = Livewire::actingAs($staff)->test(Index::class)->call('openSettle', $key)
        ->assertSee(__('admin.payments.no_target', ['amount' => '110.000 ₫']))->assertDontSeeHtml('id="pay-target"')->html();
    expect($html)->toMatch('/<input type="radio" name="pay-way" value="move"[^>]*aria-describedby="pay-no-target"[^>]*\sdisabled/')
        ->not->toMatch('/<input type="radio" name="pay-way" value="refund"[^>]*\sdisabled/');
});

it('moves nothing someone else settled while the box was open', function (): void {
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    $target = pyrOrder('R5KT8MWD');
    $late = pyrMove($staff, $key, $target);
    app(ResolveAttentionItem::class)->refund(pyrStaff(), Str::after($key, 'item:'));
    $late->call('settle')->assertSet('settleOpen', false)->assertSee(__('billing.refusal.already_resolved'));
    expect(pyrStatus($target))->toBe('open')
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->value('resolution'))->toBe('refunded');
});

it('says that someone else settled the money when they move it elsewhere at the same moment', function (): void {
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    [$mine, $theirs] = [pyrOrder('R5KT8MWD'), pyrOrder('V6NB3XQK')];
    $page = pyrMove($staff, $key, $mine);
    $other = pyrStaff();
    $moved = false;
    // the first read of the payment is made before its locks: the other person's move is done right after it
    DB::listen(function ($query) use (&$moved, $other, $key, $theirs): void {
        if (! $moved && str_contains($query->sql, 'left join subscriptions s on s.id = c.subscription_id')) {
            $moved = true;
            app(ResolveAttentionItem::class)->move($other, Str::after($key, 'item:'), $theirs, now());
        }
    });
    $page->call('settle')->assertSet('settleOpen', false)->assertSee(__('billing.refusal.already_resolved'))->assertDispatched('payments-focus', id: 'pay-result');
    expect($moved)->toBeTrue()->and([pyrStatus($mine), pyrStatus($theirs)])->toBe(['open', 'paid']);
});

it('reads the orders to choose from only while the box is open', function (): void {
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    pyrOrder('R5KT8MWD');
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'select i.checkout_id, i.received_vnd, c.tenant_id') ? 1 : 0;
    });
    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', Index::REVIEW);
    expect($reads)->toBe(0);
    $page->call('openSettle', $key);
    expect($reads)->toBe(1);
});

it('gives an excess back and nothing else, with the sums of the order', function (): void {
    $staff = pyrStaff();
    $ulid = pyrOrder('K7M2QX9P');
    $received = now()->subMinutes(10);
    app(ConfirmPayment::class)->handle($staff, $ulid, 170_000, 'FTOVER', $received);
    pyrOrder('R5KT8MWD', 60_000);

    Livewire::actingAs($staff)->test(Index::class)->call('setTab', Index::REVIEW)->call('openSettle', 'order:'.$ulid)
        ->assertSeeHtml('<b>170.000 ₫</b> · '.CarbonImmutable::instance($received)->setTimezone(Index::ZONE)->format('d/m/Y H:i'))
        ->assertSeeHtmlInOrder([__('admin.payments.to_pay'), '110.000 ₫', __('admin.payments.over'), '60.000 ₫', 'FTOVER', __('admin.payments.todo_overpaid'), __('admin.payments.over_only')])
        ->assertDontSeeHtml('name="pay-way"')->assertDontSeeHtml('name="pay-target"')
        ->call('settle')->assertSet('settleOpen', false)->assertSee(__('admin.payments.result_refunded', ['amount' => '60.000 ₫']));
    expect(DB::table('billing_checkouts')->where('ulid', $ulid)->value('attention_resolved_at'))->not->toBeNull();
});

it('ends the words of an excess and of a late transfer with the mail only when one went out', function (int $daysOld, string $amount, string $words, bool $mailed): void {
    if ($mailed) {
        pyrAccount();
    }
    app()->setLocale('vi');
    $page = Livewire::actingAs(pyrStaff())->test(Index::class)->call('openRecord', pyrOrder('K7M2QX9P', daysOld: $daysOld))
        ->set('receivedAt', CarbonImmutable::now(Index::ZONE)->format('Y-m-d\TH:i'))->set('amount', $amount)->set('reference', 'FTMAIL')
        ->call('record')->assertSee(__('admin.payments.result_'.$words.'_lead'));
    expect($page->get('results')[0]['text'])->when($mailed, fn ($text) => $text->toEndWith('Khách nhận email xác nhận.'))
        ->when(! $mailed, fn ($text) => $text->not->toContain('email'));
})->with([
    'an excess, mailed' => [0, '170000', 'over', true], 'an excess, not mailed' => [0, '170000', 'over', false],
    'late, mailed' => [11, '110000', 'late', true], 'late, not mailed' => [11, '110000', 'late', false],
]);

it('takes a second transfer on a paid order for staff to settle, and compares it with nothing', function (): void {
    $staff = pyrStaff();
    $ulid = pyrOrder('C8VJ4MRT');
    app(ConfirmPayment::class)->handle($staff, $ulid, 110_000, 'FTFIRST', now());
    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', PaymentDesk::PAID)
        ->assertSeeHtml("openRecord('{$ulid}')")->assertSee(__('admin.payments.tab_paid'))->assertDontSee(__('admin.payments.due_left', ['n' => pyrDaysLeft()]))
        ->call('openRecord', $ulid)->assertSet('recording', true)->assertSeeHtml('paid: true')->assertDontSee(__('admin.payments.result_under', ['amount' => '110.000 ₫']))
        // less than the order: it is not asked to be paid in full again
        ->set('receivedAt', CarbonImmutable::now(Index::ZONE)->format('Y-m-d\TH:i'))->set('amount', '50000')->set('reference', 'FTSECOND')->call('record');
    $page->assertSet('recording', false)->assertSee(__('admin.payments.result_review'))
        ->assertDontSee(__('admin.payments.result_review_lead'))->assertDontSee(__('admin.payments.result_change_late_lead'));
    expect(DB::table('billing_checkouts')->where('ulid', $ulid)->value('gateway_ref'))->toBe('FTFIRST')
        ->and((int) DB::table('billing_attention_items')->where('bank_ref', 'FTSECOND')->value('received_vnd'))->toBe(50_000);

    Livewire::actingAs(pyrStaff('support'))->test(Index::class)->call('setTab', PaymentDesk::PAID)->assertSee('C8VJ4MRT')->assertDontSeeHtml('openRecord(');
});

it('says that the transaction typed paid the order before, not that someone has just recorded it', function (): void {
    $staff = pyrStaff();
    $ulid = pyrOrder('C8VJ4MRT');
    app(ConfirmPayment::class)->handle($staff, $ulid, 110_000, 'FTFIRST', now());
    Livewire::actingAs($staff)->test(Index::class)->call('setTab', PaymentDesk::PAID)->call('openRecord', $ulid)
        ->set('receivedAt', CarbonImmutable::now(Index::ZONE)->format('Y-m-d\TH:i'))->set('amount', '110000')->set('reference', 'FTFIRST')->call('record')
        ->assertSet('recording', false)->assertSee(__('admin.payments.result_paid_by_it'))->assertDontSee(__('admin.payments.result_already_lead'));
    expect(DB::table('billing_attention_items')->where('kind', 'transfer')->exists())->toBeFalse();
});

it('reports a payment the database refuses by the rule alone, and carries no database error on', function (): void {
    $staff = pyrStaff();
    $ulid = pyrOrder('C8VJ4MRT');
    pyrAccount();
    Exceptions::fake();
    pyrFaultAt('insert into "einvoices"', pyrRule());
    try {
        app(ConfirmPayment::class)->handle($staff, $ulid, 110_000, 'FTFIRST', now());
        $refused = null;
    } catch (CheckoutRefused $e) {
        $refused = $e;
    }
    expect($refused?->reason)->toBe(CheckoutRefused::NOT_APPLIED)->and($refused?->getPrevious())->toBeNull()->and(pyrStatus($ulid))->toBe('open');
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => ! str_contains((string) $e, 'Nguyễn') && $e->getPrevious() === null && str_contains($e->getMessage(), 'einvoices_rule'));
});

it('puts a customer\'s invoice details right and requests the invoice waiting for them, keeping none of them', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    $page = Livewire::actingAs($staff)->test(Index::class)->call('setTab', Index::REVIEW);
    // the table's row and the phone's card
    expect(substr_count($page->html(), "openBuyer('{$key}')"))->toBe(2);

    $page->call('openBuyer', $key)->assertSet('buyerOpen', true)->assertSet('unreadable', true)
        ->assertSee([__('billing.invoice.refusal.account_unreadable'), __('admin.payments.buyer_title', ['code' => 'M3XF7Q2B'])])
        ->set('buyer.buyer_kind', 'company')->set('buyer.buyer_name', 'Công ty Cổ phần Hải Long')->set('buyer.tax_code', '010123456')
        ->call('saveBuyer')
        ->assertSet('buyerOpen', true)->assertHasErrors(['buyer.tax_code', 'buyer.invoice_email', 'buyer.address'])
        ->assertSee([__('billing.account.tax_code_shape'), __('billing.account.email_required'), __('billing.account.address_required')])
        ->assertSeeHtml('aria-describedby="pay-buyer-tax-e"')->assertDispatched('payments-focus', id: 'pay-buyer-tax');
    expect(DB::table('billing_accounts')->count())->toBe(0);

    $page->set('buyer.tax_code', '0101234567')->set('buyer.address', 'Số 8 Lê Văn Lương, Hà Nội')->set('buyer.invoice_email', 'ketoan@hailong.test')
        ->call('saveBuyer')->assertSet('buyerOpen', false)->assertSet('buyer', [])
        ->assertSee(__('admin.bl.saved').' '.__('admin.payments.buyer_requested', ['code' => 'M3XF7Q2B']))
        ->assertSee(__('admin.payments.none_review'))->assertDispatched('payments-focus', id: 'pay-result');
    expect((array) DB::table('billing_accounts')->sole(['buyer_kind', 'buyer_name', 'tax_code']))
        ->toBe(['buyer_kind' => 'company', 'buyer_name' => 'Công ty Cổ phần Hải Long', 'tax_code' => '0101234567'])
        ->and(DB::table('einvoices')->count())->toBe(1)
        ->and(DB::table('billing_attention_items')->value('resolution'))->toBe('fixed')
        ->and((string) DB::table('audit_logs')->pluck('meta')->implode(' '))->not->toContain('0101234567')->not->toContain('hailong');

    $page->call('saveBuyer');
    expect(DB::table('einvoices')->count())->toBe(1);
});

it('shows the details stored now, warns only of those that make no invoice, and forgets them once closed', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    $page = Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)
        ->assertSet('buyer.buyer_name', 'Nguyễn Văn An')->assertSet('buyer.invoice_email', 'an@anvinh.test')
        ->assertSet('unreadable', false)->assertDontSee(__('billing.invoice.refusal.account_unreadable'));
    $page->call('closeBuyer')->assertSet('buyer', [])->assertSet('buyerOpen', false)->assertSet('settling', '');

    // a person is asked for no tax code or address: what a company left in the form is not saved
    $page->call('openBuyer', $key)->set('buyer.tax_code', '0101234567')->call('saveBuyer')->assertSet('buyerOpen', false);
    expect(DB::table('billing_accounts')->value('tax_code'))->toBeNull()
        ->and(DB::table('einvoices')->count())->toBe(1);
});

it('keeps the tax code and address stored for a person, and clears a company\'s when it becomes a person', function (string $kind, ?string $tax, ?string $address): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    DB::table('billing_accounts')->update(['buyer_kind' => $kind, 'tax_code' => '0101234567', 'address' => 'Số 8 Lê Văn Lương, Hà Nội']);
    Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->set('buyer.buyer_kind', 'person')->call('saveBuyer')->assertSet('buyerOpen', false);
    expect((array) DB::table('billing_accounts')->sole(['buyer_kind', 'tax_code', 'address']))->toBe(['buyer_kind' => 'person', 'tax_code' => $tax, 'address' => $address]);
})->with(['a person' => ['person', '0101234567', 'Số 8 Lê Văn Lương, Hà Nội'], 'a company' => ['company', null, null]]);

it('gives the form to nobody who only reads payments, nor in a support session', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    $reader = pyrStaff('support');
    Livewire::actingAs($reader)->test(Index::class)->call('setTab', Index::REVIEW)->assertSee('M3XF7Q2B')->assertDontSeeHtml('openBuyer(');
    foreach ([['openBuyer', $key], ['saveBuyer']] as $call) {
        Livewire::actingAs($reader)->test(Index::class)->call(...$call)->assertForbidden();
    }

    $open = Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->set('buyer.buyer_name', 'Tên khác');
    pyrUnderSupport($staff);
    $open->call('saveBuyer')->assertForbidden();
    Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->assertForbidden();
    expect(fn () => app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', ['buyer_kind' => 'person', 'buyer_name' => 'Tên khác', 'invoice_email' => 'an@anvinh.test']))
        ->toThrow(AuthorizationException::class, __('admin.support.locked'));
    expect(DB::table('einvoices')->count())->toBe(0)->and(DB::table('billing_accounts')->value('buyer_name'))->toBe('Nguyễn Văn An')
        ->and(DB::table('audit_logs')->where('action', 'like', 'billing.account.%')->exists())->toBeFalse();
});

it('moves nothing in a support session', function (): void {
    $staff = pyrStaff();
    $key = pyrWaiting($staff);
    $target = pyrOrder('R5KT8MWD');
    $page = pyrMove($staff, $key, $target);
    pyrUnderSupport($staff);
    $page->call('settle')->assertForbidden();
    expect(pyrStatus($target))->toBe('open');
});

it('changes no details once someone else put them right', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    $late = Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->set('buyer.buyer_name', 'Tên khác');
    Livewire::actingAs(pyrStaff())->test(Index::class)->call('openBuyer', $key)->call('saveBuyer')->assertSet('buyerOpen', false);
    $late->call('saveBuyer')->assertSet('buyerOpen', false)->assertSet('buyer', [])->assertSee(__('billing.refusal.already_resolved'));
    expect(DB::table('billing_accounts')->value('buyer_name'))->toBe('Nguyễn Văn An')->and(DB::table('einvoices')->count())->toBe(1);
});

it('says the invoice was requested only when it was: the details saved, the row stays', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    $page = Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->set('buyer.buyer_name', 'Nguyễn Văn Bình');
    // the details turn unreadable again between the two steps
    DB::listen(function ($query): void {
        if (str_starts_with($query->sql, 'UPDATE billing_accounts SET buyer_name')) {
            DB::connection('pgsql')->afterCommit(fn () => DB::connection('pgsql_admin')->table('billing_accounts')->update(['buyer_name' => "\u{0001}"]));
        }
    });
    $page->call('saveBuyer')->assertSet('buyerOpen', false)
        ->assertSee([__('admin.bl.saved'), __('admin.payments.buyer_not_requested', ['code' => 'M3XF7Q2B'])])
        ->assertDontSee(__('admin.payments.buyer_requested', ['code' => 'M3XF7Q2B']));
    expect(DB::table('einvoices')->count())->toBe(0)
        ->and(app(PaymentDesk::class)->waitingFor($staff, $key))->not->toBeNull();
});

it('says who requested the invoice when someone else did between the two steps', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    $other = pyrStaff();
    $order = (string) DB::table('billing_checkouts')->where('code', 'M3XF7Q2B')->value('ulid');
    $page = Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->set('buyer.buyer_name', 'Nguyễn Văn Bình');
    $done = false;
    DB::listen(function ($query) use (&$done, $other, $order): void {
        if (! $done && str_starts_with($query->sql, 'UPDATE billing_accounts SET buyer_name')) {
            $done = true;
            DB::connection('pgsql')->afterCommit(fn () => app(RequestOriginalAfterAccountFix::class)->handle($other, $order));
        }
    });
    $page->call('saveBuyer')->assertSet('buyerOpen', false)
        ->assertSee([__('admin.bl.saved'), __('admin.payments.buyer_requested_before', ['code' => 'M3XF7Q2B'])])
        ->assertDontSee(__('billing.refusal.already_resolved'));
    expect(DB::table('einvoices')->count())->toBe(1);
});

it('says the details are saved when the request fails for a reason of its own, and reports no word of them', function (Closure $fault, string $named): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    Exceptions::fake();
    $page = Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->set('buyer.buyer_name', 'Nguyễn Văn Bình');
    pyrFaultAt('insert into "einvoices"', $fault());
    $page->call('saveBuyer')->assertSet('buyerOpen', false)
        ->assertSee([__('admin.bl.saved'), __('admin.payments.buyer_not_requested', ['code' => 'M3XF7Q2B'])]);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (RuntimeException $e): bool => ! str_contains((string) $e, 'Nguyễn') && $e->getPrevious() === null && str_contains($e->getMessage(), $named));
    expect(DB::table('billing_accounts')->value('buyer_name'))->toBe('Nguyễn Văn Bình')
        ->and(DB::table('einvoices')->count())->toBe(0);
})->with([
    'the connection' => [fn (): Throwable => new PDOException('Failing row contains (Nguyễn Văn Bình)'), 'SQLSTATE none'],
    'a rule of the database' => [fn (): Throwable => pyrRule(), 'einvoices_rule'],
]);

it('carries no database error on when the invoice cannot be written', function (): void {
    $staff = pyrStaff();
    pyrNoInvoice($staff);
    pyrAccount();
    Exceptions::fake();
    pyrFaultAt('insert into "einvoices"', pyrRule());
    try {
        app(RequestOriginalAfterAccountFix::class)->handle($staff, (string) DB::table('billing_checkouts')->where('code', 'M3XF7Q2B')->value('ulid'));
        $refused = null;
    } catch (InvoiceRefused $e) {
        $refused = $e;
    }
    expect($refused?->reason)->toBe(InvoiceRefused::NOT_WRITTEN)->and($refused?->getPrevious())->toBeNull();
});

it('keeps the form as typed when the details cannot be saved, and reports no word of them', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    Exceptions::fake();
    $this->mock(BillingGateway::class, function ($gateway): void {
        $gateway->shouldReceive('key')->andReturn('self');
        $gateway->shouldReceive('ensureCustomer')->andThrow(new RuntimeException('refused: Nguyễn Văn Bình'));
    });
    Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->set('buyer.buyer_name', 'Nguyễn Văn Bình')->call('saveBuyer')
        ->assertSet('buyerOpen', true)->assertSet('buyer.buyer_name', 'Nguyễn Văn Bình')
        ->assertSee(__('admin.payments.buyer_not_saved'))->assertDispatched('payments-focus', id: 'pay-failure');
    Exceptions::assertReported(fn (RuntimeException $e): bool => ! str_contains((string) $e, 'Nguyễn') && $e->getPrevious() === null);
    expect(DB::table('billing_accounts')->value('buyer_name'))->toBe('Nguyễn Văn An');
});

it('keeps the form as typed when the details it is held against cannot be read', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    Exceptions::fake();
    $page = Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key)->set('buyer.buyer_name', 'Nguyễn Văn Bình');
    pyrFaultAt('select "a"."buyer_kind"', pyrRule());
    $page->call('saveBuyer')->assertSet('buyerOpen', true)->assertSet('buyer.buyer_name', 'Nguyễn Văn Bình')
        ->assertSee(__('admin.payments.buyer_not_saved'))->assertDispatched('payments-focus', id: 'pay-failure');
    Exceptions::assertReported(fn (RuntimeException $e): bool => ! str_contains((string) $e, 'Nguyễn') && $e->getPrevious() === null);
    expect(DB::table('billing_accounts')->value('buyer_name'))->toBe('Nguyễn Văn An');
});

it('says so when the customer went to the trash meanwhile', function (): void {
    $staff = pyrStaff();
    $key = pyrNoInvoice($staff);
    pyrAccount();
    $page = Livewire::actingAs($staff)->test(Index::class)->call('openBuyer', $key);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['deleted_at' => now()]);
    $page->call('saveBuyer')->assertSet('buyerOpen', true)->assertSee(__('billing.account.refusal.customer_not_found'));
});
