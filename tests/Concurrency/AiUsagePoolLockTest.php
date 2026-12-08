<?php

use App\Modules\Admin\Support\Ai\AiAttempt;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Admin\Support\Ai\AiUsageRefused;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Two websites of one subscription racing for its last AI words. The pool is one row per customer
 * and month (ai_usage_monthly), changed by a single UPDATE that refuses to pass the limit: the second
 * website waits on the row until the first commits, then sees the first's count and is refused —
 * the pool is never passed and nothing is lost or counted twice. Another customer does not wait.
 *
 * PHP runs one statement at a time, so the race is staged on two real connections: the first
 * website's settle runs on pgsql_admin inside its tenant context and stays uncommitted while the
 * second runs on the app connection with a short lock_timeout.
 */

beforeEach(function (): void {
    seedTenancy(); // tenant 1: sites 1 and 2
    $admin = DB::connection('pgsql_admin');
    $admin->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily restart identity');
    $admin->statement('select public.ai_usage_months_ensure()');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily restart identity');
});

function aplAttempt(int $units): AiAttempt
{
    $ulid = (string) Str::ulid();

    return new AiAttempt(
        ulid: $ulid, requestUlid: $ulid, attempt: 1, task: 'translate', channelId: 1, keyId: 1, status: 'ok',
        period: now('UTC')->startOfMonth()->toDateString(), costMicroUsd: 100, book: 'words', units: $units, limit: 100,
    );
}

/** The second website's settle, waiting at most 300 ms for the pool's row: the SQLSTATE or the outcome. */
function aplSettle(int $site, int $units): string
{
    try {
        return app(Tenancy::class)->enter($site, function () use ($units): string {
            DB::statement("set local lock_timeout = '300ms'");

            return app(AiUsageLedger::class)->settle(aplAttempt($units))->outcome;
        });
    } catch (AiUsageRefused $e) {
        return $e->reason;
    } catch (QueryException $e) {
        return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
    }
}

function aplUsed(int $tenant): int
{
    return (int) DB::connection('pgsql_admin')->table('ai_usage_monthly')->where('tenant_id', $tenant)->value('words_used');
}

/** The first website's settle on pgsql_admin, left uncommitted. */
function aplHoldOpen(int $site, int $units): void
{
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    $admin->select('select set_config(?, ?, true)', ['app.current_site_id', (string) $site]);
    $a = aplAttempt($units);
    $admin->select(
        'select * from public.ai_usage_settle(p_ulid => ?, p_request_ulid => ?, p_attempt => 1::smallint, p_part => null, p_task => ?, '
        .'p_channel_id => 1, p_key_id => 1, p_status => ?, p_error_code => null, p_input_tokens => 0, p_output_tokens => 0, '
        .'p_cache_read_tokens => 0, p_cache_write_tokens => 0, p_images => 0::smallint, p_search_calls => 0::smallint, '
        .'p_cost_micro_usd => 100, p_book => ?, p_units => ?, p_hold_ulid => null, p_limit => 100, p_period => ?::date, '
        .'p_latency_ms => null, p_user_id => null)',
        [$a->ulid, $a->requestUlid, $a->task, $a->status, $a->book, $units, $a->period],
    );
}

it('lets exactly one of two websites of a subscription take its last words', function (): void {
    expect(aplSettle(1, 90))->toBe('settled'); // 10 words left in the pool
    $admin = DB::connection('pgsql_admin');

    aplHoldOpen(1, 8);
    try {
        // site 2 waits on the pool's row: it does not pass on the old count
        expect(aplSettle(2, 8))->toBe('55P03')
            // another customer is not held up
            ->and(aplSettle(3, 8))->toBe('settled');
    } finally {
        $admin->commit();
    }

    // once the first committed, the second sees its count: only the 2 words left are charged
    // (adapted: clamped and recorded with its cost, no longer refused), never past the pool
    expect(aplSettle(2, 8))->toBe('clamped')
        ->and(aplUsed(1))->toBe(100)
        ->and(aplSettle(2, 1))->toBe('clamped')
        ->and(aplUsed(1))->toBe(100)
        ->and(aplUsed(2))->toBe(8)
        ->and((int) $admin->table('ai_usage_monthly')->where('tenant_id', 1)->value('calls'))->toBe(4)
        ->and((int) $admin->table('ai_usage_monthly')->where('tenant_id', 1)->value('cost_micro_usd'))->toBe(400)
        ->and($admin->table('ai_usage_events')->count())->toBe(5);
});

it('lets exactly one first settle of the month make the pool\'s row', function (): void {
    $admin = DB::connection('pgsql_admin');

    aplHoldOpen(1, 60);
    try {
        expect(aplSettle(2, 60))->toBe('55P03'); // waits on the other's new row instead of making a second one
    } finally {
        $admin->commit();
    }

    // adapted: the second charge is clamped to the 40 left instead of refused
    expect(aplSettle(2, 60))->toBe('clamped')
        ->and(aplUsed(1))->toBe(100)
        ->and($admin->table('ai_usage_monthly')->where('tenant_id', 1)->count())->toBe(1);
});
