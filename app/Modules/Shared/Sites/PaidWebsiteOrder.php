<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

use App\Modules\Shared\Billing\TransferInstructions;
use Carbon\CarbonImmutable;

/**
 * The order a customer's website waits for (PaidWebsiteStarter::waiting()): the website (its reference, a ulid,
 * its name and its address), the order (its reference, the code staff know it by, whole đồng, tax included, and
 * until when it is to be paid, UTC) and how to pay it by transfer: to whom, the VietQR text and its image. No
 * transfer is given while no account receives the money.
 */
final readonly class PaidWebsiteOrder
{
    /**
     * @param  string|null  $cycle  `monthly` or `yearly`
     * @param  bool  $late  its time to pay has passed (a transfer sent now still pays it)
     * @param  list<string>  $labels  what is bought, line by line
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
        public ?TransferInstructions $transfer = null,
        public ?string $qrText = null,
        public ?string $qrSvg = null,
    ) {}
}
