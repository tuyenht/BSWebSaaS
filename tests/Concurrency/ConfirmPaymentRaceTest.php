<?php

use App\Modules\Billing\Actions\ChangeSitePlan;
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
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
 * Two staff members confirming a payment at the same moment, for the same order or the same transfer: two
 * real ConfirmPayment calls, the rival in a PHP process of its own (its own app_user session), ours here.
 * The rival runs the whole confirm (every lock, the payment, the plan, the invoice) and holds its
 * transaction open just before the commit; ours starts then, waits on the first lock the rival holds, and
 * reads what the rival committed:
 *  - the same transfer on the same order: «đã áp dụng», nothing written twice (one invoice, one plan
 *    change, one running subscription, no transfer item);
 *  - another transfer on the same order: the money waits for staff as a transfer item; the order keeps the
 *    first transfer;
 *  - the same transfer on another order: refused in plain words naming the order it paid, never a raw
 *    23505;
 *  - the same transfer on the same plan change: applied once; the second confirm, which read the plan
 *    before the first moved it, reads it as applied, never as a failure to try again.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival is about to commit (an advisory mark it takes then), so no sleep decides the order. Each side gives
 * up after 20 s, so a test that goes wrong fails instead of hanging.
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

/**
 * The rival: a PHP process of its own that boots the application and confirms checkout $argv[3] with
 * $argv[4] đồng and reference $argv[5] as user $argv[2]. Just before its transaction commits (the checkout
 * paid in it), it takes the mark $argv[6] and waits until another session waits on it; prints what it got.
 */
const CPR_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $user, $ulid, $vnd, $ref, $mark] = $argv;
    $held = false;
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$held, $ulid, $mark): void {
        $db = Illuminate\Support\Facades\DB::connection();
        if ($held || $db->table('billing_checkouts')->where('ulid', $ulid)->value('status') !== 'paid') {
            return;
        }
        $held = true;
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
    try {
        $done = app(App\Modules\Billing\Actions\ConfirmPayment::class)
            ->handle(App\Modules\Identity\Models\User::query()->findOrFail((int) $user), $ulid, (int) $vnd, $ref, now());
        echo json_encode(['result' => $done->result, 'held' => $held]);
    } catch (App\Modules\Billing\Exceptions\CheckoutRefused $e) {
        echo json_encode(['refused' => $e->reason, 'held' => $held]);
    }
    PHP;

/**
 * Confirms $ref on $ours while the rival confirms $theirRef on $theirs, each for the amount due.
 *
 * @return array{done: ConfirmedPayment|null, refused: CheckoutRefused|null, rival: mixed}
 */
function cprRace(User $staff, OpenedCheckout $theirs, string $theirRef, OpenedCheckout $ours, string $ref): array
{
    $rival = new Process([PHP_BINARY, '-r', CPR_RIVAL, '--', base_path(), (string) $staff->getKey(), $theirs->ulid, (string) $theirs->amountVnd, $theirRef, (string) CPR_MARK]);
    $rival->setTimeout(60);
    $rival->start();
    try {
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
                    RAISE EXCEPTION 'the rival never came to its commit';
                END $$
                SQL, CPR_MARK));
        } catch (QueryException $e) {
            $rival->wait();

            throw new RuntimeException('The rival never came to its commit: '.$rival->getOutput().$rival->getErrorOutput(), 0, $e);
        }
        $done = $refused = null;
        try {
            $done = app(ConfirmPayment::class)->handle($staff, $ours->ulid, $ours->amountVnd, $ref, now());
        } catch (CheckoutRefused $e) {
            $refused = $e;
        }
        $rival->wait();
    } finally {
        if ($rival->isRunning()) {
            $rival->stop(0);
        }
    }

    return ['done' => $done, 'refused' => $refused, 'rival' => json_decode($rival->getOutput(), true) ?? $rival->getOutput().$rival->getErrorOutput()];
}

/** The rows a confirm writes once: invoices, plan changes, running subscriptions, paid Audit lines. */
function cprWritten(): array
{
    return [
        'invoices' => DB::table('einvoices')->count(),
        'plan_changes' => DB::table('tenant_history')->where('kind', 'plan_changed')->count(),
        'running' => DB::table('subscriptions')->where('status', 'active')->count(),
        'paid' => DB::table('audit_logs')->where('action', 'billing.checkout.paid')->count(),
    ];
}

it('answers the same transfer confirmed twice at once as applied already, and writes nothing the second time', function (): void {
    $staff = cprStaff();
    $opened = cprOpen($staff, 'SITEA000000000000000000001');

    $race = cprRace($staff, $opened, 'FT777', $opened, ' ft 777 ');

    expect($race['rival'])->toBe(['result' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['refused'])->toBeNull()
        ->and($race['done']?->result)->toBe(ConfirmedPayment::ALREADY_APPLIED)
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('gateway_ref'))->toBe('FT777')
        ->and(cprWritten())->toBe(['invoices' => 1, 'plan_changes' => 1, 'running' => 1, 'paid' => 1])
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});

it('records another transfer confirmed at the same moment on an order paid meanwhile, for staff', function (): void {
    $staff = cprStaff();
    $opened = cprOpen($staff, 'SITEA000000000000000000001');

    $race = cprRace($staff, $opened, 'FT777', $opened, 'FT888');

    expect($race['rival'])->toBe(['result' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['done']?->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_checkouts')->where('ulid', $opened->ulid)->value('gateway_ref'))->toBe('FT777')
        ->and(DB::table('billing_attention_items')->get(['kind', 'bank_ref', 'received_vnd'])->map(fn (object $r): array => (array) $r)->all())
        ->toBe([['kind' => 'transfer', 'bank_ref' => 'FT888', 'received_vnd' => $opened->amountVnd]])
        ->and(cprWritten())->toBe(['invoices' => 1, 'plan_changes' => 1, 'running' => 1, 'paid' => 1]);
});

it('refuses a transfer confirmed on two orders at the same moment on the second, naming the first', function (): void {
    $staff = cprStaff();
    $first = cprOpen($staff, 'SITEA000000000000000000001');
    siteBToSecondCustomer();                                                        // one customer, one website waiting for payment
    $second = cprOpen($staff, 'SITEB000000000000000000001');

    $race = cprRace($staff, $first, 'FT777', $second, 'ft777');

    expect($race['rival'])->toBe(['result' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::REFERENCE_USED)
        ->and($race['refused']?->text())->toContain($first->code)
        ->and(DB::table('billing_checkouts')->where('ulid', $second->ulid)->value('status'))->toBe('open')
        ->and(DB::table('subscriptions')->where('site_id', 2)->value('status'))->toBe('pending')
        ->and(cprWritten())->toBe(['invoices' => 1, 'plan_changes' => 1, 'running' => 1, 'paid' => 1])
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});

it('applies a plan change confirmed twice at once exactly once, the second reading it as applied', function (): void {
    DB::connection('pgsql_admin')->table('plans')->where('key', 'ind')->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    $staff = cprStaff();
    $bought = cprOpen($staff, 'SITEA000000000000000000001');
    expect(app(ConfirmPayment::class)->handle($staff, $bought->ulid, $bought->amountVnd, 'FT100', now())->result)->toBe(ConfirmedPayment::APPLIED);
    $change = app(ChangeSitePlan::class)->plan($staff, 'SITEA000000000000000000001', 'plan.ind', 'https://a.test/admin/thanh-toan');

    $race = cprRace($staff, $change, 'FT778', $change, 'ft 778');

    expect($race['rival'])->toBe(['result' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['refused'])->toBeNull()
        ->and($race['done']?->result)->toBe(ConfirmedPayment::ALREADY_APPLIED)
        ->and(DB::table('subscriptions')->where('site_id', 1)->value('item_id'))->toBe(DB::table('billing_items')->where('code', 'plan.ind')->value('id'))
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.changed')->count())->toBe(1)
        ->and(cprWritten())->toBe(['invoices' => 2, 'plan_changes' => 2, 'running' => 1, 'paid' => 2])
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});
