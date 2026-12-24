<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Payments\Index;
use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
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

it('shows the queue on the console to staff who may view payments, by code, never by a database id', function (): void {
    $ulid = payOrder('K7M2QX9P');
    $id = (int) DB::table('billing_checkouts')->where('ulid', $ulid)->value('id');
    $host = (string) config('tenancy.platform_host');

    $html = (string) $this->actingAs(payStaff())->get("http://{$host}/payments")->assertOk()
        ->assertSee(['K7M2QX9P', '110.000 ₫', __('admin.payments.record'), __('admin.payments.due_left', ['n' => 7])])
        ->assertDontSee(__('admin.payments.read_only'))->getContent();
    expect($html)->toContain($ulid)->not->toContain("openRecord('{$id}')");

    $this->flushSession();
    $this->actingAs(payStaff('support'))->get("http://{$host}/payments")->assertOk()
        ->assertSee('K7M2QX9P')->assertSee(__('admin.payments.read_only'))->assertDontSee('openRecord(', false);
});

it('lets nobody without the right read or write through any method', function (): void {
    $ulid = payOrder('K7M2QX9P');
    $reader = payStaff('support');
    foreach ([['openRecord', $ulid], ['record'], ['openSettle', 'order:'.$ulid], ['settle']] as $call) {
        Livewire::actingAs($reader)->test(Index::class)->call(...$call)->assertForbidden();
    }

    // an operator with neither right: the words, no row, and every method refused
    $other = payStaff('support');
    app(PlatformAccess::class)->onPlatform(fn () => Role::findByName('support', PermissionRegistry::GUARD)->revokePermissionTo('platform.billing.view'));
    app(PlatformAccess::class)->forgetMemo();
    Livewire::actingAs($other)->test(Index::class)->assertSee(__('admin.payments.no_right'))->assertDontSee('K7M2QX9P');
    foreach ([['setTab', 'paid'], ['loadMore'], ['retry'], ['openRecord', $ulid], ['record'], ['openSettle', 'x'], ['settle']] as $call) {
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
        ->assertSee(__('admin.payments.result_full', ['amount' => '110.000 ₫', 'code' => 'K7M2QX9P']))
        ->assertDispatched('payments-focus', id: 'pay-result');
    expect(payStatus($ulid))->toBe('paid')
        ->and(CarbonImmutable::parse((string) DB::table('billing_checkouts')->where('ulid', $ulid)->value('paid_at'))->utc()->format('Y-m-d H:i'))->toBe('2026-12-24 02:42');

    $page->call('record')->assertSee(__('admin.payments.result_full', ['amount' => '110.000 ₫', 'code' => 'K7M2QX9P']));
    expect(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(0);
});

it('tells the second of two people that the same transfer was just recorded', function (): void {
    $ulid = payOrder('K7M2QX9P');
    $first = payTyped(payStaff(), $ulid);
    $second = payTyped(payStaff(), $ulid);
    $first->call('record');
    $second->call('record')->assertSet('recording', false)->assertSee(__('admin.payments.result_already_lead'));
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
    payTyped(payStaff(), $ulid, '100000')->call('record')
        ->assertSet('recording', true)->assertSet('amount', '100000')
        ->assertSee([__('admin.payments.result_under_lead'), __('billing.refusal.underpaid'), __('admin.payments.result_under')])
        ->assertDispatched('payments-focus', id: 'pay-failure');
    expect(payStatus($ulid))->toBe('open');
});

it('says which order a bank reference already paid', function (): void {
    $staff = payStaff();
    app(ConfirmPayment::class)->handle($staff, payOrder('P9ZD3KEV'), 110_000, 'FT26358K2Q9X', now());
    payTyped($staff, payOrder('K7M2QX9P'))->call('record')
        ->assertSet('recording', true)->assertSee(__('billing.refusal.reference_used', ['code' => 'P9ZD3KEV']));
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
        ->assertSee(__('admin.payments.result_over', ['amount' => '170.000 ₫', 'code' => 'K7M2QX9P', 'excess' => '60.000 ₫']))
        ->call('setTab', Index::REVIEW)->assertSee([__('admin.payments.kind_overpaid'), '60.000 ₫']);

    // made 11 days ago, to be paid by 20/12, the money came on 24/12
    payTyped($staff, payOrder('P9ZD3KEV', 11), reference: 'FTLATE')->call('record')
        ->assertSee(__('admin.payments.result_late', ['code' => 'P9ZD3KEV', 'due' => '20/12', 'received' => '24/12']));
});

it('sends the money of a cancelled order to «Cần xem lại», where it is settled once', function (): void {
    $staff = payStaff();
    $gone = payOrder('Q2WN6HTA');
    app(CancelCheckout::class)->handle($staff, $gone);
    $page = payTyped($staff, $gone)->call('record')
        ->assertSee([__('admin.payments.result_review_lead'), __('admin.payments.result_review')])
        ->call('setTab', Index::REVIEW)->assertSee([__('admin.payments.kind_transfer'), 'FT26358K2Q9X']);
    $key = 'item:'.DB::table('billing_attention_items')->value('ulid');

    $page->call('openSettle', $key)->assertSet('settleOpen', true)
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
]);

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
