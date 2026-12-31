<?php

declare(strict_types=1);

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Billing\Actions\ResolveAttention;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\PaymentDesk;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The staff read of the orders paid by transfer (PaymentDesk): who may read, which order is in which list,
 * search by code, transfer content or amount, pages that neither skip nor repeat, and what waits for staff.
 */

beforeEach(function (): void {
    config(['tenancy.assert' => 'strict']);
    pdkReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn', 'BSW')->save();
});

afterEach(function (): void {
    pdkReset();
});

function pdkReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate tenant_history restart identity cascade');
    $admin->statement('truncate billing_items, billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function pdkStaff(?string $role = 'billing'): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    if ($role !== null) {
        app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    }
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** An order of services of customer 1 (website 1, 110.000 ₫) made $daysOld days ago, to be paid within 7 days of it. */
function pdkOrder(string $code, int $daysOld = 0, int $net = 100_000): string
{
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'pd.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
    $ulid = (string) Str::ulid();
    DB::transaction(function () use ($item, $ulid, $code, $net): void {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => $code, 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => $net, 'vat_vnd' => intdiv($net, 10), 'amount_vnd' => $net + intdiv($net, 10), 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => now()->addDays(7),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => $net, 'net_vnd' => $net,
            'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });
    if ($daysOld > 0) {
        backdateCheckout($ulid, now()->subDays($daysOld), now()->subDays($daysOld)->addDays(7));
    }

    return $ulid;
}

/** @return list<string> the codes of one list */
function pdkCodes(User $staff, string $list, string $search = ''): array
{
    return array_column(app(PaymentDesk::class)->orders($staff, $list, $search)['rows'], 'code');
}

it('reads for staff who may view billing, and for nobody else', function (): void {
    pdkOrder('K7M2QX9P');
    $desk = app(PaymentDesk::class);
    $nobody = pdkStaff(null);

    expect(pdkCodes(pdkStaff('support'), PaymentDesk::WAITING))->toBe(['K7M2QX9P'])
        ->and(fn () => $desk->orders($nobody, PaymentDesk::WAITING))->toThrow(AuthorizationException::class)
        ->and(fn () => $desk->order($nobody, 'x'))->toThrow(AuthorizationException::class)
        ->and(fn () => $desk->counts($nobody))->toThrow(AuthorizationException::class)
        ->and(fn () => $desk->review($nobody))->toThrow(AuthorizationException::class)
        ->and(fn () => $desk->waitingFor($nobody, 'x'))->toThrow(AuthorizationException::class)
        ->and(fn () => $desk->targets($nobody, 'x'))->toThrow(AuthorizationException::class);
});

it('keeps an order waiting for its 7 late days and the 3 staff have to confirm, then lists it as closed', function (): void {
    $staff = pdkStaff();
    pdkOrder('AAAA2222');
    pdkOrder('BBBB3333', 10);   // 3 days past its time
    pdkOrder('CCCC4444', 18);   // 11 days past it
    app(CancelCheckout::class)->handle($staff, pdkOrder('DDDD5555'));
    $paid = pdkOrder('EEEE6666');
    app(ConfirmPayment::class)->handle($staff, $paid, 110_000, 'FT1', now());

    $row = app(PaymentDesk::class)->order($staff, $paid);
    expect(pdkCodes($staff, PaymentDesk::WAITING))->toBe(['BBBB3333', 'AAAA2222'])
        ->and(pdkCodes($staff, PaymentDesk::CLOSED))->toBe(['DDDD5555', 'CCCC4444'])
        ->and(pdkCodes($staff, PaymentDesk::PAID))->toBe(['EEEE6666'])
        // the paid one waits for its customer's invoice details
        ->and(app(PaymentDesk::class)->counts($staff))->toBe(['waiting' => 2, 'review' => 1])
        ->and($row)->toMatchArray(['received_vnd' => 110_000, 'reference' => 'FT1', 'status' => 'paid', 'content' => 'BSW EEEE6666'])
        ->and($row)->not->toHaveKey('id');
});

it('keeps in front of staff, for 3 days, the order whose money came on the last evening of its late days', function (string $purpose): void {
    // opened before the clock is set: the database dates the order by its own clock and refuses one due before it was made
    $ulid = pdkOrder('GGGG8888');
    $this->travelTo(CarbonImmutable::parse('2026-12-25 01:00', 'UTC'));
    $staff = pdkStaff();
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid, $purpose): void {
        $admin->statement('set local session_replication_role = replica');
        if ($purpose === 'new') {
            $plan = $admin->table('subscriptions')->insertGetId([
                'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => 1, 'kind' => 'plan', 'quantity' => 1,
                'cycle' => 'monthly', 'status' => 'pending', 'created_at' => now()->subDays(15),
            ]);
            $admin->table('billing_checkouts')->where('ulid', $ulid)->update(['purpose' => 'new', 'subscription_id' => $plan, 'cycle' => 'monthly']);
        }
    });
    $lists = function (string $due) use ($staff, $ulid): array {
        backdateCheckout($ulid, CarbonImmutable::parse($due, 'Asia/Ho_Chi_Minh')->subDays(7)->utc(), CarbonImmutable::parse($due, 'Asia/Ho_Chi_Minh')->utc());

        return [pdkCodes($staff, PaymentDesk::WAITING), pdkCodes($staff, PaymentDesk::CLOSED)];
    };

    // 25/12, 08:00 in Vietnam: due on the 17th, late until the end of the 24th, confirmed until the end of the 27th
    expect($lists('2026-12-17 09:00'))->toBe([['GGGG8888'], []])
        ->and($lists('2026-12-15 00:00'))->toBe([['GGGG8888'], []])
        ->and($lists('2026-12-14 23:59'))->toBe([[], ['GGGG8888']]);
})->with(['an order of services' => ['service'], 'a first plan' => ['new']]);

it('takes late money for a first plan no longer than its plan may still wait', function (int $planDays, int $overdue, int $payDay, int $lateDay): void {
    $ulid = (string) Str::ulid();
    $made = CarbonImmutable::now()->startOfSecond()->subDays($planDays);
    $due = $made->addDays($planDays - $overdue);
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($ulid, $made, $due): void {
        $admin->statement('set local session_replication_role = replica');
        $plan = $admin->table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => 1, 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'status' => 'pending', 'created_at' => $made,
        ]);
        $admin->table('billing_checkouts')->insert([
            'ulid' => $ulid, 'code' => 'FFFF7777', 'tenant_id' => 1, 'site_id' => 1, 'subscription_id' => $plan, 'purpose' => 'new', 'cycle' => 'monthly',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'created_at' => $made, 'expires_at' => $due, 'opened_xact' => DB::raw("'1'::xid8"),
        ]);
    });

    $row = app(PaymentDesk::class)->order(pdkStaff(), $ulid);
    expect($row['pay_until'])->toEqual($made->addDays($payDay))
        // to the end of that day in Vietnam, or to the moment the plan's last days begin, kept for staff to confirm
        ->and($row['late_until'])->toEqual($lateDay === ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS ? $made->addDays($lateDay) : $made->addDays($lateDay)->setTimezone('Asia/Ho_Chi_Minh')->endOfDay()->utc())
        ->and($row['late_until']->lessThanOrEqualTo($made->addDays(ExpireBilling::PENDING_MAX_DAYS - ExpireBilling::CONFIRM_DAYS)))->toBeTrue();
})->with([
    'its first order: all 7 days' => [10, 3, 7, 14],
    'ordered again near the end: the days that are left' => [24, 2, 22, 25],
    'due on the plan\'s last day: none' => [26, 1, 25, 25],
    'due after the plan\'s last day: that day' => [20, -10, 25, 25],
]);

it('finds an order by its code, the transfer\'s content or the amount, however it is typed', function (string $typed, array $codes): void {
    pdkOrder('K7M2QX9P');
    pdkOrder('H4TR8WNA', net: 200_000);

    expect(pdkCodes(pdkStaff(), PaymentDesk::WAITING, $typed))->toBe($codes);
})->with([
    ['k7m2', ['K7M2QX9P']], ['BSW K7M2QX9P', ['K7M2QX9P']], ['220.000 ₫', ['H4TR8WNA']], ['110000', ['K7M2QX9P']],
    ['999', []], ['%', []], ["'; --", []], ['', ['H4TR8WNA', 'K7M2QX9P']],
    ['110,000.00 VND', ['K7M2QX9P']], ['1100.00', []], ['1.100.00', []], ['110000.5', []],
]);

it('reads an amount as typed or as a statement prints it, two zeros after the mark being no đồng', function (string $typed, int $vnd): void {
    expect(PaymentDesk::amount($typed))->toBe($vnd);
})->with([
    ['110000', 110_000], ['110.000', 110_000], ['110,000', 110_000], ['110 000', 110_000], ["110\u{A0}000\u{A0}₫", 110_000], ["1\u{202F}110\u{202F}000", 1_110_000],
    ['110,000.00', 110_000], ['110.000,00', 110_000], ['110 000,00', 110_000], ['110 000.00', 110_000], ['110000.00', 110_000], ['110000,00', 110_000], ['100,00', 100],
    ['100,000.00 VND', 100_000], ['1.234.567,00 đ', 1_234_567], ['1,234,567.00', 1_234_567],
    ['110.000 ₫', 110_000], ['110.000đ', 110_000], ['110000 vnd', 110_000], ['110.000 VNĐ', 110_000], [" 110.000\n", 110_000], ['0 ₫', 0],
    ['999.999.999.999.999.999', 999_999_999_999_999_999],
]);

it('reads no amount where the separators do not say which one it is', function (string $typed): void {
    expect(PaymentDesk::amount($typed))->toBeNull();
})->with([
    '110000.5', '110.000,5', '110,000.50', '1.1', '1.10', '100,00.00', '1.000.00', '1,000,00', '1.1000', '1100.000', '1.000,000', '1.000 000', "1 000\u{A0}000",
    '1..000', '.000', '110.', '110.000.', '110,000.0', '110,000.000.00', '110.000,00,00', '-110.000', '+110000', '1e5', '110.000 USD', 'VND 110.000', '₫', '', '١١٠',
    '１１０', '1000000000000000000', '1.000.000.000.000.000.000', '110 000 1',
]);

it('grows by 20 orders without skipping or repeating, with as many queries as a short list', function (): void {
    $staff = pdkStaff();
    $desk = app(PaymentDesk::class);
    pdkOrder('PAGE2222');
    $queries = function (Closure $read): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();

        return count(DB::getQueryLog());
    };
    $desk->orders($staff, PaymentDesk::WAITING);
    $short = $queries(fn () => $desk->orders($staff, PaymentDesk::WAITING));
    foreach (range(1, 21) as $i) {
        pdkOrder('PAGE3'.str_pad((string) $i, 3, '0', STR_PAD_LEFT));
    }

    expect($queries(fn () => $desk->orders($staff, PaymentDesk::WAITING)))->toBe($short);
    $first = $desk->orders($staff, PaymentDesk::WAITING);
    $both = $desk->orders($staff, PaymentDesk::WAITING, pages: 2);
    expect($first['rows'])->toHaveCount(20)->and($first['more'])->toBeTrue()
        ->and(array_slice($both['rows'], 0, 20))->toEqual($first['rows'])
        ->and(array_unique(array_column($both['rows'], 'code')))->toHaveCount(22)->and($both['more'])->toBeFalse()
        ->and($desk->orders($staff, PaymentDesk::WAITING, pages: -1)['rows'])->toHaveCount(20);
});

it('lists what waits for staff until it is settled: an excess, invoice details nobody can read, and money for a cancelled order with the orders it can pay', function (): void {
    $staff = pdkStaff();
    $desk = app(PaymentDesk::class);
    $over = pdkOrder('OVER2222');
    app(ConfirmPayment::class)->handle($staff, $over, 170_000, 'FTOVER', now());
    $gone = pdkOrder('GQNE3333');
    app(CancelCheckout::class)->handle($staff, $gone);
    expect(app(ConfirmPayment::class)->handle($staff, $gone, 110_000, 'FTGONE', now())->result)->toBe(ConfirmedPayment::RECORDED);
    pdkOrder('SAME4444');
    pdkOrder('MORE5555', net: 200_000);

    $rows = $desk->review($staff)['rows'];
    expect(array_map(fn (array $r): array => [$r['kind'], $r['code'], $r['amount_vnd'], $r['reference']], $rows))
        ->toBe([['transfer', 'GQNE3333', 110_000, 'FTGONE'], ['overpaid', 'OVER2222', 60_000, 'FTOVER'], ['buyer_details', 'OVER2222', 110_000, null]])
        ->and($desk->counts($staff)['review'])->toBe(3)
        ->and($desk->waitingFor($staff, $rows[0]['key']))->toEqual($rows[0])
        ->and(array_column($desk->targets($staff, (string) $rows[0]['item']), 'code'))->toBe(['SAME4444']);

    app(ResolveAttentionItem::class)->refund($staff, (string) $rows[0]['item']);
    app(ResolveAttention::class)->handle($staff, $rows[1]['order']);
    expect(array_column($desk->review($staff)['rows'], 'kind'))->toBe(['buyer_details'])
        ->and($desk->waitingFor($staff, $rows[0]['key']))->toBeNull()
        ->and($desk->targets($staff, (string) $rows[0]['item']))->toBe([]);
});

it('lists every waiting thing newest first as the list grows', function (): void {
    $staff = pdkStaff();
    $desk = app(PaymentDesk::class);
    $gone = pdkOrder('GQNE3333');
    app(CancelCheckout::class)->handle($staff, $gone);
    foreach (range(1, 22) as $i) {
        app(ConfirmPayment::class)->handle($staff, $gone, 1_000 + $i, 'FT'.$i, now());
    }

    $first = $desk->review($staff);
    expect(array_column($first['rows'], 'reference'))->toBe(array_map(fn (int $i): string => 'FT'.$i, range(22, 3)))
        ->and($first['more'])->toBeTrue()
        ->and(array_slice(array_column($desk->review($staff, 2)['rows'], 'reference'), 20))->toBe(['FT2', 'FT1'])
        ->and($desk->review($staff, 2)['more'])->toBeFalse();
});
