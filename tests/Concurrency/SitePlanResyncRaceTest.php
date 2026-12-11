<?php

use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * `tenancy:backfill-site-plans --resync` while a payment puts a plan on one website, on two real app_user
 * sessions. The other session does what SetSitePlan does when a website's paid plan starts: the customer
 * FOR SHARE, the website FOR UPDATE, the plan subscription active and the website on the plan it pays
 * for, not committed yet. The resync batch share-locks the same customer (no wait), so only its lock on
 * the batch's websites makes it wait for the payment; it then reads the website as paying and leaves it on
 * its plan. Without that lock it reads which websites pay before the payment commits, waits only in its
 * UPDATE (the website was left behind with no plan, so its row matches), re-checks the row once the
 * payment commits, and puts the paying website back on its customer's plan.
 *
 * The other session commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only
 * once the other's writes are done (an advisory mark taken after them), so no sleep decides the order.
 * Each side gives up after 20 s, so a test that goes wrong fails instead of hanging.
 */

const SPR_MARK = 7_204_813;

beforeEach(function (): void {
    sprReset();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
});

afterEach(function (): void {
    sprReset();
});

function sprReset(): void
{
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function sprSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    expect($conn)->toBeInstanceOf(Connection::class);
    assert($conn instanceof Connection);

    return $conn;
}

it('has a resync wait for a payment putting a plan on a website, then leave the website on the plan it pays for', function (): void {
    $lpk = Plan::query()->where('key', 'lpk')->firstOrFail();
    $biz = Plan::query()->where('key', 'biz')->firstOrFail();
    app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), $lpk, 'Ký hợp đồng');   // both websites on lpk
    // website A left behind with no plan (drift), so the resync's UPDATE does reach its row
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => null]);
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $price = (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')
        ->orderByDesc('effective_from')->value('id');
    $ulid = (string) Str::ulid();
    $mark = SPR_MARK;
    $rival = sprSession();

    try {
        expect(pg_send_query($rival, <<<SQL
            BEGIN;
            SELECT id FROM tenants WHERE id = 1 FOR SHARE;
            SELECT id FROM sites WHERE id = 1 AND tenant_id = 1 FOR UPDATE;
            INSERT INTO subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status, current_period_start, current_period_end)
            VALUES ('{$ulid}', 1, 1, {$item}, 'plan', 1, 'monthly', {$price}, 'active', now(), now() + interval '1 month');
            UPDATE sites SET plan_id = {$biz->id} WHERE id = 1;
            SELECT pg_advisory_xact_lock({$mark});
            DO \$\$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'the resync never waited on the payment';
            END \$\$;
            COMMIT
            SQL))->toBeTrue();
        DB::statement(sprintf(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted AND classid = 0 AND objid = %d AND pid <> pg_backend_pid()) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'the payment never wrote';
            END $$
            SQL, SPR_MARK));

        $this->artisan('tenancy:backfill-site-plans', ['--resync' => true])
            ->expectsOutput("Resynced 0 website(s) to their customer's plan; drift 0.")
            ->assertSuccessful();

        $errors = [];
        while (($r = pg_get_result($rival)) !== false) {
            if (pg_result_status($r) === PGSQL_FATAL_ERROR) {
                $errors[] = (string) pg_result_error($r);
            }
        }
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and(DB::table('sites')->orderBy('id')->pluck('plan_id')->all())->toBe([$biz->id, $lpk->id]);
});
