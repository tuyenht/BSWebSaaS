<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

/**
 * What became of the first order of a customer's website once it waits no more (PaidWebsiteStarter::ended()):
 * paid or cancelled, with the website's name, its address, and whether it is open.
 */
final readonly class PaidWebsiteEnd
{
    public const string PAID = 'paid';

    public const string CANCELLED = 'cancelled';

    /** @param  self::PAID|self::CANCELLED  $state */
    public function __construct(
        public string $state,
        public string $name,
        public ?string $address,
        public bool $websiteOpen,
        public bool $websitePaused = false,
    ) {}
}
