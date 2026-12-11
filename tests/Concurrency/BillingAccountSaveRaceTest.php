<?php

use App\Modules\Billing\Actions\SaveBillingAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Billing\BillingCustomer;
use App\Modules\Shared\Billing\CheckoutRequest;
use App\Modules\Shared\Billing\CheckoutSession;
use App\Modules\Shared\Contracts\BillingGateway;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;

/*
 * Two saves of one customer's invoice details at the same moment (SaveBillingAccount): the first to insert
 * the customer's account at the gateway wins; the other's insert meets (tenant_id, gateway) taken by a row
 * that is not committed yet, waits for it (ON CONFLICT), then loads the committed account under a row lock
 * and changes its buyer fields in place: one account, the winner's client reference, never a raw 23505.
 *
 * A real race on two sessions, both app_user. While our save asks the gateway, a session outside Laravel
 * inserts the customer's account in an open transaction and marks that with an advisory lock; our save
 * goes on only once that mark is visible, so its insert starts while the rival row is uncommitted. The
 * rival commits only once Postgres shows a session waiting on it (pg_locks), so no sleep decides the
 * order. A save that did not wait (a plain read, then a plain insert) would end in 23505 here. Each side
 * gives up after 20 s, so a test that goes wrong fails instead of hanging.
 */

const BAS_MARK = 7_204_811;

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
});

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function basSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    expect($conn)->toBeInstanceOf(Connection::class);
    assert($conn instanceof Connection);

    return $conn;
}

it('waits for a save of the same customer still in flight, then changes its account in place', function (): void {
    $staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    $staff = $staff->fresh() ?? $staff;

    $rival = basSession();
    // the gateway answers while the rival save has inserted the account and not committed it yet
    app()->instance(BillingGateway::class, new class($rival) implements BillingGateway
    {
        public function __construct(private Connection $rival) {}

        public function key(): string
        {
            return 'self';
        }

        public function ensureCustomer(BillingCustomer $customer): string
        {
            $mark = BAS_MARK;
            expect(pg_send_query($this->rival, <<<SQL
                BEGIN;
                INSERT INTO billing_accounts (tenant_id, gateway, gateway_client_ref, buyer_kind, buyer_name, invoice_email)
                VALUES (1, 'self', 'won-the-race', 'person', 'Nguyễn Văn An', 'an@anvinh.test');
                SELECT pg_advisory_xact_lock({$mark});
                DO \$\$
                BEGIN
                    FOR i IN 1..2000 LOOP
                        IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                            RETURN;
                        END IF;
                        PERFORM pg_sleep(0.01);
                    END LOOP;
                    RAISE EXCEPTION 'the save never waited on the rival';
                END \$\$;
                COMMIT
                SQL))->toBeTrue();
            // go on only once the rival's insert is done (its mark is taken after it)
            DB::statement(sprintf(<<<'SQL'
                DO $$
                BEGIN
                    FOR i IN 1..2000 LOOP
                        IF EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted AND classid = 0 AND objid = %d AND pid <> pg_backend_pid()) THEN
                            RETURN;
                        END IF;
                        PERFORM pg_sleep(0.01);
                    END LOOP;
                    RAISE EXCEPTION 'the rival never inserted';
                END $$
                SQL, BAS_MARK));

            return 'lost-the-race';
        }

        public function openCheckout(CheckoutRequest $request): CheckoutSession
        {
            throw new LogicException('not used');
        }

        public function cancelCheckout(string $checkoutUlid): void
        {
            throw new LogicException('not used');
        }
    });

    try {
        $result = app(SaveBillingAccount::class)->handle($staff, 'TENANT0000000000000000001', [
            'buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567',
            'address' => 'Số 1 Tràng Tiền, Hà Nội', 'invoice_email' => 'an@anvinh.test',
        ]);
        $errors = [];
        while (($r = pg_get_result($rival)) !== false) {
            if (pg_result_status($r) === PGSQL_FATAL_ERROR) {
                $errors[] = pg_result_error($r);
            }
        }
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($result)->toBe(['created' => false, 'changed' => ['buyer_kind', 'buyer_name', 'tax_code', 'address']])
        ->and(DB::table('billing_accounts')->count())->toBe(1)
        // who it belongs to and the gateway's reference stay the winner's
        ->and((array) DB::table('billing_accounts')->where('tenant_id', 1)->first(['gateway_client_ref', 'buyer_kind', 'buyer_name', 'tax_code']))
        ->toBe(['gateway_client_ref' => 'won-the-race', 'buyer_kind' => 'company', 'buyer_name' => 'Công ty TNHH An Vinh', 'tax_code' => '0101234567']);
});
