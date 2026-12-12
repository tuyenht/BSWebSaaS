<?php

use App\Modules\Billing\Actions\RecordInvoiceIssued;
use App\Modules\Billing\Actions\RequestAdjustment;
use App\Modules\Billing\Actions\RequestReplacement;
use App\Modules\Billing\Actions\WithdrawInvoiceRequest;
use App\Modules\Billing\Exceptions\InvoiceRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use Tests\Fixtures\FakeEInvoiceIssuer;

/*
 * Staff requesting a replacement or an adjustment while a writer on a second session (a raw rival, written
 * by hand) adds one to the same order. Every invoice write locks the order first, then the invoice, so the
 * request waits for the rival and then weighs what it committed:
 *  - a rival that takes the order first adds an adjustment of −80 000 ₫ to an order of 100 000 ₫: the
 *    request of −30 000 ₫ waits once, runs once, and is refused (below zero), never written past it;
 *  - a rival that takes the invoice before its order deadlocks with the request; PostgreSQL fails the
 *    request (40P01), BillingLocks runs it again, and it is then refused the same way;
 *  - a rival that adds a replacement first: the second replacement of the invoice is refused
 *    (already_replaced, the partial UNIQUE), after one wait.
 *  - two staff withdrawing one request at once: the rival takes the order first and withdraws it; ours
 *    waits once, then finds it withdrawn (not_withdrawable) and writes nothing.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival holds a mark it takes when ready, so no sleep decides the order. Each side gives up after 20 s.
 */

const RIALO_MARK = 7_204_839;

beforeEach(function (): void {
    rialoReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    FakeEInvoiceIssuer::install();
});

afterEach(function (): void {
    rialoReset();
});

function rialoReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_checkouts, billing_discount_groups, billing_items, audit_logs restart identity cascade');
}

function rialoStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/**
 * A paid order of 100 000 ₫ + 10 % tax with its original invoice issued: [the invoice's id, ulid, the order's id].
 *
 * @return array{int, string, int}
 */
function rialoIssued(User $staff): array
{
    $checkout = DB::transaction(function (): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self',
            'expires_at' => now()->addDays(3),
        ]);
        $item = (int) DB::table('billing_items')->insertGetId(['code' => 'rialo.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site']);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
    DB::update("update billing_checkouts set status = 'paid', gateway_ref = 'FTRIALO1', received_vnd = amount_vnd, paid_at = now(), applied_at = now() where id = ?", [$checkout]);
    $ulid = (string) Str::ulid();
    $id = (int) DB::table('einvoices')->insertGetId([
        'ulid' => $ulid, 'checkout_id' => $checkout, 'kind' => 'original', 'provider' => 'bkav', 'status' => 'requested',
        'buyer_snapshot' => json_encode(['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test']),
    ]);
    app(RecordInvoiceIssued::class)->handle($staff, $ulid, 'C26TAA', 101, CarbonImmutable::now());

    return [$id, $ulid, $checkout];
}

/** The rival's INSERT of a $kind of invoice $of of order $checkout (an adjustment of −80 000 ₫ + −8 000 ₫ tax). */
function rialoInsert(string $kind, int $of, int $checkout): string
{
    [$net, $vat] = $kind === 'adjustment' ? ['-80000', '-8000'] : ['NULL', 'NULL'];

    return sprintf(<<<'SQL'
        INSERT INTO einvoices (ulid, checkout_id, kind, replaces_id, provider, status, buyer_snapshot, adjust_net_vnd, adjust_vat_vnd)
        VALUES ('%s', %d, '%s', %d, 'bkav', 'requested', '{"buyer_kind": "person", "buyer_name": "An", "invoice_email": "an@anvinh.test"}', %s, %s)
        SQL, (string) Str::ulid(), $checkout, $kind, $of, $net, $vat);
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function rialoSession(): Connection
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
 * Runs $request while a raw rival on a second session runs $steps (its first statement, then the mark,
 * then a wait until another session waits on it, then the rest). How many times BillingLocks ran the
 * request, the reason it was refused with, and the rival's SQLSTATE per statement (null: none).
 *
 * @param  list<string>  $steps
 * @return array{runs: int, refused: string|null, rival: list<string|null>}
 */
function rialoRace(Closure $request, array $steps): array
{
    $other = rialoSession();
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
    $script = implode('; ', ['BEGIN', "SET LOCAL lock_timeout = '20s'", $first, 'SELECT pg_advisory_xact_lock('.RIALO_MARK.')', $wait, ...$steps, 'COMMIT']);
    expect(pg_send_query($other, $script))->toBeTrue();

    $runs = 0;
    DB::listen(function (QueryExecuted $query) use (&$runs): void {
        if (str_contains($query->sql, "current_setting('transaction_isolation')")) {
            $runs++;
        }
    });
    $ready = true;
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
            SQL, RIALO_MARK));
    } catch (QueryException) {
        $ready = false;
    }
    expect($ready)->toBeTrue();
    $refused = null;
    try {
        $request();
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

it('waits once on a writer that takes the order first and adds an adjustment, then refuses one that would go below zero', function (): void {
    $staff = rialoStaff();
    [$invoice, $ulid, $checkout] = rialoIssued($staff);

    $race = rialoRace(fn () => app(RequestAdjustment::class)->handle($staff, $ulid, -30_000, -3_000), [
        "SELECT id FROM billing_checkouts WHERE id = {$checkout} FOR UPDATE",
        rialoInsert('adjustment', $invoice, $checkout),
    ]);

    expect($race['runs'])->toBe(1)
        ->and($race['rival'])->toBe(array_fill(0, 7, null))
        ->and($race['refused'])->toBe(InvoiceRefused::BELOW_ZERO)
        ->and(DB::table('einvoices')->where('kind', 'adjustment')->pluck('adjust_net_vnd')->all())->toBe([-80_000])
        ->and(DB::table('audit_logs')->where('action', 'billing.invoice.adjustment_requested')->count())->toBe(0);
});

it('requests an adjustment again when PostgreSQL fails it on a deadlock with a writer that took the invoice before its order', function (): void {
    $staff = rialoStaff();
    [$invoice, $ulid, $checkout] = rialoIssued($staff);

    $race = rialoRace(fn () => app(RequestAdjustment::class)->handle($staff, $ulid, -30_000, -3_000), [
        "SELECT id FROM einvoices WHERE id = {$invoice} FOR UPDATE",
        "SELECT id FROM billing_checkouts WHERE id = {$checkout} FOR UPDATE",
        rialoInsert('adjustment', $invoice, $checkout),
    ]);

    expect($race['runs'])->toBe(2)
        ->and($race['rival'])->toBe(array_fill(0, 8, null))
        ->and($race['refused'])->toBe(InvoiceRefused::BELOW_ZERO)
        ->and(DB::table('einvoices')->where('kind', 'adjustment')->pluck('adjust_net_vnd')->all())->toBe([-80_000]);
});

it('refuses a second replacement of one invoice after waiting once on the writer that added the first', function (): void {
    $staff = rialoStaff();
    [$invoice, $ulid, $checkout] = rialoIssued($staff);

    $race = rialoRace(fn () => app(RequestReplacement::class)->handle($staff, $ulid), [
        "SELECT id FROM billing_checkouts WHERE id = {$checkout} FOR UPDATE",
        rialoInsert('replacement', $invoice, $checkout),
    ]);

    expect($race['runs'])->toBe(1)
        ->and($race['rival'])->toBe(array_fill(0, 7, null))
        ->and($race['refused'])->toBe(InvoiceRefused::ALREADY_REPLACED)
        ->and(DB::table('einvoices')->where('kind', 'replacement')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'billing.invoice.replacement_requested')->count())->toBe(0);
});

it('lets one of two staff withdrawing one request at once win: the other waits once, then is refused', function (): void {
    $staff = rialoStaff();
    [, $ulid, $checkout] = rialoIssued($staff);
    $adjustment = app(RequestAdjustment::class)->handle($staff, $ulid, -30_000, -3_000);

    $race = rialoRace(fn () => app(WithdrawInvoiceRequest::class)->handle($staff, $adjustment, 'Nhập nhầm số tiền'), [
        "SELECT id FROM billing_checkouts WHERE id = {$checkout} FOR UPDATE",
        "UPDATE einvoices SET status = 'failed' WHERE ulid = '{$adjustment}'",
    ]);

    expect($race['runs'])->toBe(1)
        ->and($race['rival'])->toBe(array_fill(0, 7, null))
        ->and($race['refused'])->toBe(InvoiceRefused::NOT_WITHDRAWABLE)
        ->and(DB::table('einvoices')->where('ulid', $adjustment)->value('status'))->toBe('failed')
        ->and(DB::table('audit_logs')->where('action', 'billing.invoice.withdrawn')->count())->toBe(0);
});
