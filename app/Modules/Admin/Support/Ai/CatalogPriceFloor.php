<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Contracts\PriceFloor;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The price floor of a sales item from the costs staff record (billing_item_costs, the cost row in force
 * at the date asked), before tax (billing-pricing-spec §4, §12.2, §12.6, §12.11):
 *
 *  - a feature: its marginal cost; none for a feature included in every plan («Miễn phí ở mọi gói»): it is
 *    sold at 0 (§12.6), and its cost counts in the floor of every plan instead;
 *  - an AI pack: its worst-case cost × 1.5;
 *  - a plan: Σ its components' marginal cost × qty, plus the cost of every feature included in all
 *    plans (§12.6: «có tính vào giá sàn qua chi phí biên»), plus the cost of the AI it includes × 1.5.
 *    The plan item's own cost row is that AI cost (what its included words and images cost at worst);
 *    a part without a cost counts 0. A free plan (plans.is_free) is given away: no floor;
 *  - a service, or an item with no cost at all: no floor («Không áp dụng»): the spec sets no floor for
 *    work done by people.
 *
 * Read only; three indexed lookups at most.
 */
final class CatalogPriceFloor implements PriceFloor
{
    /** «giá vốn AI × 1,5» (§12.2), as a fraction. */
    private const int AI_MARKUP_NUM = 3;

    private const int AI_MARKUP_DEN = 2;

    public function floorFor(string $itemCode, CarbonImmutable $at): ?int
    {
        $item = DB::table('billing_items')->where('code', $itemCode)->first(['id', 'kind', 'plan_id', 'is_included_everywhere']);
        if ($item === null) {
            return null;
        }
        $id = Cast::int($item->id);
        // the same instant in UTC: a date is bound to the query without its offset
        $at = $at->utc();

        return match ($item->kind) {
            'feature' => (bool) $item->is_included_everywhere ? null : $this->cost($id, $at),
            'ai_pack' => self::aiMarkup($this->cost($id, $at)),
            'plan' => $this->planFloor($id, Cast::int($item->plan_id), $at),
            default => null,
        };
    }

    private function planFloor(int $planItemId, int $planId, CarbonImmutable $at): ?int
    {
        if ((bool) DB::table('plans')->where('id', $planId)->value('is_free')) {
            return null;
        }

        /** @var list<object{qty: int|string, cost_vnd: int|string|null}> $parts */
        $parts = DB::select(
            'with lines as (
                select pi.feature_item_id as item_id, pi.qty from billing_plan_items pi where pi.plan_item_id = ?
                union all
                select f.id, 1 from billing_items f
                where f.kind = \'feature\' and f.is_included_everywhere
                  and not exists (select 1 from billing_plan_items x where x.plan_item_id = ? and x.feature_item_id = f.id)
            )
            select l.qty,
                (select c.cost_vnd from billing_item_costs c where c.item_id = l.item_id and c.effective_from <= ?
                 order by c.effective_from desc, c.id desc limit 1) as cost_vnd
            from lines l',
            [$planItemId, $planItemId, $at],
        );

        $known = false;
        $sum = 0;
        foreach ($parts as $part) {
            if ($part->cost_vnd !== null) {
                $known = true;
                $sum += Cast::int($part->cost_vnd) * Cast::int($part->qty);
            }
        }

        $ai = self::aiMarkup($this->cost($planItemId, $at));
        if ($ai !== null) {
            $known = true;
            $sum += $ai;
        }

        return $known ? $sum : null;
    }

    private function cost(int $itemId, CarbonImmutable $at): ?int
    {
        $cost = DB::table('billing_item_costs')->where('item_id', $itemId)->where('effective_from', '<=', $at)
            ->orderByDesc('effective_from')->orderByDesc('id')->value('cost_vnd');

        return $cost === null ? null : Cast::int($cost);
    }

    /** cost × 1.5, rounded up: a floor never ends below what was asked. */
    private static function aiMarkup(?int $cost): ?int
    {
        return $cost === null ? null : intdiv($cost * self::AI_MARKUP_NUM + self::AI_MARKUP_DEN - 1, self::AI_MARKUP_DEN);
    }
}
