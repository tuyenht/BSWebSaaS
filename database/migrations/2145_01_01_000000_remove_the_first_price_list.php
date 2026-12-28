<?php

declare(strict_types=1);

use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Removes the five plans of the first price list, which the sales catalog replaced, with every record that
 * names them (the owner's order of 28/12/2026: as if they had never existed). One time, by key; a database
 * without these plans is left as it is, and a second run changes nothing.
 *
 *  - The plans go with everything set on them: their features, AI routes and AI costing, and their item in
 *    the sales catalog with its texts, grants, components and counter (ON DELETE CASCADE). A plan that a
 *    customer or a website holds, trashed ones included, stops the migration before anything is written; a
 *    price, a cost, an order or a subscription stops it through its own foreign key.
 *  - tenant_history: a change TO one of them is removed; the row that tells a customer was created stays,
 *    without the plan. A change FROM one of them to a plan that stays is kept as that customer's first plan:
 *    the old side and the reason, which names the old plan, are emptied. A change that would be left with
 *    no plan on either side is removed.
 *  - audit_logs: the same rules, for the rows written about these plans and their catalog items, and about
 *    a customer's change of plan, from the console's screens (tenancy.*, billing.*) and its commands
 *    (provisioning.*). No other row of either table is touched.
 *  - ai_usage_events and ai_usage_daily stay as they are: what the AI was used for is a customer's own
 *    record. Their plan_id has no foreign key and no screen reads a plan's name through it.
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
            DB::table('tenant_history')->where('kind', 'plan_changed')->whereIn('from_plan_id', $ids)->whereNull('to_plan_id')->delete();
            DB::table('tenant_history')->whereIn('to_plan_id', $ids)->update(['to_plan_id' => null]);
            DB::table('tenant_history')->whereIn('from_plan_id', $ids)->update(['from_plan_id' => null, 'reason' => null]);

            $codes = array_map(static fn (mixed $key): string => 'plan.'.Cast::string($key), $keys);
            $moved = ['tenancy.customer.plan_changed', 'provisioning.customer.plan_changed'];
            DB::table('audit_logs')->whereRaw("action ~ '^(tenancy|provisioning)[.]plan[.]'")->whereIn('meta->plan', $keys)->delete();
            DB::table('audit_logs')->whereRaw("action ~ '^billing[.]'")
                ->where(fn (Builder $q): Builder => $q->whereIn('meta->item', $codes)->orWhereIn('meta->plan', [...$codes, ...$keys]))->delete();
            DB::table('audit_logs')->whereIn('action', $moved)->whereIn('meta->to', $keys)->delete();
            DB::table('audit_logs')->whereIn('action', $moved)->whereIn('meta->from', $keys)->whereNull('meta->to')->delete();
            DB::table('audit_logs')->whereIn('action', [...$moved, 'tenancy.plan.duplicated'])->whereIn('meta->from', $keys)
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
