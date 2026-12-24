<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use stdClass;

/**
 * The bill of a first plan or an order of services with a promotion taken off, for opening the checkout and
 * for showing its price alike: which plan it is, what the AI in it costs, the highest an amount may take off,
 * then PromotionPricing. Reads at most one row; writes nothing.
 */
final class PromotionBill
{
    /** A year paid ahead is twelve months of use, whatever number of months it is charged. */
    public const int YEAR_MONTHS = 12;

    /**
     * $cycle is null for an order of services. $custom: the custom plan's item, for a quote of features.
     *
     * @param  array{id: int, code: string}|null  $custom
     *
     * @throws CheckoutRefused promotion_not_for_this (nothing in it reaches what is bought, or nothing can be
     *                         taken off) · zero_total (nothing is left to pay)
     */
    public static function of(PromotionOffer $offer, Quote $quote, ?string $cycle, ?array $custom = null): PromotionPrice
    {
        $plan = $cycle === null ? null : self::plan($quote, $custom);
        $floor = $plan === null ? 0 : self::aiCost($quote, $plan['id'], $plan['ready']);
        if ($plan !== null && $floor === null) {
            Log::warning('billing: a promotion was refused because what the AI of the plan costs is not known', [
                'promotion' => $offer->promotionId, 'item' => $plan['code'],
            ]);

            throw new CheckoutRefused(CheckoutRefused::PROMOTION_NOT_FOR_THIS);
        }

        $price = PromotionPricing::apply(
            $offer, $quote, $plan === null ? null : ['id' => $plan['id'], 'code' => $plan['code']],
            $floor * ($cycle === 'yearly' ? self::YEAR_MONTHS : 1),
            PromotionPricing::amountCeilingBp($offer->decided, Cast::int(config('billing.promotions.ceiling_bp')), Cast::int(config('billing.promotions.approval_over_bp'))),
        ) ?? throw new CheckoutRefused(CheckoutRefused::PROMOTION_NOT_FOR_THIS);
        if ($price->quote->totals['amount'] === 0) {
            throw new CheckoutRefused(CheckoutRefused::ZERO_TOTAL);
        }

        return $price;
    }

    /**
     * The plan the quote sells: the ready plan it is, or the custom plan its features make.
     *
     * @param  array{id: int, code: string}|null  $custom
     * @return array{id: int, code: string, ready: bool}
     */
    private static function plan(Quote $quote, ?array $custom): array
    {
        if ($quote->composition === null || OpenCheckout::exactPlan($quote) !== null) {
            $line = $quote->lines[0] ?? throw new LogicException('A plan quote has its plan line.');

            return ['id' => $line->itemId, 'code' => $line->line->itemCode, 'ready' => true];
        }

        return $custom === null
            ? throw new CheckoutRefused(CheckoutRefused::CUSTOM_PLAN_MISSING)
            : [...$custom, 'ready' => false];
    }

    /**
     * What a month of the AI the plan includes costs, before tax: a ready plan's own cost row in force when it
     * was quoted, a custom plan's words and images at the AI costing. 0 for a plan without AI; null when it
     * includes some and its cost is not known.
     */
    private static function aiCost(Quote $quote, int $planItemId, bool $ready): ?int
    {
        if (! $ready) {
            $ai = is_array($quote->composition['ai'] ?? null) ? $quote->composition['ai'] : [];
            [$words, $images] = [Cast::int($ai['words'] ?? null), Cast::int($ai['images'] ?? null)];

            return $words === 0 && $images === 0 ? 0 : AiCosting::current()?->costVnd($words, $images);
        }
        $row = DB::selectOne(<<<'SQL'
            select coalesce(i.ai_words_monthly, 0) <> 0 or coalesce(i.ai_images_monthly, 0) <> 0 as has_ai,
                (select c.cost_vnd from billing_item_costs c where c.item_id = i.id and c.effective_from <= ?
                 order by c.effective_from desc, c.id desc limit 1) as cost_vnd
            from billing_items i where i.id = ?
            SQL, [Catalog::at($quote->at), $planItemId]);
        if (! $row instanceof stdClass) {
            throw new LogicException('The plan of a quote is in the catalog.');
        }

        return $row->cost_vnd === null ? ((bool) $row->has_ai ? null : 0) : Cast::int($row->cost_vnd);
    }
}
