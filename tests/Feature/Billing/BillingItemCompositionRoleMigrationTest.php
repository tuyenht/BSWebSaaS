<?php

use Illuminate\Support\Facades\DB;

/*
 * Migration 2126: billing_items.composition_role (a feature's part in a custom plan: its website base, a
 * task, or other), and the item guard reading «a price in force» from the database clock at the row, as
 * the catalog decides it.
 */

beforeEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups, billing_items restart identity cascade');
    DB::connection('pgsql_admin')->table('billing_discount_groups')->insert([['key' => 'content_updates'], ['key' => 'custom_pack']]);
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->statement('truncate billing_discount_groups, billing_items restart identity cascade');
});

/** Runs 2126's $method on the privileged connection, in a transaction of its own. */
function tfRun(string $method): void
{
    $migration = require database_path('migrations/2126_01_01_000000_add_composition_role_to_billing_items.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        DB::transaction(fn () => $migration->{$method}());
    } finally {
        DB::setDefaultConnection($default);
    }
}

/** The SQLSTATE $run fails with, or null. */
function tfFailure(Closure $run): ?string
{
    try {
        $run();
    } catch (PDOException $e) {
        $state = $e->errorInfo[0] ?? $e->getCode();

        return is_string($state) && $state !== '' ? $state : 'unknown';
    }

    return null;
}

/** A body as the migration that wrote it defines it, as Postgres keeps it (the heredoc's indent removed). */
function tfWritten(string $file): string
{
    $source = (string) file_get_contents(database_path("migrations/{$file}"));
    expect(preg_match('/public function up\(\): void.*?CREATE OR REPLACE FUNCTION public\.billing_item_identity_guard\(\) RETURNS trigger\n\s+LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS \$fn\$(.*?)\$fn\$;/s', $source, $m))->toBe(1);

    return (string) preg_replace('/^ {12}/m', '', $m[1]);
}

it('gives every item a composition role, `other` unless set, and a role of its own to features only', function (): void {
    $column = DB::connection('pgsql_admin')->selectOne(
        "select data_type, character_maximum_length, is_nullable, column_default from information_schema.columns where table_name = 'billing_items' and column_name = 'composition_role'"
    );
    $id = DB::table('billing_items')->insertGetId(['code' => 'feature.tf', 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site']);
    $service = DB::table('billing_items')->insertGetId(['code' => 'service.tf2', 'kind' => 'service', 'recurrence' => 'monthly', 'scope' => 'site']);
    $set = fn (int $item, ?string $role): ?string => tfFailure(fn () => DB::table('billing_items')->where('id', $item)->update(['composition_role' => $role]));

    expect((array) $column)->toBe(['data_type' => 'character varying', 'character_maximum_length' => 16, 'is_nullable' => 'NO', 'column_default' => "'other'::character varying"])
        ->and(DB::table('billing_items')->where('id', $id)->value('composition_role'))->toBe('other')
        ->and($set($id, 'base'))->toBeNull()
        ->and($set($id, 'task'))->toBeNull()
        ->and($set($id, 'other'))->toBeNull()
        ->and($set($id, 'Task'))->toBe('23514')
        ->and($set($id, 'bonus'))->toBe('23514')
        ->and($set($id, null))->toBe('23502')
        ->and(DB::table('billing_items')->where('id', $service)->value('composition_role'))->toBe('other')
        ->and($set($service, 'task'))->toBe('23514')                                    // a service is never part of a custom plan
        ->and($set($service, 'base'))->toBe('23514');
});

it('keeps the discount group once a price came into force, in a transaction that began before it', function (): void {
    $item = (int) DB::table('billing_items')->insertGetId([
        'code' => 'service.tf', 'kind' => 'service', 'recurrence' => 'monthly', 'scope' => 'site', 'discount_group' => 'content_updates',
    ]);
    DB::table('billing_item_prices')->insert([
        'item_id' => $item, 'effective_from' => DB::raw("clock_timestamp() + interval '2 seconds'"), 'price_vnd' => 50_000,
    ]);
    $from = (string) DB::table('billing_item_prices')->where('item_id', $item)->value(DB::raw('effective_from::text'));

    DB::beginTransaction();
    try {
        $before = (bool) DB::scalar('select now() < ?::timestamptz', [$from]);   // the transaction began before the price's start
        for ($i = 0; $i < 500 && ! (bool) DB::scalar('select clock_timestamp() >= ?::timestamptz', [$from]); $i++) {
            usleep(10_000);
        }
        $stillBefore = (bool) DB::scalar('select now() < ?::timestamptz', [$from]);
        $moved = tfFailure(fn () => DB::table('billing_items')->where('id', $item)->update(['discount_group' => 'custom_pack']));
    } finally {
        DB::rollBack();
    }

    expect($before)->toBeTrue()
        ->and($stillBefore)->toBeTrue()          // the transaction's now() is still before the price's start…
        ->and($moved)->toBe('23514');            // …but the price is in force by the clock, so the group stays
});

it('pins the replaced guard to the system catalog and runs it as the caller', function (): void {
    $proc = DB::connection('pgsql_admin')->table('pg_proc')->where('proname', 'billing_item_identity_guard')->first(['proconfig', 'prosecdef', 'prosrc']);

    expect($proc->proconfig)->toBe('{"search_path=pg_catalog, pg_temp"}')
        ->and($proc->prosecdef)->toBeFalse()
        ->and($proc->prosrc)->toContain('p.effective_from <= clock_timestamp()')
        ->and($proc->prosrc)->not->toContain('now()');
});

it('rolls back to the guard 2114 wrote, without the column, and builds again', function (): void {
    $admin = DB::connection('pgsql_admin');
    $body = fn (): string => (string) $admin->table('pg_proc')->where('proname', 'billing_item_identity_guard')->value('prosrc');
    $column = fn (): int => (int) $admin->scalar("select count(*) from pg_attribute where attrelid = 'public.billing_items'::regclass and attname = 'composition_role' and not attisdropped");

    // up() and down() each wait at most 5 s for their locks: read inside a transaction then rolled back
    $migration = require database_path('migrations/2126_01_01_000000_add_composition_role_to_billing_items.php');
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    $admin->beginTransaction();
    try {
        $migration->down();
        $timeouts = [$admin->scalar("select current_setting('lock_timeout')")];
        $admin->statement("SET LOCAL lock_timeout = '0'");
        $migration->up();
        $timeouts[] = $admin->scalar("select current_setting('lock_timeout')");
    } finally {
        $admin->rollBack();
        DB::setDefaultConnection($default);
    }

    try {
        customPlanSetsDown();                                                                         // they replace this guard again
        tfRun('down');
        $down = [$body(), $column()];
        tfRun('up');
        $up = [$body(), $column()];
    } finally {
        if (! isset($up)) {
            tfRun('up');
        }
        customPlanSetsUp();
    }

    expect($timeouts)->toBe(['5s', '5s'])
        ->and($down)->toBe([tfWritten('2114_01_01_000000_lock_billing_item_discount_group_once_priced.php'), 0])
        ->and($up)->toBe([tfWritten('2126_01_01_000000_add_composition_role_to_billing_items.php'), 1]);
});
