<?php

use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use PgSql\Connection;

/*
 * Staff confirming a payment while another staff member confirms one for the same order or the same
 * transfer, on two real app_user sessions. The other session takes the locks ConfirmPayment takes, in its
 * order (the subscription, the checkout, the bank reference), marks the checkout paid and has not
 * committed yet; ours waits on its first lock, then reads what the other committed:
 *  - the same transfer on the same order: «đã áp dụng», nothing written twice (no invoice, no plan, no
 *    transfer item);
 *  - another transfer on the same order: the money waits for staff as a transfer item; the order keeps the
 *    first transfer;
 *  - the same transfer on another order: refused in plain words naming the order it paid, never a raw
 *    23505.
 *
 * The other session commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only
 * once the other's write is done (an advisory mark taken after it), so no sleep decides the order. Each
 * side gives up after 20 s, so a test that goes wrong fails instead of hanging.
 */

const CPR_MARK = 7_204_814;

beforeEach(function (): void {
    cprReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->where('key', 'biz')->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
});

afterEach(function (): void {
    cprReset();
});

function cprReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function cprStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function cprOpen(User $staff, string $site): OpenedCheckout
{
    return app(OpenCheckout::class)->plan($staff, $site, 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function cprSession(): Connection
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
 * Has $rival take ConfirmPayment's locks on $opened's subscription, checkout and the bank reference $ref,
 * mark the checkout paid with $ref, take the mark, and commit only once another session waits on it;
 * returns once the mark is visible, so the payment is written and not committed.
 */
function cprRivalPays(Connection $rival, OpenedCheckout $opened, string $ref): void
{
    $mark = CPR_MARK;
    expect(pg_send_query($rival, <<<SQL
        BEGIN;
        SELECT s.id FROM subscriptions s JOIN billing_checkouts c ON c.subscription_id = s.id WHERE c.ulid = '{$opened->ulid}' FOR UPDATE OF s;
        SELECT id FROM billing_checkouts WHERE ulid = '{$opened->ulid}' FOR UPDATE;
        SELECT pg_advisory_xact_lock(hashtextextended('billing_reference:self:{$ref}', 0));
        UPDATE billing_checkouts SET status = 'paid', gateway_ref = '{$ref}', received_vnd = amount_vnd, paid_at = now(), applied_at = now(), updated_at = now()
        WHERE ulid = '{$opened->ulid}' AND status IN ('open', 'expired') AND applied_at IS NULL;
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
            RAISE EXCEPTION 'the rival never wrote';
        END $$
        SQL, CPR_MARK));
}

/** @return list<string> the errors the rival's queries ended with */
function cprRivalErrors(Connection $rival): array
{
    $errors = [];
    while (($r = pg_get_result($rival)) !== false) {
        if (pg_result_status($r) === PGSQL_FATAL_ERROR) {
            $errors[] = (string) pg_result_error($r);
        }
    }

    return $errors;
}

/**
 * Confirms $ref on $ours while $rival pays $theirs with $theirRef.
 *
 * @return array{done: ConfirmedPayment|null, refused: CheckoutRefused|null, errors: list<string>}
 */
function cprRace(User $staff, OpenedCheckout $theirs, string $theirRef, OpenedCheckout $ours, string $ref): array
{
    $rival = cprSession();
    try {
        cprRivalPays($rival, $theirs, $theirRef);
        $done = $refused = null;
        try {
            $done = app(ConfirmPayment::class)->handle($staff, $ours->ulid, $ours->amountVnd, $ref);
        } catch (CheckoutRefused $e) {
            $refused = $e;
        }
        $errors = cprRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    return ['done' => $done, 'refused' => $refused, 'errors' => $errors];
}

it('answers the same transfer confirmed twice at once as applied already, and writes nothing the second time', function (): void {
    $staff = cprStaff();
    $opened = cprOpen($staff, 'SITEA000000000000000000001');

    $race = cprRace($staff, $opened, 'FT777', $opened, ' ft 777 ');

    expect($race['errors'])->toBe([])
        ->and($race['refused'])->toBeNull()
        ->and($race['done']?->result)->toBe(ConfirmedPayment::ALREADY_APPLIED)
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('gateway_ref'))->toBe('FT777')
        ->and(DB::table('subscriptions')->value('status'))->toBe('pending')
        ->and(DB::table('einvoices')->count())->toBe(0)
        ->and(DB::table('billing_attention_items')->count())->toBe(0)
        ->and(DB::table('sites')->where('id', 1)->value('plan_id'))->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'like', 'billing.checkout.%')->where('action', '<>', 'billing.checkout.opened')->count())->toBe(0);
});

it('records another transfer confirmed at the same moment on an order paid meanwhile, for staff', function (): void {
    $staff = cprStaff();
    $opened = cprOpen($staff, 'SITEA000000000000000000001');

    $race = cprRace($staff, $opened, 'FT777', $opened, 'FT888');

    expect($race['errors'])->toBe([])
        ->and($race['done']?->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('gateway_ref'))->toBe('FT777')
        ->and(DB::table('billing_attention_items')->get(['kind', 'bank_ref', 'received_vnd'])->map(fn (object $r): array => (array) $r)->all())
        ->toBe([['kind' => 'transfer', 'bank_ref' => 'FT888', 'received_vnd' => $opened->amountVnd]])
        ->and(DB::table('einvoices')->count())->toBe(0);
});

it('refuses a transfer confirmed on two orders at the same moment on the second, naming the first', function (): void {
    $staff = cprStaff();
    $first = cprOpen($staff, 'SITEA000000000000000000001');
    $second = cprOpen($staff, 'SITEB000000000000000000001');

    $race = cprRace($staff, $first, 'FT777', $second, 'ft777');

    expect($race['errors'])->toBe([])
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::REFERENCE_USED)
        ->and($race['refused']?->text())->toContain($first->code)
        ->and(DB::table('billing_checkouts')->where('ulid', $second->ulid)->value('status'))->toBe('open')
        ->and(DB::table('subscriptions')->where('site_id', 2)->value('status'))->toBe('pending')
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});
