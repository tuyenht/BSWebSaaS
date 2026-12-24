<?php

use App\Modules\Billing\Actions\SavePromotion;
use App\Modules\Billing\Actions\SubmitPromotion;
use App\Modules\Billing\Exceptions\PromotionRefused;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Support\PromotionTerms;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PgSql\Connection;
use PgSql\Result;

/*
 * The platform's promotions with two sessions at once. A submission waits for a save under way and judges
 * what that save left; two orders that take one code at the same moment both go through.
 *
 * The second session is outside Laravel (app_user through PgBouncer). Whoever must wait is seen waiting in
 * pg_locks before the other commits, so no sleep decides the order; a lock is given up after 10 s, so a test
 * that goes wrong fails instead of hanging.
 */

beforeEach(function (): void {
    pprReset();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(PlatformAccess::class)->forgetMemo();
});

afterEach(function (): void {
    pprReset();
});

function pprReset(): void
{
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate billing_promotions, billing_checkouts, billing_items, audit_logs restart identity cascade');
}

/** A draft of 10 % off every plan with a budget of 1 000 000 ₫, saved by $by; its ulid. */
function pprDraft(User $by): string
{
    return app(SavePromotion::class)->handle($by, null, PromotionTerms::from(
        'Chào hè', startsAt: now()->subDay(), budgetVnd: 1_000_000, code: 'CHAOHE', benefits: [['item' => null, 'percent_bp' => 1_000]],
    ));
}

function pprStaff(): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh() ?? $user;
}

function pprSession(): Connection
{
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql');
    $quote = fn (int|string $v): string => "'".addcslashes((string) $v, "'\\")."'";
    $conn = pg_connect(sprintf('host=%s port=%s dbname=%s user=%s password=%s', $quote($c['host']), $quote($c['port']), $quote($c['database']), $quote($c['username']), $quote($c['password'])), PGSQL_CONNECT_FORCE_NEW);
    assert($conn instanceof Connection);

    return $conn;
}

/** Waits, in the session that runs it, until another session waits for a lock it holds (10 s at most). */
function pprUntilWaitedFor(): string
{
    return <<<'SQL'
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
        $$
        SQL;
}

/** The first error of what $conn was sent, or null once all of it went through. */
function pprError(Connection $conn): ?string
{
    $error = null;
    while (($result = pg_get_result($conn)) instanceof Result) {
        $error ??= pg_result_error($result) ?: null;
    }

    return $error;
}

/** An open order of customer 1, 110 000 ₫ for a service; its id. */
function pprOrder(): int
{
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'ppr.'.Str::lower(Str::random(8)), 'kind' => 'service', 'recurrence' => 'monthly', 'scope' => 'site']);
    $price = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 100_000]);

    return DB::transaction(function () use ($item, $price): int {
        $id = (int) DB::table('billing_checkouts')->insertGetId([
            'ulid' => (string) Str::ulid(), 'code' => Str::upper(Str::random(10)), 'tenant_id' => 1, 'site_id' => 1, 'purpose' => 'service',
            'net_vnd' => 100_000, 'vat_vnd' => 10_000, 'amount_vnd' => 110_000, 'pricing_version' => 1, 'status' => 'open', 'gateway' => 'self', 'expires_at' => now()->addDays(3),
        ]);
        DB::table('billing_checkout_lines')->insert([
            'checkout_id' => $id, 'item_id' => $item, 'price_id' => $price, 'label' => 'Dịch vụ', 'quantity' => 1,
            'unit_price_vnd' => 100_000, 'discount_vnd' => 0, 'net_vnd' => 100_000, 'tax_code' => 'vat', 'vat_rate_bp' => 1000,
        ]);

        return $id;
    });
}

it('makes a submission wait for a save under way, then refuses it: the terms are not the ones that were read', function (): void {
    $staff = pprStaff();
    $ulid = pprDraft($staff);
    $row = Promotion::query()->where('ulid', $ulid)->firstOrFail();
    $other = pprSession();

    // the other session takes the budget away and has not committed: at once approved before, waiting after
    $saved = pg_query($other, "BEGIN; UPDATE billing_promotions SET budget_vnd = NULL, updated_at = clock_timestamp() WHERE id = {$row->id}");
    expect($saved)->toBeInstanceOf(Result::class)
        ->and(pg_send_query($other, pprUntilWaitedFor().'; COMMIT'))->toBeTrue();

    $reason = null;
    try {
        DB::transaction(function () use ($staff, $ulid, $row): void {
            DB::statement("set local lock_timeout = '10s'");
            app(SubmitPromotion::class)->handle($staff, $ulid, $row->updated_at);
        });
    } catch (PromotionRefused $e) {
        $reason = $e->reason;
    }
    $error = pprError($other);
    pg_close($other);

    expect($error)->toBeNull()                                                                         // the submission was seen waiting
        ->and($reason)->toBe(PromotionRefused::CHANGED_SINCE)
        ->and(Promotion::query()->where('ulid', $ulid)->first(['status', 'budget_vnd'])?->only(['status', 'budget_vnd']))->toBe(['status' => 'draft', 'budget_vnd' => null]);
});

it('lets two orders record a use of one promotion and count it at the same moment', function (): void {
    $staff = pprStaff();
    $ulid = pprDraft($staff);
    $row = Promotion::query()->where('ulid', $ulid)->firstOrFail();
    app(SubmitPromotion::class)->handle($staff, $ulid, $row->updated_at);
    $code = (int) DB::table('billing_promotion_codes')->where('promotion_id', $row->id)->value('id');
    $use = fn (int $order): string => sprintf(
        "INSERT INTO billing_promotion_redemptions (ulid, promotion_id, code_id, tenant_id, checkout_id, discount_vnd, offer) VALUES ('%s', %d, %d, 1, %d, 10000, '{}')",
        (string) Str::ulid(), $row->id, $code, $order,
    );
    $count = "UPDATE billing_promotions SET used_count = used_count + 1, used_vnd = used_vnd + 10000 WHERE id = {$row->id} AND status = 'approved'";
    [$first, $second] = [pprOrder(), pprOrder()];
    $other = pprSession();

    DB::beginTransaction();
    try {
        DB::statement("set local lock_timeout = '10s'");
        DB::statement($use($first));
        // both hold the promotion for their use before either counts it
        expect(pg_query($other, "BEGIN; SET LOCAL lock_timeout = '10s'; ".$use($second)))->toBeInstanceOf(Result::class)
            ->and(DB::update($count))->toBe(1)
            ->and(pg_send_query($other, "{$count}; COMMIT"))->toBeTrue();
        DB::statement(pprUntilWaitedFor());
        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();

        throw $e;
    }
    $error = pprError($other);
    pg_close($other);

    expect($error)->toBeNull()
        ->and(DB::table('billing_promotion_redemptions')->count())->toBe(2)
        ->and(Promotion::query()->where('ulid', $ulid)->first(['used_count', 'used_vnd'])?->only(['used_count', 'used_vnd']))->toBe(['used_count' => 2, 'used_vnd' => 20_000]);
});
