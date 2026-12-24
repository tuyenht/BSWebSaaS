<?php

use App\Modules\Billing\Actions\ReturnSiteToCustomerPlan;
use App\Modules\Billing\Exceptions\SiteReturnRefused;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
 * A website put back on its customer's plan (ReturnSiteToCustomerPlan) against what meets it on the same
 * customer at the same moment, from two connections: the rival, a PHP process of its own, holds its
 * transaction open just before the commit; ours starts then, waits on a row the rival holds, and goes by what
 * it committed. Customer 1's plan has room for two websites: A is on it, B and C are paused on the free plan.
 *
 * The rival commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only once the
 * rival is about to commit (an advisory mark it takes then). Each side gives up after 20 s.
 */

const SRR_MARK = 7_204_893;

const SRR_SITES = [2 => 'SITEB000000000000000000001', 3 => 'SITEC000000000000000000001'];

beforeEach(function (): void {
    srrReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    (new BillingCatalogSeeder)->run();
    $admin = DB::connection('pgsql_admin');
    $free = (int) $admin->table('plans')->where('key', 'free')->value('id');
    $two = srrPlan('srr-two', 2);
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $two]);
    $admin->table('sites')->where('id', 1)->update(['plan_id' => $two]);
    $admin->table('sites')->where('id', 2)->update(['plan_id' => $free, 'status' => 'paused']);
    $admin->table('sites')->insert(['ulid' => SRR_SITES[3], 'tenant_id' => 1, 'code' => 'cccccc', 'name' => 'C', 'status' => 'paused', 'plan_id' => $free,
        'created_at' => now(), 'updated_at' => now()]);
    blockLibraryUser(2, 'owner');
    blockLibraryUser(3, 'owner');
    $this->staff = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $this->staff->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
});

afterEach(function (): void {
    srrReset();
});

function srrReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

/** A paid plan for $sites websites; its id. */
function srrPlan(string $key, int $sites): int
{
    $admin = DB::connection('pgsql_admin');
    $plan = (int) $admin->table('plans')->insertGetId(['key' => $key, 'name' => $key, 'is_active' => true, 'is_free' => false, 'sort_order' => 99, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'sites.max', 'value' => (string) $sites]);

    return $plan;
}

/**
 * The rival: boots the application and either puts website $argv[4] back as user $argv[3] (`back`), moves
 * customer 1 to plan $argv[4] (`plan`), or orders plan.biz for website $argv[4] (`order`: the row an order
 * opens with). Just before the transaction of that commits, it takes the mark $argv[5] and waits until another
 * session waits on it; prints what it got.
 */
const SRR_RIVAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $mode, $user, $target, $mark] = $argv;
    $held = false;
    Illuminate\Support\Facades\Event::listen(Illuminate\Database\Events\TransactionCommitting::class, function () use (&$held, $mode, $target, $mark): void {
        $db = Illuminate\Support\Facades\DB::connection();
        $done = match ($mode) {
            'back' => $db->table('audit_logs')->where('action', App\Modules\Billing\Actions\ReturnSiteToCustomerPlan::AUDIT)->exists(),
            'plan' => (int) $db->table('tenants')->where('id', 1)->value('plan_id') === (int) $target,
            default => $db->table('subscriptions')->where('site_id', (int) $target)->exists(),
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
    $did = match ($mode) {
        'back' => app(App\Modules\Billing\Actions\ReturnSiteToCustomerPlan::class)
            ->handle(App\Modules\Identity\Models\User::query()->findOrFail((int) $user), $target, 'Khách ngừng gói riêng'),
        'plan' => app(App\Modules\Tenancy\Actions\ChangeCustomerPlan::class)
            ->handle(App\Modules\Tenancy\Models\Tenant::query()->findOrFail(1), App\Modules\Tenancy\Models\Plan::query()->findOrFail((int) $target), 'Đổi gói')->was !== null,
        default => Illuminate\Support\Facades\DB::transaction(function () use ($target): bool {
            $db = Illuminate\Support\Facades\DB::connection();
            $item = $db->table('billing_items')->where('code', 'plan.biz')->value('id');

            return $db->table('subscriptions')->insert([
                'ulid' => (string) Illuminate\Support\Str::ulid(), 'tenant_id' => 1, 'site_id' => (int) $target, 'item_id' => $item, 'kind' => 'plan',
                'quantity' => 1, 'cycle' => 'monthly', 'status' => 'pending',
                'price_id' => $db->table('billing_item_prices')->where('item_id', $item)->orderByDesc('effective_from')->value('id'),
            ]);
        }),
    };
    echo json_encode(['did' => $did, 'held' => $held]);
    PHP;

/**
 * Runs the rival ($args after the base path) and, once it is about to commit, $ours here.
 *
 * @param  list<string>  $args
 * @return array{ours: mixed, refused: string|null, rival: mixed}
 */
function srrRace(array $args, Closure $ours): array
{
    $rival = new Process([PHP_BINARY, '-r', SRR_RIVAL, '--', base_path(), ...$args, (string) SRR_MARK]);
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
                SQL, SRR_MARK));
        } catch (QueryException $e) {
            $rival->wait();

            throw new RuntimeException('The rival never came to its commit: '.$rival->getOutput().$rival->getErrorOutput(), 0, $e);
        }
        $result = $refused = null;
        try {
            $result = $ours();
        } catch (SiteReturnRefused $e) {
            $refused = $e->reason;
        }
        $rival->wait();
    } finally {
        if ($rival->isRunning()) {
            $rival->stop(0);
        }
    }

    return ['ours' => $result, 'refused' => $refused, 'rival' => json_decode($rival->getOutput(), true) ?? $rival->getOutput().$rival->getErrorOutput()];
}

/** @return array<string, array{string, string}> website name => [its plan's key, its status] */
function srrSites(): array
{
    return DB::table('sites as s')->join('plans as p', 'p.id', '=', 's.plan_id')->orderBy('s.id')->get(['s.name', 'p.key', 's.status'])
        ->mapWithKeys(fn (object $s): array => [$s->name => [$s->key, $s->status]])->all();
}

it('gives the last place to one of two websites put back at once', function (): void {
    $race = srrRace(['back', (string) $this->staff->id, SRR_SITES[2]], fn () => app(ReturnSiteToCustomerPlan::class)->handle($this->staff, SRR_SITES[3], 'Dùng chung gói'));

    expect($race['rival'])->toBe(['did' => true, 'held' => true])
        ->and($race['refused'])->toBe(SiteReturnRefused::NO_ROOM)
        ->and(srrSites())->toBe(['A' => ['srr-two', 'active'], 'B' => ['srr-two', 'active'], 'C' => ['free', 'paused']]);
});

it('puts a website back once when two staff members press at once', function (): void {
    $race = srrRace(['back', (string) $this->staff->id, SRR_SITES[2]], fn () => app(ReturnSiteToCustomerPlan::class)->handle($this->staff, SRR_SITES[2], 'Dùng chung gói'));

    expect($race['rival'])->toBe(['did' => true, 'held' => true])
        ->and($race['refused'])->toBe(SiteReturnRefused::ALREADY_BACK)
        ->and(TenantHistory::query()->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', ReturnSiteToCustomerPlan::AUDIT)->count())->toBe(1);
});

it('goes by the plan the customer is being moved to: one with less room refuses, one with more is the plan it takes', function (int $sites, ?string $refused): void {
    $plan = srrPlan('srr-other', $sites);

    $race = srrRace(['plan', '0', (string) $plan], fn () => app(ReturnSiteToCustomerPlan::class)->handle($this->staff, SRR_SITES[2], 'Dùng chung gói'));

    expect($race['rival'])->toBe(['did' => true, 'held' => true])
        ->and($race['refused'])->toBe($refused)
        ->and(srrSites())->toBe(['A' => ['srr-other', 'active'], 'B' => $refused === null ? ['srr-other', 'active'] : ['free', 'paused'], 'C' => ['free', 'paused']]);
})->with(['room for one' => [1, SiteReturnRefused::NO_ROOM], 'room for three' => [3, null]]);

it('is moved with the customer when its plan changes right after', function (): void {
    $plan = srrPlan('srr-other', 1);

    $race = srrRace(['back', (string) $this->staff->id, SRR_SITES[2]],
        fn () => app(ChangeCustomerPlan::class)->handle(Tenant::query()->findOrFail(1), Plan::query()->findOrFail($plan), 'Đổi gói')->freeSites);

    expect($race['rival'])->toBe(['did' => true, 'held' => true])
        ->and($race['ours'])->toBe([SRR_SITES[3]])
        ->and(srrSites())->toBe(['A' => ['srr-other', 'active'], 'B' => ['srr-other', 'active'], 'C' => ['free', 'paused']]);
});

it('sees an order being opened for the website at the same moment', function (): void {
    $race = srrRace(['order', '0', '2'], fn () => app(ReturnSiteToCustomerPlan::class)->handle($this->staff, SRR_SITES[2], 'Dùng chung gói'));

    expect($race['rival'])->toBe(['did' => true, 'held' => true])
        ->and($race['refused'])->toBe(SiteReturnRefused::ORDER_WAITING)
        ->and(srrSites()['B'])->toBe(['free', 'paused']);
});
