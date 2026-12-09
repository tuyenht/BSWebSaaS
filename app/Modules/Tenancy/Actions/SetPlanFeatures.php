<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Events\PlanGrantsChanged;
use App\Modules\Tenancy\Events\PlanGrantsSaved;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\PlanFeature;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Set what a plan grants, as ONE whole table (design.md §15.2): a feature in the table is granted
 * with that value, a feature left out is no longer granted and falls back to its default. The
 * single write path to `plan_features`.
 *
 * Every entry is checked before anything is written — the feature exists, a switch takes
 * true/false, a limit a whole number of 0 or more — so a refused table changes nothing. A plan may
 * grant customer-wide features (how many websites) as well as per-website ones.
 *
 * A lowered limit or a feature switched off only changes what a customer may do NEXT; what their
 * websites already have stays.
 *
 * The plan is given as its model or its id (a module that may not read Tenancy's models writes a plan's
 * table by id). PlanGrantsSaved runs inside the write, so a listener can still refuse it.
 */
final readonly class SetPlanFeatures
{
    /**
     * @param  array<string, bool|int>  $features  feature key → value
     *
     * @throws FeatureChangeRejectedException unknown_feature · wrong_kind
     */
    public function handle(Plan|int $plan, array $features): void
    {
        $planId = $plan instanceof Plan ? $plan->id : $plan;

        foreach ($features as $key => $value) {
            // a switch no plan carries is not a feature of a plan
            $refusal = FeatureRegistry::siteOnly($key) ? 'unknown_feature' : FeatureRegistry::refusal($key, $value);

            if ($refusal !== null) {
                throw new FeatureChangeRejectedException($refusal);
            }
        }

        DB::transaction(function () use ($planId, $features): void {
            // the plan row is locked first, like every other writer of a plan, so a table written
            // here can never interleave with a discard that is comparing it
            if (Plan::query()->whereKey($planId)->lockForUpdate()->value('id') === null) {
                throw new FeatureChangeRejectedException('unknown_plan');
            }
            PlanFeature::query()->where('plan_id', $planId)->whereNotIn('feature_key', array_keys($features))->delete();

            // one statement whatever the number of features
            if ($features !== []) {
                PlanFeature::query()->upsert(
                    array_map(static fn (string $key, bool|int $value): array => ['plan_id' => $planId, 'feature_key' => $key, 'value' => json_encode($value, JSON_THROW_ON_ERROR)], array_keys($features), $features),
                    ['plan_id', 'feature_key'],
                    ['value'],
                );
            }

            event(new PlanGrantsSaved($planId));
            event(new PlanGrantsChanged($planId));
        });
    }
}
