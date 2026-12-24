<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\PromotionBill;
use App\Modules\Billing\Support\PromotionCodes;
use App\Modules\Billing\Support\PromotionPrice;
use App\Modules\Billing\Support\PromotionUses;
use App\Modules\Billing\Support\Quote;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * What a promotion's code takes off a first plan or an order of services, told before the order is opened: the
 * same people may ask, the same attempts are limited, the same pricing and the same refusals as OpenCheckout.
 * Writes nothing and holds nothing: the order asks everything again under its locks, and may still be refused
 * when the promotion ended or was used up meanwhile. An empty code is refused as one that does not exist.
 *
 * Called outside any database transaction, as OpenCheckout.
 */
final readonly class QuotePromotion
{
    public function __construct(private OpenCheckout $checkout, private QuoteSiteComposition $plans, private QuoteOrder $orders) {}

    /**
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function plan(User $actor, string $siteUlid, string $planCode, string $cycle, string $promotionCode, string $locale = 'vi'): PromotionPrice
    {
        return $this->price($actor, $siteUlid, $promotionCode, $cycle, fn (): Quote => $this->plans->plan($planCode, $cycle, $locale));
    }

    /**
     * @param  array<array-key, mixed>  $features
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function composition(User $actor, string $siteUlid, array $features, ?int $commitmentMonths, string $cycle, string $promotionCode, string $locale = 'vi'): PromotionPrice
    {
        return $this->price($actor, $siteUlid, $promotionCode, $cycle,
            fn (): Quote => $this->plans->composition($features, $commitmentMonths, $cycle, $locale), features: true);
    }

    /**
     * @param  array<array-key, mixed>  $items
     *
     * @throws AuthorizationException
     * @throws CheckoutRefused
     * @throws QuoteRefused
     */
    public function services(User $actor, string $siteUlid, array $items, ?int $commitmentMonths, string $promotionCode, string $locale = 'vi'): PromotionPrice
    {
        return $this->price($actor, $siteUlid, $promotionCode, null, fn (): Quote => $this->orders->handle($items, $commitmentMonths, $locale));
    }

    /**
     * @param  string|null  $cycle  null for an order of services
     * @param  Closure(): Quote  $quote
     */
    private function price(User $actor, string $siteUlid, string $promotionCode, ?string $cycle, Closure $quote, bool $features = false): PromotionPrice
    {
        $site = $this->checkout->authorizedSite($actor, $siteUlid);
        $offer = PromotionCodes::find($actor, $site['tenant'], $promotionCode) ?? throw new CheckoutRefused(CheckoutRefused::PROMOTION_INVALID);
        $custom = $features ? CustomPlan::item() : null;
        $price = PromotionBill::of($offer, $quote(), $cycle, $custom === null ? null : ['id' => Cast::int($custom->id), 'code' => Cast::string($custom->code)]);
        PromotionUses::mayTake($price, $site['tenant'], $cycle === null ? null : $site['id']);

        return $price;
    }
}
