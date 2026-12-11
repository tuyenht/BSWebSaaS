<?php

use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\RecordInvoiceIssued;
use App\Modules\Billing\Events\CheckoutPaid;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Billing\Notifications\InvoiceIssued;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use PgSql\Connection;

/*
 * Staff recording an invoice as issued while a writer on a second session (a raw rival, written by hand)
 * holds the same invoice or its order. Every invoice write locks the order first, then the invoice:
 *  - a rival that takes the invoice before its order (the order no invoice writer takes) deadlocks with the
 *    record; PostgreSQL fails the record (40P01), BillingLocks runs it again, and it then reads what the rival
 *    committed: the invoice issued, so the number is not typed again (already_issued). No deadlock reaches
 *    staff;
 *  - a rival that takes the order first, as every invoice writer does, never deadlocks with it: the record
 *    waits once, runs once and reads the rival's commit.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival holds a mark it takes when ready, so no sleep decides the order. Each side gives up after 20 s.
 */

const ELO_MARK = 7_204_821;

beforeEach(function (): void {
    eloReset();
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
    eloReset();
});

function eloReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function eloStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/**
 * Website A's plan biz paid in full, its original invoice requested: [the invoice's id, ulid, the order's id].
 *
 * @return array{int, string, int}
 */
function eloPaid(User $staff): array
{
    $opened = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
    expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTELO1')->result)->toBe(ConfirmedPayment::APPLIED);
    $row = DB::table('einvoices')->sole(['id', 'ulid', 'checkout_id']);

    return [(int) $row->id, $row->ulid, (int) $row->checkout_id];
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function eloSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    expect($conn)->toBeInstanceOf(Connection::class);
    assert($conn instanceof Connection);

    return $conn;
}

/** Waits until another session holds the mark (the rival is ready); false after 20 s. */
function eloWaitForMark(): bool
{
    try {
        DB::statement(sprintf(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND granted AND classid = 0 AND objid = %d AND pid <> pg_backend_pid()) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'the rival never got ready';
            END $$
            SQL, ELO_MARK));
    } catch (QueryException) {
        return false;
    }

    return true;
}

/**
 * Records invoice $ulid as issued (C26TAA 101) as $staff while a raw rival on a second session runs $steps
 * (SQL statements), with the mark taken after its first statement and, after the second, a wait until another
 * session waits on it. How many times BillingLocks ran the record, and what the record and the rival ended with.
 *
 * @param  list<string>  $steps  the rival's statements: [first, then the rest after the mark and the wait]
 * @return array{runs: int, refused: string|null, rival: list<string|null>}
 */
function eloRawRace(User $staff, string $ulid, array $steps): array
{
    $other = eloSession();
    $wait = <<<'SQL'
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
        SQL;
    $first = array_shift($steps);
    $script = implode('; ', ['BEGIN', "SET LOCAL lock_timeout = '20s'", $first, 'SELECT pg_advisory_xact_lock('.ELO_MARK.')', $wait, ...$steps, 'COMMIT']);
    expect(pg_send_query($other, $script))->toBeTrue();

    $runs = 0;
    DB::listen(function (QueryExecuted $query) use (&$runs): void {
        if (str_contains($query->sql, "current_setting('transaction_isolation')")) {
            $runs++;
        }
    });
    expect(eloWaitForMark())->toBeTrue();
    $refused = null;
    try {
        app(RecordInvoiceIssued::class)->handle($staff, $ulid, 'C26TAA', 101, CarbonImmutable::now()->subMinute());
    } catch (InvoiceRefused $e) {
        $refused = $e->reason;
    }

    $errors = [];
    while (($result = pg_get_result($other)) !== false) {
        $errors[] = pg_result_error_field($result, PGSQL_DIAG_SQLSTATE) ?: null;
    }
    pg_close($other);

    return ['runs' => $runs, 'refused' => $refused, 'rival' => $errors];
}

it('records an invoice again when PostgreSQL fails it on a deadlock with a writer that took the invoice before its order, and then reads that it is issued', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    $staff = eloStaff();
    [$invoice, $ulid, $checkout] = eloPaid($staff);

    // the rival takes the invoice before its order: the record waits on the invoice holding the order, the
    // rival then waits on the order the record holds
    $race = eloRawRace($staff, $ulid, [
        "SELECT id FROM einvoices WHERE id = {$invoice} FOR UPDATE",
        "SELECT id FROM billing_checkouts WHERE id = {$checkout} FOR UPDATE",
        "UPDATE einvoices SET status = 'issued', series = 'C26TZZ', number = 900, issued_at = now() WHERE id = {$invoice}",
    ]);

    expect($race['runs'])->toBe(2)
        ->and($race['rival'])->toBe(array_fill(0, 8, null))
        ->and($race['refused'])->toBe(InvoiceRefused::ALREADY_ISSUED)
        ->and(DB::table('einvoices')->where('id', $invoice)->first(['status', 'series', 'number']))->toEqual((object) ['status' => 'issued', 'series' => 'C26TZZ', 'number' => 900])
        ->and(DB::table('audit_logs')->where('action', 'billing.invoice.issued')->count())->toBe(0);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 0);
});

it('waits once, without a deadlock, on a writer that takes the order before the invoice', function (): void {
    Event::fake([CheckoutPaid::class]);
    Notification::fake();
    $staff = eloStaff();
    [$invoice, $ulid, $checkout] = eloPaid($staff);

    $race = eloRawRace($staff, $ulid, [
        "SELECT id FROM billing_checkouts WHERE id = {$checkout} FOR UPDATE",
        "SELECT id FROM einvoices WHERE id = {$invoice} FOR UPDATE",
        "UPDATE einvoices SET status = 'issued', series = 'C26TZZ', number = 900, issued_at = now() WHERE id = {$invoice}",
    ]);

    expect($race['runs'])->toBe(1)
        ->and($race['rival'])->toBe(array_fill(0, 8, null))
        ->and($race['refused'])->toBe(InvoiceRefused::ALREADY_ISSUED)
        ->and(DB::table('einvoices')->where('id', $invoice)->value('number'))->toBe(900);
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 0);
});
