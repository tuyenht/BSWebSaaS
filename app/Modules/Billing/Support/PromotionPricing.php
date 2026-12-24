<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Billing\CheckoutLine;

/**
 * Takes a promotion off a quote (billing-pricing-spec §13.12). Pure: nothing is read or written.
 *
 * It comes after everything the catalog itself takes off (tiers, quantity, tasks, commitment, the yearly
 * figure) and before tax: it is worked out on the lines' net amounts, and the quote it gives works the tax out
 * on what is left.
 *
 *  - What a benefit reaches: for a website's plan ($plan: the ready plan, or the custom plan) the whole
 *    bill, a custom plan's feature lines together; for an order of services, the line of its item. The benefit
 *    naming the item wins over the one for every plan, which never reaches a service.
 *  - A percent is of the net of what it reaches, rounded half up, once. An amount is taken once, whatever the
 *    quantity, and stops at the highest percent an amount may reach (ceilingBp), rounded down.
 *  - A plan's price never goes below $floorVnd, what the AI it includes costs over the time paid for: the
 *    discount is lowered to it.
 *  - The discount of a custom plan is shared over its lines by their net amounts, to the đồng
 *    (LargestRemainder), so the lines add up to it exactly and none goes below zero.
 */
final class PromotionPricing
{
    /**
     * The highest percent (basis points) a promotion's amount may take off, and its percent too when nobody
     * approved it (a person who did saw the percent): `billing.promotions.ceiling_bp` when a person approved
     * the promotion; never more than `approval_over_bp` either when nobody did, so a ceiling raised later does
     * not widen what no second person has seen. A number missing in the config reads as 0: nothing.
     */
    public static function ceilingBp(bool $decided, int $ceilingBp, int $approvalOverBp): int
    {
        return max(0, min(10_000, $decided ? $ceilingBp : min($ceilingBp, $approvalOverBp)));
    }

    /**
     * The quote with $offer taken off, or null when it takes nothing off (no benefit reaches what is bought, or
     * nothing is left to give above the floor).
     *
     * @param  array{id: int, code: string}|null  $plan  the plan bought, null for an order of services
     * @param  int  $ceiling  ceilingBp() for this promotion
     */
    public static function apply(PromotionOffer $offer, Quote $quote, ?array $plan, int $floorVnd, int $ceiling): ?PromotionPrice
    {
        $benefits = [];
        $everyPlan = null;
        foreach ($offer->benefits as $benefit) {
            if ($benefit['item'] === null) {
                $everyPlan = $benefit;
            } else {
                $benefits[$benefit['item']] = $benefit;
            }
        }

        // what one benefit reaches: line => its net amount
        $groups = [];
        foreach ($quote->lines as $i => $line) {
            $groups[$plan['id'] ?? $line->itemId][$i] = $line->line->netVnd;
        }

        $off = [];
        $items = [];
        foreach ($groups as $itemId => $nets) {
            $benefit = $benefits[$itemId] ?? ($plan === null ? null : $everyPlan);
            if ($benefit === null) {
                continue;
            }
            $net = array_sum($nets);
            $discount = $benefit['percent_bp'] !== null ? intdiv($net * $benefit['percent_bp'] + 5_000, 10_000) : $benefit['amount_vnd'] ?? 0;
            if ($benefit['percent_bp'] === null || ! $offer->decided) {
                $discount = min($discount, intdiv($net * $ceiling, 10_000)); // rounded down: not half a đồng above it
            }
            $discount = max(0, min($discount, $plan === null ? $net : $net - $floorVnd));
            if ($discount === 0) {
                continue;
            }
            $off += count($nets) === 1 ? [array_key_first($nets) => $discount] : LargestRemainder::share($discount, $nets);
            $items[] = [
                'item' => $plan['code'] ?? $quote->lines[array_key_first($nets)]->line->itemCode,
                ...($benefit['percent_bp'] !== null ? ['percent_bp' => $benefit['percent_bp']] : ['amount_vnd' => $benefit['amount_vnd'] ?? 0]),
                'discount_vnd' => $discount,
            ];
        }
        if ($items === []) {
            return null;
        }

        $lines = [];
        foreach ($quote->lines as $i => $line) {
            $lines[] = self::less($line, $off[$i] ?? 0);
        }

        return new PromotionPrice($offer, new Quote($lines, $quote->pricingVersion, $quote->at, $quote->composition), array_sum($off), $items);
    }

    /** $line with $discount more off it, given by a promotion. */
    private static function less(QuoteLine $line, int $discount): QuoteLine
    {
        if ($discount === 0) {
            return $line;
        }
        $bill = $line->line;

        return new QuoteLine(
            new CheckoutLine($bill->itemCode, $bill->label, $bill->quantity, $bill->unitPriceVnd, $bill->discountVnd + $discount,
                $bill->netVnd - $discount, $bill->taxCode, $bill->vatRateBp),
            $line->itemId,
            $line->priceId,
            $line->tierSavingVnd,
            $discount,
        );
    }
}
