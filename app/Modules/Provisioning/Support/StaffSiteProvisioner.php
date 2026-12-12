<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Provisioning\Actions\FindTenant;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\HostnameNotPlatformSubdomainException;
use App\Modules\Provisioning\Exceptions\HostnameOwnedByAnotherTenantException;
use App\Modules\Provisioning\Exceptions\HostnamePendingVerificationException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Shared\Contracts\SiteProvisioner;
use App\Modules\Shared\Sites\NewSite;
use App\Modules\Shared\Sites\SiteRefused;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\Tenant;

/**
 * SiteProvisioner for the console's «Tạo website»: one language, the default modules, and ProvisionSite's
 * refusals the person can act on turned into SiteRefused.
 */
final readonly class StaffSiteProvisioner implements SiteProvisioner
{
    public function __construct(private ProvisionSite $provision, private FindTenant $tenants) {}

    public function provision(NewSite $site): array
    {
        $tenantName = $site->newTenantName
            ?? ($site->tenantId === null ? '' : Cast::string(Tenant::query()->whereKey($site->tenantId)->value('name')));

        try {
            $made = $this->provision->handle(new ProvisionSiteData(
                tenantName: $tenantName,
                siteName: $site->siteName,
                hostname: $site->hostname,
                ownerEmail: $site->ownerEmail,
                ownerName: $site->ownerName,
                defaultLocale: $site->locale,
                locales: [$site->locale],
                tenantId: $site->tenantId,
                newTenantName: $site->newTenantName,
                newTenantPlanId: $site->newTenantPlanId,
                newTenantPhone: $site->newTenantPhone,
            ));
        } catch (SiteLimitReachedException $e) {
            throw new SiteRefused(SiteRefused::LIMIT, $e->count, $e->limit, $e);
        } catch (HostnameNotPlatformSubdomainException|HostnamePendingVerificationException|HostnameOwnedByAnotherTenantException $e) {
            // a reserved label too (HostnameReservedLabelException extends the first)
            throw new SiteRefused(SiteRefused::ADDRESS, previous: $e);
        }

        return ['ulid' => $made->ulid, 'name' => $made->name];
    }

    public function namesakes(string $name): string
    {
        return $this->tenants->namesakes($name);
    }
}
