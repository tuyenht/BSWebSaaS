<?php

use App\Modules\Tenancy\Actions\SavePlan;
use Illuminate\Support\Facades\DB;

/*
 * billing:reconcile-counters recounts «Khách đang dùng» of every plan's sales item from the live
 * websites of live customers on the plan, and of every feature from the running subscriptions holding it
 * (none here: tests/Feature/Billing/ItemCountersTest.php counts custom plans), corrects what drifted (a
 * missing counter row included) and reports it; a second run finds nothing.
 */

beforeEach(function (): void {
    seedTenancy();
    DB::connection('pgsql_admin')->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
});

afterEach(function (): void {
    DB::connection('pgsql_admin')->table('tenants')->update(['plan_id' => null]);
    deleteAllPlans();
});

it('recounts every plan\'s customers and a feature nobody holds, and corrects the drift once', function (): void {
    $admin = DB::connection('pgsql_admin');
    $basic = app(SavePlan::class)->handle(null, 'Cơ bản', true);
    $pro = app(SavePlan::class)->handle(null, 'Chuyên nghiệp', true);
    $basicItem = (int) DB::table('billing_items')->where('plan_id', $basic->id)->value('id');
    $proItem = (int) DB::table('billing_items')->where('plan_id', $pro->id)->value('id');
    $feature = (int) $admin->table('billing_items')->insertGetId(['code' => 'feature.news', 'kind' => 'feature', 'recurrence' => 'monthly', 'scope' => 'site']);
    $admin->table('billing_item_counters')->insert(['item_id' => $feature, 'active_count' => 7]);

    // customer T1 (two live websites) is on Cơ bản; a third website of theirs is in the trash
    $admin->table('tenants')->where('id', 1)->update(['plan_id' => $basic->id]);
    $admin->table('sites')->insert(['ulid' => 'SITEC000000000000000000001', 'tenant_id' => 1, 'code' => 'cccccc', 'name' => 'C', 'status' => 'active', 'deleted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    // Chuyên nghiệp's counter says 4 and its row for Cơ bản is gone
    $admin->table('billing_item_counters')->where('item_id', $proItem)->update(['active_count' => 4]);
    $admin->table('billing_item_counters')->where('item_id', $basicItem)->delete();

    $this->artisan('billing:reconcile-counters', ['--dry-run' => true])
        ->expectsOutputToContain("plan.{$basic->key}: missing → 2")
        ->expectsOutputToContain("plan.{$pro->key}: 4 → 0")
        ->expectsOutputToContain('feature.news: 7 → 0')
        ->expectsOutputToContain('3 item counter(s) drifted (dry run: nothing corrected).')
        ->assertSuccessful();
    expect(DB::table('billing_item_counters')->where('item_id', $proItem)->value('active_count'))->toBe(4);

    $this->artisan('billing:reconcile-counters')->expectsOutputToContain('Corrected 3 item counter(s).')->assertSuccessful();
    expect(DB::table('billing_item_counters')->orderBy('item_id')->pluck('active_count', 'item_id')->all())
        ->toBe([$basicItem => 2, $proItem => 0, $feature => 0]);

    $this->artisan('billing:reconcile-counters')->expectsOutputToContain('Corrected 0 item counter(s).')->assertSuccessful();

    // a customer that is gone is no longer counted
    $admin->table('tenants')->where('id', 1)->update(['deleted_at' => now()]);
    $this->artisan('billing:reconcile-counters')->expectsOutputToContain('Corrected 1 item counter(s).')->assertSuccessful();
    expect(DB::table('billing_item_counters')->where('item_id', $basicItem)->value('active_count'))->toBe(0);
    $admin->table('tenants')->where('id', 1)->update(['deleted_at' => null]);
});
