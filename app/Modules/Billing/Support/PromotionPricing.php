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
 *    quantity. Both stop at the highest percent they may take off today (mostBp), rounded down.
 *  - A plan's price never goes below $floorVnd, what the AI it includes costs over the time paid for: the
 *    discount is lowered to it.
 *  - The discount of a custom plan is shared over its lines by their net amounts, to the đồng
 *    (LargestRemainder), so the lines add up to it exactly and none goes below zero.
 */
final class PromotionPricing
{
    /**
     * The highest percent (basis points) that one benefit of $offer may take off today, by its kind:
     *  - a percent: `billing.promotions.ceiling_bp` without a legal basis on file, whoever approved it, so a
     *    ceiling lowered later holds at once; no number holds one with a legal basis. `approval_over_bp` says
     *    who approves at submission and never touches a percent: the percent is fixed after that;
     *  - an amount: `ceiling_bp`, and when the promotion needed no approval never more than `approval_over_bp`
     *    either: what an amount comes to depends on the bill, so a ceiling raised later would widen what no
     *    second person has seen.
     * A number missing in the config reads as 0: nothing is given.
     */
    public static function mostBp(PromotionOffer $offer, bool $percent, int $ceilingBp, int $approvalOverBp): int
    {
        $most = match (true) {
            $percent => $offer->hasLegalBasis ? 10_000 : $ceilingBp,
            $offer->neededApproval => $ceilingBp,
            default => min($ceilingBp, $approvalOverBp),
        };

        return max(0, min(10_000, $most));
    }

    /**
     * The quote with $offer taken off, or null when it takes nothing off (no benefit reaches what is bought, or
     * nothing is left to give above the floor).
     *
     * @param  array{id: int, code: string}|null  $plan  the plan bought, null for an order of services
     * @param  int  $ceilingBp  `billing.promotions.ceiling_bp` of today
     * @param  int  $approvalOverBp  `billing.promotions.approval_over_bp` of today
     */
    public static function apply(PromotionOffer $offer, Quote $quote, ?array $plan, int $floorVnd, int $ceilingBp, int $approvalOverBp): ?PromotionPrice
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
            $most = self::mostBp($offer, $benefit['percent_bp'] !== null, $ceilingBp, $approvalOverBp);
            $discount = $benefit['percent_bp'] !== null ? intdiv($net * $benefit['percent_bp'] + 5_000, 10_000) : $benefit['amount_vnd'] ?? 0;
            // the highest is rounded down: not half a đồng above it
            $discount = max(0, min($discount, intdiv($net * $most, 10_000), $plan === null ? $net : $net - $floorVnd));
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
