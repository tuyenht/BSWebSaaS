<?php

declare(strict_types=1);

use App\Modules\Billing\Exceptions\CheckoutRefused;
use App\Modules\Provisioning\Support\PaidWebsitePrice;
use App\Modules\Shared\Sites\PaidWebsiteRefused;

it('tells a buyer whose money is being checked that it is, and one with an order to pay that it waits', function (string $refused, string $told): void {
    expect(PaidWebsitePrice::reason(new CheckoutRefused($refused)))->toBe($told);
})->with([
    'its own plan leaves too little time' => [CheckoutRefused::FIRST_PLAN_ENDING, PaidWebsiteRefused::LAST_DAYS],
    'that of another website does' => [CheckoutRefused::PENDING_SITE_ENDING, PaidWebsiteRefused::LAST_DAYS],
    'another website waits to be paid for' => [CheckoutRefused::PENDING_SITE_EXISTS, PaidWebsiteRefused::WAITING],
    'an order is open' => [CheckoutRefused::OPEN_EXISTS, PaidWebsiteRefused::WAITING],
]);
