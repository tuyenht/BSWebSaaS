<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use PgSql\Result;

/*
 * A set of features is written only under a plan subscription that is still running: the set guard reads
 * the subscription FOR SHARE, so a set written while the subscription is being ended waits for that end to
 * commit, then sees the subscription ended and is refused. Without the lock the set would read the
 * subscription as running before the end commits, and an ended subscription would hold a set no one pays.
 *
 * A real race on two sessions, both app_user: the first ends the subscription in an open transaction on
 * the app connection; the second, a session outside Laravel, sends its set without waiting for it; the
 * first commits only once Postgres shows the second waiting on it (pg_locks), so no sleep decides the
 * order. The second gives up a lock after 10 s, so a test that goes wrong fails instead of hanging; the
 * first gives up after 20 s if the second never waits.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
});

afterEach(function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, billing_items restart identity cascade');
    $admin->table('plans')->where('key', 'like', 'sier-%')->delete();
});

/** A running subscription of website A on the custom plan, holding one feature × 1 at 100 000 ₫ in its set in force. */
function sierCustom(): int
{
    $plan = (int) DB::connection('pgsql_admin')->table('plans')->insertGetId([
        'key' => 'sier-'.Str::lower(Str::random(8)), 'name' => 'Gói tùy chỉnh', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $custom = (int) DB::table('billing_items')->insertGetId([
        'code' => 'sier.custom', 'kind' => 'plan', 'recurrence' => 'monthly', 'scope' => 'site', 'plan_id' => $plan, 'is_composition' => true,
    ]);
    $feature = (int) DB::table('billing_items')->insertGetId(['code' => 'sier.feature', 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site']);
    $price = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $feature, 'effective_from' => now(), 'price_vnd' => 100_000]);

    return DB::transaction(function () use ($custom, $feature, $price): int {
        $sub = (int) DB::table('subscriptions')->insertGetId([
            'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $custom, 'kind' => 'plan', 'quantity' => 1,
            'cycle' => 'monthly', 'price_id' => null, 'status' => 'active', 'current_period_start' => now(), 'current_period_end' => now()->addMonth(),
        ]);
        $set = (int) DB::table('subscription_item_sets')->insertGetId([
            'subscription_id' => $sub, 'state' => 'current', 'reason' => 'manual', 'ai_words' => 0, 'ai_images' => 0, 'current_from' => now(),
        ]);
        DB::table('subscription_items')->insert([
            'subscription_id' => $sub, 'set_id' => $set, 'feature_item_id' => $feature, 'price_id' => $price, 'qty' => 1,
            'unit_price_vnd' => 100_000, 'discount_vnd' => 0, 'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $sub;
    });
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function sierSession(): Connection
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
function sierRace(string $first, string $rival): Result
{
    $other = sierSession();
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

it('refuses a set written while its subscription is being ended, once the end commits', function (): void {
    $sub = sierCustom();
    $end = sprintf("update subscriptions set status = 'cancelled', updated_at = now() where id = %d", $sub);
    $set = sprintf(<<<'SQL'
        insert into subscription_item_sets (subscription_id, state, reason, ai_words, ai_images)
        values (%d, 'next', 'manual', 0, 0)
        SQL, $sub);

    $second = sierRace($end, $set);

    expect(pg_result_error_field($second, PGSQL_DIAG_SQLSTATE))->toBe('23514')            // it waited, then saw the end
        ->and((string) pg_result_error_field($second, PGSQL_DIAG_MESSAGE_PRIMARY))->toContain('is not a plan subscription that is still running')
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('cancelled')
        ->and(DB::table('subscription_item_sets')->where('subscription_id', $sub)->count())->toBe(1);
});
