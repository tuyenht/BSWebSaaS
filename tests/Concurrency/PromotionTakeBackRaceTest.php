<?php

use App\Modules\Billing\Actions\ConfirmPayment;
use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Actions\TakeBackPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\ConfirmedPayment;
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
 * Two people taking the discount of one refunded order back at the same moment, and the re-count of a
 * promotion while an order that takes it is being written. The other session is a real app_user connection
 * that writes what the other person or the other order writes.
 */

beforeEach(function (): void {
    pbrReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
    TransferAccount::tidy('970436', '0123456789', 'Công ty TNHH Bảo Sơn')->save();
    DB::table('billing_accounts')->insert([
        'tenant_id' => 1, 'gateway' => 'self', 'gateway_client_ref' => 'TENANT0000000000000000001', 'buyer_kind' => 'person',
        'buyer_name' => 'Nguyễn Văn An', 'invoice_email' => 'an@anvinh.test',
    ]);
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'service.back', 'kind' => 'service', 'recurrence' => 'once', 'scope' => 'site', 'is_sold' => true]);
    DB::table('billing_item_prices')->insert(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000]);
});

afterEach(function (): void {
    pbrReset();
});

function pbrReset(): void
{
    truncateRbac();
    seedTenancy();
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate billing_promotions, billing_checkouts, subscriptions, billing_items, audit_logs restart identity cascade');
    $admin->table('platform_settings')->where('group_name', 'billing')->delete();
}

function pbrStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

/** A running promotion, code THULAI: a tenth off the service sold here. */
function pbrPromotion(): Promotion
{
    $staff = pbrStaff();
    $ulid = app(SavePromotion::class)->handle($staff, null, PromotionTerms::from(
        name: 'Thu lại', startsAt: now()->subDay(), budgetVnd: 1_000_000, code: 'THULAI', benefits: [['item' => 'service.back', 'percent_bp' => 1_000]],
    ), null);
    $row = fn (): Promotion => Promotion::query()->where('ulid', $ulid)->firstOrFail();
    app(SubmitPromotion::class)->handle($staff, $ulid, $row()->updated_at);

    return $row();
}

function pbrSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    assert($conn instanceof Connection);

    return $conn;
}

/**
 * Runs $first in another session, then $ours while that session is not committed. It goes on once $until
 * holds (looked at every 5 ms), runs $then, and commits; the test fails when $until never came to hold, or
 * $never did before it.
 */
function pbrDuring(string $first, Closure $ours, string $until, string $then = 'SELECT 1', string $never = 'false'): void
{
    $rival = pbrSession();
    expect(pg_query($rival, "BEGIN; SET LOCAL lock_timeout = '10s'; {$first}"))->toBeInstanceOf(Result::class)
        ->and(pg_send_query($rival, <<<SQL
            DO \$\$
            BEGIN
                FOR i IN 1..2000 LOOP
                    IF {$never} THEN
                        RAISE EXCEPTION 'what must not happen happened';
                    END IF;
                    IF {$until} THEN
                        RETURN;
                    END IF;
                    PERFORM pg_sleep(0.005);
                END LOOP;
                RAISE EXCEPTION 'nothing happened';
            END
            \$\$; {$then}; COMMIT
            SQL))->toBeTrue();
    try {
        $ours();
    } finally {
        $error = null;
        while (($result = pg_get_result($rival)) instanceof Result) {
            $error ??= pg_result_error($result) ?: null;
        }
        pg_close($rival);
    }
    expect($error)->toBeNull();
}

/** Somebody waits for the session that asks. */
const PBR_WAITED = 'EXISTS (SELECT 1 FROM pg_locks l WHERE NOT l.granted AND pg_backend_pid() = ANY (pg_blocking_pids(l.pid)))';

/** What another customer's order that takes the promotion writes before it is counted: the order, its line, its use. */
function pbrOrderSql(Promotion $promotion): string
{
    $tenant = (int) DB::connection('pgsql_admin')->table('tenants')->insertGetId(['ulid' => (string) Str::ulid(), 'name' => 'Khách khác', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    [$ulid, $use, $code] = [(string) Str::ulid(), (string) Str::ulid(), Str::upper(Str::random(8))];

    return <<<SQL
        INSERT INTO billing_checkouts (ulid, code, tenant_id, purpose, net_vnd, vat_vnd, amount_vnd, pricing_version, status, gateway, expires_at)
        VALUES ('{$ulid}', '{$code}', {$tenant}, 'service', 90000, 9000, 99000, 1, 'open', 'self', now() + interval '7 days');
        INSERT INTO billing_checkout_lines (checkout_id, item_id, price_id, label, quantity, unit_price_vnd, discount_vnd, promotion_discount_vnd, net_vnd, tax_code, vat_rate_bp)
        SELECT c.id, p.item_id, p.id, 'Dịch vụ', 1, 100000, 10000, 10000, 90000, 'vat', 1000 FROM billing_checkouts c, billing_item_prices p WHERE c.ulid = '{$ulid}';
        INSERT INTO billing_promotion_redemptions (ulid, promotion_id, code_id, tenant_id, checkout_id, discount_vnd, offer)
        SELECT '{$use}', k.promotion_id, k.id, {$tenant}, c.id, 10000, '{}' FROM billing_checkouts c, billing_promotion_codes k WHERE c.ulid = '{$ulid}' AND k.promotion_id = {$promotion->id}
        SQL;
}

function pbrCountSql(Promotion $promotion): string
{
    return "UPDATE billing_promotions SET used_count = used_count + 1, used_vnd = used_vnd + 10000 WHERE id = {$promotion->id}";
}

/** @return array{0: int, 1: int, 2: int} uses and money counted, uses recorded */
function pbrCounts(Promotion $promotion): array
{
    $row = DB::table('billing_promotions')->where('id', $promotion->id)->first(['used_count', 'used_vnd']);

    return [(int) ($row->used_count ?? -1), (int) ($row->used_vnd ?? -1), DB::table('billing_promotion_redemptions')->count()];
}

function pbrFix(): Closure
{
    return fn () => test()->artisan('billing:reconcile-promotions', ['--fix' => true])->assertSuccessful()->execute();
}

it('reads what is taken back once the other person is done: the same refund counts once, a larger one adds the rest, and one who saw nothing taken back is told', function (int $refunded, int $shown, ?string $refused, int $back): void {
    $promotion = pbrPromotion();
    $staff = pbrStaff();
    $opened = app(OpenCheckout::class)->services($staff, 'SITEA000000000000000000001', ['service.back' => 1], null, 'https://a.test/admin/thanh-toan', promotionCode: 'THULAI');
    expect(app(ConfirmPayment::class)->handle($staff, $opened->ulid, $opened->amountVnd, 'FTPBR1', now())->result)->toBe(ConfirmedPayment::APPLIED);
    // the other person: half of the order refunded
    $half = <<<SQL
        SELECT 1 FROM billing_checkouts WHERE ulid = '{$opened->ulid}' FOR UPDATE;
        INSERT INTO billing_promotion_reversals (redemption_id, kind, discount_vnd, reason) SELECT id, 'taken_back', 5000, 'Hoàn một nửa' FROM billing_promotion_redemptions;
        UPDATE billing_promotions SET used_vnd = used_vnd - 5000 WHERE id = {$promotion->id}
        SQL;
    $reason = null;
    pbrDuring($half, function () use ($staff, $opened, $refunded, $shown, &$reason): void {
        try {
            app(TakeBackPromotion::class)->handle($staff, $opened->ulid, [1 => ['refunded' => $refunded, 'parts' => 4]], $shown, 'Khách dừng giữa chừng');
        } catch (PromotionRefused $e) {
            $reason = $e->reason;
        }
    }, PBR_WAITED);

    expect($reason)->toBe($refused)
        ->and((int) DB::table('billing_promotion_reversals')->sum('discount_vnd'))->toBe($back)
        ->and(pbrCounts($promotion))->toBe([1, 10_000 - $back, 1]);
})->with([
    'the same half, both shown nothing taken back' => [2, 0, 'taken_back_since', 5_000],
    'the whole order, shown nothing taken back' => [4, 0, 'taken_back_since', 5_000],
    'the same half' => [2, 5_000, 'nothing_to_take_back', 5_000],
    'three quarters' => [3, 5_000, null, 7_500],
    'the whole order' => [4, 5_000, null, 10_000],
]);

it('waits for an order being counted, then counts it with the rest', function (): void {
    $promotion = pbrPromotion();
    DB::connection('pgsql_admin')->table('billing_promotions')->where('id', $promotion->id)->update(['used_count' => 5, 'used_vnd' => 50_000]);

    pbrDuring(pbrOrderSql($promotion).'; '.pbrCountSql($promotion), pbrFix(), PBR_WAITED);
    expect(pbrCounts($promotion))->toBe([1, 10_000, 1]);
});

it('does not wait for an order that recorded its use and has yet to count it, whose count then adds up', function (): void {
    $promotion = pbrPromotion();
    DB::connection('pgsql_admin')->table('billing_promotions')->where('id', $promotion->id)->update(['used_count' => 5, 'used_vnd' => 50_000]);

    pbrDuring(pbrOrderSql($promotion), pbrFix(), until: "EXISTS (SELECT 1 FROM billing_promotions WHERE id = {$promotion->id} AND used_count = 0)",
        then: pbrCountSql($promotion), never: PBR_WAITED);
    expect(pbrCounts($promotion))->toBe([1, 10_000, 1]);
});
