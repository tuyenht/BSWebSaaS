<?php

declare(strict_types=1);

namespace App\Modules\Billing\Listeners;

use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Events\PlanGrantsSaved;
use App\Modules\Tenancy\Events\PlanSaved;
use App\Modules\Tenancy\Events\PlansReordered;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps each plan's sales item in step with the plan (billing-pricing-spec §2.2 a, §13.10 items 6–7),
 * inside the transaction that changes the plan, so the two never disagree:
 *
 *  - a new plan gets its bare item at once, shaped like the items made for the plans that existed when
 *    the catalog arrived: code `plan.<key>`, monthly, per website, its name as the Vietnamese source
 *    text, a customer counter at 0. No price: it cannot be bought until staff set one;
 *  - «Đang bán» of a plan has one source, plans.is_active: the item's is_sold follows it, and so does its
 *    place in the list (sort_order); a plan that opens or closes moves the quotes of custom plans that
 *    hold it, so it raises the catalog version, the last row it locks;
 *  - a plan goes on sale only when its catalog allows it: not while the plan or one of its components
 *    is «Sắp có», and, for a composed plan, only once its plan_features are exactly what its components
 *    derive (SavePlanComposition) — otherwise its customers would get the registry's defaults;
 *  - a composed plan's plan_features are never edited by hand: a write that leaves them different from
 *    the derivation is refused (§12.1 «Không sửa plan_features của gói tay»);
 *  - the custom plan (the item flagged is_composition) never goes on sale as a plan and grants nothing of
 *    its own: what a custom website holds comes from the features its subscription holds, so a write
 *    that leaves its plan_features non-empty is refused.
 */
final class KeepPlanItemInStep
{
    /** The language plan names are written in on the console (the catalog's source texts). */
    public const string SOURCE_LOCALE = 'vi';

    /** @throws PlanChangeRejectedException plan_not_ready */
    public function saved(PlanSaved $event): void
    {
        $item = DB::table('billing_items')->where('plan_id', $event->planId)->lockForUpdate()->first(['id', 'is_sold', 'is_coming_soon', 'is_composition']);

        if ($item === null) {
            $id = Cast::int(DB::table('billing_items')->insertGetId([
                'code' => 'plan.'.$event->key, 'kind' => 'plan', 'plan_id' => $event->planId,
                'recurrence' => 'monthly', 'scope' => 'site', 'is_sold' => false, 'sort_order' => $event->sortOrder,
            ]));
            DB::table('billing_item_translations')->insertOrIgnore([
                'item_id' => $id, 'locale' => self::SOURCE_LOCALE, 'name' => mb_substr($event->name, 0, 80), 'status' => 'source',
            ]);
            DB::table('billing_item_counters')->insertOrIgnore(['item_id' => $id]);
            $wasSold = false;
            $comingSoon = false;
        } else {
            $id = Cast::int($item->id);
            $wasSold = (bool) $item->is_sold;
            $comingSoon = (bool) $item->is_coming_soon;
        }

        if ($event->isActive && $item !== null && (bool) $item->is_composition) {
            throw new PlanChangeRejectedException('plan_not_ready');
        }
        if ($event->isActive && ! $wasSold && ! $this->mayGoOnSale($id, $event->planId, $comingSoon)) {
            throw new PlanChangeRejectedException('plan_not_ready');
        }

        DB::table('billing_items')->where('id', $id)->update(['is_sold' => $event->isActive, 'sort_order' => $event->sortOrder, 'updated_at' => now()]);
        if ($item !== null && $wasSold !== $event->isActive) {
            CatalogSettings::bumpVersion();
        }
    }

    public function reordered(PlansReordered $event): void
    {
        if ($event->planIds === []) {
            return;
        }

        DB::update(
            'update billing_items b set sort_order = x.pos, updated_at = now()
            from unnest(?::bigint[]) with ordinality as x(plan_id, pos)
            where b.plan_id = x.plan_id and b.sort_order is distinct from x.pos::integer',
            ['{'.implode(',', array_map('intval', $event->planIds)).'}'],
        );
    }

    /** @throws FeatureChangeRejectedException plan_composed */
    public function grantsSaved(PlanGrantsSaved $event): void
    {
        $item = DB::table('billing_items')->where('plan_id', $event->planId)->first(['id', 'is_composition']);
        if ($item === null) {
            return;
        }
        if ((bool) $item->is_composition) {
            if (DB::table('plan_features')->where('plan_id', $event->planId)->exists()) {
                throw new FeatureChangeRejectedException('plan_composed');
            }

            return;
        }

        $itemId = Cast::int($item->id);
        if (PlanComposition::isComposed($itemId) && ! PlanComposition::inStep($itemId, $event->planId)) {
            throw new FeatureChangeRejectedException('plan_composed');
        }
    }

    private function mayGoOnSale(int $itemId, int $planId, bool $comingSoon): bool
    {
        if ($comingSoon) {
            return false;
        }

        // the components read under a shared lock, in id order (after the plan row and its item: the
        // catalog's lock order), so none becomes «Sắp có» between this check and the commit
        $componentSoon = DB::table('billing_items')
            ->whereIn('id', fn (Builder $q): Builder => $q->select('feature_item_id')->from('billing_plan_items')->where('plan_item_id', $itemId))
            ->orderBy('id')->sharedLock()->pluck('is_coming_soon')->contains(fn (mixed $soon): bool => (bool) $soon);
        if ($componentSoon) {
            return false;
        }

        return ! PlanComposition::isComposed($itemId) || PlanComposition::inStep($itemId, $planId);
    }
}
