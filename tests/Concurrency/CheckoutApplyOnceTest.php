<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use PgSql\Result;

/*
 * A payment is applied once (billing-pricing-spec §2.2 e, §13.2 «bấm đôi»; the database half of the test,
 * the ConfirmPayment Action adds its own): two staff confirming the same checkout at the same moment run
 * the conditional update `… WHERE id = ? AND status IN ('open', 'expired') AND applied_at IS NULL`; the
 * second waits on the first's row lock, then finds the row applied and changes nothing. And one transfer
 * confirmed on two checkouts at the same moment: the second waits on the first's reference in the unique
 * index, then is refused.
 *
 * A real race on two sessions, both app_user: the first applies in an open transaction on the app
 * connection; the second, a session outside Laravel, sends the same update without waiting for it; the
 * first commits only once Postgres shows the second waiting on it (pg_locks), so no sleep decides the
 * order. The second gives up a lock after 10 s, so a test that goes wrong fails instead of hanging; the
 * first gives up after 20 s if the second never waits.
 */

const CA_APPLY = <<<'SQL'
    update billing_checkouts
    set status = 'paid', gateway_ref = %s, received_vnd = %s, paid_at = now(), applied_at = now(), updated_at = now()
    where ulid = %s and status in ('open', 'expired') and applied_at is null
    SQL;

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items restart identity cascade');
});

/** Opens a checkout of 110 000 ₫ (100 000 ₫ + 10 % tax) as the app; returns its ulid. */
function caOpen(): string
{
    $item = (int) DB::table('billing_items')->insertGetId([
        'code' => 'ca.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site',
    ]);
    $ulid = (string) Str::ulid();
    DB::transaction(function () use ($item, $ulid): void {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => $ulid, 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);
    });

    return $ulid;
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function caSession(): Connection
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
 * Applies $ulid with $ref on the app connection in an open transaction, sends $rival's update from a second
 * session, commits once the second session waits on this transaction, and gives the second session's result.
 *
 * @return array{first: int, second: Result}
 */
function caRace(string $ulid, string $ref, string $rival): array
{
    $other = caSession();
    $app = DB::connection();
    $app->beginTransaction();
    try {
        $first = $app->update(sprintf(CA_APPLY, '?', '?', '?'), [$ref, 110_000, $ulid]);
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
                RAISE EXCEPTION 'the second confirmation never waited on the first';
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
    $update = $results[2] ?? null;                                                       // after BEGIN and SET LOCAL
    assert($update instanceof Result);

    return ['first' => $first, 'second' => $update];
}

it('applies a payment once when two staff confirm it at the same moment', function (): void {
    $ulid = caOpen();
    $race = caRace($ulid, 'FT0001', sprintf(CA_APPLY, "'FT0002'", '120000', "'".$ulid."'"));

    expect($race['first'])->toBe(1)
        ->and(pg_result_status($race['second']))->toBe(PGSQL_COMMAND_OK)
        ->and(pg_affected_rows($race['second']))->toBe(0)                                   // it waited, then found the row applied
        ->and((array) DB::table('billing_checkouts')->where('ulid', $ulid)->first(['status', 'gateway_ref', 'received_vnd']))
        ->toBe(['status' => 'paid', 'gateway_ref' => 'FT0001', 'received_vnd' => 110_000]);
});

it('lets one transfer pay one checkout when it is confirmed on two at the same moment', function (): void {
    $first = caOpen();
    $second = caOpen();
    $race = caRace($first, 'FT0001', sprintf(CA_APPLY, "'FT0001'", '110000', "'".$second."'"));

    expect($race['first'])->toBe(1)
        ->and(pg_result_error_field($race['second'], PGSQL_DIAG_SQLSTATE))->toBe('23505')    // it waited, then was refused
        ->and(DB::table('billing_checkouts')->where('ulid', $second)->value('status'))->toBe('open');
});
