<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\CancelScheduledPrice;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SchedulePrice;
use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Support\BillingRefusal;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Database\Seeders\BillingCatalogSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;

/*
 * Checkouts opened at the same moment as another write, on two real app_user sessions.
 *
 * - Two checkouts for one website's plan: the other session has written the website's pending plan
 *   subscription and its checkout and not committed yet; ours locks the same item (FOR KEY SHARE, which
 *   does not block), does not see that subscription, inserts its own, waits on the one-plan-per-website
 *   key until the other commits, and is refused in plain words (open_exists) — never a deadlock, never a
 *   raw 23505.
 * - The same when the other session wrote an ACTIVE plan for the website: the website pays for a plan
 *   now, so the refusal says so (already_subscribed), not that a checkout waits.
 * - First plans for two websites of one customer: the other session has taken the customer's lock and
 *   written website B's pending plan, not committed yet; ours waits on that lock, then sees it and is
 *   refused in plain words (pending_site_exists): a customer has one website waiting for payment.
 * - Two checkouts for a website whose pending plan exists: the other session holds that subscription FOR
 *   UPDATE and writes its checkout; ours waits on the subscription, then sees the checkout and is refused
 *   (open_exists).
 * - Staff cancelling a scheduled price while a checkout is opened: the cancel holds the item FOR UPDATE;
 *   ours waits on the item lock, then prices at the price in force (the cancelled one is never named),
 *   with no raw error.
 * - A renewal paid early (written by hand, as the renewal run will) holding a scheduled price while staff
 *   cancel that price: the renewal's lines hold the item and the price; the cancel waits on the item lock
 *   until the renewal commits, then the held-price guard refuses it with its reason. Once staff cancel the
 *   checkout, the price cancel passes.
 * - Two custom plans for one website: the other session has written the website's pending custom plan,
 *   its checkout and the set of features it holds, and not committed yet; ours is refused in plain words
 *   (open_exists), leaving one checkout and one set.
 * - Staff raising the price of a feature while a custom plan that holds it is opened (OpenCheckout itself):
 *   the opener holds the feature FOR KEY SHARE and moves its counter last; the rise (the feature FOR
 *   UPDATE, then its counter, as SchedulePrice reads them) waits on the item lock until the opener
 *   commits, then reads the new count, and SchedulePrice asks for notice.
 *
 * The other session commits only once Postgres shows ours waiting on it (pg_locks), and ours starts only
 * once the other's insert is done (an advisory mark taken after it), so no sleep decides the order. Each
 * side gives up after 20 s, so a test that goes wrong fails instead of hanging.
 */

const COR_MARK = 7_204_812;

beforeEach(function (): void {
    corReset();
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
    corReset();
});

function corReset(): void
{
    truncateRbac();
    seedTenancy();
    deleteAllPlans();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_discount_groups, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function corStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** A second app_user session outside Laravel, that can send a query without waiting for it. */
function corSession(): Connection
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
 * Has $rival run $sql in an open transaction, take the mark, and commit only once another session waits
 * on it; returns once the mark is visible, so $sql is done and not committed.
 */
function corRivalWrites(Connection $rival, string $sql): void
{
    $mark = COR_MARK;
    expect(pg_send_query($rival, <<<SQL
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
        SQL))->toBeTrue();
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
        SQL, COR_MARK));
}

/** @return list<string> the errors the rival's queries ended with */
function corRivalErrors(Connection $rival): array
{
    $errors = [];
    while (($r = pg_get_result($rival)) !== false) {
        if (pg_result_status($r) === PGSQL_FATAL_ERROR) {
            $errors[] = (string) pg_result_error($r);
        }
    }

    return $errors;
}

/** The SQL that writes a checkout of $purpose on subscription $subUlid with one plan.biz line on $priceId at $vnd. */
function corCheckoutSql(string $subUlid, string $purpose, int $itemId, int $priceId, int $vnd): string
{
    $ulid = (string) Str::ulid();
    $code = 'RIVAL'.random_int(100, 999);
    $vat = intdiv($vnd * 1000 + 5_000, 10_000);
    $total = $vnd + $vat;
    $version = CatalogSettings::version();

    return <<<SQL
        INSERT INTO billing_checkouts (ulid, code, tenant_id, site_id, subscription_id, purpose, cycle, net_vnd, vat_vnd, amount_vnd, pricing_version, status, gateway, expires_at)
        SELECT '{$ulid}', '{$code}', 1, 1, id, '{$purpose}', 'monthly', {$vnd}, {$vat}, {$total}, {$version}, 'open', 'self', now() + interval '7 days'
        FROM subscriptions WHERE ulid = '{$subUlid}';
        INSERT INTO billing_checkout_lines (checkout_id, item_id, price_id, label, quantity, unit_price_vnd, net_vnd, tax_code, vat_rate_bp)
        SELECT id, {$itemId}, {$priceId}, 'Website doanh nghiệp, tổ chức', 1, {$vnd}, {$vnd}, 'vat', 1000 FROM billing_checkouts WHERE ulid = '{$ulid}'
        SQL;
}

/**
 * The SQL that writes website 1's pending custom plan $subUlid with its checkout and a set in force holding
 * one feature.intro at its price in force (229 000 ₫), as OpenCheckout::composition does.
 */
function corCustomSql(string $subUlid): string
{
    $custom = (int) DB::table('billing_items')->where('is_composition', true)->value('id');
    $intro = (int) DB::table('billing_items')->where('code', 'feature.intro')->value('id');
    $price = (int) DB::table('billing_item_prices')->where('item_id', $intro)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('id');

    return <<<SQL
        INSERT INTO subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status)
        VALUES ('{$subUlid}', 1, 1, {$custom}, 'plan', 1, 'monthly', NULL, 'pending');
        SQL.corCheckoutSql($subUlid, 'new', $intro, $price, 229_000).<<<SQL
        ;
        INSERT INTO subscription_item_sets (subscription_id, state, reason, checkout_id, ai_words, ai_images, current_from)
        SELECT c.subscription_id, 'current', 'new', c.id, 5000, 5, now() FROM billing_checkouts c JOIN subscriptions s ON s.id = c.subscription_id
        WHERE s.ulid = '{$subUlid}';
        INSERT INTO subscription_items (subscription_id, set_id, feature_item_id, qty, price_id, unit_price_vnd, discount_vnd, net_vnd, tax_code, vat_rate_bp)
        SELECT st.subscription_id, st.id, {$intro}, 1, {$price}, 229000, 0, 229000, 'vat', 1000
        FROM subscription_item_sets st JOIN subscriptions s ON s.id = st.subscription_id WHERE s.ulid = '{$subUlid}'
        SQL;
}

it('refuses in plain words a second custom plan for a website another session is opening one for, leaving one set', function (): void {
    $staff = corStaff();
    $subUlid = (string) Str::ulid();
    $rival = corSession();

    try {
        corRivalWrites($rival, corCustomSql($subUlid));

        $refusal = null;
        try {
            app(OpenCheckout::class)->composition($staff, 'SITEA000000000000000000001', ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1],
                null, 'monthly', 'https://a.test/admin/thanh-toan');
        } catch (CheckoutRefused $e) {
            $refusal = $e->reason;
        }
        $errors = corRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($refusal)->toBe(CheckoutRefused::OPEN_EXISTS)
        ->and(DB::table('subscriptions')->pluck('ulid')->all())->toBe([$subUlid])
        ->and(DB::table('billing_checkouts')->count())->toBe(1)
        ->and(DB::table('subscription_item_sets')->count())->toBe(1)
        ->and(DB::table('subscription_items')->count())->toBe(1);
});

it('has a price rise of a feature wait for a custom plan being opened that holds it, then read its count', function (): void {
    $staff = corStaff();
    $intro = (int) DB::table('billing_items')->where('code', 'feature.intro')->value('id');
    $rival = corSession();
    $sent = false;

    // once OpenCheckout moves the counters (its last write), the other session does what SchedulePrice does
    // (the feature FOR UPDATE, then its counter) and ours commits only once Postgres shows it waiting on us
    DB::listen(function (QueryExecuted $query) use (&$sent, $rival, $intro): void {
        if ($sent || ! str_starts_with(ltrim($query->sql), 'update billing_item_counters')) {
            return;
        }
        $sent = true;
        expect(pg_send_query($rival, <<<SQL
            BEGIN;
            SET LOCAL lock_timeout = '20s';
            SELECT id FROM billing_items WHERE id = {$intro} FOR UPDATE;
            SELECT active_count FROM billing_item_counters WHERE item_id = {$intro};
            COMMIT
            SQL))->toBeTrue();
        // through PgBouncer the other session's server process is not known here: any session waiting on ours is it
        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.01);
                END LOOP;
                RAISE EXCEPTION 'the rise never waited on the opening';
            END $$
            SQL);
    });

    try {
        app(OpenCheckout::class)->composition($staff, 'SITEA000000000000000000001', ['feature.intro' => 1, 'feature.news' => 1, 'feature.svc' => 1],
            null, 'monthly', 'https://a.test/admin/thanh-toan');

        $read = [];
        $errors = [];
        while (($r = pg_get_result($rival)) !== false) {
            if (pg_result_status($r) === PGSQL_FATAL_ERROR) {
                $errors[] = (string) pg_result_error($r);
            } elseif (pg_num_fields($r) === 1 && pg_field_name($r, 0) === 'active_count') {
                $read[] = (int) pg_fetch_result($r, 0, 0);
            }
        }
    } finally {
        pg_close($rival);
    }

    $refusal = null;
    try {
        app(SchedulePrice::class)->handle($staff, 'feature.intro', ['price_vnd' => 249_000]);
    } catch (CatalogChangeRejected $e) {
        $refusal = $e->reason;
    }

    expect($sent)->toBeTrue()
        ->and($errors)->toBe([])
        ->and($read)->toBe([1])
        ->and($refusal)->toBe('notice')
        ->and(DB::table('billing_item_prices')->where('price_vnd', 249_000)->count())->toBe(0);
});

it('refuses in plain words a second checkout for a website whose plan another session is opening, without a deadlock', function (): void {
    $staff = corStaff();
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $price = (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('id');
    $subUlid = (string) Str::ulid();
    $rival = corSession();

    try {
        corRivalWrites($rival, <<<SQL
            INSERT INTO subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status)
            VALUES ('{$subUlid}', 1, 1, {$item}, 'plan', 1, 'monthly', {$price}, 'pending');
            SQL.corCheckoutSql($subUlid, 'new', $item, $price, 299_000));

        $refusal = null;
        try {
            app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
        } catch (CheckoutRefused $e) {
            $refusal = $e->reason;
        }
        $errors = corRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($refusal)->toBe(CheckoutRefused::OPEN_EXISTS)
        ->and(DB::table('subscriptions')->pluck('ulid')->all())->toBe([$subUlid])
        ->and(DB::table('billing_checkouts')->count())->toBe(1);
});

it('refuses in plain words a plan for a website another session has just made pay for one', function (): void {
    $staff = corStaff();
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $price = (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('id');
    $subUlid = (string) Str::ulid();
    $rival = corSession();

    try {
        corRivalWrites($rival, <<<SQL
            INSERT INTO subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status, current_period_start, current_period_end)
            VALUES ('{$subUlid}', 1, 1, {$item}, 'plan', 1, 'monthly', {$price}, 'active', now() - interval '1 day', now() + interval '29 days')
            SQL);

        $refusal = null;
        try {
            app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
        } catch (CheckoutRefused $e) {
            $refusal = $e->reason;
        }
        $errors = corRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($refusal)->toBe(CheckoutRefused::ALREADY_SUBSCRIBED)
        ->and(DB::table('subscriptions')->pluck('ulid')->all())->toBe([$subUlid])
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
});

it('refuses in plain words a first plan for a website while another session opens one for another website of the customer', function (): void {
    $staff = corStaff();
    $subUlid = (string) Str::ulid();
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $price = (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('id');
    $lock = OpenCheckout::PENDING_LOCK.'1';
    $rival = corSession();

    try {
        // as OpenCheckout does for website B: the customer's lock, then its pending plan, not committed yet
        corRivalWrites($rival, <<<SQL
            SELECT pg_advisory_xact_lock(hashtextextended('{$lock}', 0));
            INSERT INTO subscriptions (ulid, tenant_id, site_id, item_id, kind, quantity, cycle, price_id, status)
            VALUES ('{$subUlid}', 1, 2, {$item}, 'plan', 1, 'monthly', {$price}, 'pending')
            SQL);

        $refusal = null;
        try {
            app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
        } catch (CheckoutRefused $e) {
            $refusal = $e->reason;
        }
        $errors = corRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($refusal)->toBe(CheckoutRefused::PENDING_SITE_EXISTS)
        ->and(DB::table('subscriptions')->pluck('ulid')->all())->toBe([$subUlid])
        ->and(DB::table('billing_checkouts')->count())->toBe(0);
});

it('refuses in plain words a second checkout for a pending plan another session is opening one for', function (): void {
    $staff = corStaff();
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $price = (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('id');
    $subUlid = (string) Str::ulid();
    DB::table('subscriptions')->insert([
        'ulid' => $subUlid, 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $item, 'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly',
        'price_id' => $price, 'status' => 'pending',
    ]);
    $rival = corSession();

    try {
        // the opener's order: the item (KEY SHARE), the subscription (FOR UPDATE), then the checkout
        corRivalWrites($rival, <<<SQL
            SELECT id FROM billing_items WHERE id = {$item} FOR KEY SHARE;
            SELECT id FROM subscriptions WHERE ulid = '{$subUlid}' FOR UPDATE;
            SQL.corCheckoutSql($subUlid, 'new', $item, $price, 299_000));

        $refusal = null;
        try {
            app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
        } catch (CheckoutRefused $e) {
            $refusal = $e->reason;
        }
        $errors = corRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($refusal)->toBe(CheckoutRefused::OPEN_EXISTS)
        ->and(DB::table('subscriptions')->pluck('ulid')->all())->toBe([$subUlid])
        ->and(DB::table('billing_checkouts')->count())->toBe(1);
});

it('opens a checkout at the price in force once staff have cancelled a scheduled price of the item at that moment', function (): void {
    $staff = corStaff();
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $now = (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('id');
    $scheduled = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() + interval '20 days'"), 'price_vnd' => 349_000, 'yearly_months' => 10, 'apply_to' => 'renewal',
    ]);
    $rival = corSession();

    try {
        // CancelScheduledPrice's order: the item FOR UPDATE, then its price
        corRivalWrites($rival, <<<SQL
            SELECT id FROM billing_items WHERE id = {$item} FOR UPDATE;
            UPDATE billing_item_prices SET cancelled_at = now() WHERE id = {$scheduled}
            SQL);

        $opened = app(OpenCheckout::class)->plan($staff, 'SITEA000000000000000000001', 'plan.biz', 'monthly', 'https://a.test/admin/thanh-toan');
        $errors = corRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and(DB::table('billing_item_prices')->where('id', $scheduled)->value('cancelled_at'))->not->toBeNull()
        ->and((int) DB::table('billing_checkout_lines')->sole()->price_id)->toBe($now)
        ->and($opened->amountVnd)->toBe(328_900);
});

it('refuses to cancel a scheduled price an early renewal is holding at that moment, then cancels it once the checkout is cancelled', function (): void {
    $staff = corStaff();
    $item = (int) DB::table('billing_items')->where('code', 'plan.biz')->value('id');
    $now = (int) DB::table('billing_item_prices')->where('item_id', $item)->whereRaw('effective_from <= clock_timestamp()')->orderByDesc('effective_from')->value('id');
    $scheduled = (int) DB::connection('pgsql_admin')->table('billing_item_prices')->insertGetId([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() + interval '20 days'"), 'price_vnd' => 349_000, 'yearly_months' => 10, 'apply_to' => 'renewal',
    ]);
    $subUlid = (string) Str::ulid();
    DB::table('subscriptions')->insert([
        'ulid' => $subUlid, 'tenant_id' => 1, 'site_id' => 1, 'item_id' => $item, 'kind' => 'plan', 'quantity' => 1, 'cycle' => 'monthly',
        'price_id' => $now, 'status' => 'active', 'current_period_start' => now()->subDays(27), 'current_period_end' => now()->addDays(3),
    ]);
    $cancelPrice = function () use ($staff): ?string {
        try {
            app(CancelScheduledPrice::class)->handle($staff, 'plan.biz');
        } catch (CatalogChangeRejected $e) {
            return $e->reason;
        }

        return null;
    };
    $rival = corSession();

    try {
        corRivalWrites($rival, corCheckoutSql($subUlid, 'renew', $item, $scheduled, 349_000));
        $refusal = $cancelPrice();
        $errors = corRivalErrors($rival);
    } finally {
        pg_close($rival);
    }

    expect($errors)->toBe([])
        ->and($refusal)->toBe(BillingRefusal::HELD_BY_CHECKOUT)
        ->and(DB::table('billing_item_prices')->where('id', $scheduled)->value('cancelled_at'))->toBeNull();

    app(CancelCheckout::class)->handle($staff, (string) DB::table('billing_checkouts')->value('ulid'));
    expect($cancelPrice())->toBeNull()
        ->and(DB::table('billing_item_prices')->where('id', $scheduled)->value('cancelled_at'))->not->toBeNull();
});
