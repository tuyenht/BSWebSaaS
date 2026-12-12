<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Actions\SchedulePlanChange;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\ConfirmedPayment;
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
 * A running plan's renewal order against the writers that meet it on the same subscription or price at the
 * same moment, from two connections: the rival, a PHP process of its own, runs one of them whole and holds
 * its transaction open just before the commit; ours starts then, waits on what the rival holds, and reads
 * what it committed. Neither deadlocks:
 *  - the renewal paid first: a change of the next period is refused (renewal_paid);
 *  - the change of the next period written first: the renewal it cancelled, paid now, waits for staff;
 *  - the renewal opened first on a scheduled price for renewals: cancelling that price is refused until
 *    staff cancel the order.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival is about to commit (an advisory mark it takes then). Each side gives up after 20 s.
 */

const RNR_MARK = 7_204_861;

const RNR_SITE = 'SITEA000000000000000000001';

beforeEach(function (): void {
    rnrReset();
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
    rnrReset();
});

function rnrReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function rnrStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function rnrItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** Website 1 on plan.biz, active, its period ending in 5 days; its id. */
function rnrRunning(): int
{
    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rnrItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'status' => 'active',
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', rnrItem('plan.biz'))->whereRaw('effective_from <= clock_timestamp()')
            ->orderByDesc('effective_from')->orderByDesc('id')->value('id'),
        'current_period_start' => DB::raw("now() - interval '25 days'"), 'current_period_end' => DB::raw("now() + interval '5 days'"),
    ]);
}

/** The renewal order of subscription $sub: [reference, amount]. */
function rnrRenewal(int $sub): array
{
    $row = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->where('status', 'open')->first(['ulid', 'amount_vnd']);

    return [(string) $row->ulid, (int) $row->amount_vnd];
}

/**
 * The rival: boots the application and, as user $argv[3], either confirms checkout $argv[4] for $argv[5]
 * đồng with reference $argv[6] (`confirm`), moves website 1 down to plan.lpk from the next period
 * (`schedule`), or opens the renewal of subscription $argv[4] (`renew`). Just before its transaction commits
 * what it came for, it takes the mark $argv[7] and waits until another session waits on it; prints what it
 * got.
 */
const RNR_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $mode, $user, $target, $vnd, $ref, $mark] = $argv;
    $held = false;
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$held, $mode, $target, $mark): void {
        $db = Illuminate\Support\Facades\DB::connection();
        $done = match ($mode) {
            'confirm' => $db->table('billing_checkouts')->where('ulid', $target)->value('status') === 'paid',
            'schedule' => $db->table('subscriptions')->where('site_id', 1)->whereNotNull('next_item_id')->exists(),
            default => $db->table('billing_checkouts')->where('purpose', 'renew')->where('status', 'open')->exists(),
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
    $actor = App\Modules\Identity\Models\User::query()->findOrFail((int) $user);
    try {
        echo json_encode(match ($mode) {
            'confirm' => ['result' => app(App\Modules\Billing\Actions\ConfirmPayment::class)->handle($actor, $target, (int) $vnd, $ref)->result, 'held' => $held],
            'schedule' => ['next' => app(App\Modules\Billing\Actions\SchedulePlanChange::class)->plan($actor, 'SITEA000000000000000000001', 'plan.lpk')?->itemId, 'held' => $held],
            default => ['opened' => app(App\Modules\Billing\Actions\OpenRenewal::class)->handle((int) $target) !== null, 'held' => $held],
        });
    } catch (App\Modules\Billing\Exceptions\CheckoutRefused $e) {
        echo json_encode(['refused' => $e->reason, 'held' => $held]);
    }
    PHP;

/**
 * Runs the rival ($args after the base path) and, once it is about to commit, $ours here.
 *
 * @param  list<string>  $args
 * @return array{ours: mixed, refused: Throwable|null, rival: mixed}
 */
function rnrRace(array $args, Closure $ours): array
{
    $rival = new Process([PHP_BINARY, '-r', RNR_RIVAL, '--', base_path(), ...$args, (string) RNR_MARK]);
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
                SQL, RNR_MARK));
        } catch (QueryException $e) {
            $rival->wait();

            throw new RuntimeException('The rival never came to its commit: '.$rival->getOutput().$rival->getErrorOutput(), 0, $e);
        }
        $result = $refused = null;
        try {
            $result = $ours();
        } catch (CheckoutRefused|CatalogChangeRejected $e) {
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

it('refuses a change of the next period at the moment its renewal is paid', function (): void {
    $staff = rnrStaff();
    $sub = rnrRunning();
    app(OpenRenewal::class)->handle($sub);
    [$ulid, $amount] = rnrRenewal($sub);

    $race = rnrRace(['confirm', (string) $staff->getKey(), $ulid, (string) $amount, 'FTRNR1'],
        fn () => app(SchedulePlanChange::class)->plan($staff, RNR_SITE, 'plan.lpk'));

    expect($race['rival'])->toBe(['result' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['refused'] instanceof CheckoutRefused ? $race['refused']->reason : $race['refused'])->toBe(CheckoutRefused::RENEWAL_PAID)
        ->and(DB::table('subscriptions')->where('id', $sub)->value('next_item_id'))->toBeNull()
        ->and(DB::table('billing_checkouts')->where('ulid', $ulid)->value('status'))->toBe('paid');
});

it('has staff settle a renewal paid at the moment a change of the next period cancels it', function (): void {
    $staff = rnrStaff();
    $sub = rnrRunning();
    app(OpenRenewal::class)->handle($sub);
    [$ulid, $amount] = rnrRenewal($sub);

    $race = rnrRace(['schedule', (string) $staff->getKey(), '-', '0', '-'],
        fn () => app(ConfirmPayment::class)->handle($staff, $ulid, $amount, 'FTRNR2'));

    expect($race['rival'])->toBe(['next' => rnrItem('plan.lpk'), 'held' => true])
        ->and($race['ours']?->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('billing_checkouts')->where('ulid', $ulid)->value('status'))->toBe('cancelled')
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->count())->toBe(1);
});

it('refuses to cancel a scheduled price for renewals a renewal is being opened on at that moment, then cancels it once staff cancel the order', function (): void {
    $staff = rnrStaff();
    $sub = rnrRunning();
    $scheduled = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => rnrItem('plan.biz'), 'effective_from' => DB::raw("clock_timestamp() + interval '2 days'"), 'price_vnd' => 319_000,
        'yearly_months' => 10, 'apply_to' => 'renewal',
    ]);
    $cancelPrice = function () use ($staff): ?string {
        try {
            app(CancelScheduledPrice::class)->handle($staff, 'plan.biz');
        } catch (CatalogChangeRejected $e) {
            return $e->reason;
        }

        return null;
    };

    $race = rnrRace(['renew', (string) $staff->getKey(), (string) $sub, '0', '-'], $cancelPrice);

    expect($race['rival'])->toBe(['opened' => true, 'held' => true])
        ->and($race['ours'])->toBe(BillingRefusal::HELD_BY_CHECKOUT)
        ->and(DB::table('billing_checkout_lines')->value('price_id'))->toBe($scheduled)
        ->and(DB::table('billing_item_prices')->where('id', $scheduled)->value('cancelled_at'))->toBeNull();

    app(CancelCheckout::class)->handle($staff, rnrRenewal($sub)[0]);
    expect($cancelPrice())->toBeNull();
});
