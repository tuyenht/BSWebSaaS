<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Provisioning\Actions\FindTenant;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\HostnameNotPlatformSubdomainException;
use App\Modules\Provisioning\Exceptions\HostnameOwnedByAnotherTenantException;
use App\Modules\Provisioning\Exceptions\HostnamePendingVerificationException;
use App\Modules\Provisioning\Exceptions\OwnerIsPlatformStaffException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Exceptions\TenantSelectionException;
use App\Modules\Shared\Contracts\SiteProvisioner;
use App\Modules\Shared\Sites\NewSite;
use App\Modules\Shared\Sites\SiteRefused;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Tenant;
use Closure;

/**
 * SiteProvisioner for the console's «Tạo website»: one language, the default modules, the staff member
 * named as the one who made it, and ProvisionSite's refusals the person can act on turned into
 * SiteRefused. It is the only caller that may go past the customer's website limit, and only when the
 * screen says its member was shown the limit ($overLimit); site:provision keeps the limit.
 */
final readonly class StaffSiteProvisioner implements SiteProvisioner
{
    public function __construct(private ProvisionSite $provision, private FindTenant $tenants) {}

    public function provision(NewSite $site, ?Closure $ownerMade = null): array
    {
        if ($site->tenantId === null && $site->newTenantName === null) {
            // a staff run always names its customer: never one found or made by an empty name
            throw new \InvalidArgumentException('A new website needs its customer: tenantId or newTenantName.');
        }
        $tenantName = $site->newTenantName ?? Cast::string(Tenant::query()->whereKey($site->tenantId)->value('name'));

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
                actorUserId: $site->actorUserId,
                newTenantUlid: $site->newTenantUlid,
                allowOverLimit: $site->overLimit,
            ), $ownerMade);
        } catch (SiteLimitReachedException $e) {
            throw new SiteRefused(SiteRefused::LIMIT, $e->count, $e->limit, $e);
        } catch (HostnameNotPlatformSubdomainException|HostnamePendingVerificationException|HostnameOwnedByAnotherTenantException $e) {
            // a reserved label too (HostnameReservedLabelException extends the first)
            throw new SiteRefused(SiteRefused::ADDRESS, previous: $e);
        } catch (OwnerIsPlatformStaffException $e) {
            throw new SiteRefused(SiteRefused::OWNER, previous: $e);
        } catch (TenantSelectionException $e) {
            // a new customer was asked for, and meanwhile the address got a website (host_taken) or
            // another customer took the name (name_exists): the two races ProvisionSite settles under its locks
            throw match ($e->reason) {
                'host_taken' => new SiteRefused(SiteRefused::ADDRESS, previous: $e),
                'name_exists' => new SiteRefused(SiteRefused::NAME, previous: $e),
                default => $e,
            };
        } catch (PlanChangeRejectedException $e) {
            // the new customer's plan stopped being sold after the screen checked it
            throw $e->reason === 'plan_not_sold' ? new SiteRefused(SiteRefused::PLAN, previous: $e) : $e;
        }

        return ['ulid' => $made->ulid, 'name' => $made->name];
    }

    public function namesakes(string $name): string
    {
        return $this->tenants->namesakes($name);
    }
}
