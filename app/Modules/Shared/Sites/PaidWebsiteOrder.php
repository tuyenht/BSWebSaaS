<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

use App\Modules\Shared\Billing\TransferInstructions;
use Carbon\CarbonImmutable;

/**
 * The order a customer's website waits for (PaidWebsiteStarter::waiting()): the website (its reference, a ulid,
 * its name, its address and whether it is open), the order (its reference, the code staff know it by, whole đồng,
 * tax included, until when it is to be paid, UTC, and where it stands) and how to pay it by transfer: to whom, the
 * VietQR text and its image. No transfer is given while no account receives the money. `lookMissed` is that of
 * the website's last run (PaidWebsiteRun), while it is kept. `request` is there while a payment request of the order
 * can be printed: a transfer is asked for, an account receives it and the seller is set.
 */
final readonly class PaidWebsiteOrder
{
    /**
     * @param  string|null  $cycle  `monthly` or `yearly`
     * @param  bool  $late  its time to pay has passed (a transfer sent now still pays it)
     * @param  bool  $websiteOpen  the website runs, so its admin opens; one paused opens once it is paid for
     * @param  string  $standing  where the order stands, as the website's own page of it tells (Billing's OrderStanding)
     * @param  CarbonImmutable|null  $lateUntil  the end of the days a transfer sent in time still counts
     * @param  bool  $renewable  a new order for this same website is taken now, in place of this one (not once its plan leaves too little time to pay one)
     * @param  CarbonImmutable|null  $againAfter  the moment after whose day a new order is taken, once its plan leaves too little time to pay one; null too while ordering is off, the website is stopped or its address is not the platform's
     * @param  list<string>  $labels  what is bought, line by line
     * @param  string  $title  what the order buys, in one line, as the website's own page of it says it
     */
    public function __construct(
        public string $website,
        public string $name,
        public ?string $address,
        public string $order,
        public string $code,
        public ?string $cycle,
        public array $labels,
        public int $netVnd,
        public int $vatVnd,
        public int $amountVnd,
        public CarbonImmutable $expiresAt,
        public bool $late,
        public bool $websiteOpen,
        public string $standing,
        public ?CarbonImmutable $lateUntil,
        public bool $renewable,
        public string $title,
        public ?TransferInstructions $transfer = null,
        public ?string $qrText = null,
        public ?string $qrSvg = null,
        public ?string $lookMissed = null,
        public ?PaymentRequest $request = null,
        public ?CarbonImmutable $againAfter = null,
    ) {}
}
