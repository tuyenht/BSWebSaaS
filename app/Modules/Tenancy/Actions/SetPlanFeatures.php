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
 * write path to `plan_features`; the only other one, AddPlanFeatures, adds features a plan does not
 * hold yet and never changes or removes one.
 *
 * Every entry is checked before anything is written — the feature exists, a switch takes
 * true/false, a limit a whole number from 0 to 999,999,999 — so a refused table changes nothing.
 * A value the plan already holds is kept as it is (see handle). A plan may grant customer-wide
 * features (how many websites) as well as per-website ones.
 *
 * A lowered limit or a feature switched off only changes what a customer may do NEXT; what their
 * websites already have stays.
 *
 * The plan is given as its model or its id (a module that may not read Tenancy's models writes a plan's
 * table by id). PlanGrantsSaved runs inside the write, so a listener can still refuse it.
 *
 * An internal value (FeatureRegistry::internal(): the AI per-website switch) is written only by the
 * sales catalog, which passes `$internal`. Any other table keeps what is stored for it when it leaves
 * it out, and is refused (unknown_feature) when it gives one that differs: a hand-set plan's save, a
 * copy or a console command never writes or drops it.
 */
final readonly class SetPlanFeatures
{
    /**
     * @param  array<string, bool|int>  $features  feature key → value
     * @param  bool  $internal  the sales catalog's derived table: its internal values are written as given
     *
     * @throws FeatureChangeRejectedException unknown_feature · wrong_kind
     */
    public function handle(Plan|int $plan, array $features, bool $internal = false): void
    {
        $planId = $plan instanceof Plan ? $plan->id : $plan;

        DB::transaction(function () use ($planId, $features, $internal): void {
            // the plan row is locked first, like every other writer of a plan, so a table written
            // here can never interleave with a discard that is comparing it
            if (Plan::query()->whereKey($planId)->lockForUpdate()->value('id') === null) {
                throw new FeatureChangeRejectedException('unknown_plan');
            }
            // Checked after the plan row is locked, so the values compared are the ones being replaced.
            // A value the plan already holds is not a change: one stored before a rule was tightened (a
            // limit wider than 9 digits) never stops the rest of the table from being saved. A copy of
            // the plan is new, so its values are all checked. A refusal rolls back: nothing is written.
            $stored = PlanFeature::query()->where('plan_id', $planId)->pluck('value', 'feature_key')->all();
            $kept = [];
            if (! $internal) {
                foreach ($features as $key => $value) {
                    if (FeatureRegistry::internal($key) && (! array_key_exists($key, $stored) || $stored[$key] !== $value)) {
                        throw new FeatureChangeRejectedException('unknown_feature');
                    }
                }
                $kept = array_values(array_filter(array_keys($stored), static fn (string $key): bool => FeatureRegistry::internal($key)));
            }
            foreach ($features as $key => $value) {
                if (array_key_exists($key, $stored) && $stored[$key] === $value && ! FeatureRegistry::siteOnly($key) && FeatureRegistry::has($key)) {
                    continue;
                }
                // a switch no plan carries is not a feature of a plan
                $refusal = FeatureRegistry::siteOnly($key) ? 'unknown_feature' : FeatureRegistry::refusal($key, $value);

                if ($refusal !== null) {
                    throw new FeatureChangeRejectedException($refusal);
                }
            }

            PlanFeature::query()->where('plan_id', $planId)->whereNotIn('feature_key', [...array_keys($features), ...$kept])->delete();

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
