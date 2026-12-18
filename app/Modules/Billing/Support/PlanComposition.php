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
 *     form, the floating contact buttons…, §12.6), except one «Sắp có»: what is coming never reaches a
 *     plan on sale (§12.6). Turning «Sắp có» on takes its keys out of every composed plan (refused for
 *     a plan customers are on, see rederive); turning it off gives them back;
 *  3. a bought language (`locales.extra`, a key no plan may carry) becomes the plan's `locales.max`:
 *     the registry's default (the website's own language) plus the languages it includes; its first
 *     translation's words (`ai.translation_first_words`, bought for one website too) are left out;
 *  4. the plan item's included AI (`ai_words_monthly`, `ai_images_monthly`) becomes `ai.words_monthly`
 *     and `ai.images_monthly`;
 *  5. a grant written on the plan item itself is the plan's fixed value and wins over all of the above
 *     (the trial's 300 MB and 2 accounts). A switch whose «on» takes from the customer
 *     (FeatureRegistry::restricts(): the trial's read-only mode and footer line) comes from here alone:
 *     what a component or a feature in every plan grants for it is left out, so a restriction is never
 *     ORed into a plan from one of its parts;
 *  6. its AI quotas add per website (FeatureRegistry::AI_PER_WEBSITE on), except the free trial's, which
 *     count once per customer however many trial websites it has (off). Set last: no grant changes it.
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
        // one query either way, so a save costs the same whether the plan is composed yet or not
        return (bool) DB::scalar(
            'select exists (select 1 from billing_plan_items where plan_item_id = ?) or exists (select 1 from billing_item_grants where item_id = ?)',
            [$planItemId, $planItemId],
        );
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
            where f.kind = 'feature' and f.is_included_everywhere and not f.is_coming_soon",
            [$planItemId],
        );

        $grants = [];
        foreach ($rows as $row) {
            $key = Cast::string($row->feature_key);
            if (FeatureRegistry::restricts($key)) {
                continue; // the plan's own grant alone (5.)
            }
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

        unset($grants['ai.translation_first_words']);
        if (array_key_exists('locales.extra', $grants)) {
            $extra = $grants['locales.extra'];
            unset($grants['locales.extra']);
            if (! is_int($extra)) {
                throw new CatalogChangeRejected('wrong_kind', ['keys' => ['locales.extra']]);
            }
            $base = FeatureRegistry::default('locales.max');
            $grants['locales.max'] = (is_int($base) ? $base : 1) + $extra;
        }

        $item = DB::table('billing_items as i')->leftJoin('plans as p', 'p.id', '=', 'i.plan_id')
            ->where('i.id', $planItemId)->first(['i.ai_words_monthly', 'i.ai_images_monthly', 'p.is_free']);
        if ($item !== null && $item->ai_words_monthly !== null) {
            $grants['ai.words_monthly'] = Cast::int($item->ai_words_monthly);
        }
        // the images key joins the registry with account-wide AI limits; until then the column is kept as input only
        if ($item !== null && $item->ai_images_monthly !== null && FeatureRegistry::has('ai.images_monthly')) {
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
            // an internal value is the catalog's own (set below), never a grant
            $refusal = FeatureRegistry::siteOnly($key) || FeatureRegistry::internal($key) ? 'unknown_feature' : FeatureRegistry::refusal($key, $value);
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

        // the trial counts once per customer, every other plan of the catalog once per website
        $grants[FeatureRegistry::AI_PER_WEBSITE] = ! (bool) ($item->is_free ?? false);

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
     * transaction, which holds those plans' rows (Catalog::lockPlans). A plan the catalog did not compose
     * (no component and no grant of its own: every plan that existed before the catalog) is never
     * touched: it keeps the table staff set by hand. A plan whose table is unchanged is not written.
     *
     * Refused, nothing written:
     *  - a plan whose table can no longer be derived (unknown_feature · wrong_kind);
     *  - a change that would lower what a plan customers are on gives them, a key left out counting as
     *    the registry's default (lost(); plan_customers_lose_features, naming the plans and the keys): what a plan gives the customers
     *    already on it never shrinks without a rule for it (billing-pricing-spec §12.10).
     *
     * $mayLower names keys whose lowering is not counted as a loss here: only a release step passes them
     * (`billing:rederive-plans --lower`, for a key whose lowering keeps what the customers stored, §12.10).
     *
     * Each plan costs the same few queries whatever the number of keys it grants.
     *
     * @param  list<int>  $planItemIds
     * @param  list<string>  $mayLower
     *
     * @throws CatalogChangeRejected unknown_feature · wrong_kind · plan_customers_lose_features
     */
    public static function rederive(array $planItemIds, array $mayLower = []): int
    {
        if ($planItemIds === []) {
            return 0;
        }

        $plans = DB::table('billing_items as b')->whereIn('b.id', $planItemIds)->where('b.kind', 'plan')
            ->where(fn (Builder $q): Builder => $q->whereExists(fn (Builder $e): Builder => $e->from('billing_plan_items as pi')->whereColumn('pi.plan_item_id', 'b.id'))
                ->orWhereExists(fn (Builder $e): Builder => $e->from('billing_item_grants as g')->whereColumn('g.item_id', 'b.id')))
            ->orderBy('b.id')->get(['b.id', 'b.code', 'b.plan_id']);

        $writes = [];
        $losses = [];
        foreach ($plans as $plan) {
            $itemId = Cast::int($plan->id);
            $table = self::derive($itemId);
            $stored = self::stored(Cast::int($plan->plan_id));
            if ($table === $stored) {
                continue;
            }
            $lost = array_values(array_diff(self::lost($stored, $table), $mayLower));
            if ($lost !== []) {
                $losses[$itemId] = ['code' => Cast::string($plan->code), 'keys' => $lost];
            }
            $writes[Cast::int($plan->plan_id)] = $table;
        }

        if ($losses !== []) {
            $codes = [];
            $keys = [];
            foreach (Catalog::withCustomers(array_keys($losses)) as $itemId) {
                $codes[] = $losses[$itemId]['code'];
                $keys = [...$keys, ...$losses[$itemId]['keys']];
            }
            if ($codes !== []) {
                $keys = array_values(array_unique($keys));
                sort($codes);
                sort($keys);

                throw new CatalogChangeRejected('plan_customers_lose_features', ['plans' => $codes, 'keys' => $keys]);
            }
        }

        foreach ($writes as $planId => $table) {
            app(SetPlanFeatures::class)->handle($planId, $table, internal: true);
        }

        return count($writes);
    }

    /**
     * The keys whose value customers would get lower from $after than from $before: a limit made smaller,
     * a switch turned off — or turned on, for a switch whose «on» is the restriction
     * (FeatureRegistry::restricts(): the trial's read-only mode and footer line) — or a value of another kind. Every key of either table is compared, and a key a
     * table leaves out is what a customer then gets, the registry's default (FeatureRegistry::default, the
     * value Entitlement falls back to): a plan without `ai.words_monthly` gives 20 000 words, so setting
     * 5 000 lowers it, and a component granting `users.max` 2 lowers the default of 10.
     *
     * @param  array<string, bool|int>  $before
     * @param  array<string, bool|int>  $after
     * @return list<string> sorted
     */
    public static function lost(array $before, array $after): array
    {
        $lost = [];
        foreach (array_keys($before + $after) as $key) {
            $was = $before[$key] ?? FeatureRegistry::default($key);
            $now = $after[$key] ?? FeatureRegistry::default($key);
            $kept = match (true) {
                is_bool($was) => is_bool($now) && (FeatureRegistry::restricts($key) ? ($was || ! $now) : ($now || ! $was)),
                default => is_int($now) && $now >= $was,
            };
            if (! $kept) {
                $lost[] = $key;
            }
        }
        sort($lost);

        return $lost;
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
