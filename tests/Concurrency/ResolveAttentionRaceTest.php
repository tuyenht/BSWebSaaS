<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\ResolveAttentionItem;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\OpenedCheckout;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use Symfony\Component\Process\Process;

/*
 * Staff resolving a transfer waiting in the attention queue while another staff member, or a payment, moves
 * or resolves the same transfer, or another transfer of the same cancelled order:
 *  - two real Actions, the rival in a PHP process of its own (its own app_user session) that does all its
 *    work and holds its transaction open just before the commit; ours starts then, waits on the first lock
 *    the rival holds, and reads what the rival committed. A move and a refund of the two transfers of one
 *    cancelled order settle that order's «paid_cancelled» once both are resolved, whichever commits first
 *    (the move locks the order its transfer waits on in the checkout stage); a transfer moved or dismissed
 *    meanwhile is never refunded or moved again (already_resolved);
 *  - a writer that takes the transfer item before the reference lock, written by hand on a second session
 *    (a raw rival): it deadlocks with a resolve, PostgreSQL fails the resolve (40P01), and BillingLocks runs
 *    it again, which then reads the move the rival committed. A rival that takes the reference lock first,
 *    as every Billing Action does, never deadlocks with it: the resolve waits once and runs once.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival holds a mark it takes when ready, so no sleep decides the order. Each side gives up after 20 s.
 */

const RAR_MARK = 7_204_815;

beforeEach(function (): void {
    rarReset();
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
    rarReset();
});

function rarReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function rarStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function rarPlan(User $staff): OpenedCheckout
{
    return app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
}

/**
 * Website A's cancelled order with one transfer item per [reference => amount] (the order's own amount when
 * null), then a new order of website A waiting for payment: [the cancelled one, the new one].
 *
 * @param  array<string, int|null>  $transfers
 * @return array{OpenedCheckout, OpenedCheckout}
 */
function rarCancelledThenNew(User $staff, array $transfers): array
{
    $old = rarPlan($staff);
    app(CancelCheckout::class)->handle($staff, $old->ulid);
    foreach ($transfers as $ref => $vnd) {
        app(ConfirmPayment::class)->handle($staff, $old->ulid, $vnd ?? $old->amountVnd, $ref, now());
    }

    return [$old, rarPlan($staff)];
}

function rarItem(string $ref): string
{
    return (string) DB::table('billing_attention_items')->where('bank_ref', $ref)->value('ulid');
}

/** @return array{string|null, bool} the order's attention, and whether it is settled */
function rarAttention(OpenedCheckout $opened): array
{
    $row = DB::table('billing_checkouts')->where('ulid', $opened->ulid)->first(['attention', 'attention_resolved_at']);

    return [$row->attention, $row->attention_resolved_at !== null];
}

/**
 * The rival: a PHP process of its own that boots the application and, as user $argv[3], runs ResolveAttentionItem
 * $argv[4] (refund, dismiss or move) on item $argv[5] (move: to checkout $argv[6]; dismiss: with note $argv[6]).
 * Just before its transaction commits it takes the mark $argv[2] and waits until another session waits on it;
 * prints what it got.
 */
const RAR_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $mark, $user, $kind, $item, $extra] = $argv;
    $armed = $held = false;
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$armed, &$held, $mark): void {
        if (! $armed || $held) {
            return;
        }
        $held = true;
        $db = Illuminate\Support\Facades\DB::connection();
        $db->select('select pg_advisory_xact_lock(?)', [(int) $mark]);
        $db->statement(<<<'SQL'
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
    });
    $staff = App\Modules\Identity\Models\User::query()->findOrFail((int) $user);
    $resolve = app(App\Modules\Billing\Actions\ResolveAttentionItem::class);
    try {
        $armed = true;
        $done = match ($kind) {
            'refund' => $resolve->refund($staff, $item),
            'dismiss' => $resolve->dismiss($staff, $item, $extra),
            'move' => $resolve->move($staff, $item, $extra, now())->result,
        };
        echo json_encode(['done' => $done, 'held' => $held]);
    } catch (App\Modules\Billing\Exceptions\CheckoutRefused $e) {
        echo json_encode(['refused' => $e->reason, 'held' => $held]);
    }
    PHP;

/** Waits until another session holds the mark (the rival is ready); false after 20 s. */
function rarWaitForMark(): bool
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
            SQL, RAR_MARK));
    } catch (QueryException) {
        return false;
    }

    return true;
}

/**
 * Runs $ours while the rival runs ResolveAttentionItem $kind on $item ($extra: the move's checkout or the
 * dismissal's note), held just before its commit.
 *
 * @return array{ours: mixed, refused: CheckoutRefused|null, rival: mixed}
 */
function rarRace(User $staff, string $kind, string $item, string $extra, Closure $ours): array
{
    $rival = new Process([PHP_BINARY, '-r', RAR_RIVAL, '--', base_path(), (string) RAR_MARK, (string) $staff->getKey(), $kind, $item, $extra]);
    $rival->setTimeout(60);
    $rival->start();
    try {
        if (! rarWaitForMark()) {
            $rival->wait();

            throw new RuntimeException('The rival never got ready: '.$rival->getOutput().$rival->getErrorOutput());
        }
        $done = $refused = null;
        try {
            $done = $ours();
        } catch (CheckoutRefused $e) {
            $refused = $e;
        }
        $rival->wait();
    } finally {
        if ($rival->isRunning()) {
            $rival->stop(0);
        }
    }

    return ['ours' => $done, 'refused' => $refused, 'rival' => json_decode($rival->getOutput(), true) ?? $rival->getOutput().$rival->getErrorOutput()];
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function rarSession(): Connection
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
 * A cancelled service order of 110 000 ₫ of website A with «paid_cancelled» and one transfer of 110 000 ₫
 * with reference $ref waiting on it, and an open service order of 110 000 ₫ of the same customer: [the
 * transfer item's id, the open order's id].
 *
 * @return array{int, int}
 */
function rarServiceTransfer(User $staff, string $ref): array
{
    $item = (int) DB::table('billing_items')->insertGetId([
        'code' => 'rar.'.Str::lower(Str::random(10)), 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site',
    ]);
    $open = fn (): int => DB::transaction(function () use ($item): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1,
            'purpose' => 'service', 'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1,
            'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'label' => 'Dịch vụ', 'quantity' => 1, 'unit_price_vnd' => 100_000,
            'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
    $source = $open();
    DB::table('billing_checkouts')->where('id', $source)->update(['status' => 'cancelled']);
    DB::table('billing_checkouts')->where('id', $source)->update(['attention' => 'paid_cancelled']);
    $itemId = (int) DB::table('billing_attention_items')->insertGetId([
        'ulid' => (string) Str::ulid(), 'checkout_id' => $source, 'kind' => 'transfer', 'gateway' => 'self',
        'received_vnd' => 110_000, 'bank_ref' => $ref, 'created_by' => $staff->id,
    ]);

    return [$itemId, $open()];
}

/**
 * Refunds item $itemId as $staff while a raw rival on a second session runs $steps (SQL statements), with the
 * mark taken after its first statement and, after the second, a wait until another session waits on it. How
 * many times BillingLocks ran the refund, and what the refund and the rival ended with.
 *
 * @param  list<string>  $steps  the rival's statements: [first, then the rest after the mark and the wait]
 * @return array{runs: int, refused: CheckoutRefused|null, rival: list<string|null>}
 */
function rarRawRace(User $staff, int $itemId, array $steps): array
{
    $other = rarSession();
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
    $script = implode('; ', ['BEGIN', "SET LOCAL lock_timeout = '20s'", $first, 'SELECT pg_advisory_xact_lock('.RAR_MARK.')', $wait, ...$steps, 'COMMIT']);
    expect(pg_send_query($other, $script))->toBeTrue();

    $runs = 0;
    DB::listen(function (QueryExecuted $query) use (&$runs): void {
        if (str_contains($query->sql, "current_setting('transaction_isolation')")) {
            $runs++;
        }
    });
    expect(rarWaitForMark())->toBeTrue();
    $refused = null;
    try {
        app(ResolveAttentionItem::class)->refund($staff, (string) DB::table('billing_attention_items')->where('id', $itemId)->value('ulid'), 'Đã hoàn');
    } catch (CheckoutRefused $e) {
        $refused = $e;
    }

    $errors = [];
    while (($result = pg_get_result($other)) !== false) {
        $errors[] = pg_result_error_field($result, PGSQL_DIAG_SQLSTATE) ?: null;
    }
    pg_close($other);

    return ['runs' => $runs, 'refused' => $refused, 'rival' => $errors];
}

it('settles a cancelled order once its two transfers are resolved at the same moment, one moved and one refunded', function (): void {
    $staff = rarStaff();
    [$old, $new] = rarCancelledThenNew($staff, ['FTA' => null, 'FTB' => 20_000]);

    // the rival refunds FTB and holds its commit; ours moves FTA and waits on the cancelled order
    $race = rarRace($staff, 'refund', rarItem('FTB'), '', fn () => app(ResolveAttentionItem::class)->move($staff, rarItem('FTA'), $new->ulid, now()));

    expect($race['rival'])->toBe(['done' => false, 'held' => true])
        ->and($race['ours']?->result)->toBe(ConfirmedPayment::APPLIED)
        ->and(DB::table('billing_attention_items')->orderBy('id')->pluck('resolution')->all())->toBe(['moved', 'refunded'])
        ->and(rarAttention($old))->toBe(['paid_cancelled', true])
        ->and(DB::table('audit_logs')->where('action', 'billing.checkout.attention_resolved')->count())->toBe(1);
});

it('refuses to refund a transfer that staff move at the same moment, once the move commits', function (): void {
    $staff = rarStaff();
    [$old, $new] = rarCancelledThenNew($staff, ['FTA' => null]);

    $race = rarRace($staff, 'move', rarItem('FTA'), $new->ulid, fn () => app(ResolveAttentionItem::class)->refund($staff, rarItem('FTA')));

    expect($race['rival'])->toBe(['done' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::ALREADY_RESOLVED)
        ->and(DB::table('billing_attention_items')->value('resolution'))->toBe('moved')
        ->and(DB::table('billing_checkouts')->where('ulid', $new->ulid)->value('status'))->toBe('paid')
        ->and(rarAttention($old))->toBe(['paid_cancelled', true])
        ->and(DB::table('audit_logs')->where('action', 'billing.attention_item.resolved')->count())->toBe(1);
});

it('refuses to move a transfer that staff refund or dismiss at the same moment, even with a note, once theirs commits', function (string $kind, string $resolution): void {
    $staff = rarStaff();
    [, $new] = rarCancelledThenNew($staff, ['FTA' => null]);

    $race = rarRace($staff, $kind, rarItem('FTA'), 'Ghi nhầm', fn () => app(ResolveAttentionItem::class)->move($staff, rarItem('FTA'), $new->ulid, now(), 'Chuyển sang đơn mới'));

    expect($race['rival'])->toBe(['done' => true, 'held' => true])
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::ALREADY_RESOLVED)
        ->and(DB::table('billing_attention_items')->value('resolution'))->toBe($resolution)
        ->and(DB::table('billing_checkouts')->where('ulid', $new->ulid)->value('status'))->toBe('open');
})->with([
    'refunded' => ['refund', 'refunded'],
    'dismissed' => ['dismiss', 'dismissed'],
]);

it('runs a refund again when PostgreSQL fails it on a deadlock with a payment moving the same transfer, and then reads the move', function (): void {
    $staff = rarStaff();
    [$item, $target] = rarServiceTransfer($staff, 'FTDEAD');

    // the rival takes the item before the reference lock (the order no Billing Action takes): the refund waits
    // on the item, the rival's payment then waits on the reference lock the refund holds
    $race = rarRawRace($staff, $item, [
        "SELECT id FROM billing_attention_items WHERE id = {$item} FOR UPDATE",
        "UPDATE billing_checkouts SET status = 'paid', gateway_ref = 'FTDEAD', received_vnd = 110000, paid_at = now(), applied_at = now() WHERE id = {$target}",
        "UPDATE billing_attention_items SET resolution = 'moved', resolved_by = {$staff->id} WHERE id = {$item}",
    ]);

    expect($race['runs'])->toBe(2)
        ->and($race['rival'])->toBe(array_fill(0, 8, null))
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::ALREADY_RESOLVED)
        ->and(DB::table('billing_attention_items')->where('id', $item)->value('resolution'))->toBe('moved')
        ->and(DB::table('billing_checkouts')->where('id', $target)->value('gateway_ref'))->toBe('FTDEAD');
});

it('waits once, without a deadlock, on a payment that takes the reference lock before the transfer it moves', function (): void {
    $staff = rarStaff();
    [$item, $target] = rarServiceTransfer($staff, 'FTWAIT');

    $race = rarRawRace($staff, $item, [
        "SELECT pg_advisory_xact_lock(hashtextextended('billing_reference:self:FTWAIT', 0))",
        "SELECT id FROM billing_attention_items WHERE id = {$item} FOR UPDATE",
        "UPDATE billing_checkouts SET status = 'paid', gateway_ref = 'FTWAIT', received_vnd = 110000, paid_at = now(), applied_at = now() WHERE id = {$target}",
        "UPDATE billing_attention_items SET resolution = 'moved', resolved_by = {$staff->id} WHERE id = {$item}",
    ]);

    expect($race['runs'])->toBe(1)
        ->and($race['rival'])->toBe(array_fill(0, 9, null))
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::ALREADY_RESOLVED)
        ->and(DB::table('billing_attention_items')->where('id', $item)->value('resolution'))->toBe('moved');
});
