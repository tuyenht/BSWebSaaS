<?php

use Illuminate\Support\Facades\DB;

/*
 * The two credit-lot migrations (2137_01_01_000000 and 000100) undo and redo cleanly: down() puts the
 * ledger functions of 2108_01_01_000200 back and drops the table and the month's lot columns; up() on a
 * ledger that already has months gives every existing month 0 from lots and validates its CHECK.
 * Each file runs as the migrator runs it (pgsql_admin, one transaction): aiCreditLotsDown/Up in Pest.php.
 */

beforeEach(function (): void {
    seedTenancy();
    resetAiLedger();
});

afterEach(function (): void {
    aiCreditLotsUp();
    resetAiLedger();
});

/** @return list<string> the result columns of a function, by name */
function aclmResultColumns(string $function): array
{
    $names = DB::connection('pgsql_admin')->scalar(
        "select array_to_string(proargnames[pronargs + 1:], ',') from pg_proc where proname = ? and pronamespace = 'public'::regnamespace",
        [$function],
    );

    return $names === null || $names === '' ? [] : explode(',', (string) $names);
}

it('goes back to the ledger before lots, and forward again over existing months', function (): void {
    $admin = DB::connection('pgsql_admin');
    $period = now('Asia/Ho_Chi_Minh')->startOfMonth()->toDateString();

    aiCreditLotsDown();

    expect($admin->scalar("select to_regclass('public.ai_credit_lots')"))->toBeNull()
        ->and($admin->scalar("select to_regprocedure('public.ai_credit_grant(text)')"))->toBeNull()
        ->and($admin->scalar("select to_regprocedure('public.ai_credit_lots_left(bigint, text, timestamptz)')"))->toBeNull()
        ->and($admin->scalar("select count(*) from information_schema.columns where table_name = 'ai_usage_monthly' and column_name like '%from_lots'"))->toBe(0)
        ->and(aclmResultColumns('ai_usage_settle'))->toBe(['outcome', 'used', 'held'])
        ->and(aclmResultColumns('ai_usage_pool'))->toBe(['used', 'held'])
        ->and($admin->scalar("select prosrc ~ 'ai_credit' from pg_proc where proname = 'ai_usage_hold' and pronargs = 6"))->toBeFalse()
        ->and($admin->scalar("select has_function_privilege('app_user', 'public.ai_usage_settle(text, text, smallint, smallint, text, bigint, bigint, text, text, integer, integer, integer, integer, smallint, smallint, bigint, text, integer, text, bigint, date, integer, bigint)', 'EXECUTE')"))->toBeTrue()
        ->and($admin->scalar("select has_function_privilege('app_user', 'public.ai_usage_pool(date, text)', 'EXECUTE')"))->toBeTrue();

    // months recorded before the lots existed
    $admin->table('ai_usage_monthly')->insert([
        ['tenant_id' => 1, 'period' => $period, 'words_used' => 7, 'images_used' => 0],
        ['tenant_id' => 9, 'period' => $period, 'words_used' => 0, 'images_used' => 3],
    ]);

    aiCreditLotsUp();

    expect($admin->table('ai_usage_monthly')->orderBy('tenant_id')->get(['tenant_id', 'words_used', 'words_from_lots', 'images_from_lots'])->map(fn ($r) => array_map('intval', (array) $r))->all())
        ->toBe([
            ['tenant_id' => 1, 'words_used' => 7, 'words_from_lots' => 0, 'images_from_lots' => 0],
            ['tenant_id' => 9, 'words_used' => 0, 'words_from_lots' => 0, 'images_from_lots' => 0],
        ])
        ->and($admin->scalar("select convalidated from pg_constraint where conname = 'ai_usage_monthly_from_lots_check'"))->toBeTrue()
        ->and($admin->scalar("select to_regclass('public.ai_credit_lots')::text"))->toBe('ai_credit_lots')
        ->and(aclmResultColumns('ai_usage_settle'))->toBe(['outcome', 'used', 'held', 'from_lots', 'lots_left'])
        ->and(aclmResultColumns('ai_usage_pool'))->toBe(['used', 'held', 'from_lots', 'lots_left'])
        ->and($admin->scalar("select has_function_privilege('app_user', 'public.ai_credit_grant(text)', 'EXECUTE')"))->toBeTrue()
        ->and($admin->scalar("select has_function_privilege('app_user', 'public.ai_usage_pool(date, text)', 'EXECUTE')"))->toBeTrue();
});
