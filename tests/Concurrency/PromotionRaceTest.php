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

/** SQL that writes an open order of customer 1 for a service, 10 000 ₫ off it by promotion $promotion, and records the use. */
function pprOrderSql(int $promotion, int $code): string
{
    $item = (int) DB::table('billing_items')->insertGetId(['code' => 'ppr.'.Str::lower(Str::random(8)), 'kind' => 'service', 'recurrence' => 'monthly', 'scope' => 'site']);
    $price = (int) DB::table('billing_item_prices')->insertGetId(['item_id' => $item, 'effective_from' => now(), 'price_vnd' => 110_000]);
    [$ulid, $use, $order] = [(string) Str::ulid(), (string) Str::ulid(), Str::upper(Str::random(10))];

    return <<<SQL
        INSERT INTO billing_checkouts (ulid, code, tenant_id, site_id, purpose, net_vnd, vat_vnd, amount_vnd, pricing_version, status, gateway, expires_at)
        VALUES ('{$ulid}', '{$order}', 1, 1, 'service', 100000, 10000, 110000, 1, 'open', 'self', now() + interval '3 days');
        INSERT INTO billing_checkout_lines (checkout_id, item_id, price_id, label, quantity, unit_price_vnd, discount_vnd, promotion_discount_vnd, net_vnd, tax_code, vat_rate_bp)
        SELECT c.id, {$item}, {$price}, 'Dịch vụ', 1, 110000, 10000, 10000, 100000, 'vat', 1000 FROM billing_checkouts c WHERE c.ulid = '{$ulid}';
        INSERT INTO billing_promotion_redemptions (ulid, promotion_id, code_id, tenant_id, checkout_id, discount_vnd, offer)
        SELECT '{$use}', {$promotion}, {$code}, 1, c.id, 10000, '{}' FROM billing_checkouts c WHERE c.ulid = '{$ulid}'
        SQL;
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
    $count = "UPDATE billing_promotions SET used_count = used_count + 1, used_vnd = used_vnd + 10000 WHERE id = {$row->id} AND status = 'approved'";
    [$first, $second] = [pprOrderSql($row->id, $code), pprOrderSql($row->id, $code)];
    $other = pprSession();

    DB::beginTransaction();
    try {
        DB::statement("set local lock_timeout = '10s'");
        DB::unprepared($first);
        // both hold the promotion for their use before either counts it
        expect(pg_query($other, "BEGIN; SET LOCAL lock_timeout = '10s'; ".$second))->toBeInstanceOf(Result::class)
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
