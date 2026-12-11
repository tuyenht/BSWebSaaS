<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use PgSql\Result;

/*
 * A bank reference is one truth across the checkouts and the staff queue of transfers to handle by hand:
 * a payment with a reference and a transfer item with that reference each take the reference lock
 * (pg_advisory_xact_lock on 'billing_reference:' || gateway || ':' || reference) before they read the
 * other table, so the second waits for the first, then sees what it committed. Without the lock both
 * would read the other table before the first commits, and one transfer would pay one checkout and sit
 * as unapplied money on another, or be refunded and pay a checkout too.
 *
 * A real race on two sessions, both app_user: the first writes in an open transaction on the app
 * connection; the second, a session outside Laravel, sends its write without waiting for it; the first
 * commits only once Postgres shows the second waiting on it (pg_locks), so no sleep decides the order.
 * The second gives up a lock after 10 s, so a test that goes wrong fails instead of hanging; the first
 * gives up after 20 s if the second never waits.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('users')->where('email', 'like', 'brl-%@example.test')->delete();
});

/** A checkout of 110 000 ₫ (100 000 ₫ + 10 % tax) of customer $tenant, opened as the app and left open or cancelled. */
function brlCheckout(string $status = 'open', int $tenant = 1): int
{
    $item = (int) DB::table('billing_items')->insertGetId([
        'code' => 'brl.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site',
    ]);
    $id = DB::transaction(function () use ($item, $tenant): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => $tenant, 'site_id' => $tenant === 1 ? 1 : null,
            'purpose' => 'service', 'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
    if ($status === 'cancelled') {
        DB::table('billing_checkouts')->where('id', $id)->update(['status' => 'cancelled']);
    }

    return $id;
}

/** A second customer, with no website. */
function brlTenant(): int
{
    return (int) DB::connection('pgsql_admin')->table('tenants')->insertGetId([
        'ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** The conditional update that pays checkout $checkout with $ref and 110 000 ₫. */
function brlPay(int $checkout, string $ref): string
{
    return sprintf(<<<'SQL'
        update billing_checkouts
        set status = 'paid', gateway_ref = '%s', received_vnd = 110000, paid_at = now(), applied_at = now(), updated_at = now()
        where id = %d and status in ('open', 'expired') and applied_at is null
        SQL, $ref, $checkout);
}

/** Records a transfer of 110 000 ₫ with $ref for checkout $checkout. */
function brlRecord(int $checkout, string $ref): string
{
    return sprintf(<<<'SQL'
        insert into billing_attention_items (ulid, checkout_id, kind, gateway, received_vnd, bank_ref)
        values ('%s', %d, 'transfer', 'self', 110000, '%s')
        SQL, (string) Str::ulid(), $checkout, $ref);
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function brlSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    expect($conn)->toBeInstanceOf(Connection::class);
    assert($conn instanceof Connection);

    return $conn;
}

/**
 * Runs $first on the app connection in an open transaction, sends $rival from a second session, commits
 * once the second session waits on this transaction, and gives the second session's result.
 */
function brlRace(string $first, string $rival): Result
{
    $other = brlSession();
    $app = DB::connection();
    $app->beginTransaction();
    try {
        $app->statement($first);
        $pid = (int) $app->scalar('select pg_backend_pid()');
        // its own transaction, so the lock timeout stays with it (the session goes through PgBouncer)
        expect(pg_send_query($other, "BEGIN; SET LOCAL lock_timeout = '10s'; {$rival}; COMMIT"))->toBeTrue();
        $app->statement(sprintf(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND %d = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'the second write never waited on the first';
            END $$
            SQL, $pid));
        $app->commit();
    } finally {
        while ($app->transactionLevel() > 0) {
            $app->rollBack();
        }
    }

    $results = [];
    while (($result = pg_get_result($other)) !== false) {
        $results[] = $result;
    }
    pg_close($other);
    $write = $results[2] ?? null;                                                          // after BEGIN and SET LOCAL
    assert($write instanceof Result);

    return $write;
}

it('refuses a payment with a reference that another customer\'s transfer item is being recorded with, once that item commits', function (): void {
    $source = brlCheckout('cancelled');
    $stranger = brlCheckout('open', brlTenant());
    $second = brlRace(brlRecord($source, 'FT0001'), brlPay($stranger, 'FT0001'));

    expect(pg_result_error_field($second, PGSQL_DIAG_SQLSTATE))->toBe('23514')            // it waited, then saw the item
        ->and((string) pg_result_error_field($second, PGSQL_DIAG_MESSAGE_PRIMARY))->toContain("waits as money of checkout {$source}")
        ->and(DB::table('billing_checkouts')->where('id', $stranger)->value('status'))->toBe('open')
        ->and(DB::table('billing_attention_items')->where('bank_ref', 'FT0001')->count())->toBe(1);
});

it('refuses a transfer item for a reference that a payment is being applied with, once that payment commits', function (): void {
    $paying = brlCheckout();
    $source = brlCheckout('cancelled');
    $second = brlRace(brlPay($paying, 'FT0002'), brlRecord($source, 'FT0002'));

    expect(pg_result_error_field($second, PGSQL_DIAG_SQLSTATE))->toBe('23514')            // it waited, then saw the payment
        ->and((string) pg_result_error_field($second, PGSQL_DIAG_MESSAGE_PRIMARY))->toContain('already pays a checkout')
        ->and(DB::table('billing_checkouts')->where('id', $paying)->value('status'))->toBe('paid')
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});

it('refuses to refund a transfer that a payment is moving, once that payment commits', function (): void {
    $source = brlCheckout('cancelled');
    DB::statement(brlRecord($source, 'FT0003'));
    $item = (int) DB::table('billing_attention_items')->where('bank_ref', 'FT0003')->value('id');
    $staff = (int) DB::connection('pgsql_admin')->table('users')->insertGetId([
        'ulid' => (string) Str::ulid(), 'name' => 'Kế toán', 'email' => 'brl-'.Str::lower(Str::random(8)).'@example.test',
        'password' => 'x', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $target = brlCheckout();
    $refund = sprintf("update billing_attention_items set resolution = 'refunded', resolved_by = %d where id = %d", $staff, $item);
    $second = brlRace(brlPay($target, 'FT0003'), $refund);

    expect(pg_result_error_field($second, PGSQL_DIAG_SQLSTATE))->toBe('23514')            // it waited, then saw the move
        ->and((string) pg_result_error_field($second, PGSQL_DIAG_MESSAGE_PRIMARY))->toContain('it was moved, not refunded')
        ->and(DB::table('billing_attention_items')->where('id', $item)->value('resolved_at'))->toBeNull();
});
