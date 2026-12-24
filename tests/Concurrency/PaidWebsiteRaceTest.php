<?php

use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\SiteAwaitsPaymentException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Rbac\Context\TeamContext;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;

/*
 * Two real sessions at once: a website that waits for its first payment is made while another session has
 * written, and not committed, what takes that place: another website of the customer, or an order that makes
 * one wait. The new one waits on the customer's row, then counts what the other committed and is refused.
 */

const PWR_MARK = 730_214_611;

beforeEach(function (): void {
    pwrReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    (new BillingCatalogSeeder)->run();
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->where('key', 'free')->update(['is_active' => true]);
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'pwr-held', 'name' => 'Gói đang dùng', 'is_active' => false, 'is_free' => false, 'sort_order' => 99, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'sites.max', 'value' => '2']);
    $this->owner = User::factory()->create();
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan, 'owner_user_id' => $this->owner->id]);
});

afterEach(function (): void {
    pwrReset();
});

function pwrReset(): void
{
    DB::connection('pgsql_admin')->statement('truncate tenant_history, billing_discount_groups, audit_logs restart identity cascade');
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->delete();
}

/**
 * Makes a website that waits for its payment while another app_user session holds $sql written and not
 * committed; that session commits once this one waits on it. Returns the class this one was refused with, and
 * the other's errors.
 *
 * @return array{0: class-string|null, 1: list<string>}
 */
function pwrAgainst(User $owner, string $sql): array
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $rival = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    assert($rival instanceof Connection);
    $mark = PWR_MARK;

    try {
        pg_send_query($rival, <<<SQL
            BEGIN;
            {$sql};
            SELECT pg_advisory_xact_lock({$mark});
            DO \$\$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'nobody ever waited on the rival';
            END \$\$;
            COMMIT
            SQL);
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
            SQL, PWR_MARK));

        $refused = null;
        try {
            app(ProvisionSite::class)->handle(new ProvisionSiteData(
                tenantName: 'T1', siteName: 'Chi nhánh', hostname: 'chinhanh.platform.test', ownerEmail: $owner->email, ownerName: $owner->name,
                tenantId: 1, actorUserId: $owner->id, deferActivation: true, awaitsPayment: true,
            ));
        } catch (SiteAwaitsPaymentException|SiteLimitReachedException $e) {
            $refused = $e::class;
        }

        $errors = [];
        while (($result = pg_get_result($rival)) !== false) {
            if (pg_result_status($result) === PGSQL_FATAL_ERROR) {
                $errors[] = (string) pg_result_error($result);
            }
        }
    } finally {
        pg_close($rival);
    }

    return [$refused, $errors];
}

it('refuses a second website past the limit that another session is making', function (): void {
    [$refused, $errors] = pwrAgainst($this->owner, <<<'SQL'
        SELECT id FROM tenants WHERE id = 1 FOR UPDATE;
        INSERT INTO sites (ulid, tenant_id, code, name, status, created_at, updated_at) VALUES ('SITED000000000000000000001', 1, 'dddddd', 'D', 'provisioning', now(), now())
        SQL);

    expect($errors)->toBe([])
        ->and($refused)->toBe(SiteLimitReachedException::class)
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3);
});

it('refuses it when another session is opening the first order of a website of the customer', function (): void {
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $price = (int) DB::table('billing_item_prices')->where('item_id', $item)->orderByDesc('effective_from')->value('id');
    [$refused, $errors] = pwrAgainst($this->owner, <<<SQL
        INSERT INTO subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status)
        VALUES ('01JGQ0000000000000000000PW', 1, 2, {$item}, 'plan', 1, 'monthly', {$price}, 'pending')
        SQL);

    expect($errors)->toBe([])
        ->and($refused)->toBe(SiteAwaitsPaymentException::class)
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(2);
});
