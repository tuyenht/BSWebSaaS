<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Billing\Actions\OpenCheckout;
use App\Modules\Billing\Actions\QuoteSiteComposition;
use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRefused;

/**
 * Whether a ready plan can be ordered now for the amount the buyer was shown, asked before a website is made
 * for it (at the press, and again when the website's turn comes). OpenCheckout prices it a last time under
 * its locks; this only keeps a website from being made for an order that cannot be opened.
 */
final readonly class PaidWebsitePrice
{
    public function __construct(private QuoteSiteComposition $plans, private OpenCheckout $checkout) {}

    /**
     * @throws PaidWebsiteRefused plan_not_on_sale · total_changed · unavailable · error (the price list kept changing: try again)
     */
    public function assertShown(string $planCode, string $cycle, int $shownVnd): void
    {
        try {
            $this->checkout->assertPayable(OpenCheckout::shown($this->plans->plan($planCode, $cycle), $shownVnd));
        } catch (QuoteRefused|CheckoutRefused $e) {
            throw new PaidWebsiteRefused(self::reason($e), $e);
        }
    }

    /** What the buyer is told for a refusal of the price list or of the order. */
    public static function reason(QuoteRefused|CheckoutRefused $refusal): string
    {
        if ($refusal instanceof QuoteRefused) {
            return $refusal->reason === QuoteRefused::CATALOG_CHANGING ? PaidWebsiteRefused::ERROR : PaidWebsiteRefused::PLAN_NOT_ON_SALE;
        }

        return match ($refusal->reason) {
            CheckoutRefused::CHECKOUT_OFF => PaidWebsiteRefused::CHECKOUT_OFF,
            CheckoutRefused::TOTAL_CHANGED => PaidWebsiteRefused::TOTAL_CHANGED,
            CheckoutRefused::PENDING_SITE_EXISTS, CheckoutRefused::OPEN_EXISTS, CheckoutRefused::ALREADY_SUBSCRIBED => PaidWebsiteRefused::WAITING,
            default => PaidWebsiteRefused::UNAVAILABLE,
        };
    }
}
