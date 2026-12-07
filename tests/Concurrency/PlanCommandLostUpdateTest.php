<?php

use App\Modules\Admin\Support\PlatformPlans;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * `platform:plan <plan> <feature> <value>` rewrites the plan's whole table from what it read. Another
 * writer of the same plan (the plan screen, another run) changing a different feature at the same
 * moment must never be written over: the command reads and writes under the plan row lock.
 *
 * A real race on two connections, made deterministic without timing (PlanEditLostUpdateTest): right
 * after the command has read the table, the rival grants another feature on pgsql_admin, locking the
 * plan row first as every plan writer does, with a short lock_timeout. The command holds the row, so
 * the rival gives up and runs again once the command has committed; both changes stay.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate audit_logs restart identity cascade');
    DB::connection('pgsql_admin')->statement('truncate tenant_history restart identity cascade');
    DB::connection('pgsql_admin')->table('tenants')->update(['plan_id' => null]);
    DB::connection('pgsql_admin')->statement('delete from plans');
    test()->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    Cache::flush();
});

/** Grants rbac.custom_roles on pgsql_admin, as another staffer's save would. False when the plan row stayed locked. */
function pccRivalGrant(int $planId): bool
{
    $admin = DB::connection('pgsql_admin');

    try {
        $admin->transaction(function () use ($admin, $planId): void {
            $admin->statement("SET LOCAL lock_timeout = '500ms'");
            $admin->select('select id from plans where id = ? for update', [$planId]);
            $admin->insert(
                "insert into plan_features (plan_id, feature_key, value) values (?, 'rbac.custom_roles', 'true') on conflict (plan_id, feature_key) do update set value = excluded.value",
                [$planId],
            );
        });
    } catch (QueryException $e) {
        if (($e->errorInfo[0] ?? null) === '55P03') {   // lock_not_available
            return false;
        }

        throw $e;
    }

    return true;
}

it('never writes over a feature another staffer granted while the command was changing the plan', function (): void {
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('billing'));
    app(PlatformAccess::class)->forgetMemo();
    $plan = app(PlatformPlans::class)->create($staff->fresh(), 'Pro');
    app(PlatformPlans::class)->setFeatures($staff->fresh(), $plan, ['locales.max' => 2]);

    $rivalFirst = null;
    DB::listen(function (QueryExecuted $query) use (&$rivalFirst, $plan): void {
        $sql = strtolower($query->sql);
        if ($rivalFirst !== null || $query->connectionName === 'pgsql_admin' || ! str_starts_with($sql, 'select') || ! str_contains($sql, 'from "plan_features"')) {
            return;
        }
        $rivalFirst = false;   // set before running it, so the rival's own queries never re-enter
        $rivalFirst = pccRivalGrant($plan->id);
    });

    test()->artisan('platform:plan', ['plan' => $plan->key, 'feature' => 'locales.max', 'value' => '3'])->assertSuccessful();

    expect($rivalFirst)->toBeFalse();   // the rival raced the command and waited for its lock
    expect(pccRivalGrant($plan->id))->toBeTrue();

    $grants = DB::connection('pgsql_admin')->table('plan_features')->where('plan_id', $plan->id)->orderBy('feature_key')->pluck('value', 'feature_key')->all();
    expect(array_map(fn (string $v): mixed => json_decode($v, true), $grants))->toBe(['locales.max' => 3, 'rbac.custom_roles' => true]);
});
