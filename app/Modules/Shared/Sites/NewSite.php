<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

/**
 * What a staff member asks for when making a website (SiteProvisioner): the website, its owner, and its
 * customer, either an existing one ($tenantId) or a new one ($newTenantName, on $newTenantPlanId).
 *
 * $actorUserId is the staff member making it: the customer's history and the trail name them.
 * $newTenantUlid is the code the new customer gets, chosen by the caller, so a run that stops midway
 * can tell whether it already made that customer. $overLimit says the staff member was shown that the
 * customer has every website its plan allows and goes ahead (the console may; nothing else does): the
 * website is then made past the limit, and that is recorded with who, the limit and the count.
 */
final readonly class NewSite
{
    public function __construct(
        public string $siteName,
        public string $hostname,
        public string $locale,
        public string $ownerEmail,
        public string $ownerName,
        public ?int $tenantId = null,
        public ?string $newTenantName = null,
        public ?int $newTenantPlanId = null,
        public ?string $newTenantPhone = null,
        public ?int $actorUserId = null,
        public ?string $newTenantUlid = null,
        public bool $overLimit = false,
    ) {}
}
