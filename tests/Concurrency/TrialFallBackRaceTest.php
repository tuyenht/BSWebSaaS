<?php

use App\Modules\Billing\Actions\ExpireBilling;
use App\Modules\Tenancy\Models\Plan;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * A website falling back onto the free trial (TrialSiteGuard, here through ExpireBilling) while another
 * session writes for the same customer, on two real app_user sessions. Customer T1 is on the free plan
 * (one trial website); website B pays for its plan, so website A, whose first plan expires unpaid, has room.
 *
 * - A new website provisioned at that moment: the other session holds the customer row FOR UPDATE and has
 *   inserted website C, as ProvisionSite does, and not committed yet. The guard waits on the customer row,
 *   then counts C as the customer's open trial and pauses A: never two trials from one slot.
 * - A billing write holding the customer row FOR KEY SHARE (what any insert referencing the customer takes
 *   through its foreign key, before the item counters: OpenCheckout's pending plan): the guard's lock (FOR
 *   NO KEY UPDATE) does not wait on it, so the guard, which holds the counters by then, never closes a
 *   circle with such a writer.
 *
 * The other session commits only once Postgres shows ours waiting on it (first case), or sleeps on past
 * ours (second case); each side gives up after 20 s.
 */

const TFB_MARK = 7_204_813;

beforeEach(function (): void {
    tfbReset();
    (new BillingCatalogSeeder)->run();
    config(['billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => 'base64:'.'YWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWFhYWE='], 'previous' => ['version' => 0, 'key' => '']]]);
    $plan = Plan::query()->create(['key' => 'tfb-trial', 'name' => 'Dùng thử', 'is_active' => true, 'sort_order' => 1, 'is_free' => true]);
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['plan_id' => $plan->id]);
    tfbSubscription(2, 'active');
    tfbSubscription(1, 'pending');
});

afterEach(function (): void {
    tfbReset();
});

function tfbReset(): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_checkouts, subscriptions, billing_discount_groups, tenant_history, audit_logs, trial_claims, trial_claim_keys restart identity cascade');
    seedTenancy();
    deleteAllPlans();
}

/** A plan.biz subscription of website $site in $status (a pending one made 20 days ago, past its time). */
function tfbSubscription(int $site, string $status): void
{
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $running = $status === 'active';
    DB::table('subscriptions')->insert([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => $site, 'item_id' => $item, 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'status' => $status, 'created_at' => now()->subDays(20),
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('id'),
        'current_period_start' => $running ? now()->subDays(10) : null, 'current_period_end' => $running ? now()->addDays(20) : null,
    ]);
}

function tfbSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    expect($conn)->toBeInstanceOf(Connection::class);
    assert($conn instanceof Connection);

    return $conn;
}

/** Sends $sql to the other session in one transaction, then the mark, then $then; returns once the mark is held. */
function tfbRival(Connection $rival, string $sql, string $then): void
{
    $mark = TFB_MARK;
    expect(pg_send_query($rival, "BEGIN;\n{$sql};\nSELECT pg_advisory_xact_lock({$mark});\n{$then};\nCOMMIT"))->toBeTrue();
    DB::statement(sprintf(<<<'SQL'
        DO $$
        BEGIN
            FOR i IN 1..2000 LOOP
                IF EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted AND classid = 0 AND objid = %d AND pid <> pg_backend_pid()) THEN
                    RETURN;
                END IF;
                PERFORM pg_sleep(0.01);
            END LOOP;
            RAISE EXCEPTION 'the rival never wrote';
        END $$
        SQL, TFB_MARK));
}

/** @return list<string> */
function tfbRivalErrors(Connection $rival): array
{
    $errors = [];
    while (($r = pg_get_result($rival)) !== false) {
        if (pg_result_status($r) === PGSQL_FATAL_ERROR) {
            $errors[] = (string) pg_result_error($r);
        }
    }

    return $errors;
}

it('counts a website provisioned at the same moment, under the customer\'s lock, and pauses the one falling back', function (): void {
    $rival = tfbSession();
    try {
        // as ProvisionSite does: the customer row FOR UPDATE, then the new website, not committed yet
        tfbRival($rival, <<<'SQL'
            SELECT 1 FROM tenants WHERE id = 1 FOR UPDATE;
            INSERT INTO sites (ulid, tenant_id, code, name, status, created_at, updated_at)
            VALUES ('SITEC000000000000000000001', 1, 'cccccc', 'C', 'active', now(), now())
            SQL, <<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'nobody ever waited on the rival';
            END $$
            SQL);

        $expired = app(ExpireBilling::class)->pendingSubscriptions();
        $errors = tfbRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($expired)->toBe(1)
        ->and(DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('status', 'id')->all())->toBe([1 => 'paused', 2 => 'active', 3 => 'active']);
});

it('never waits on a billing write holding the customer row FOR KEY SHARE', function (): void {
    $rival = tfbSession();
    try {
        tfbRival($rival, 'SELECT 1 FROM tenants WHERE id = 1 FOR KEY SHARE', 'SELECT pg_sleep(6)');

        $expired = app(ExpireBilling::class)->pendingSubscriptions();
        // ours is done while the other session still holds its lock
        $stillHeld = pg_connection_busy($rival);
        $errors = tfbRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($expired)->toBe(1)
        ->and($stillHeld)->toBeTrue()
        ->and(DB::connection('pgsql_admin')->table('sites')->orderBy('id')->pluck('status', 'id')->all())->toBe([1 => 'active', 2 => 'active']);
});
