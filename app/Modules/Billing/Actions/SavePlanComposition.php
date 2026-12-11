<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetPlanFeatures;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Set a plan's components — feature items × quantity (billing_plan_items, billing-pricing-spec §12.1) —
 * and write the plan_features they derive (PlanComposition) in the same transaction, through
 * SetPlanFeatures, the one writer of plan_features. The given list is the whole composition: a feature
 * left out is no longer part of the plan.
 *
 *  - only platform staff with `platform.billing.manage`;
 *  - on a plan customers are on (Catalog::hasCustomers, the live check included), what they have never
 *    shrinks without a rule for it (billing-pricing-spec §12.10), the same rule as SaveItem's:
 *      - a plan the catalog did not compose keeps its hand-set table (#1312 Q1): composing it is
 *        refused — plan_has_customers;
 *      - a composed plan may be saved again when the new table keeps or raises what every key gives
 *        them now, a key left out counting as the registry's default (PlanComposition::lost); a key
 *        lowered is refused — plan_customers_lose_features, naming the plan and the keys;
 *    nothing is written when refused;
 *  - an empty composition of a plan the catalog did not compose changes nothing: it keeps its hand-set
 *    table, and nothing is written (no table, no trail line);
 *  - a component «Sắp có» is refused while the plan is on sale (plans.is_active; §12.6) —
 *    component_coming_soon, naming the components;
 *  - a component is a feature item (not a service level, not a plan) that is not already in every plan
 *    (`is_included_everywhere`: those are granted to all plans anyway, §12.6), 1–20 of it;
 *  - a composition holds exactly one website base: one unit of one feature whose composition_role is
 *    `base` («Nền website · chọn một»), as a custom plan's quote requires (QuoteSiteComposition), so a
 *    plan and the same features picked one by one are the same website — one_base, naming the plan;
 *  - every key the composition grants must be one a plan may carry: a key the FeatureRegistry does not
 *    know yet refuses the whole save (unknown_feature, naming the keys), so nothing is half-written.
 *
 * Locks follow the catalog's one order (Catalog::lockPlans): the plan row, the plan's item, then the
 * component items in id order, shared, so a feature cannot become «Sắp có» or included in every plan
 * between the check and the write (it would then be counted twice). A saved composition moves the
 * quotes of custom plans that hold the plan, so it raises the catalog version, the last row it locks.
 *
 * Putting the plan on sale stays with SavePlan (plans.is_active is the one source of «Đang bán», §2.2 a):
 * it refuses a composed plan whose table is not what this derives, so a plan the catalog made becomes
 * sellable only after this ran.
 */
final readonly class SavePlanComposition
{
    /** No plan is made of more feature lines than this. */
    public const int MAX_COMPONENTS = 60;

    public function __construct(private BillingAccess $access) {}

    /**
     * @param  array<array-key, mixed>  $components  feature item code → quantity (1–20)
     * @return array<string, bool|int> the plan's table as written
     *
     * @throws AuthorizationException
     * @throws CatalogChangeRejected item_not_found · not_a_plan · composition_plan · plan_has_customers · plan_customers_lose_features · not_a_feature · one_base · component_coming_soon · invalid · unknown_feature · wrong_kind
     */
    public function handle(User $actor, string $planCode, array $components): array
    {
        $this->access->authorize($actor);

        if (count($components) > self::MAX_COMPONENTS) {
            throw new CatalogChangeRejected('invalid', ['field' => 'components']);
        }
        $wanted = [];
        foreach ($components as $code => $qty) {
            if (! is_string($code) || $code === '' || ! is_int($qty) || $qty < 1 || $qty > 20) {
                throw new CatalogChangeRejected('invalid', ['field' => 'components', 'code' => $code]);
            }
            $wanted[$code] = $qty;
        }
        $components = $wanted;

        return DB::transaction(function () use ($actor, $planCode, $components): array {
            // kind and plan never change: read unlocked, to lock the plan row before its item
            $peek = DB::table('billing_items')->where('code', $planCode)->first(['kind', 'plan_id', 'is_composition']);
            if ($peek === null) {
                throw new CatalogChangeRejected('item_not_found', ['code' => $planCode]);
            }
            if ($peek->kind !== 'plan') {
                throw new CatalogChangeRejected('not_a_plan', ['code' => $planCode]);
            }
            // the custom plan is made of what each customer picks, never of a fixed list
            if ((bool) $peek->is_composition) {
                throw new CatalogChangeRejected('composition_plan', ['code' => $planCode]);
            }
            Catalog::lockPlans([Cast::int($peek->plan_id)]);
            $onSale = (bool) DB::table('plans')->where('id', $peek->plan_id)->value('is_active');
            $plan = Catalog::lockItem($planCode);
            $planItemId = Cast::int($plan->id);
            $customers = Catalog::hasCustomers($plan);
            $composed = PlanComposition::isComposed($planItemId);
            if ($customers && ($components === [] || ! $composed)) {
                // an empty composition would leave a plan customers are on uncomposed, out of every re-derive;
                // a composition would replace the hand-set table its customers are on
                throw new CatalogChangeRejected('plan_has_customers', ['plan' => $plan->code]);
            }
            if ($components === [] && ! $composed) {
                // nothing to compose: the plan keeps the table staff set by hand, and nothing is written
                return PlanComposition::stored(Cast::int($plan->plan_id));
            }

            $features = [];
            if ($components !== []) {
                /** @var list<object{id: int|string, code: string, kind: string, parent_item_id: int|string|null, is_included_everywhere: bool, is_coming_soon: bool, composition_role: string}> $found */
                $found = DB::table('billing_items')->whereIn('code', array_keys($components))->orderBy('id')->sharedLock()
                    ->get(['id', 'code', 'kind', 'parent_item_id', 'is_included_everywhere', 'is_coming_soon', 'composition_role'])->all();
                foreach ($found as $row) {
                    $features[mb_strtolower($row->code)] = $row;
                }
            }

            $rows = [];
            $soon = [];
            $bases = 0;
            foreach ($components as $code => $qty) {
                $feature = $features[mb_strtolower($code)] ?? null;
                if ($feature === null || $feature->kind !== 'feature' || $feature->parent_item_id !== null || $feature->is_included_everywhere) {
                    throw new CatalogChangeRejected('not_a_feature', ['code' => $code]);
                }
                if ($onSale && $feature->is_coming_soon) {
                    $soon[] = $feature->code;
                }
                $bases += $feature->composition_role === 'base' ? $qty : 0;
                $rows[] = ['plan_item_id' => $planItemId, 'feature_item_id' => Cast::int($feature->id), 'qty' => $qty];
            }
            if ($components !== [] && $bases !== 1) {
                throw new CatalogChangeRejected('one_base', ['plan' => $plan->code]);
            }
            if ($soon !== []) {
                sort($soon);

                throw new CatalogChangeRejected('component_coming_soon', ['codes' => $soon]);
            }

            $before = DB::table('billing_plan_items as pi')->join('billing_items as f', 'f.id', '=', 'pi.feature_item_id')
                ->where('pi.plan_item_id', $planItemId)->orderBy('f.code')->pluck('pi.qty', 'f.code')->all();

            DB::table('billing_plan_items')->where('plan_item_id', $planItemId)
                ->whereNotIn('feature_item_id', array_column($rows, 'feature_item_id'))->delete();
            if ($rows !== []) {
                DB::table('billing_plan_items')->upsert($rows, ['plan_item_id', 'feature_item_id'], ['qty']);
            }

            $table = PlanComposition::derive($planItemId);
            if ($customers) {
                $lost = PlanComposition::lost(PlanComposition::stored(Cast::int($plan->plan_id)), $table);
                if ($lost !== []) {
                    // thrown inside the transaction: the components written above are rolled back
                    throw new CatalogChangeRejected('plan_customers_lose_features', ['plans' => [$plan->code], 'keys' => $lost]);
                }
            }
            app(SetPlanFeatures::class)->handle(Cast::int($plan->plan_id), $table, internal: true);

            Catalog::audit($actor, 'billing.plan.composition_saved', [
                'plan' => $plan->code, 'from' => $before, 'to' => $components, 'features' => $table,
            ]);
            CatalogSettings::bumpVersion();

            return $table;
        });
    }
}
