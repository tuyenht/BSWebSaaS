<?php

use App\Modules\Billing\Actions\CancelCheckout;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Billing\Support\TransferAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use PgSql\Result;

/*
 * An order that takes a promotion while another session holds the same promotion, not committed: the order
 * waits, then judges the promotion as the other left it. The other session is a real app_user connection that
 * writes what the other order, the stop or the payment writes, and commits only once the order is seen waiting.
 */

const POR_SITE = 'SITEA000000000000000000001';

beforeEach(function (): void {
    porReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'service.race', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
    DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000]);
});

afterEach(function (): void {
    porReset();
});

function porReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_promotions, billing_checkouts, subscriptions, billing_items, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function porStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** A running promotion, code CUNGLUC: a tenth off the service sold here. */
function porPromotion(mixed ...$with): Promotion
{
    $staff = porStaff();
    $ulid = app(SavePromotion::class)->handle($staff, null, PromotionTerms::from(...[
        'name' => 'Cùng lúc', 'startsAt' => now()->subDay(), 'budgetVnd' => 1_000_000, 'code' => 'CUNGLUC',
        'benefits' => [['item' => 'service.race', 'percent_bp' => 1_000]], ...$with,
    ]), null);
    $row = fn (): Promotion => Promotion::query()->where('ulid', $ulid)->firstOrFail();
    app(SubmitPromotion::class)->handle($staff, $ulid, $row()->updated_at);

    return $row();
}

function porSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    assert($conn instanceof Connection);

    return $conn;
}

/** What another order that takes the promotion writes, for customer $tenant: the order, its use and the count. */
function porOrderSql(Promotion $promotion, int $tenant): string
{
    [$ulid, $use, $code] = [(string) Str::ulid(), (string) Str::ulid(), Str::upper(Str::random(8))];

    return <<<SQL
        INSERT INTO billing_checkouts (ulid, code, tenant_id, purpose, net_vnd, vat_vnd, amount_vnd, pricing_version, status, gateway, expires_at)
        VALUES ('{$ulid}', '{$code}', {$tenant}, 'service', 90000, 9000, 99000, 1, 'open', 'self', now() + interval '7 days');
        INSERT INTO billing_checkout_lines (checkout_id, item_id, price_id, label, quantity, unit_price_vnd, discount_vnd, promotion_discount_vnd, net_vnd, tax_code, vat_rate_bp)
        SELECT c.id, p.item_id, p.id, 'Dịch vụ', 1, 100000, 10000, 10000, 90000, 'vat', 1000 FROM billing_checkouts c, billing_item_prices p WHERE c.ulid = '{$ulid}';
        INSERT INTO billing_promotion_redemptions (ulid, promotion_id, code_id, tenant_id, checkout_id, discount_vnd, offer)
        SELECT '{$use}', k.promotion_id, k.id, {$tenant}, c.id, 10000, '{}' FROM billing_checkouts c, billing_promotion_codes k WHERE c.ulid = '{$ulid}' AND k.promotion_id = {$promotion->id};
        UPDATE billing_promotions SET used_count = used_count + 1, used_vnd = used_vnd + 10000 WHERE id = {$promotion->id}
        SQL;
}

/**
 * Runs $sql in another session, then $ours while that session is not committed: it commits once $ours is seen
 * waiting for it. The reason $ours is refused with, or null.
 */
function porAgainst(string $sql, Closure $ours): ?string
{
    $rival = porSession();
    expect(pg_query($rival, "BEGIN; SET LOCAL lock_timeout = '10s'; {$sql}"))->toBeInstanceOf(Result::class)
        ->and(pg_send_query($rival, <<<'SQL'
            DO $$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid))) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.005);
                END LOOP;
                RAISE EXCEPTION 'nobody waited';
            END
            $$; COMMIT
            SQL))->toBeTrue();
    $reason = null;
    try {
        $ours();
    } catch (CheckoutRefused $e) {
        $reason = $e->reason;
    }
    $error = null;
    while (($result = pg_get_result($rival)) instanceof Result) {
        $error ??= pg_result_error($result) ?: null;
    }
    pg_close($rival);
    expect($error)->toBeNull();                                                                        // it was waited for, and committed

    return $reason;
}

function porOpen(): Closure
{
    $staff = porStaff();

    return fn () => app(OpenCheckout::class)->services($staff, POR_SITE, ['service.race' => 1], null, 'https://a.test/admin/thanh-toan', promotionCode: 'CUNGLUC');
}

/** @return array{0: int, 1: int, 2: int, 3: int} uses and money counted, uses recorded, orders */
function porCounts(Promotion $promotion): array
{
    $row = DB::table('billing_promotions')->where('id', $promotion->id)->first(['used_count', 'used_vnd']);

    return [(int) ($row->used_count ?? -1), (int) ($row->used_vnd ?? -1), DB::table('billing_promotion_redemptions')->count(), DB::table('billing_checkouts')->count()];
}

function porOther(): int
{
    return (int) DB::connection('pgsql_admin')->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Khách khác', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
}

it('sells the last use, or the last of the budget, to one of two customers, and leaves nothing of the other\'s order', function (array $with): void {
    $promotion = porPromotion(...$with);

    expect(porAgainst(porOrderSql($promotion, porOther()), porOpen()))->toBe('promotion_used_up')
        ->and(porCounts($promotion))->toBe([1, 10_000, 1, 1]);
})->with([
    'one use' => [['maxUses' => 1]],
    'the budget of one order' => [['budgetVnd' => 19_999]],
]);

it('lets both orders through when there is room for both', function (): void {
    $promotion = porPromotion(maxUses: 2, budgetVnd: 20_000);

    expect(porAgainst(porOrderSql($promotion, porOther()), porOpen()))->toBeNull()
        ->and(porCounts($promotion))->toBe([2, 20_000, 2, 2]);
});

it('sells one use to a customer who orders twice at the same moment', function (): void {
    $promotion = porPromotion();

    expect(porAgainst(porOrderSql($promotion, 1), porOpen()))->toBe('promotion_already_used')
        ->and(porCounts($promotion))->toBe([1, 10_000, 1, 1]);
});

it('refuses an order as ended when the promotion is stopped while the order is being written', function (): void {
    $promotion = porPromotion();
    $stop = "UPDATE billing_promotions SET status = 'stopped', stopped_by = {$promotion->created_by}, stopped_at = now(), updated_at = clock_timestamp() WHERE id = {$promotion->id}";

    expect(porAgainst("SELECT 1 FROM billing_promotions WHERE id = {$promotion->id} FOR UPDATE; {$stop}", porOpen()))->toBe('promotion_ended')
        ->and(porCounts($promotion))->toBe([0, 0, 0, 0]);
});

it('keeps the use of an order paid while staff cancel it', function (): void {
    $promotion = porPromotion();
    $opened = porOpen()();
    $staff = porStaff();
    $pay = "UPDATE billing_checkouts SET status = 'paid', gateway_ref = 'FTPOR1', received_vnd = amount_vnd, paid_at = now(), applied_at = now() WHERE ulid = '{$opened->ulid}'";

    expect(porAgainst($pay, fn () => app(CancelCheckout::class)->handle($staff, $opened->ulid)))->toBe('not_cancellable')
        ->and(porCounts($promotion))->toBe([1, 10_000, 1, 1])
        ->and(DB::table('billing_promotion_reversals')->count())->toBe(0);
});
