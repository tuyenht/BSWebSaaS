<?php

use App\Modules\Admin\Support\Ai\AiQuotaBook;
use App\Modules\Admin\Support\Ai\AiUsageLedger;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Two websites of one customer holding the pool's last AI words at the same moment (per-row holds,
 * migration 2108_01_01_000200). Holds of one subscription, month and book queue on one transaction
 * advisory lock, never on the month's row: the second waits until the first commits, then sees the
 * first's row and is refused when both do not fit. Another customer does not wait.
 *
 * Staged on two real connections: the first hold runs on pgsql_admin inside site 1's context and
 * stays uncommitted while the second runs through the ledger's own connection (lock_timeout 3 s).
 */

beforeEach(function (): void {
    seedTenancy(); // tenant 1: sites 1 and 2
    resetAiLedger();
    $admin = DB::connection('pgsql_admin');
    $admin->table('tenants')->insert(['ulid' => 'TENANT0000000000000000002', 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 2, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily restart identity');
});

/** Site $site holds $units of 100 through the app's ledger: the units left, null, or the SQLSTATE. */
function ahrHold(int $site, int $units): int|string|null
{
    try {
        return app(Tenancy::class)->enter($site, fn (): ?int => app(AiUsageLedger::class)->hold(
            (string) Str::ulid(), app(AiQuotaBook::class)->period(), 'words', $units, 100, 300,
        ));
    } catch (QueryException $e) {
        return is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : 'unknown';
    }
}

it('lets exactly one of two websites of a customer hold the last words, and keeps another customer moving', function (): void {
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $admin->select('select set_config(?, ?, true)', ['app.current_site_id', '1']);
        expect((int) $admin->scalar('select public.ai_usage_hold(?, ?::date, ?, ?::bigint, ?::bigint, ?::integer)', [
            (string) Str::ulid(), app(AiQuotaBook::class)->period(), 'words', 60, 100, 300,
        ]))->toBe(40);

        // site 2 waits for the first hold: it never passes on the count before it
        expect(ahrHold(2, 60))->toBe('55P03')
            // another customer has its own pool and lock
            ->and(ahrHold(3, 60))->toBe(40);
    } finally {
        $admin->commit();
    }

    // once the first committed, the second does not fit: nothing held
    expect(ahrHold(2, 60))->toBeNull()
        ->and(ahrHold(2, 40))->toBe(0)
        ->and(DB::connection('pgsql_admin')->table('ai_usage_holds')->whereIn('site_id', [1, 2])->sum('units'))->toEqual(100);
});

it('keeps counting the hold of a part while its settle is uncommitted, so another website never takes those words twice', function (): void {
    $period = app(AiQuotaBook::class)->period();
    $held = (string) Str::ulid();
    expect(app(Tenancy::class)->enter(1, fn (): ?int => app(AiUsageLedger::class)->hold($held, $period, 'words', 60, 100, 300)))->toBe(40);

    // site 1 settles its hold of 60 in its request's transaction, still open
    $admin = DB::connection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $admin->select('select set_config(?, ?, true)', ['app.current_site_id', '1']);
        $ulid = (string) Str::ulid();
        $admin->select(
            'select * from public.ai_usage_settle(p_ulid => ?, p_request_ulid => ?, p_attempt => 1::smallint, p_part => null, p_task => ?, '
            .'p_channel_id => 1, p_key_id => 1, p_status => ?, p_error_code => null, p_input_tokens => 0, p_output_tokens => 0, '
            .'p_cache_read_tokens => 0, p_cache_write_tokens => 0, p_images => 0::smallint, p_search_calls => 0::smallint, '
            .'p_cost_micro_usd => 100, p_book => ?, p_units => 60, p_hold_ulid => ?, p_limit => 100, p_period => ?::date, '
            .'p_latency_ms => null, p_user_id => null)',
            [$ulid, $ulid, 'translate', 'ok', 'words', $held, $period],
        );

        // a settle does not take the pool lock (it runs in the request's transaction, which may hold
        // the next part's turn): site 2 does not wait, and still counts the 60 as held. This does not
        // stage a commit BETWEEN a hold's two reads (PHP cannot pause inside the function): that order
        // (live holds first, used second, migration 2108_01_01_000200) is checked by review, not here.
        expect(ahrHold(2, 41))->toBeNull();
    } finally {
        $admin->commit();
    }

    // after the commit the 60 count as used: 40 fit, 41 do not
    expect(ahrHold(2, 41))->toBeNull()
        ->and(ahrHold(2, 40))->toBe(0)
        ->and((int) $admin->table('ai_usage_monthly')->where('tenant_id', 1)->value('words_used'))->toBe(60);
});
