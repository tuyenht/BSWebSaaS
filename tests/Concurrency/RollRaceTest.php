<?php

use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenRenewal;
use App\Modules\Billing\Actions\RollPeriod;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\ConfirmedPayment;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * The period roll against the writers that meet it on the same subscription at the same moment, from two
 * connections: the rival, a PHP process of its own, runs one of them whole and holds its transaction open
 * just before the commit; ours starts then, waits on what the rival holds, and reads what it committed.
 * Neither deadlocks, and no money is lost:
 *  - the roll moving an unpaid period past due first: the transfer for its renewal, confirmed meanwhile, is
 *    applied to that period (it still fits), and the next roll renews the plan;
 *  - a change of the next period written in the last moments of the period: the roll, which read the plan
 *    before that change committed, leaves it to the next pass, which moves it past due with the change kept;
 *  - a payment and the end of an unpaid plan, the days staff have after its promised day over: whichever
 *    commits first stands. The payment first: the roll that waited on it renews the plan. The end first: the
 *    money waits for staff;
 *  - two passes on one plan at once: its customer is told once, a promise is taken back once, and it ends once.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival is about to commit (an advisory mark it takes then). Each side gives up after 20 s.
 */

const RLR_MARK = 7_204_862;

beforeEach(function (): void {
    rlrReset();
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
    DB::table('platform_settings')->insert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY, 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function (): void {
    rlrReset();
});

function rlrReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function rlrStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function rlrItem(string $code): int
{
    return (int) DB::table('billing_items')->where('code', $code)->value('id');
}

/** Website 1 on plan.biz, active, its period a month long ending at $end (SQL); its id. */
function rlrRunning(string $end): int
{
    DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['plan_id' => (int) DB::table('billing_items')->where('code', 'plan.biz')->value('plan_id')]);

    return (int) DB::table('subscriptions')->insertGetId([
        'ulid' => (string) Str::ulid(), 'tenant_id' => 1, 'site_id' => 1, 'item_id' => rlrItem('plan.biz'), 'kind' => 'plan', 'quantity' => 1,
        'cycle' => 'monthly', 'status' => 'active',
        'price_id' => (int) DB::table('billing_item_prices')->where('item_id', rlrItem('plan.biz'))->whereRaw('effective_from <= clock_timestamp()')
            ->orderByDesc('effective_from')->orderByDesc('id')->value('id'),
        'current_period_start' => DB::raw("{$end} - interval '1 month'"), 'current_period_end' => DB::raw($end),
    ]);
}

/**
 * The rival: boots the application and either rolls subscription $argv[4] (`roll`), or, as user $argv[3],
 * moves website 1 down to plan.lpk from the next period (`schedule`) or confirms the transfer for the
 * subscription's waiting renewal (`pay`). `end` rolls too, and holds once the plan ended unpaid. Just before its transaction commits
 * what it came for, it takes the mark $argv[5] and waits until another session waits on it; prints what it
 * got, and for a roll how many mails it sent.
 */
const RLR_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $mode, $user, $target, $mark] = $argv;
    $held = false;
    $mails = 0;
    Illuminate\Support\Facades\Event::listen(Illuminate\Notifications\Events\NotificationSent::class, function () use (&$mails): void {
        $mails++;
    });
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$held, $mode, $target, $mark): void {
        $db = Illuminate\Support\Facades\DB::connection();
        $done = match ($mode) {
            'schedule' => $db->table('subscriptions')->where('site_id', 1)->whereNotNull('next_item_id')->exists(),
            'pay' => $db->table('billing_checkouts')->where('subscription_id', (int) $target)->where('status', 'paid')->exists(),
            'end' => $db->table('subscriptions')->where('id', (int) $target)->where('status', 'expired')->exists(),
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
            'schedule' => ['next' => app(App\Modules\Billing\Actions\SchedulePlanChange::class)
                ->plan(App\Modules\Identity\Models\User::query()->findOrFail((int) $user), 'SITEA000000000000000000001', 'plan.lpk')?->itemId, 'held' => $held],
            'pay' => (function () use ($user, $target, &$held): array {
                $order = Illuminate\Support\Facades\DB::table('billing_checkouts')->where('subscription_id', (int) $target)->where('purpose', 'renew')->sole(['ulid', 'amount_vnd']);

                return ['paid' => app(App\Modules\Billing\Actions\ConfirmPayment::class)->handle(App\Modules\Identity\Models\User::query()->findOrFail((int) $user),
                    $order->ulid, (int) $order->amount_vnd, 'FTRLRPAY', now())->result, 'held' => $held];
            })(),
            default => ['rolled' => app(App\Modules\Billing\Actions\RollPeriod::class)->handle((int) $target)['outcome'] ?? null, 'held' => $held, 'mails' => $mails],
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
function rlrRace(array $args, Closure $ours): array
{
    $rival = new Process([PHP_BINARY, '-r', RLR_RIVAL, '--', base_path(), ...$args, (string) RLR_MARK]);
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
                SQL, RLR_MARK));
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

/**
 * Subscription $sub's period over for $since (SQL interval), its renewal order unpaid; $promised (SQL): past
 * due already, and the day it was promised.
 */
function rlrOver(int $sub, string $since, ?string $promised = null): void
{
    DB::connection('pgsql_admin')->transaction(function ($admin) use ($sub, $since, $promised): void {
        $admin->statement('set local session_replication_role = replica');
        $admin->update(sprintf(<<<'SQL'
            update subscriptions set current_period_start = now() - ?::interval - interval '1 month', current_period_end = now() - ?::interval %s
            where id = ?
            SQL, $promised === null ? '' : ", status = 'past_due', ending_reminded_at = now(), ends_unpaid_at = {$promised}"), [$since, $since, $sub]);
        $admin->update(<<<'SQL'
            update billing_checkouts
            set composition = jsonb_set(composition, '{renewal,from}', to_jsonb(to_char((now() - ?::interval) at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"')))
            where subscription_id = ? and purpose = 'renew'
            SQL, [$since, $sub]);
    });
}

it('applies to its period a renewal transfer confirmed while the roll moves that period past due, and the next roll renews the plan', function (): void {
    $staff = rlrStaff();
    $sub = rlrRunning("now() + interval '5 days'");
    app(OpenRenewal::class)->handle($sub);
    $order = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->sole(['ulid', 'amount_vnd']);
    // the period ends with the order unpaid
    rlrOver($sub, '1 minute');

    $race = rlrRace(['roll', '0', (string) $sub],
        fn () => app(ConfirmPayment::class)->handle($staff, $order->ulid, (int) $order->amount_vnd, 'FTRLR1', now()));
    $next = app(RollPeriod::class)->handle($sub);

    expect($race['rival'])->toBe(['rolled' => RollPeriod::PAST_DUE, 'held' => true, 'mails' => 1])
        ->and($race['ours']?->result)->toBe(ConfirmedPayment::APPLIED)
        ->and($next['outcome'] ?? null)->toBe(RollPeriod::RENEWED)
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('active')
        ->and((bool) DB::scalar("select current_period_end > now() + interval '25 days' from subscriptions where id = ?", [$sub]))->toBeTrue()
        ->and(DB::table('billing_attention_items')->count())->toBe(0);
});

it('leaves to its next pass a plan whose next period changed in the last moments of its period, which then falls past due with the change kept', function (): void {
    $staff = rlrStaff();
    // the change is written before the period ends, the roll's transaction opens after it
    $sub = rlrRunning("clock_timestamp() + interval '8 seconds'");

    $race = rlrRace(['schedule', (string) $staff->getKey(), (string) $sub], function () use ($sub): ?array {
        for ($i = 0; $i < 200 && ! DB::scalar('select current_period_end <= clock_timestamp() from subscriptions where id = ?', [$sub]); $i++) {
            usleep(50_000);
        }

        return app(RollPeriod::class)->handle($sub);
    });
    $next = app(RollPeriod::class)->handle($sub);

    expect($race['rival'])->toBe(['next' => rlrItem('plan.lpk'), 'held' => true])
        ->and($race['ours'])->toBeNull()
        ->and($next['outcome'] ?? null)->toBe(RollPeriod::PAST_DUE)
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['status', 'next_item_id']))->toEqual((object) ['status' => 'past_due', 'next_item_id' => rlrItem('plan.lpk')]);
});

it('renews a plan paid just before the pass that would have ended it: the payment committed first', function (): void {
    $staff = rlrStaff();
    $sub = rlrRunning("now() + interval '5 days'");
    app(OpenRenewal::class)->handle($sub);
    rlrOver($sub, '21 days', "now() - interval '7 days 1 second'");

    $race = rlrRace(['pay', (string) $staff->getKey(), (string) $sub], fn () => app(RollPeriod::class)->handle($sub));

    expect($race['rival'])->toBe(['paid' => ConfirmedPayment::APPLIED, 'held' => true])
        ->and($race['ours']['outcome'] ?? null)->toBe(RollPeriod::RENEWED)
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['status', 'ends_unpaid_at', 'ending_reminded_at']))
        ->toEqual((object) ['status' => 'active', 'ends_unpaid_at' => null, 'ending_reminded_at' => null])
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.expired_unpaid')->count())->toBe(0);
});

it('leaves to staff a transfer confirmed while the plan ends unpaid: the end committed first', function (): void {
    $staff = rlrStaff();
    $sub = rlrRunning("now() + interval '5 days'");
    app(OpenRenewal::class)->handle($sub);
    rlrOver($sub, '21 days', "now() - interval '7 days 1 second'");
    $order = DB::table('billing_checkouts')->where('subscription_id', $sub)->where('purpose', 'renew')->sole(['ulid', 'amount_vnd']);

    $race = rlrRace(['end', '0', (string) $sub],
        fn () => app(ConfirmPayment::class)->handle($staff, $order->ulid, (int) $order->amount_vnd, 'FTRLR2', now()));

    expect($race['rival'])->toBe(['rolled' => RollPeriod::EXPIRED, 'held' => true, 'mails' => 0])
        ->and($race['ours']?->result)->toBe(ConfirmedPayment::RECORDED)
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('expired')
        ->and(DB::table('billing_attention_items')->where('kind', 'transfer')->whereNull('resolved_at')->count())->toBe(1);
});

it('tells a customer once that its plan is past due when two passes meet on it', function (): void {
    $sub = rlrRunning("now() + interval '5 days'");
    app(OpenRenewal::class)->handle($sub);
    rlrOver($sub, '1 minute');
    Notification::fake();

    $race = rlrRace(['roll', '0', (string) $sub], fn () => app(RollPeriod::class)->handle($sub));

    expect($race['rival'])->toBe(['rolled' => RollPeriod::PAST_DUE, 'held' => true, 'mails' => 1])
        ->and($race['ours'])->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.end_promised')->count())->toBe(1);
    Notification::assertNothingSent();
});

it('takes a promise back once when two passes meet on its day while the customer cannot pay', function (): void {
    $sub = rlrRunning("now() + interval '5 days'");
    app(OpenRenewal::class)->handle($sub);
    rlrOver($sub, '14 days', "now() - interval '1 second'");
    DB::table('platform_settings')->where('group_name', 'billing')->where('key', CheckoutSwitch::KEY)->update(['value' => 'false']);

    $race = rlrRace(['roll', '0', (string) $sub], fn () => app(RollPeriod::class)->handle($sub));

    expect($race['rival'])->toBe(['rolled' => RollPeriod::KEPT, 'held' => true, 'mails' => 0])
        ->and($race['ours'])->toBeNull()
        ->and(DB::table('subscriptions')->where('id', $sub)->first(['status', 'ends_unpaid_at', 'ending_reminded_at']))
        ->toEqual((object) ['status' => 'past_due', 'ends_unpaid_at' => null, 'ending_reminded_at' => null])
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.end_withdrawn')->count())->toBe(1);
});

it('ends an unpaid plan once when two passes meet on it', function (): void {
    $sub = rlrRunning("now() + interval '5 days'");
    app(OpenRenewal::class)->handle($sub);
    rlrOver($sub, '21 days', "now() - interval '7 days 1 second'");

    $race = rlrRace(['end', '0', (string) $sub], fn () => app(RollPeriod::class)->handle($sub));

    expect($race['rival'])->toBe(['rolled' => RollPeriod::EXPIRED, 'held' => true, 'mails' => 0])
        ->and($race['ours'])->toBeNull()
        ->and(DB::table('subscriptions')->where('id', $sub)->value('status'))->toBe('expired')
        ->and(DB::table('audit_logs')->where('action', 'billing.subscription.expired_unpaid')->count())->toBe(1);
});
