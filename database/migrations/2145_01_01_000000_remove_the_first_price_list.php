<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Removes the five plans of the first price list, which the sales catalog replaced, with every record that
 * names them (the owner's order of 28/12/2026: as if they had never existed). One time, by key; a database
 * without these plans is left as it is, and a second run changes nothing.
 *
 *  - The plans go with their features, their item in the sales catalog, its texts and its counter. A plan
 *    that a customer or a website holds, trashed ones included, stops the migration before anything is
 *    written; a price, an order, a subscription or a component row stops it through its own foreign key.
 *  - tenant_history: a change TO one of them is removed; the row that tells a customer was created stays,
 *    without the plan. A change FROM one of them to a plan that stays is kept as that customer's first plan:
 *    the old side and the reason, which names the old plan, are emptied.
 *  - audit_logs: the same rules, for the rows written about these plans and about a customer's change of
 *    plan. No other row of either table is touched.
 *
 * Locks. The plan rows are locked first (FOR UPDATE, by id, as every writer of plans does), so a customer
 * being put on one of them at that moment is either seen by the check or refused by the foreign key;
 * lock_timeout 5 s. A handful of rows in small tables: the parent deletes look their children up without an
 * index of their own. Both logs refuse an UPDATE or DELETE from the application's role; the migration role
 * is the only one that can do this.
 *
 * down() does nothing: the rows are gone, only the database backup taken before the release holds them.
 */
return new class extends Migration
{
    private const array KEYS = ['mien-phi', 'khoi-dau', 'co-ban', 'chuyen-nghiep', 'doanh-nghiep'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::transaction(function (): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            $plans = DB::table('plans')->whereIn('key', self::KEYS)->orderBy('id')->lockForUpdate()->pluck('key', 'id')->all();
            if ($plans === []) {
                return;
            }
            $ids = array_keys($plans);
            $keys = array_values($plans);

            foreach (['tenants', 'sites'] as $holder) {
                $held = DB::table($holder)->whereIn('plan_id', $ids)->count();
                if ($held > 0) {
                    throw new RuntimeException("{$held} rows of {$holder} still hold a plan of the first price list: move them to another plan first.");
                }
            }

            DB::table('tenant_history')->where('kind', 'plan_changed')->whereIn('to_plan_id', $ids)->delete();
            DB::table('tenant_history')->whereIn('to_plan_id', $ids)->update(['to_plan_id' => null]);
            DB::table('tenant_history')->whereIn('from_plan_id', $ids)->update(['from_plan_id' => null, 'reason' => null]);

            DB::table('audit_logs')->whereIn('meta->plan', $keys)
                ->whereIn('action', ['provisioning.plan.created', 'provisioning.plan.updated', 'provisioning.plan.features_changed'])->delete();
            DB::table('audit_logs')->where('action', 'provisioning.customer.plan_changed')->whereIn('meta->to', $keys)->delete();
            DB::table('audit_logs')->where('action', 'provisioning.customer.plan_changed')->whereIn('meta->from', $keys)
                ->update(['meta' => DB::raw("meta - 'from' - 'reason'")]);

            DB::table('billing_items')->whereIn('plan_id', $ids)->delete();
            DB::table('plans')->whereIn('id', $ids)->delete();

            // a price board opened before this reads its copy as out of date; the last row a catalog writer locks
            DB::statement(<<<'SQL'
                UPDATE platform_settings
                SET value = jsonb_build_object('version', coalesce((value ->> 'version')::bigint, 0) + 1), updated_at = now()
                WHERE group_name = 'billing' AND key = 'catalog_version'
                SQL);
        });
    }

    public function down(): void {}
};
