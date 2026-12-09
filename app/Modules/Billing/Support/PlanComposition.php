<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\SetPlanFeatures;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a plan grants, derived from its sales catalog (billing-pricing-spec §2.2 a2, §12.1, §12.6,
 * §13.4.3) — the one source of a composed plan's plan_features:
 *
 *  1. every component (billing_plan_items) grants value × qty of its billing_item_grants: limits add
 *     up, switches OR;
 *  2. so does, once, every feature sold in all plans (`is_included_everywhere`: tracking, the contact
 *     form, the floating contact buttons…, §12.6);
 *  3. a bought language (`locales.extra`, a key no plan may carry) becomes the plan's `locales.max`:
 *     the registry's default (the website's own language) plus the languages it includes;
 *  4. the plan item's included AI (`ai_words_monthly`, `ai_images_monthly`) becomes `ai.words_monthly`
 *     and `ai.images_monthly`;
 *  5. a grant written on the plan item itself is the plan's fixed value and wins over all of the above
 *     (the trial's 300 MB and 2 accounts).
 *
 * A plan item is «composed» once it has a component or a grant of its own; the plans that existed
 * before the catalog have neither and keep the table staff set by hand. Every key must be one a plan
 * may carry in the FeatureRegistry, or the derivation is refused (unknown_feature, naming the keys): a
 * plan sold without part of its table would give its customers the registry's defaults instead.
 */
final class PlanComposition
{
    public static function isComposed(int $planItemId): bool
    {
        return DB::table('billing_plan_items')->where('plan_item_id', $planItemId)->exists()
            || DB::table('billing_item_grants')->where('item_id', $planItemId)->exists();
    }

    /**
     * @return array<string, bool|int> feature key → value, sorted by key
     *
     * @throws CatalogChangeRejected unknown_feature · wrong_kind
     */
    public static function derive(int $planItemId): array
    {
        /** @var list<object{feature_key: string, value: string, qty: int|string}> $rows */
        $rows = DB::select(
            "select g.feature_key, g.value::text as value, pi.qty
            from billing_plan_items pi join billing_item_grants g on g.item_id = pi.feature_item_id
            where pi.plan_item_id = ?
            union all
            select g.feature_key, g.value::text, 1
            from billing_items f join billing_item_grants g on g.item_id = f.id
            where f.kind = 'feature' and f.is_included_everywhere",
            [$planItemId],
        );

        $grants = [];
        foreach ($rows as $row) {
            $key = Cast::string($row->feature_key);
            $value = json_decode(Cast::string($row->value), false, 4, JSON_THROW_ON_ERROR);
            $qty = Cast::int($row->qty, 1);
            $have = $grants[$key] ?? null;
            if (is_bool($value)) {
                if (is_int($have)) {
                    throw new CatalogChangeRejected('wrong_kind', ['keys' => [$key]]);
                }
                $grants[$key] = ($have ?? false) || $value;
            } elseif (is_int($value)) {
                if (is_bool($have)) {
                    throw new CatalogChangeRejected('wrong_kind', ['keys' => [$key]]);
                }
                $grants[$key] = ($have ?? 0) + $value * $qty;
            }
        }

        if (array_key_exists('locales.extra', $grants)) {
            $extra = $grants['locales.extra'];
            unset($grants['locales.extra']);
            if (! is_int($extra)) {
                throw new CatalogChangeRejected('wrong_kind', ['keys' => ['locales.extra']]);
            }
            $base = FeatureRegistry::default('locales.max');
            $grants['locales.max'] = (is_int($base) ? $base : 1) + $extra;
        }

        $item = DB::table('billing_items')->where('id', $planItemId)->first(['ai_words_monthly', 'ai_images_monthly']);
        if ($item !== null && $item->ai_words_monthly !== null) {
            $grants['ai.words_monthly'] = Cast::int($item->ai_words_monthly);
        }
        if ($item !== null && $item->ai_images_monthly !== null) {
            $grants['ai.images_monthly'] = Cast::int($item->ai_images_monthly);
        }

        $own = DB::table('billing_item_grants')->where('item_id', $planItemId)->pluck('value', 'feature_key');
        foreach ($own as $key => $value) {
            $decoded = json_decode(Cast::string($value), false, 4, JSON_THROW_ON_ERROR);
            if (is_bool($decoded) || is_int($decoded)) {
                $grants[Cast::string($key)] = $decoded;
            }
        }

        $unknown = [];
        $wrong = [];
        foreach ($grants as $key => $value) {
            $refusal = FeatureRegistry::siteOnly($key) ? 'unknown_feature' : FeatureRegistry::refusal($key, $value);
            if ($refusal === 'unknown_feature') {
                $unknown[] = $key;
            } elseif ($refusal !== null) {
                $wrong[] = $key;
            }
        }
        if ($unknown !== []) {
            throw new CatalogChangeRejected('unknown_feature', ['keys' => $unknown]);
        }
        if ($wrong !== []) {
            throw new CatalogChangeRejected('wrong_kind', ['keys' => $wrong]);
        }

        ksort($grants);

        return $grants;
    }

    /**
     * The plan's stored table, sorted by key.
     *
     * @return array<string, bool|int>
     */
    public static function stored(int $planId): array
    {
        $table = [];
        foreach (DB::table('plan_features')->where('plan_id', $planId)->pluck('value', 'feature_key') as $key => $value) {
            $decoded = json_decode(Cast::string($value), false, 4, JSON_THROW_ON_ERROR);
            $table[Cast::string($key)] = is_bool($decoded) || is_int($decoded) ? $decoded : null;
        }
        ksort($table);

        return array_filter($table, static fn (bool|int|null $v): bool => $v !== null);
    }

    /**
     * Write again the table of every composed plan among $planItemIds (after a change to what their
     * components or the features in every plan grant), through SetPlanFeatures, in the caller's
     * transaction. A plan whose table can no longer be derived refuses the whole change.
     *
     * @param  list<int>  $planItemIds
     *
     * @throws CatalogChangeRejected unknown_feature · wrong_kind
     */
    public static function rederive(array $planItemIds): int
    {
        if ($planItemIds === []) {
            return 0;
        }

        $plans = DB::table('billing_items as b')->whereIn('b.id', $planItemIds)->where('b.kind', 'plan')
            ->where(fn (Builder $q): Builder => $q->whereExists(fn (Builder $e): Builder => $e->from('billing_plan_items as pi')->whereColumn('pi.plan_item_id', 'b.id'))
                ->orWhereExists(fn (Builder $e): Builder => $e->from('billing_item_grants as g')->whereColumn('g.item_id', 'b.id')))
            ->orderBy('b.id')->pluck('b.plan_id', 'b.id');

        foreach ($plans as $itemId => $planId) {
            app(SetPlanFeatures::class)->handle(Cast::int($planId), self::derive(Cast::int($itemId)));
        }

        return $plans->count();
    }

    /**
     * The plan items whose table depends on feature $featureItemId: those it is a component of, or
     * every plan item when it is (or was) in every plan.
     *
     * @return list<int>
     */
    public static function plansUsing(int $featureItemId, bool $everywhere): array
    {
        $query = $everywhere
            ? DB::table('billing_items')->where('kind', 'plan')->select('id')
            : DB::table('billing_plan_items')->where('feature_item_id', $featureItemId)->select('plan_item_id as id');

        return array_values(array_map(static fn (mixed $id): int => Cast::int($id), $query->pluck('id')->all()));
    }

    /** Whether the plan's stored table is exactly what its catalog derives (false when it cannot be derived). */
    public static function inStep(int $planItemId, int $planId): bool
    {
        try {
            return self::derive($planItemId) === self::stored($planId);
        } catch (CatalogChangeRejected) {
            return false;
        }
    }
}
