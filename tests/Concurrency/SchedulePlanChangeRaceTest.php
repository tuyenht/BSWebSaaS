<?php

use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SchedulePlanChange;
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
 * A move down from the next period (SchedulePlanChange) and the payment of a move up (ConfirmPayment) on
 * the same subscription at the same moment, from two connections: the rival, a PHP process of its own,
 * runs one of them whole and holds its transaction open just before the commit; ours starts then, waits
 * on the subscription the rival holds, and reads what it committed. Neither deadlocks:
 *  - the move up paid first: the move down, priced from the plan read before, is refused (plan_changed);
 *  - the move down written first: the move up is applied and drops it.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival is about to commit (an advisory mark it takes then). Each side gives up after 20 s.
 */

const NXR_MARK = 7_204_822;

const NXR_SITE = 'SITEA000000000000000000001';

beforeEach(function (): void {
    nxrReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    DB::connection('pgsql_admin')->table('plans')->whereIn('key', ['lpk', 'biz', 'ind'])->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
});

afterEach(function (): void {
    nxrReset();
});

function nxrReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

/** Staff, website 1 on biz bought and paid, and a move up to ind waiting for payment. */
function nxrUpgradeWaiting(): array
{
    $staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    $staff = $staff->fresh() ?? $staff;
    $bought = app(OpenCheckout::class)->plan($staff, NXR_SITE, 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
    expect(app(ConfirmPayment::class)->handle($staff, $bought->ulid, $bought->amountVnd, 'FTNXR1', now())->result)->toBe(ConfirmedPayment::APPLIED);

    return [$staff, app(ChangeSitePlan::class)->plan($staff, NXR_SITE, 'plan.ind', 'https://a.test/admin/thanh-toan')];
}

/**
 * The rival: boots the application and, as user $argv[3], either confirms checkout $argv[4] for $argv[5]
 * đồng with reference $argv[6] (`confirm`), or moves website $argv[4] down to plan.lpk from the next
 * period (`schedule`). Just before its transaction commits what it came for, it takes the mark $argv[7]
 * and waits until another session waits on it; prints what it got.
 */
const NXR_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $mode, $user, $target, $vnd, $ref, $mark] = $argv;
    $held = false;
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$held, $mode, $target, $mark): void {
        $db = Illuminate\Support\Facades\DB::connection();
        $done = $mode === 'confirm'
            ? $db->table('billing_checkouts')->where('ulid', $target)->value('status') === 'paid'
            : $db->table('subscriptions')->where('site_id', 1)->whereNotNull('next_item_id')->exists();
        if ($held || ! $done) {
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
    $actor = App\Modules\Identity\Models\User::query()->findOrFail((int) $user);
    try {
        if ($mode === 'confirm') {
            echo json_encode(['result' => app(App\Modules\Billing\Actions\ConfirmPayment::class)->handle($actor, $target, (int) $vnd, $ref, now())->result, 'held' => $held]);
        } else {
            echo json_encode(['next' => app(App\Modules\Billing\Actions\SchedulePlanChange::class)->plan($actor, $target, 'plan.lpk')->itemId, 'held' => $held]);
        }
    } catch (App\Modules\Billing\Exceptions\CheckoutRefused $e) {
        echo json_encode(['refused' => $e->reason, 'held' => $held]);
    }
    PHP;

/**
 * Runs the rival ($args after the base path) and, once it is about to commit, $ours here.
 *
 * @param  list<string>  $args
 * @return array{ours: mixed, refused: CheckoutRefused|null, rival: mixed}
 */
function nxrRace(array $args, Closure $ours): array
{
    $rival = new Process([PHP_BINARY, '-r', NXR_RIVAL, '--', base_path(), ...$args, (string) NXR_MARK]);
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
                SQL, NXR_MARK));
        } catch (QueryException $e) {
            $rival->wait();

            throw new RuntimeException('The rival never came to its commit: '.$rival->getOutput().$rival->getErrorOutput(), 0, $e);
        }
        $result = $refused = null;
        try {
            $result = $ours();
        } catch (CheckoutRefused $e) {
            $refused = $e;
        }
        $rival->wait();
    } finally {
        if ($rival->isRunning()) {
            $rival->stop(0);
        }
    }

    return ['ours' => $result, 'refused' => $refused, 'rival' => json_decode($rival->getOutput(), true) ?? $rival->getOutput().$rival->getErrorOutput()];
}

function nxrItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

it('refuses a move down from the next period priced from the plan a move up paid at the same moment replaced', function (): void {
    /** @var OpenedCheckout $upgrade */
    [$staff, $upgrade] = nxrUpgradeWaiting();

    $race = nxrRace(['confirm', (string) $staff->getKey(), $upgrade->ulid, (string) $upgrade->amountVnd, 'FTNXR2'],
        fn () => app(SchedulePlanChange::class)->plan($staff, NXR_SITE, 'plan.lpk'));

    $sub = DB::table('subscriptions')->where('site_id', 1)->first(['item_id', 'next_item_id', 'next_cycle']);
    expect($race['rival'])->toBe(['result' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::PLAN_CHANGED)
        ->and([(int) $sub->item_id, $sub->next_item_id, $sub->next_cycle])->toBe([nxrItem('plan.ind'), null, null])
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.next_set')->count())->toBe(0);
});

it('applies a move up paid at the same moment a move down from the next period is written, dropping it', function (): void {
    /** @var OpenedCheckout $upgrade */
    [$staff, $upgrade] = nxrUpgradeWaiting();

    $race = nxrRace(['schedule', (string) $staff->getKey(), NXR_SITE, '0', '-'],
        fn () => app(ConfirmPayment::class)->handle($staff, $upgrade->ulid, $upgrade->amountVnd, 'FTNXR3', now()));

    $sub = DB::table('subscriptions')->where('site_id', 1)->first(['item_id', 'next_item_id', 'next_cycle']);
    $changed = json_decode(DB::table('audit_logs')->where('action', 'billing.subscription.changed')->value('meta'), true);
    expect($race['rival'])->toBe(['next' => nxrItem('plan.lpk'), 'held' => true])
        ->and($race['refused'])->toBeNull()
        ->and($race['ours']?->result)->toBe(ConfirmedPayment::APPLIED)
        ->and([(int) $sub->item_id, $sub->next_item_id, $sub->next_cycle])->toBe([nxrItem('plan.ind'), null, null])
        ->and($changed['dropped_next'])->toBe(['item' => nxrItem('plan.lpk'), 'cycle' => null]);
});
