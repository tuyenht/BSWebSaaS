<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Billing\Support\CustomPlanOffer;
use App\Modules\Billing\Support\PublicPriceList;
use App\Modules\Shared\Sites\PaidWebsiteRefused;

/**
 * Whether a ready plan, or one the customer put together, can be ordered now for the amount the buyer was
 * shown, asked before a website is made for it (at the press, and again when the website's turn comes).
 * OpenCheckout prices it a last time under its locks; this only keeps a website from being made for an order
 * that cannot be opened.
 */
final readonly class PaidWebsitePrice
{
    public function __construct(private QuoteSiteComposition $plans, private OpenCheckout $checkout) {}

    /**
     * @param  array<array-key, mixed>  $composition  feature item code → quantity, in place of the ready plan
     *
     * @throws PaidWebsiteRefused plan_not_on_sale · composition · total_changed · unavailable · error (the price list kept changing: try again)
     */
    public function assertShown(string $planCode, string $cycle, int $shownVnd, array $composition = []): void
    {
        try {
            if ($composition !== []) {
                CustomPlanOffer::read(app()->getLocale())->assertSold($composition);
            }
            $quote = $composition === [] ? $this->plans->plan($planCode, $cycle) : $this->plans->composition($composition, null, $cycle);
            $this->checkout->assertPayable(OpenCheckout::shown($quote, $shownVnd));
        } catch (QuoteRefused|CheckoutRefused $e) {
            throw new PaidWebsiteRefused(self::reason($e, $composition !== []), $e);
        }
    }

    /**
     * The same for a website that starts as the free trial, which has no price: the free plan is on offer, as the
     * price list tells it.
     *
     * @throws PaidWebsiteRefused plan_not_on_sale · error (the price list kept changing: try again)
     */
    public function assertTrialOffered(): void
    {
        try {
            $offered = PublicPriceList::offersTrial();
        } catch (QuoteRefused $e) {
            throw new PaidWebsiteRefused(self::reason($e), $e);
        }
        if (! $offered) {
            throw new PaidWebsiteRefused(PaidWebsiteRefused::PLAN_NOT_ON_SALE);
        }
    }

    /** What the buyer is told for a refusal of the price list or of the order. */
    public static function reason(QuoteRefused|CheckoutRefused $refusal, bool $composed = false): string
    {
        if ($refusal instanceof QuoteRefused) {
            return match (true) {
                $refusal->reason === QuoteRefused::CATALOG_CHANGING => PaidWebsiteRefused::ERROR,
                $composed => PaidWebsiteRefused::COMPOSITION,
                default => PaidWebsiteRefused::PLAN_NOT_ON_SALE,
            };
        }

        return match ($refusal->reason) {
            CheckoutRefused::CHECKOUT_OFF => PaidWebsiteRefused::CHECKOUT_OFF,
            CheckoutRefused::CUSTOM_PLAN_MISSING => PaidWebsiteRefused::COMPOSITION,
            CheckoutRefused::TOTAL_CHANGED => PaidWebsiteRefused::TOTAL_CHANGED,
            CheckoutRefused::PENDING_SITE_EXISTS, CheckoutRefused::OPEN_EXISTS, CheckoutRefused::ALREADY_SUBSCRIBED => PaidWebsiteRefused::WAITING,
            CheckoutRefused::FIRST_PLAN_ENDING, CheckoutRefused::PENDING_SITE_ENDING => PaidWebsiteRefused::LAST_DAYS,
            default => PaidWebsiteRefused::UNAVAILABLE,
        };
    }
}
