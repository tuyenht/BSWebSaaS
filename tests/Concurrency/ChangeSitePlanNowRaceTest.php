<?php

use App\Modules\Billing\Actions\ChangeSitePlan;
use App\Modules\Billing\Actions\ChangeSitePlanNow;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\RollPeriod;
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
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * A staff change applied now (ChangeSitePlanNow) against the writers that meet it on the same subscription
 * at the same moment, from two connections: the rival, a PHP process of its own, runs one of them whole and
 * holds its transaction open just before the commit; ours starts then, waits on the subscription the rival
 * holds, and reads what it committed. Neither deadlocks, and nothing is applied to a plan it was not
 * priced for:
 *  - a move up paid first: the staff change, read from the plan it replaced, is refused (plan_changed);
 *  - the staff change first: the payment of the move up it cancelled, read from the plan it replaced, writes
 *    nothing (not_applied, staff confirm again) and, confirmed again, is only recorded for staff;
 *  - the roll moving an unpaid period past due first: the staff change is refused (plan_not_running);
 *  - the staff change in the last moments of the period: the roll, which read the plan before it
 *    committed, leaves it to the next pass, which moves the new plan past due.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival is about to commit (an advisory mark it takes then). Each side gives up after 20 s.
 */

const SNR_MARK = 7_204_871;

const SNR_SITE = 'SITEA000000000000000000001';

beforeEach(function (): void {
    snrReset();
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
    snrReset();
});

function snrReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function snrStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function snrItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** Staff, website 1 on biz bought and paid, and a move up to ind waiting for payment. */
function snrUpgradeWaiting(): array
{
    $staff = snrStaff();
    $bought = app(OpenCheckout::class)->plan($staff, SNR_SITE, 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
    expect(app(ConfirmPayment::class)->handle($staff, $bought->ulid, $bought->amountVnd, 'FTSNR1', now())->result)->toBe(ConfirmedPayment::APPLIED);

    return [$staff, app(ChangeSitePlan::class)->plan($staff, SNR_SITE, 'plan.ind', 'https://a.test/admin/thanh-toan')];
}

/** Website 1 on plan.biz, active, its period a month long ending at $end (SQL); its id. */
function snrRunning(string $end): int
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => (int) DB::table('billing_items')->where('code', 'plan.biz')->value('plan_id')]);

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => snrItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'status' => 'active',
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', snrItem('plan.biz'))->whereRaw('effective_from <= clock_timestamp()')
            ->orderByDesc('effective_from')->orderByDesc('id')->value('id'),
        'current_period_start' => DB::raw("{$end} - interval '1 month'"), 'current_period_end' => DB::raw($end),
    ]);
}

/**
 * The rival: boots the application and, as user $argv[3], either confirms checkout $argv[4] for $argv[5]
 * đồng with reference $argv[6] (`confirm`), moves website 1 to plan.lpk now (`now`), or rolls subscription
 * $argv[4] (`roll`). Just before its transaction commits what it came for, it takes the mark $argv[7] and
 * waits until another session waits on it; prints what it got.
 */
const SNR_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $mode, $user, $target, $vnd, $ref, $mark] = $argv;
    $held = false;
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$held, $mode, $target, $mark): void {
        $db = Illuminate\Support\Facades\DB::connection();
        $done = match ($mode) {
            'confirm' => $db->table('billing_checkouts')->where('ulid', $target)->value('status') === 'paid',
            'now' => $db->table('subscriptions')->where('site_id', 1)
                ->where('item_id', $db->table('billing_items')->where('code', 'plan.lpk')->value('id'))->exists(),
            default => $db->table('subscriptions')->where('id', (int) $target)->where('status', 'past_due')->exists(),
        };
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
    try {
        echo json_encode(match ($mode) {
            'confirm' => ['result' => app(App\Modules\Billing\Actions\ConfirmPayment::class)
                ->handle(App\Modules\Identity\Models\User::query()->findOrFail((int) $user), $target, (int) $vnd, $ref, now())->result, 'held' => $held],
            'now' => ['item' => app(App\Modules\Billing\Actions\ChangeSitePlanNow::class)
                ->handle(App\Modules\Identity\Models\User::query()->findOrFail((int) $user), $target, ['plan' => 'plan.lpk'], 'Hạ gói ngay theo ý khách')['item'], 'held' => $held],
            default => ['rolled' => app(App\Modules\Billing\Actions\RollPeriod::class)->handle((int) $target)['outcome'] ?? null, 'held' => $held],
        });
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
function snrRace(array $args, Closure $ours): array
{
    $rival = new Process([PHP_BINARY, '-r', SNR_RIVAL, '--', base_path(), ...$args, (string) SNR_MARK]);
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
                SQL, SNR_MARK));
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

it('refuses a staff change now read from the plan a move up paid at the same moment replaced', function (): void {
    /** @var OpenedCheckout $upgrade */
    [$staff, $upgrade] = snrUpgradeWaiting();

    $race = snrRace(['confirm', (string) $staff->getKey(), $upgrade->ulid, (string) $upgrade->amountVnd, 'FTSNR2'],
        fn () => app(ChangeSitePlanNow::class)->handle($staff, SNR_SITE, ['plan' => 'plan.lpk'], 'Hạ gói ngay theo ý khách'));

    expect($race['rival'])->toBe(['result' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::PLAN_CHANGED)
        ->and((int) DB::table('subscriptions')->where('site_id', 1)->value('item_id'))->toBe(snrItem('plan.ind'))
        ->and((int) DB::table('sites')->where('id', 1)->value('plan_id'))->toBe((int) DB::table('billing_items')->where('code', 'plan.ind')->value('plan_id'))
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.changed_now')->count())->toBe(0);
});

it('applies nothing of a move up paid at the same moment a staff change now cancels it, and only records it for staff once confirmed again', function (): void {
    /** @var OpenedCheckout $upgrade */
    [$staff, $upgrade] = snrUpgradeWaiting();

    $race = snrRace(['now', (string) $staff->getKey(), SNR_SITE, '0', '-'],
        fn () => app(ConfirmPayment::class)->handle($staff, $upgrade->ulid, $upgrade->amountVnd, 'FTSNR3', now()));

    $raced = DB::table('billing_checkouts')->where('ulid', $upgrade->ulid)->first(['status', 'attention', 'received_vnd']);
    $again = app(ConfirmPayment::class)->handle($staff, $upgrade->ulid, $upgrade->amountVnd, 'FTSNR3', now());
    $checkout = DB::table('billing_checkouts')->where('ulid', $upgrade->ulid)->first(['status', 'attention']);
    expect($race['rival'])->toBe(['item' => snrItem('plan.lpk'), 'held' => true])
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::NOT_APPLIED)
        ->and([$raced->status, $raced->attention, $raced->received_vnd])->toBe(['cancelled', null, null])
        ->and($again->result)->toBe(ConfirmedPayment::RECORDED)
        ->and([$checkout->status, $checkout->attention])->toBe(['cancelled', 'paid_cancelled'])
        ->and((int) DB::table('subscriptions')->where('site_id', 1)->value('item_id'))->toBe(snrItem('plan.lpk'))
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.changed')->count())->toBe(0);
});

it('refuses a staff change now while the roll moves the unpaid period past due', function (): void {
    $staff = snrStaff();
    $sub = snrRunning("now() - interval '1 minute'");

    $race = snrRace(['roll', '0', (string) $sub, '0', '-'],
        fn () => app(ChangeSitePlanNow::class)->handle($staff, SNR_SITE, ['plan' => 'plan.lpk'], 'Hạ gói ngay theo ý khách'));

    expect($race['rival'])->toBe(['rolled' => RollPeriod::PAST_DUE, 'held' => true])
        ->and($race['refused']?->reason)->toBe(CheckoutRefused::PLAN_NOT_RUNNING)
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['status', 'item_id']))->toEqual((object) ['status' => 'past_due', 'item_id' => snrItem('plan.biz')])
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.changed_now')->count())->toBe(0);
});

it('leaves to its next pass a plan staff changed in the last moments of its period, which then falls past due on the new plan', function (): void {
    $staff = snrStaff();
    // the change is written before the period ends, the roll's transaction opens after it
    $sub = snrRunning("clock_timestamp() + interval '8 seconds'");

    $race = snrRace(['now', (string) $staff->getKey(), SNR_SITE, '0', '-'], function () use ($sub): ?array {
        for ($i = 0; $i < 200 && ! DB::scalar('select current_period_end <= clock_timestamp() from subscriptions where id = ?', [$sub]); $i++) {
            usleep(50_000);
        }

        return app(RollPeriod::class)->handle($sub);
    });
    $next = app(RollPeriod::class)->handle($sub);

    expect($race['rival'])->toBe(['item' => snrItem('plan.lpk'), 'held' => true])
        ->and($race['ours'])->toBeNull()
        ->and($next['outcome'] ?? null)->toBe(RollPeriod::PAST_DUE)
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['status', 'item_id']))->toEqual((object) ['status' => 'past_due', 'item_id' => snrItem('plan.lpk')])
        ->and((int) DB::table('sites')->where('id', 1)->value('plan_id'))->toBe((int) DB::table('billing_items')->where('code', 'plan.lpk')->value('plan_id'));
});
