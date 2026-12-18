<?php

use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * `tenants.live_site_count` counts each customer's websites that are not in the trash, kept by the trigger
 * sites_live_site_count (2070_01_01_000100) in the writer's own transaction, whatever writes `sites`.
 * The writes here go through the app's own connection (app_user), so the trigger is shown to run with the
 * app's rights. customers:reconcile-site-counts corrects a count that drifted, and a second run finds
 * nothing. The migration's fill counts by exactly the trigger's rule.
 */

beforeEach(function (): void {
    seedTenancy(); // customer T1 (id 1) with websites A (1) and B (2)
    DB::connection('pgsql_admin')->table('tenants')->insert([
        'ulid' => (string) Str::ulid(), 'name' => 'T2', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

/** @return array<int, int> live_site_count by customer id */
function lscCounts(): array
{
    return array_map('intval', DB::table('tenants')->orderBy('id')->pluck('live_site_count', 'id')->all());
}

/** A website of $tenant, written by the app (app_user); its id. */
function lscSite(int $tenant, string $name, array $attributes = []): int
{
    return (int) DB::table('sites')->insertGetId($attributes + [
        'ulid' => (string) Str::ulid(), 'tenant_id' => $tenant, 'name' => $name, 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('counts the live websites of each customer through every change a website goes through', function (): void {
    expect(lscCounts())->toBe([1 => 2, 2 => 0]);

    $c = lscSite(1, 'C');
    expect(lscCounts())->toBe([1 => 3, 2 => 0]);

    // into the trash and back, through the model as the screens do it
    Site::query()->findOrFail($c)->delete();
    expect(lscCounts())->toBe([1 => 2, 2 => 0]);
    Site::withTrashed()->findOrFail($c)->restore();
    expect(lscCounts())->toBe([1 => 3, 2 => 0]);

    // a rename, or a second trash time, changes nothing
    DB::table('sites')->where('id', $c)->update(['name' => 'C mới']);
    expect(lscCounts())->toBe([1 => 3, 2 => 0]);

    // handed over to another customer: one leaves, one arrives
    DB::table('sites')->where('id', $c)->update(['tenant_id' => 2]);
    expect(lscCounts())->toBe([1 => 2, 2 => 1]);

    // a website in the trash handed over counts for neither
    $d = lscSite(1, 'D', ['deleted_at' => now()]);
    expect(lscCounts())->toBe([1 => 2, 2 => 1]);
    DB::table('sites')->where('id', $d)->update(['tenant_id' => 2, 'deleted_at' => now()->addMinute()]);
    expect(lscCounts())->toBe([1 => 2, 2 => 1]);
    // restored and handed back in one write
    DB::table('sites')->where('id', $d)->update(['tenant_id' => 1, 'deleted_at' => null]);
    expect(lscCounts())->toBe([1 => 3, 2 => 1]);

    // deleted for good, live or from the trash
    DB::table('sites')->where('id', $c)->delete();
    expect(lscCounts())->toBe([1 => 3, 2 => 0]);
    DB::table('sites')->where('id', $d)->update(['deleted_at' => now()]);
    DB::table('sites')->where('id', $d)->delete();
    expect(lscCounts())->toBe([1 => 2, 2 => 0]);

    // one statement over many websites
    DB::table('sites')->where('tenant_id', 1)->update(['deleted_at' => now()]);
    expect(lscCounts())->toBe([1 => 0, 2 => 0]);
    DB::table('sites')->where('tenant_id', 1)->update(['deleted_at' => null, 'tenant_id' => 2]);
    expect(lscCounts())->toBe([1 => 0, 2 => 2]);
});

it('never fails a website delete over a count that drifted low, and lets a customer be deleted with its websites', function (): void {
    DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['live_site_count' => 0]);

    DB::table('sites')->where('id', 1)->delete();
    expect(lscCounts()[1])->toBe(0);

    lscSite(2, 'E');
    DB::connection('pgsql_admin')->table('tenants')->where('id', 2)->delete(); // ON DELETE CASCADE takes E
    expect(DB::table('tenants')->where('id', 2)->exists())->toBeFalse()
        ->and(DB::table('sites')->where('name', 'E')->exists())->toBeFalse();
});

it('refuses a negative count', function (): void {
    expect(fn () => DB::connection('pgsql_admin')->table('tenants')->where('id', 1)->update(['live_site_count' => -1]))
        ->toThrow(QueryException::class, 'tenants_live_site_count_check');
});

it('corrects a drifted count, logs it, and finds nothing on the next run', function (): void {
    $admin = DB::connection('pgsql_admin');
    // T1 (two live websites) says 7, a trashed customer with one live website says 0
    $admin->table('tenants')->where('id', 1)->update(['live_site_count' => 7]);
    $admin->table('tenants')->where('id', 2)->update(['deleted_at' => now()]);
    lscSite(2, 'F');
    $admin->table('tenants')->where('id', 2)->update(['live_site_count' => 0]);
    $t1 = trim((string) $admin->table('tenants')->where('id', 1)->value('ulid'));

    $this->artisan('customers:reconcile-site-counts', ['--chunk' => 1])
        ->expectsOutputToContain("{$t1}: 7 → 2")
        ->expectsOutputToContain('Checked 2 customer(s); corrected 2.')
        ->assertSuccessful();
    expect(lscCounts())->toBe([1 => 2, 2 => 1]);

    $this->artisan('customers:reconcile-site-counts')->expectsOutputToContain('corrected 0.')->assertSuccessful();
});

it('fills the count of the customers that exist by the trigger\'s own rule, and runs down and up again', function (): void {
    $fill = require base_path('database/migrations/2070_01_01_000100_add_live_site_count_to_tenants.php');
    $index = require base_path('database/migrations/2070_01_01_000200_index_and_validate_live_site_count.php');
    $admin = DB::connection('pgsql_admin');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $index->down();
        $fill->down();
        expect($admin->getSchemaBuilder()->hasColumn('tenants', 'live_site_count'))->toBeFalse();

        // written before the column: a website in the trash, a customer with none, a customer in the
        // trash with a live website, a customer with three
        $admin->table('sites')->where('id', 2)->update(['deleted_at' => now()]);
        $admin->table('tenants')->where('id', 2)->update(['deleted_at' => now()]);
        foreach (['G', 'H', 'I'] as $name) {
            $admin->table('sites')->insert(['ulid' => (string) Str::ulid(), 'tenant_id' => 2, 'name' => $name, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $admin->table('tenants')->insert(['ulid' => (string) Str::ulid(), 'name' => 'T3', 'settings' => '{}', 'created_at' => now(), 'updated_at' => now()]);

        $fill->up();
        $index->up();
    } finally {
        if (! $admin->getSchemaBuilder()->hasColumn('tenants', 'live_site_count')) {
            $fill->up();
        }
        $index->up();
        DB::setDefaultConnection($previous);
    }

    expect(lscCounts())->toBe([1 => 1, 2 => 3, 3 => 0])
        ->and($admin->scalar("select convalidated from pg_constraint where conname = 'tenants_live_site_count_check'"))->toBeTrue()
        ->and($admin->scalar("select indisvalid from pg_index where indexrelid = to_regclass('tenants_live_site_count_order_index')"))->toBeTrue();

    // a second run writes nothing and changes nothing
    DB::setDefaultConnection('pgsql_admin');
    try {
        $fill->up();
        $index->up();
    } finally {
        DB::setDefaultConnection($previous);
    }
    expect(lscCounts())->toBe([1 => 1, 2 => 3, 3 => 0]);
    $this->artisan('customers:reconcile-site-counts')->expectsOutputToContain('corrected 0.')->assertSuccessful();
});
