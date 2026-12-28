<?php

use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CheckoutSwitch;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Billing\Support\TrialClaimKind;
use App\Modules\Billing\Support\TrialClaims;
use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\SiteAwaitsPaymentException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Jobs\MakePaidWebsite;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Contracts\PaidWebsiteStarter;
use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use App\Modules\Tenancy\Context\Tenancy;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PgSql\Connection;
use Symfony\Component\Process\Process;

/*
 * Two real sessions at once: a website that waits for its first payment is made while another session has
 * written, and not committed, what takes that place: another website of the customer, or an order that makes
 * one wait. The new one waits on the customer's row, then counts what the other committed and is refused.
 * And the same button pressed twice at once, in two processes: one run, one job. And two free trials of one
 * person, for two customers of theirs, made at once in two processes: one of them opens.
 */

const PWR_MARK = 730_214_611;

beforeEach(function (): void {
    pwrReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    (new BillingCatalogSeeder)->run();
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->where('key', 'free')->update(['is_active' => true]);
    $plan = (int) $admin->table('plans')->insertGetId(['key' => 'pwr-held', 'name' => 'Gói đang dùng', 'is_active' => false, 'is_free' => false, 'sort_order' => 99, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('plan_features')->insert(['plan_id' => $plan, 'feature_key' => 'sites.max', 'value' => '2']);
    $this->owner = User::factory()->create();
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $plan, 'owner_user_id' => $this->owner->id]);
});

afterEach(function (): void {
    pwrReset();
});

function pwrReset(): void
{
    DB::connection('pgsql_admin')->statement('truncate trial_claims, trial_claim_keys, tenant_history, billing_discount_groups, audit_logs restart identity cascade');
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    DB::connection('pgsql_admin')->table('platform_settings')->where('group_name', 'billing')->delete();
}

/**
 * Makes a website that waits for its payment while another app_user session holds $sql written and not
 * committed; that session commits once this one waits on it. Returns the class this one was refused with, and
 * the other's errors.
 *
 * @return array{0: class-string|null, 1: list<string>}
 */
function pwrAgainst(User $owner, string $sql): array
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $rival = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    assert($rival instanceof Connection);
    $mark = PWR_MARK;

    try {
        pg_send_query($rival, <<<SQL
            BEGIN;
            {$sql};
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
            SQL);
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
            SQL, PWR_MARK));

        $refused = null;
        try {
            app(ProvisionSite::class)->handle(new ProvisionSiteData(
                tenantName: 'T1', siteName: 'Chi nhánh', hostname: 'chinhanh.platform.test', ownerEmail: $owner->email, ownerName: $owner->name,
                tenantId: 1, actorUserId: $owner->id, deferActivation: true, awaitsPayment: true,
            ));
        } catch (SiteAwaitsPaymentException|SiteLimitReachedException $e) {
            $refused = $e::class;
        }

        $errors = [];
        while (($result = pg_get_result($rival)) !== false) {
            if (pg_result_status($result) === PGSQL_FATAL_ERROR) {
                $errors[] = (string) pg_result_error($result);
            }
        }
    } finally {
        pg_close($rival);
    }

    return [$refused, $errors];
}

it('refuses a second website past the limit that another session is making', function (): void {
    [$refused, $errors] = pwrAgainst($this->owner, <<<'SQL'
        SELECT id FROM tenants WHERE id = 1 FOR UPDATE;
        INSERT INTO sites (ulid, tenant_id, code, name, status, created_at, updated_at) VALUES ('SITED000000000000000000001', 1, 'dddddd', 'D', 'provisioning', now(), now())
        SQL);

    expect($errors)->toBe([])
        ->and($refused)->toBe(SiteLimitReachedException::class)
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(3);
});

it('refuses it when another session is opening the first order of a website of the customer', function (): void {
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $price = (int) DB::table('billing_item_prices')->where('item_id', $item)->orderByDesc('effective_from')->value('id');
    [$refused, $errors] = pwrAgainst($this->owner, <<<SQL
        INSERT INTO subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status)
        VALUES ('01JGQ0000000000000000000PW', 1, 2, {$item}, 'plan', 1, 'monthly', {$price}, 'pending')
        SQL);

    expect($errors)->toBe([])
        ->and($refused)->toBe(SiteAwaitsPaymentException::class)
        ->and(DB::table('sites')->where('tenant_id', 1)->count())->toBe(2);
});

/**
 * The other press: boots the application on the shared cache $argv[4] and presses as user $argv[2] with the
 * total $argv[3]. Inside the press (its first read of the address, under the press lock) it says so with a
 * file, waits until this process says it presses too, and stays there a while longer. Prints its run and how
 * many jobs it queued.
 */
const PWR_PRESS = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $user, $shown, $dir] = $argv;
    config(['cache.default' => 'file', 'cache.stores.file.path' => $dir.'/cache', 'cache.stores.file.lock_path' => $dir.'/cache']);
    Illuminate\Support\Facades\Queue::fake();
    $held = false;
    Illuminate\Support\Facades\DB::listen(function ($query) use (&$held, $dir): void {
        if ($held || ! in_array('chinhanh.platform.test', $query->bindings, true)) {
            return;
        }
        $held = true;
        touch($dir.'/pressing');
        for ($i = 0; $i < 2000 && ! file_exists($dir.'/pressed'); $i++) {
            usleep(10_000);
            clearstatcache();
        }
        usleep(1_000_000);
    });
    $run = app(App\Modules\Tenancy\Context\Tenancy::class)->enter(1, fn () => app(App\Modules\Shared\Contracts\PaidWebsiteStarter::class)->start(
        App\Modules\Identity\Models\User::query()->findOrFail((int) $user),
        new App\Modules\Shared\Sites\PaidWebsite('Chi nhánh', 'chinhanh.platform.test', 'vi', 'plan.biz', 'monthly', (int) $shown,
            ['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test']),
    ));
    echo json_encode(['run' => $run->ulid, 'held' => $held, 'queued' => Illuminate\Support\Facades\Queue::pushed(App\Modules\Provisioning\Jobs\MakePaidWebsite::class)->count()]);
    PHP;

it('queues one run for the same press made twice at once', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->table('plans')->where('key', 'biz')->update(['is_active' => true]);
    CatalogSettings::bumpVersion();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');
    $admin->table('tenants')->where('id', 1)->update(['owner_user_id' => $owner->id]);
    $shown = app(QuoteSiteComposition::class)->plan('plan.biz', 'monthly')->totals['amount'];
    $dir = sys_get_temp_dir().'/pwr-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($dir.'/cache');
    config(['cache.default' => 'file', 'cache.stores.file.path' => $dir.'/cache', 'cache.stores.file.lock_path' => $dir.'/cache']);
    Queue::fake();

    $rival = new Process([PHP_BINARY, '-r', PWR_PRESS, '--', base_path(), (string) $owner->id, (string) $shown, $dir]);
    $rival->setTimeout(60);
    $rival->start();
    try {
        for ($i = 0; $i < 3000 && $rival->isRunning() && ! file_exists($dir.'/pressing'); $i++) {
            usleep(10_000);
            clearstatcache();
        }
        expect(file_exists($dir.'/pressing'))->toBeTrue($rival->getOutput().$rival->getErrorOutput());
        touch($dir.'/pressed');
        $ours = app(Tenancy::class)->enter(1, fn () => app(PaidWebsiteStarter::class)->start($owner, new PaidWebsite('Chi nhánh', 'chinhanh.platform.test',
            'vi', 'plan.biz', 'monthly', $shown, ['buyer_kind' => 'person', 'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test'])));
        $rival->wait();
    } finally {
        if ($rival->isRunning()) {
            $rival->stop(0);
        }
        File::deleteDirectory($dir);
    }

    expect(json_decode($rival->getOutput(), true) ?? $rival->getOutput().$rival->getErrorOutput())
        ->toBe(['run' => $ours->ulid, 'held' => true, 'queued' => 1]);
    Queue::assertNotPushed(MakePaidWebsite::class);
});

/**
 * The other trial: boots the application, presses as user $argv[2] on website 3 and runs the job it queued. Once it
 * has written the claim, and not committed it, it says so with a file in $argv[3] and commits only when another
 * session waits on it. Prints how its run ended and whether anyone waited.
 */
const PWR_TRIAL = <<<'PHP'
    require $argv[1].'/vendor/autoload.php';
    $app = require $argv[1].'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [, , $user, $dir, $key] = $argv;
    config(['cache.default' => 'array', 'billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => $key], 'previous' => ['version' => 0, 'key' => '']]]);
    Illuminate\Support\Facades\Queue::fake();
    $claimed = $waited = false;
    Illuminate\Support\Facades\DB::listen(function ($query) use (&$claimed, &$waited, $dir): void {
        if ($claimed || ! str_contains($query->sql, 'insert into trial_claims')) {
            return;
        }
        $claimed = true;
        touch($dir.'/claimed');
        for ($i = 0; $i < 2000 && ! $waited; $i++) {
            usleep(10_000);
            $waited = (bool) Illuminate\Support\Facades\DB::scalar('select exists (select 1 from pg_locks l where not l.granted and pg_backend_pid() = any (pg_blocking_pids(l.pid)))');
        }
    });
    $actor = App\Modules\Identity\Models\User::query()->findOrFail((int) $user);
    $run = app(App\Modules\Tenancy\Context\Tenancy::class)->enter(3, fn () => app(App\Modules\Shared\Contracts\PaidWebsiteStarter::class)->start($actor,
        new App\Modules\Shared\Sites\PaidWebsite('Cửa hàng', 'cua-hang.platform.test', 'vi', '', '', 0, [], trial: true)));
    app()->call([Illuminate\Support\Facades\Queue::pushed(App\Modules\Provisioning\Jobs\MakePaidWebsite::class)->last(), 'handle']);
    $told = app(App\Modules\Tenancy\Context\Tenancy::class)->enter(3, fn () => app(App\Modules\Shared\Contracts\PaidWebsiteStarter::class)->run($actor, $run->ulid));
    echo json_encode(['state' => $told?->state, 'waited' => $waited]);
    PHP;

it('opens one of two trials that one person asks for at once, for two customers', function (): void {
    $admin = DB::connection('pgsql_admin');
    CatalogSettings::bumpVersion();
    DB::table('platform_settings')->updateOrInsert(['group_name' => 'billing', 'key' => CheckoutSwitch::KEY], ['value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    $plan = (int) $admin->table('plans')->where('key', 'pwr-held')->value('id');
    $admin->table('plan_features')->where('plan_id', $plan)->where('feature_key', 'sites.max')->update(['value' => '3']);
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'plan_id' => $plan, 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    $owner = blockLibraryUser(1, 'owner');
    app(Tenancy::class)->enter(3, fn () => grantRole($owner, 'owner', PermissionRegistry::TENANT_PERMISSIONS));
    app(TeamContext::class)->forget();
    $admin->table('tenants')->whereIn('id', [1, 2])->update(['owner_user_id' => $owner->id]);
    $key = 'base64:'.base64_encode(str_repeat('w', 32));
    config(['cache.default' => 'array', 'billing.trial_claim_keys' => ['current' => ['version' => 1, 'key' => $key], 'previous' => ['version' => 0, 'key' => '']]]);
    // the key is in use already: the two meet on the claim itself, not on the first use of the key
    app(TrialClaims::class)->isClaimed(TrialClaimKind::Email, 'someone@else.test');
    Queue::fake();
    $dir = sys_get_temp_dir().'/pwr-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($dir);

    $rival = new Process([PHP_BINARY, '-r', PWR_TRIAL, '--', base_path(), (string) $owner->id, $dir, $key]);
    $rival->setTimeout(60);
    $rival->start();
    try {
        for ($i = 0; $i < 3000 && $rival->isRunning() && ! file_exists($dir.'/claimed'); $i++) {
            usleep(10_000);
            clearstatcache();
        }
        expect(file_exists($dir.'/claimed'))->toBeTrue($rival->getOutput().$rival->getErrorOutput());
        $run = app(Tenancy::class)->enter(1, fn () => app(PaidWebsiteStarter::class)->start($owner, new PaidWebsite('Chi nhánh', 'chinhanh.platform.test', 'vi', '', '', 0, [], trial: true)));
        app()->call([Queue::pushed(MakePaidWebsite::class)->last(), 'handle']);
        $rival->wait();
    } finally {
        if ($rival->isRunning()) {
            $rival->stop(0);
        }
        File::deleteDirectory($dir);
    }
    $told = app(Tenancy::class)->enter(1, fn () => app(PaidWebsiteStarter::class)->run($owner, $run->ulid));

    expect(json_decode($rival->getOutput(), true) ?? $rival->getOutput().$rival->getErrorOutput())->toBe(['state' => PaidWebsiteRun::DONE, 'waited' => true])
        ->and([$told?->state, $told?->reason])->toBe([PaidWebsiteRun::FAILED, PaidWebsiteRefused::TRIAL_USED])
        ->and(DB::table('sites as s')->join('domains as d', 'd.site_id', '=', 's.id')->whereIn('d.hostname', ['chinhanh.platform.test', 'cua-hang.platform.test'])
            ->orderBy('d.hostname')->pluck('s.status', 'd.hostname')->all())->toBe(['chinhanh.platform.test' => 'paused', 'cua-hang.platform.test' => 'active'])
        ->and(DB::table('trial_claims')->where('verified', true)->count())->toBe(1);
});
