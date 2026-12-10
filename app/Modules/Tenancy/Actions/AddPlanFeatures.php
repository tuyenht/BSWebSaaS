<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Events\PlanGrantsChanged;
use App\Modules\Tenancy\Events\PlanGrantsSaved;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\DB;

/**
 * Give a plan the features it does not hold yet, each with the value given; a feature the plan holds
 * keeps its value, whatever it is. The other write path to `plan_features` beside SetPlanFeatures (which
 * replaces the whole table): for a release step that gives the plans from before a new feature what their
 * customers used freely before it existed, without touching what staff set.
 *
 * Every entry is checked before anything is written, as SetPlanFeatures checks it: the feature exists, a
 * plan may carry it (never a website's own switch) and it is not a value only the sales catalog writes,
 * and the value is of its kind. A refused table changes nothing.
 *
 * The plan row is locked first, like every other writer of a plan. When something was added,
 * PlanGrantsSaved runs inside the write (a listener can still refuse it: a plan the catalog composed) and
 * PlanGrantsChanged after it, as for any change of a plan's grants.
 */
final readonly class AddPlanFeatures
{
    /**
     * @param  array<string, bool|int>  $features  feature key → value
     * @return list<string> the keys added, sorted
     *
     * @throws FeatureChangeRejectedException unknown_plan · unknown_feature · wrong_kind
     */
    public function handle(int $planId, array $features): array
    {
        foreach ($features as $key => $value) {
            $refusal = FeatureRegistry::siteOnly($key) || FeatureRegistry::internal($key) ? 'unknown_feature' : FeatureRegistry::refusal($key, $value);
            if ($refusal !== null) {
                throw new FeatureChangeRejectedException($refusal);
            }
        }

        return DB::transaction(function () use ($planId, $features): array {
            if (Plan::query()->whereKey($planId)->lockForUpdate()->value('id') === null) {
                throw new FeatureChangeRejectedException('unknown_plan');
            }
            if ($features === []) {
                return [];
            }

            // one statement whatever the number of features; a key the plan holds is left as it is
            $added = DB::select(
                'insert into plan_features (plan_id, feature_key, value)
                select ?, f.key, f.value::jsonb from unnest(?::text[], ?::text[]) as f(key, value)
                on conflict (plan_id, feature_key) do nothing
                returning feature_key',
                [
                    $planId,
                    self::pgArray(array_keys($features)),
                    self::pgArray(array_map(static fn (bool|int $value): string => json_encode($value, JSON_THROW_ON_ERROR), array_values($features))),
                ],
            );
            $keys = array_map(static fn (mixed $row): string => Cast::string(is_object($row) ? ($row->feature_key ?? null) : null), $added);
            sort($keys);

            if ($keys !== []) {
                event(new PlanGrantsSaved($planId));
                event(new PlanGrantsChanged($planId));
            }

            return $keys;
        });
    }

    /**
     * A PostgreSQL text[] literal of $values, each quoted.
     *
     * @param  list<string>  $values
     */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $v): string => '"'.addcslashes($v, '"\\').'"', $values)).'}';
    }
}
