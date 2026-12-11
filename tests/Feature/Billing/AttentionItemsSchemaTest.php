<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * The staff queue of payments to handle by hand (billing-pricing-spec §2.2 e, §13.2; COUNCIL item 3 on
 * issue #1312): money that came in and was not applied (a second transfer, a transfer for a cancelled
 * checkout, one that cannot pay its checkout), and paid checkouts whose buyer data cannot make an
 * invoice. The database itself records one transfer once (unless dismissed as a mistake), through its
 * checkout's gateway, and never one that already pays a checkout; lets a payment use a recorded transfer
 * only while it is unresolved, for a checkout of its customer and its amount; records missing buyer data
 * only for a paid checkout with no original invoice; keeps what an item records; resolves it once,
 * naming who, at its own time, in a way that matches what became of the money or the invoice, and leaves
 * no transfer without a resolution. app_user writes only the resolution and can never delete. The table has no
 * site_id: platform-wide (D6), and only the Billing module names it
 * (tests/Arch/BillingMoneyTablesChokepointTest.php).
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('users')->where('email', 'like', 'atn-%@example.test')->delete();
});

/** The SQLSTATE $run fails with, or null when it does not fail. */
function atnFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (PDOException $e) {
        $state = $e->errorInfo[0] ?? $e->getCode();

        return is_string($state) && $state !== '' ? $state : 'unknown';
    }

    return null;
}

/** The message $run fails with, or '' when it does not fail. */
function atnMessage(Closure $run): string
{
    try {
        $run();
    } catch (PDOException $e) {
        return $e->getMessage();
    }

    return '';
}

/** A second customer, with no website. */
function atnTenant(): int
{
    return (int) DB::connection('pgsql_admin')->table('tenants')->insertGetId([
        'ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/**
 * A checkout of customer $tenant (website A for the first one, none for another) for a one-off service,
 * 100 000 ₫ + 10 % tax, paid through $gateway, opened as the app and left in $status: paid (by a bank
 * transfer of the amount due, reference $ref or a random one), open, expired (its deadline passed) or
 * cancelled; one that is not paid carries $ref, when given, as a gateway sets it before payment.
 */
function atnCheckout(string $status = 'paid', ?string $ref = null, int $tenant = 1, string $gateway = 'self'): int
{
    $item = (int) DB::table('billing_items')->insertGetId([
        'code' => 'atn.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site',
    ]);
    $past = $status === 'expired';
    $id = DB::transaction(function () use ($item, $past, $tenant, $gateway): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => $tenant, 'site_id' => $tenant === 1 ? 1 : null,
            'purpose' => 'service', 'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open',
            'gateway' => $gateway,
            // created_at is always the opening transaction's start (2124): an expired one gets a deadline 1 ms on
            'expires_at' => $past ? DB::raw("now() + interval '1 millisecond'") : now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
    if ($ref !== null && $status !== 'paid') {
        DB::table('billing_checkouts')->where('id', $id)->update(['gateway_ref' => $ref]);
    }
    for ($i = 0; $past && $i < 100 && ! DB::scalar('select expires_at < clock_timestamp() from billing_checkouts where id = ?', [$id]); $i++) {
        usleep(2_000);
    }
    match ($status) {
        'paid' => DB::update(
            "update billing_checkouts set status = 'paid', gateway_ref = ?, received_vnd = amount_vnd, paid_at = now(), applied_at = now() where id = ?",
            [$ref ?? 'FT'.Str::upper(Str::random(10)), $id],
        ),
        'expired', 'cancelled' => DB::table('billing_checkouts')->where('id', $id)->update(['status' => $status]),
        default => null,
    };

    return $id;
}

/** A random bank reference, normalized. */
function atnRef(): string
{
    return 'FT'.Str::upper(Str::random(12));
}

/** Pays checkout $checkout (open or expired) with $ref and $received ₫, as the app, by the conditional update. */
function atnPay(int $checkout, string $ref, int $received = 110_000): Closure
{
    return fn (): int => DB::update(<<<'SQL'
        update billing_checkouts
        set status = 'paid', gateway_ref = ?, received_vnd = ?, paid_at = now(), applied_at = now(),
            attention = case when ? > amount_vnd then 'overpaid' end
        where id = ? and status in ('open', 'expired') and applied_at is null
        SQL, [$ref, $received, $received, $checkout]);
}

/** @return array<string, mixed> a resolution by $staff */
function atnResolve(string $resolution, int $staff): array
{
    return ['resolution' => $resolution, 'resolved_by' => $staff, 'resolution_note' => $resolution === 'dismissed' ? 'Nhập nhầm' : null];
}

/**
 * Records an item for $checkout, as the app unless $admin: a transfer of 50 000 ₫ unless $with says
 * otherwise. Returns its id.
 *
 * @param  array<string, mixed>  $with
 */
function atnRecord(int $checkout, array $with = [], bool $admin = false): Closure
{
    return fn (): int => (int) DB::connection($admin ? 'pgsql_admin' : null)->table('billing_attention_items')->insertGetId([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $checkout, 'kind' => 'transfer', 'gateway' => 'self', 'received_vnd' => 50_000,
        'bank_ref' => atnRef(), ...$with,
    ]);
}

/** @return array<string, mixed> what missing buyer data records */
function atnDetails(): array
{
    return ['kind' => 'buyer_details', 'gateway' => null, 'received_vnd' => null, 'bank_ref' => null];
}

/** @param array<string, mixed> $values */
function atnUpdate(int $id, array $values, bool $admin = false): Closure
{
    return fn () => DB::connection($admin ? 'pgsql_admin' : null)->table('billing_attention_items')->where('id', $id)->update($values);
}

/** Requests the original invoice of paid checkout $checkout, as the app unless $admin. */
function atnOriginal(int $checkout, bool $admin = false): Closure
{
    return fn (): int => (int) DB::connection($admin ? 'pgsql_admin' : null)->table('einvoices')->insertGetId([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $checkout, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
        'buyer_snapshot' => json_encode([
            'buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn A', 'invoice_email' => 'a@example.test',
        ]),
    ]);
}

function atnUser(string $name): int
{
    return (int) DB::connection('pgsql_admin')->table('users')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => $name, 'email' => 'atn-'.Str::lower(Str::random(8)).'@example.test',
        'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('keeps the amount received in whole VND, and has no website column', function (): void {
    $columns = DB::table('information_schema.columns')->where('table_schema', 'public')->where('table_name', 'billing_attention_items')
        ->orderBy('column_name')->get(['column_name', 'data_type']);

    expect($columns->filter(fn ($c): bool => str_ends_with($c->column_name, '_vnd'))->map(fn ($c): string => "{$c->column_name} {$c->data_type}")->values()->all())
        ->toBe(['received_vnd bigint'])
        ->and($columns->pluck('column_name')->all())->not->toContain('site_id')
        ->and($columns->pluck('column_name')->all())->not->toContain('tenant_id');
});

it('records a transfer with its gateway, amount and normalized reference, and missing buyer data with none', function (): void {
    $cancelled = atnCheckout('cancelled');
    $paid = atnCheckout();

    expect(atnFailure(atnRecord($cancelled)))->toBeNull()
        ->and(atnFailure(atnRecord($cancelled, ['bank_ref' => null])))->toBe('23514')
        ->and(atnFailure(atnRecord($cancelled, ['received_vnd' => null])))->toBe('23514')
        ->and(atnFailure(atnRecord($cancelled, ['gateway' => null])))->toBe('23514')
        ->and(atnFailure(atnRecord($cancelled, ['received_vnd' => 0])))->toBe('23514')
        ->and(atnFailure(atnRecord($cancelled, ['gateway' => 'bank'])))->toBe('23514')
        ->and(atnFailure(atnRecord($cancelled, ['kind' => 'refund'])))->toBe('23514')
        ->and(atnFailure(atnRecord($cancelled, ['bank_ref' => 'ft12345678'])))->toBe('23514')                      // lower case
        ->and(atnFailure(atnRecord($cancelled, ['bank_ref' => "FT1234\u{00A0}5678"])))->toBe('23514')              // a no-break space
        ->and(atnFailure(atnRecord($cancelled, ['bank_ref' => 'FT1234 5678'])))->toBe('23514')
        ->and(atnFailure(atnRecord($cancelled, ['bank_ref' => 'ＦＴ12345678'])))->toBe('23514')                     // full-width letters
        ->and(atnFailure(atnRecord($cancelled, ['note' => " \n "])))->toBe('23514')
        ->and(atnFailure(atnRecord($cancelled, ['note' => 'Khách chuyển nhầm lần hai'])))->toBeNull()
        ->and(atnFailure(atnRecord($paid, [...atnDetails(), 'bank_ref' => atnRef()])))->toBe('23514')
        ->and(atnFailure(atnRecord($paid, [...atnDetails(), 'received_vnd' => 1])))->toBe('23514')
        ->and(atnFailure(atnRecord($paid, [...atnDetails(), 'gateway' => 'self'])))->toBe('23514')
        ->and(atnFailure(atnRecord($paid, atnDetails())))->toBeNull();
});

it('records a transfer for a checkout in any state, never one whose reference already pays a checkout', function (): void {
    $ref = atnRef();
    $paid = atnCheckout('paid', $ref);
    $other = atnCheckout('paid', $otherRef = atnRef());

    expect(atnFailure(atnRecord(atnCheckout('open'))))->toBeNull()                       // less than the amount due
        ->and(atnFailure(atnRecord(atnCheckout('expired'))))->toBeNull()                  // the same, after the deadline
        ->and(atnFailure(atnRecord(atnCheckout('cancelled'))))->toBeNull()
        ->and(atnFailure(atnRecord($paid)))->toBeNull()                                   // a second transfer
        ->and(atnMessage(atnRecord($paid, ['bank_ref' => $ref])))->toContain('already pays a checkout')       // the payment itself, again
        ->and(atnMessage(atnRecord($paid, ['bank_ref' => $otherRef])))->toContain('already pays a checkout')  // another checkout's money
        ->and(atnMessage(atnRecord($other, ['bank_ref' => $ref])))->toContain('already pays a checkout')
        ->and(DB::table('billing_attention_items')->count())->toBe(4);
});

it('records a transfer only through its checkout\'s gateway', function (): void {
    $paid = atnCheckout('paid', $ref = atnRef());
    $whmcs = atnCheckout('cancelled', gateway: 'whmcs');

    expect(atnMessage(atnRecord($paid, ['bank_ref' => $ref, 'gateway' => 'whmcs'])))                         // the payment again, under the other gateway
        ->toContain("transfer {$ref} came through whmcs, checkout {$paid} takes payment through self")
        ->and(atnFailure(atnRecord($whmcs)))->toBe('23514')
        ->and(atnFailure(atnRecord($whmcs, ['gateway' => 'whmcs'])))->toBeNull();
});

it('records one transfer once, whatever became of it, unless it was dismissed as recorded by mistake', function (): void {
    $staff = atnUser('Kế toán');
    $ref = atnRef();
    $first = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $ref])();

    expect(atnFailure(atnRecord(atnCheckout(), ['bank_ref' => $ref])))->toBe('23505');

    atnUpdate($first, ['resolution' => 'refunded', 'resolved_by' => $staff])();

    expect(atnFailure(atnRecord(atnCheckout('cancelled'), ['bank_ref' => $ref])))->toBe('23505')
        ->and(atnMessage(atnRecord(atnCheckout('cancelled'), ['bank_ref' => $ref])))->toContain('billing_attention_items_transfer_unique');

    // recorded on the wrong checkout and dismissed: the transfer is then recorded on the right one, once
    $wrong = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $other = atnRef(), 'received_vnd' => 5_000])();
    atnUpdate($wrong, atnResolve('dismissed', $staff))();

    expect(atnFailure(atnRecord(atnCheckout('cancelled'), ['bank_ref' => $other])))->toBeNull()
        ->and(atnFailure(atnRecord(atnCheckout('cancelled'), ['bank_ref' => $other])))->toBe('23505')
        ->and(DB::table('billing_attention_items')->where('bank_ref', $other)->count())->toBe(2);
});

it('records missing buyer data only for a paid checkout with no original invoice, one open item per checkout', function (): void {
    $paid = atnCheckout();
    $invoiced = atnCheckout();
    atnOriginal($invoiced)();

    expect(atnMessage(atnRecord(atnCheckout('open'), atnDetails())))->toContain('is not paid')
        ->and(atnMessage(atnRecord(atnCheckout('expired'), atnDetails())))->toContain('is not paid')
        ->and(atnMessage(atnRecord(atnCheckout('cancelled'), atnDetails())))->toContain('is not paid')
        ->and(atnMessage(atnRecord($invoiced, atnDetails())))->toContain('has its original invoice requested already')
        ->and(atnFailure(atnRecord($paid, atnDetails())))->toBeNull()
        ->and(atnFailure(atnRecord($paid, atnDetails())))->toBe('23505');                                  // one open item per checkout
});

it('is born unresolved, at the start of its transaction whatever the writer sends', function (): void {
    $staff = atnUser('Kế toán');
    $checkout = atnCheckout('cancelled');

    expect(atnMessage(atnRecord($checkout, ['resolution' => 'refunded', 'resolved_at' => now()])))->toContain('born unresolved')
        ->and(atnMessage(atnRecord($checkout, ['resolved_by' => $staff])))->toContain('born unresolved')
        ->and(atnMessage(atnRecord($checkout, ['resolution_note' => 'Đã hoàn'])))->toContain('born unresolved');

    $stamped = DB::transaction(function () use ($checkout): bool {
        $id = atnRecord($checkout, ['created_at' => '2001-01-01 00:00:00+00'])();

        return (bool) DB::scalar('select created_at = now() from billing_attention_items where id = ?', [$id]);
    });

    expect($stamped)->toBeTrue();
});

it('keeps what an item records, and lets only its resolution be written', function (): void {
    $id = atnRecord(atnCheckout('cancelled'), ['note' => 'Chuyển nhầm'])();
    $other = atnCheckout('cancelled');
    $user = atnUser('Kế toán');

    foreach ([
        'checkout_id' => $other, 'kind' => 'buyer_details', 'gateway' => 'whmcs', 'received_vnd' => 1, 'bank_ref' => atnRef(),
        'note' => 'Khác', 'created_at' => now()->subDay(), 'ulid' => (string) Str::ulid(), 'id' => 999,
    ] as $column => $value) {
        expect(atnFailure(atnUpdate($id, [$column => $value])))->toBe('42501', "app_user changes {$column}")             // not granted
            ->and(atnMessage(atnUpdate($id, [$column => $value], admin: true)))->toContain('keeps what it records');
    }

    expect(atnMessage(atnUpdate($id, ['created_by' => $user], admin: true)))->toContain('keeps who recorded it')        // nobody claims it later
        ->and(atnFailure(atnUpdate($id, ['updated_at' => now()])))->toBeNull();
});

it('resolves an item once, all at once, naming who, at the database\'s time', function (): void {
    $staff = atnUser('Kế toán A');
    $other = atnUser('Kế toán B');
    $id = atnRecord(atnCheckout('cancelled'))();

    expect(atnMessage(atnUpdate($id, ['resolution' => 'refunded'])))->toContain('names who made it')
        ->and(atnMessage(atnUpdate($id, ['resolved_by' => $staff])))->toContain('all at once')
        ->and(atnMessage(atnUpdate($id, ['resolved_at' => now()])))->toContain('all at once')
        ->and(atnMessage(atnUpdate($id, ['resolution_note' => 'Đã hoàn'])))->toContain('all at once')
        ->and(atnFailure(atnUpdate($id, ['resolution' => 'paid'])))->toBe('23514')
        ->and(atnFailure(atnUpdate($id, [
            'resolution' => 'refunded', 'resolved_by' => $staff, 'resolution_note' => 'Hoàn qua Vietcombank', 'resolved_at' => '2001-01-01 00:00:00+00',
            'updated_at' => now(),
        ])))->toBeNull()
        ->and((bool) DB::scalar('select resolved_at >= created_at and resolved_at > now() - interval \'1 minute\' from billing_attention_items where id = ?', [$id]))
        ->toBeTrue();                                                                                         // the guard's time, not the writer's

    foreach ([
        'resolution' => 'dismissed', 'resolution_note' => 'Khác', 'resolved_at' => now(), 'updated_at' => now()->addMinute(),
    ] as $column => $value) {
        expect(atnMessage(atnUpdate($id, [$column => $value])))->toContain('resolved for good');
    }

    expect(atnMessage(atnUpdate($id, ['resolution' => null, 'resolved_at' => null, 'resolved_by' => null, 'resolution_note' => null])))
        ->toContain('resolved for good')
        ->and(atnMessage(atnUpdate($id, ['resolved_by' => $other])))->toContain('keeps who resolved it')
        ->and(atnMessage(atnUpdate($id, ['resolved_by' => null])))->toContain('keeps who resolved it');
});

it('resolves a transfer as refunded, moved or dismissed with a note, and missing buyer data as fixed', function (): void {
    $staff = atnUser('Kế toán');
    $transfer = fn (): int => atnRecord(atnCheckout('cancelled'))();
    $paid = atnCheckout();
    $details = atnRecord($paid, atnDetails())();
    atnOriginal($paid)();

    expect(atnFailure(atnUpdate($transfer(), ['resolution' => 'fixed', 'resolved_by' => $staff])))->toBe('23514')
        ->and(atnFailure(atnUpdate($details, ['resolution' => 'refunded', 'resolved_by' => $staff])))->toBe('23514')
        ->and(atnFailure(atnUpdate($details, ['resolution' => 'dismissed', 'resolved_by' => $staff, 'resolution_note' => 'Bỏ qua'])))->toBe('23514')
        ->and(atnFailure(atnUpdate($transfer(), ['resolution' => 'dismissed', 'resolved_by' => $staff])))->toBe('23514')              // says why
        ->and(atnFailure(atnUpdate($transfer(), ['resolution' => 'dismissed', 'resolved_by' => $staff, 'resolution_note' => "\t "])))->toBe('23514')
        ->and(atnFailure(atnUpdate($transfer(), ['resolution' => 'refunded', 'resolved_by' => $staff, 'resolution_note' => ' '])))->toBe('23514')
        ->and(atnFailure(atnUpdate($transfer(), ['resolution' => 'dismissed', 'resolved_by' => $staff, 'resolution_note' => 'Nhập nhầm, trùng mục trước'])))->toBeNull()
        ->and(atnFailure(atnUpdate($transfer(), ['resolution' => 'refunded', 'resolved_by' => $staff])))->toBeNull()
        ->and(atnFailure(atnUpdate($details, ['resolution' => 'fixed', 'resolved_by' => $staff])))->toBeNull();
});

it('moves a transfer only once its reference pays a checkout of the same customer for its amount, and then never refunds or dismisses it', function (): void {
    $staff = atnUser('Kế toán');
    $item = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $ref = atnRef(), 'received_vnd' => 110_000])();
    $twin = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $twinRef = atnRef(), 'received_vnd' => 110_000])();

    expect(atnMessage(atnUpdate($item, atnResolve('moved', $staff))))->toContain('has not been moved');      // it pays nothing yet

    $target = atnCheckout('paid', $ref);                                                                       // paid with this transfer, its amount
    atnCheckout('paid', $twinRef);

    expect(atnMessage(atnUpdate($item, ['resolution' => 'refunded', 'resolved_by' => $staff])))->toContain('it was moved, not refunded')
        ->and(atnMessage(atnUpdate($twin, atnResolve('dismissed', $staff))))->toContain('it was moved, not dismissed')
        ->and(atnFailure(atnUpdate($item, ['resolution' => 'moved', 'resolved_by' => $staff, 'resolution_note' => 'Sang đơn mới'])))->toBeNull()
        ->and((int) DB::table('billing_checkouts')->where('gateway', 'self')->where('gateway_ref', $ref)->value('id'))->toBe($target);
});

it('lets a payment use a recorded transfer only while unresolved, for a checkout of its customer and its amount', function (): void {
    $staff = atnUser('Kế toán');
    $source = atnCheckout('cancelled');
    $item = atnRecord($source, ['bank_ref' => $ref = atnRef(), 'received_vnd' => 110_000])();
    $stranger = atnTenant();
    $target = atnCheckout('open');

    expect(atnMessage(atnPay(atnCheckout('open', tenant: $stranger), $ref)))                                   // another customer
        ->toContain("transfer {$ref} waits as money of checkout {$source}")
        ->and(atnMessage(atnPay($target, $ref, 120_000)))->toContain('waits as money of checkout')             // another amount
        ->and(atnMessage(atnPay(atnCheckout('expired'), $ref, 115_000)))->toContain('waits as money of checkout');

    DB::transaction(function () use ($target, $ref, $item, $staff): void {                                    // the move: pay, then resolve
        atnPay($target, $ref)();
        atnUpdate($item, atnResolve('moved', $staff))();
    });

    expect(DB::table('billing_attention_items')->where('id', $item)->value('resolution'))->toBe('moved')
        ->and(DB::table('billing_checkouts')->where('id', $target)->value('status'))->toBe('paid');

    // a reference carried by another customer's checkout before payment: paying it with that reference is refused
    $carried = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $other = atnRef(), 'received_vnd' => 110_000])();
    expect(atnMessage(atnPay(atnCheckout('open', $other, $stranger), $other)))->toContain('waits as money of checkout')
        ->and(atnFailure(atnUpdate($carried, atnResolve('refunded', $staff))))->toBeNull();
});

it('never lets a refunded transfer pay a checkout, and frees the reference of a dismissed one', function (): void {
    $staff = atnUser('Kế toán');
    $refunded = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $ref = atnRef(), 'received_vnd' => 110_000])();
    atnUpdate($refunded, atnResolve('refunded', $staff))();
    $dismissed = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $mistake = atnRef(), 'received_vnd' => 110_000])();
    atnUpdate($dismissed, atnResolve('dismissed', $staff))();
    $open = atnCheckout('open');

    expect(atnMessage(atnPay($open, $ref)))->toContain("transfer {$ref} was refunded, it pays no checkout")    // never counted twice
        ->and(atnFailure(atnPay(atnCheckout('open', tenant: atnTenant()), $mistake)))->toBeNull();              // recorded by mistake: free
});

it('refuses up front each state that would leave a transfer with no resolution', function (): void {
    $staff = atnUser('Kế toán');
    $stranger = atnTenant();

    // one customer's money paying another customer's checkout: refused, so the item is still refunded
    $item = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $ref = atnRef(), 'received_vnd' => 110_000])();
    expect(atnFailure(atnPay(atnCheckout('open', tenant: $stranger), $ref)))->toBe('23514')
        ->and(atnFailure(atnUpdate($item, atnResolve('refunded', $staff))))->toBeNull();

    // the same with a payment of another amount: refused, so the item is still dismissed
    $item = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $ref = atnRef(), 'received_vnd' => 50_000])();
    expect(atnFailure(atnPay(atnCheckout('open'), $ref, 110_000)))->toBe('23514')
        ->and(atnFailure(atnUpdate($item, atnResolve('dismissed', $staff))))->toBeNull();

    // a reference a cancelled checkout carries but was never paid by: recorded, then refunded
    atnCheckout('cancelled', $held = atnRef());
    $item = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $held])();
    expect(atnFailure(atnUpdate($item, atnResolve('refunded', $staff))))->toBeNull()
        ->and(DB::table('billing_attention_items')->whereNull('resolved_at')->count())->toBe(0);
});

it('leaves no transfer without a resolution, whatever the state of its checkout', function (string $status): void {
    $staff = atnUser('Kế toán');
    $checkout = atnCheckout($status);
    $refunded = atnRecord($checkout)();
    $dismissed = atnRecord($checkout)();
    $moved = atnRecord($checkout, ['bank_ref' => $ref = atnRef(), 'received_vnd' => 110_000])();

    expect(atnFailure(atnUpdate($refunded, atnResolve('refunded', $staff))))->toBeNull()
        ->and(atnFailure(atnUpdate($dismissed, atnResolve('dismissed', $staff))))->toBeNull()
        ->and(atnFailure(atnPay(atnCheckout('open'), $ref)))->toBeNull()
        ->and(atnFailure(atnUpdate($moved, atnResolve('moved', $staff))))->toBeNull();
})->with(['open', 'expired', 'paid', 'cancelled']);

it('counts a reference as paying a checkout only once that checkout is paid', function (string $status): void {
    $staff = atnUser('Kế toán');
    $carrier = atnCheckout($status, $ref = atnRef());
    $record = atnRecord(atnCheckout('cancelled'), ['bank_ref' => $ref, 'received_vnd' => 110_000]);

    if ($status === 'paid') {
        expect(atnMessage($record))->toContain('already pays a checkout');                                    // that checkout's own money

        return;
    }

    $item = $record();
    expect(atnMessage(atnUpdate($item, atnResolve('moved', $staff))))->toContain('has not been moved');      // carried, paying nothing

    if ($status === 'cancelled') {                                                                            // never paid now: refunded
        expect(atnFailure(atnUpdate($item, atnResolve('refunded', $staff))))->toBeNull();

        return;
    }

    expect(atnFailure(atnPay($carrier, $ref)))->toBeNull()                                                   // paid now, with the reference it carried
        ->and(atnMessage(atnUpdate($item, atnResolve('refunded', $staff))))->toContain('it was moved, not refunded')
        ->and(atnFailure(atnUpdate($item, atnResolve('moved', $staff))))->toBeNull();
})->with(['open', 'expired', 'paid', 'cancelled']);

it('records money for a cancelled checkout as its attention and a transfer item, resolved together', function (): void {
    $staff = atnUser('Kế toán');
    $cancelled = atnCheckout('cancelled');
    $item = DB::transaction(function () use ($cancelled): int {
        DB::table('billing_checkouts')->where('id', $cancelled)->update(['attention' => 'paid_cancelled']);

        return atnRecord($cancelled, ['received_vnd' => 110_000])();
    });
    DB::transaction(function () use ($cancelled, $item, $staff): void {
        atnUpdate($item, atnResolve('refunded', $staff))();
        DB::table('billing_checkouts')->where('id', $cancelled)->update(['attention_resolved_at' => now(), 'attention_resolved_by' => $staff]);
    });

    $checkout = DB::table('billing_checkouts')->where('id', $cancelled)->first(['status', 'attention', 'attention_resolved_by']);
    expect(DB::table('billing_attention_items')->where('id', $item)->value('resolution'))->toBe('refunded')
        ->and([$checkout?->status, $checkout?->attention, (int) $checkout?->attention_resolved_by])->toBe(['cancelled', 'paid_cancelled', $staff]);
});

it('fixes missing buyer data only once the original invoice is requested, in the same transaction or after', function (): void {
    $staff = atnUser('Kế toán');
    $paid = atnCheckout();
    $item = atnRecord($paid, atnDetails())();

    expect(atnMessage(atnUpdate($item, ['resolution' => 'fixed', 'resolved_by' => $staff])))->toContain('no original invoice yet');

    DB::transaction(function () use ($paid, $item, $staff): void {
        atnOriginal($paid)();
        atnUpdate($item, ['resolution' => 'fixed', 'resolved_by' => $staff])();
    });

    expect(DB::table('billing_attention_items')->where('id', $item)->value('resolution'))->toBe('fixed')
        ->and(atnMessage(atnRecord($paid, atnDetails())))->toContain('has its original invoice requested already');
});

it('keeps who recorded and who resolved an item, unless that account is gone', function (): void {
    $staff = atnUser('Kế toán A');
    $other = atnUser('Kế toán B');
    $id = atnRecord(atnCheckout('cancelled'), ['created_by' => $staff])();
    $open = atnRecord(atnCheckout('cancelled'), ['created_by' => $staff])();
    atnUpdate($id, ['resolution' => 'refunded', 'resolved_by' => $staff])();

    expect(atnMessage(atnUpdate($id, ['created_by' => $other], admin: true)))->toContain('keeps who recorded it')
        ->and(atnMessage(atnUpdate($open, ['created_by' => null], admin: true)))->toContain('keeps who recorded it')
        ->and(atnMessage(atnUpdate($id, ['created_by' => null], admin: true)))->toContain('keeps who recorded it');

    DB::connection('pgsql_admin')->table('users')->where('id', $staff)->delete();                             // the foreign keys' SET NULL
    expect((array) DB::table('billing_attention_items')->where('id', $id)->first(['created_by', 'resolved_by', 'resolution']))
        ->toBe(['created_by' => null, 'resolved_by' => null, 'resolution' => 'refunded'])
        ->and(DB::table('billing_attention_items')->where('id', $open)->value('created_by'))->toBeNull();
});

it('records missing buyer data and requests the original invoice one after the other', function (): void {
    $admin = DB::connection('pgsql_admin');

    // an original being requested: missing buyer data for the same checkout waits for it (then sees it)
    $paid = atnCheckout();
    DB::beginTransaction();
    try {
        atnOriginal($paid)();
        $waited = atnFailure(fn () => $admin->transaction(function () use ($admin, $paid): void {
            $admin->statement("SET LOCAL lock_timeout = '300ms'");
            atnRecord($paid, atnDetails(), admin: true)();
        }));
    } finally {
        DB::rollBack();
    }

    expect($waited)->toBe('55P03')
        ->and(atnFailure(atnRecord($paid, atnDetails())))->toBeNull();

    // missing buyer data being recorded: the original of the same checkout waits for it
    $other = atnCheckout();
    DB::beginTransaction();
    try {
        atnRecord($other, atnDetails())();
        $waitedAgain = atnFailure(fn () => $admin->transaction(function () use ($admin, $other): void {
            $admin->statement("SET LOCAL lock_timeout = '300ms'");
            atnOriginal($other, admin: true)();
        }));
    } finally {
        DB::rollBack();
    }

    expect($waitedAgain)->toBe('55P03')
        ->and(atnFailure(atnOriginal($other)))->toBeNull();
});

it('lists the items to handle, oldest first, in index order', function (): void {
    $staff = atnUser('Kế toán');
    $done = atnRecord(atnCheckout('cancelled'))();
    atnUpdate($done, ['resolution' => 'refunded', 'resolved_by' => $staff])();
    $older = atnRecord(atnCheckout('cancelled'))();
    $newer = atnRecord(atnCheckout(), atnDetails())();
    $admin = DB::connection('pgsql_admin');
    $queue = 'select id from billing_attention_items where resolved_at is null order by created_at, id';
    $plan = DB::transaction(function () use ($queue): string {
        DB::statement('SET LOCAL enable_seqscan = off');
        DB::statement('SET LOCAL enable_bitmapscan = off');

        return collect(DB::select("explain (costs off) {$queue}"))->pluck('QUERY PLAN')->implode("\n");
    });

    expect(collect(DB::select($queue))->pluck('id')->all())->toBe([$older, $newer])
        ->and($plan)->toContain('billing_attention_items_queue_index')
        ->and($plan)->not->toContain('Sort')                                                              // read in index order
        ->and($admin->table('pg_indexes')->where('tablename', 'billing_attention_items')->orderBy('indexname')->pluck('indexdef', 'indexname')->all())->toBe([
            'billing_attention_items_checkout_index' => 'CREATE INDEX billing_attention_items_checkout_index ON public.billing_attention_items USING btree (checkout_id, id)',
            'billing_attention_items_one_open_buyer_details' => "CREATE UNIQUE INDEX billing_attention_items_one_open_buyer_details ON public.billing_attention_items USING btree (checkout_id) WHERE (((kind)::text = 'buyer_details'::text) AND (resolved_at IS NULL))",
            'billing_attention_items_pkey' => 'CREATE UNIQUE INDEX billing_attention_items_pkey ON public.billing_attention_items USING btree (id)',
            'billing_attention_items_queue_index' => 'CREATE INDEX billing_attention_items_queue_index ON public.billing_attention_items USING btree (created_at, id) WHERE (resolved_at IS NULL)',
            'billing_attention_items_transfer_unique' => "CREATE UNIQUE INDEX billing_attention_items_transfer_unique ON public.billing_attention_items USING btree (gateway, bank_ref) WHERE (((kind)::text = 'transfer'::text) AND ((resolution)::text IS DISTINCT FROM 'dismissed'::text))",
            'billing_attention_items_ulid_unique' => 'CREATE UNIQUE INDEX billing_attention_items_ulid_unique ON public.billing_attention_items USING btree (ulid)',
        ]);
});

it('keeps a checkout while it has an item, and an item when its staff account goes', function (): void {
    $checkout = atnCheckout('cancelled');
    atnRecord($checkout)();
    $admin = DB::connection('pgsql_admin');

    $actions = collect($admin->select(<<<'SQL'
        select a.attname || ' -> ' || p.relname as fk, con.confdeltype as action
        from pg_constraint con
        join pg_class c on c.oid = con.conrelid
        join pg_class p on p.oid = con.confrelid
        join pg_attribute a on a.attrelid = con.conrelid and a.attnum = con.conkey[1]
        where con.contype = 'f' and c.relname = 'billing_attention_items'
        order by 1
        SQL))->pluck('action', 'fk')->all();

    expect($actions)->toBe([                                                                         // r = RESTRICT, n = SET NULL
        'checkout_id -> billing_checkouts' => 'r',
        'created_by -> users' => 'n',
        'resolved_by -> users' => 'n',
    ])
        ->and(atnFailure(fn () => $admin->table('billing_checkouts')->where('id', $checkout)->delete()))->toBe('23503')
        ->and(DB::table('billing_attention_items')->count())->toBe(1);
});

it('is readable with no website context: no row-level security on this table', function (): void {
    atnRecord(atnCheckout('cancelled'))();

    expect(DB::scalar("select coalesce(current_setting('app.current_site_id', true), '')"))->toBe('')
        ->and(DB::scalar('select current_user'))->toBe('app_user')
        ->and(DB::table('billing_attention_items')->count())->toBe(1)
        ->and(DB::table('pg_class')->where('relname', 'billing_attention_items')->value('relrowsecurity'))->toBeFalse();
});

it('lets the app record and resolve items, never delete one', function (): void {
    $id = atnRecord(atnCheckout('cancelled'))();
    $admin = DB::connection('pgsql_admin');

    expect(atnFailure(fn () => DB::table('billing_attention_items')->where('id', $id)->delete()))->toBe('42501')
        ->and(collect($admin->select(<<<'SQL'
            select column_name from information_schema.column_privileges
            where grantee = 'app_user' and table_name = 'billing_attention_items' and privilege_type = 'UPDATE' order by column_name
            SQL))->pluck('column_name')->all())->toBe(['resolution', 'resolution_note', 'resolved_at', 'resolved_by', 'updated_at'])
        ->and(collect($admin->select(<<<'SQL'
            select privilege_type from information_schema.table_privileges
            where grantee = 'app_user' and table_name = 'billing_attention_items' order by 1
            SQL))->pluck('privilege_type')->all())->toBe(['INSERT', 'SELECT'])
        ->and((int) $admin->scalar("select count(*) from information_schema.table_privileges where grantee = 'PUBLIC' and table_name = 'billing_attention_items'"))->toBe(0);
});

it('pins the guard to the system catalog and runs it as the writer', function (): void {
    $guard = DB::connection('pgsql_admin')->table('pg_proc')->where('proname', 'billing_attention_item_guard')->first(['proconfig', 'prosecdef']);

    expect($guard->proconfig)->toBe('{"search_path=pg_catalog, pg_temp"}')
        ->and($guard->prosecdef)->toBeFalse();
});

it('rolls back and builds again', function (): void {
    $migration = require database_path('migrations/2125_01_01_000000_create_billing_attention_items.php');
    $run = function (string $method) use ($migration): void {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('pgsql_admin');
        try {
            DB::transaction(fn () => $migration->{$method}());
        } finally {
            DB::setDefaultConnection($default);
        }
    };
    $admin = DB::connection('pgsql_admin');
    $objects = fn (): array => [
        (int) $admin->scalar("select count(*) from pg_tables where schemaname = 'public' and tablename = 'billing_attention_items'"),
        (int) $admin->scalar("select count(*) from pg_proc where proname = 'billing_attention_item_guard'"),
    ];
    $checkoutGuard = fn (): string => (string) $admin->scalar("select prosrc from pg_proc where proname = 'billing_checkout_guard'");
    // the checkout guard as 2124 wrote it, as Postgres keeps it (the heredoc's 12-space indent removed)
    $source = (string) file_get_contents(database_path('migrations/2124_01_01_000000_harden_billing_guards.php'));
    expect(preg_match('/CREATE OR REPLACE FUNCTION public\.billing_checkout_guard\(\) RETURNS trigger\n\s+LANGUAGE plpgsql SECURITY INVOKER SET search_path = pg_catalog, pg_temp AS \$fn\$(.*?)\$fn\$;/s', $source, $m))->toBe(1);
    $body2124 = (string) preg_replace('/^ {12}/m', '', $m[1]);

    // up() and down() each wait at most 5 s for their locks (the foreign keys take billing_checkouts and
    // users): read inside a transaction, which is then rolled back
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $migration->down();
        $timeouts = [$admin->scalar("select current_setting('lock_timeout')")];
        $admin->statement("SET LOCAL lock_timeout = '0'");
        $migration->up();
        $timeouts[] = $admin->scalar("select current_setting('lock_timeout')");
    } finally {
        $admin->rollBack();
        DB::setDefaultConnection($default);
    }
    expect($timeouts)->toBe(['5s', '5s']);

    try {
        $run('down');
        expect($objects())->toBe([0, 0])
            ->and($checkoutGuard())->toBe($body2124);                                                      // 2124's guard, word for word
    } finally {
        $run('up');
    }

    $paid = atnCheckout('paid', $ref = atnRef());
    atnRecord(atnCheckout('cancelled'), ['bank_ref' => $moving = atnRef()])();
    expect($objects())->toBe([1, 1])
        ->and($checkoutGuard())->not->toBe($body2124)
        ->and(atnMessage(atnPay(atnCheckout('open'), $moving)))->toContain('waits as money of checkout')            // the checkout guard reads the items again
        ->and(atnMessage(atnRecord($paid, ['bank_ref' => $ref])))->toContain('already pays a checkout')       // the guard is back
        ->and(atnFailure(atnRecord($paid)))->toBeNull()
        ->and(atnFailure(fn () => DB::table('billing_attention_items')->delete()))->toBe('42501');             // and the grants
});
