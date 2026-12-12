<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

/**
 * What a staff member asks for when making a website (SiteProvisioner): the website, its owner, and its
 * customer, either an existing one ($tenantId) or a new one ($newTenantName, on $newTenantPlanId).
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
    ) {}
}
