<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Console;

use App\Modules\Provisioning\Actions\FindTenant;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\HostnameNotPlatformSubdomainException;
use App\Modules\Provisioning\Exceptions\HostnameOwnedByAnotherTenantException;
use App\Modules\Provisioning\Exceptions\HostnamePendingVerificationException;
use App\Modules\Provisioning\Exceptions\OwnerChangeRefusedException;
use App\Modules\Provisioning\Exceptions\OwnerIsPlatformStaffException;
use App\Modules\Provisioning\Exceptions\SiteLimitReachedException;
use App\Modules\Provisioning\Exceptions\TenantSelectionException;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\NewPassword;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Console\Command;

/**
 * Provision a site end-to-end (idempotent). The owner password is typed at a secret
 * prompt — never an argument — and held to the rule of every new password.
 *
 * A NEW website names its customer explicitly: `--tenant` (ulid, or exact name) for one that
 * exists, `--new-tenant` to create one — never by default, so a typo or a missing flag cannot mint
 * a customer with a fresh plan quota. A re-run for an existing hostname needs neither: the website
 * stays with its own customer.
 */
final class ProvisionSiteCommand extends Command
{
    #[\Override]
    protected $signature = 'site:provision
        {--name= : Site name}
        {--host= : Platform subdomain, e.g. shop.example.net (attach a customer domain afterwards with site:domain)}
        {--tenant= : Existing customer, by ulid or exact name (required unless --new-tenant; also required on a re-run)}
        {--new-tenant= : Create a new customer with this name for the website (prints its ulid)}
        {--allow-same-name : With --new-tenant: create it even if a customer with that name already exists}
        {--owner-email= : Owner email}
        {--owner-name=Owner : Owner display name}
        {--locale=vi : Default locale}';

    #[\Override]
    protected $description = 'Provision a site end-to-end (idempotent).';

    /** `tenants.name` is a varchar(255). */
    private const int TENANT_NAME_MAX = 255;

    public function handle(ProvisionSite $action, FindTenant $find): int
    {
        $name = $this->stringOption('name');
        $rawHost = trim($this->stringOption('host'));
        $ownerEmail = $this->stringOption('owner-email');

        if ($name === '' || $rawHost === '' || $ownerEmail === '') {
            $this->error('--name, --host and --owner-email are required.');

            return self::FAILURE;
        }

        // The stored spelling (DomainName::parse, as ProvisionSite stores it), so `A1.example.net.` is
        // the same website as `a1.example.net` rather than a second one.
        try {
            $host = DomainName::parse($rawHost);
        } catch (DomainChangeRejectedException) {
            $this->error(Cast::string(__('provisioning.host_invalid', ['host' => $rawHost])));

            return self::FAILURE;
        }

        // A new website may only start on a platform subdomain: say so before asking anything. A
        // hostname that already runs a website is a re-run (ProvisionSite settles both, under its lock).
        if ($this->ownerOf($host) === null && ! DomainName::isPlatformSubdomain($host)) {
            return $this->notPlatformSubdomain($host);
        }

        try {
            $customer = $this->customer($host, $find);
        } catch (TenantSelectionException $e) {
            return $this->refuse($e);
        }

        $secret = $this->secret('Owner password (leave blank: the owner sets one with the forgot-password link)');
        $password = is_string($secret) && $secret !== '' ? $secret : null;
        $refusal = $password === null ? null : NewPassword::refusal($password);
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        try {
            $site = $action->handle(new ProvisionSiteData(
                tenantName: $customer['name'],
                tenantId: $customer['id'],
                newTenantName: $customer['new'],
                allowSameName: $this->option('allow-same-name') === true,
                siteName: $name,
                hostname: $host,
                ownerEmail: $ownerEmail,
                ownerName: $this->stringOption('owner-name') ?: 'Owner',
                ownerPassword: $password,
                defaultLocale: $this->stringOption('locale') ?: 'vi',
            ));
        } catch (HostnameNotPlatformSubdomainException $e) {
            return $this->notPlatformSubdomain($e->hostname);
        } catch (HostnamePendingVerificationException $e) {
            $this->error(Cast::string(__('provisioning.hostname_pending_verification', ['host' => $e->hostname])));

            return self::FAILURE;
        } catch (HostnameOwnedByAnotherTenantException $e) {
            $this->error(Cast::string(__('provisioning.hostname_owned_by_another_tenant', ['host' => $e->hostname])));

            return self::FAILURE;
        } catch (OwnerChangeRefusedException $e) {
            $this->error(Cast::string(__('provisioning.owner_change_refused', ['host' => $e->hostname])));

            return self::FAILURE;
        } catch (OwnerIsPlatformStaffException) {
            $this->error(Cast::string(__('provisioning.owner_is_staff')));

            return self::FAILURE;
        } catch (SiteLimitReachedException $e) {
            $this->error(Cast::string(__('provisioning.sites_limit_reached', ['count' => $e->count, 'limit' => $e->limit])));

            return self::FAILURE;
        } catch (TenantSelectionException $e) {
            return $this->refuse($e);
        }

        $tenantUlid = Cast::string(Tenant::query()->whereKey($site->tenant_id)->value('ulid'));
        if ($customer['new'] !== null) {
            $this->info("Created customer {$tenantUlid} ({$customer['new']}). Use --tenant={$tenantUlid} for their next website.");
        }
        $this->info("Provisioned site #{$site->id} ({$host}) for customer {$tenantUlid} — status {$site->status}.");

        return self::SUCCESS;
    }

    /**
     * Which customer the website goes to, from the flags — before the password prompt, so a wrong
     * choice fails fast. An existing hostname keeps its own customer and a re-run must name it: no flag,
     * or a flag naming another one, is refused here, and again by ProvisionSite under its lock (the
     * authority; this is the early answer).
     *
     * @return array{id: int|null, name: string, new: string|null}
     */
    private function customer(string $host, FindTenant $find): array
    {
        $reference = trim($this->stringOption('tenant'));
        $newName = trim($this->stringOption('new-tenant'));

        if ($reference !== '' && $newName !== '') {
            throw TenantSelectionException::bothGiven();
        }

        $owner = $this->ownerOf($host);

        if ($newName !== '') {
            if ($owner !== null) {
                throw TenantSelectionException::hostTaken($host, $owner->ulid);
            }
            if (mb_strlen($newName) > self::TENANT_NAME_MAX) {
                throw TenantSelectionException::nameTooLong(self::TENANT_NAME_MAX);
            }
            // A copy-pasted --new-tenant would otherwise mint the same customer twice, each with its own
            // sites.max quota. Two real customers may share a name, so this only asks to be confirmed.
            $namesakes = $this->option('allow-same-name') === true ? '' : $find->namesakes($newName);
            if ($namesakes !== '') {
                throw TenantSelectionException::nameExists($newName, $namesakes);
            }

            return ['id' => null, 'name' => $newName, 'new' => $newName];
        }

        if ($reference !== '') {
            $tenant = $find->handle($reference);
            if ($owner !== null && $owner->id !== $tenant->id) {
                throw TenantSelectionException::mismatch($host, $owner->ulid);
            }

            return ['id' => $tenant->id, 'name' => $tenant->name, 'new' => null];
        }

        // Never default to the hostname's own customer: a mistyped --host would then attach this owner
        // to another customer's website. A re-run names its customer like a first run does.
        throw $owner === null
            ? TenantSelectionException::required()
            : TenantSelectionException::rerunNeedsTenant($host, $owner->ulid);
    }

    /**
     * The customer whose website already runs on $host, if any. Hostname → site only through
     * SiteResolver (design.md §5, §28); a stale miss just asks the operator to name the customer.
     */
    private function ownerOf(string $host): ?Tenant
    {
        $resolved = app(SiteResolver::class)->resolve($host);
        $site = $resolved === null ? null : Site::query()->find($resolved->siteId, ['id', 'tenant_id']);

        return $site === null ? null : Tenant::query()->find($site->tenant_id, ['id', 'ulid', 'name']);
    }

    /** A reserved label (admin., api., mail.…) is named, so the operator knows to pick another slug. */
    private function notPlatformSubdomain(string $host): int
    {
        $base = Cast::string(config('tenancy.primary_base'));
        $label = DomainName::reservedLabel($host);

        $this->error(Cast::string($label !== null
            ? __('provisioning.hostname_reserved_label', ['label' => $label, 'base' => $base])
            : __('provisioning.hostname_not_platform_subdomain', ['host' => $host, 'base' => $base])));

        return self::FAILURE;
    }

    private function refuse(TenantSelectionException $e): int
    {
        $this->error(Cast::string(__($e->translationKey(), $e->replace)));

        return self::FAILURE;
    }

    private function stringOption(string $key): string
    {
        $value = $this->option($key);

        return is_string($value) ? $value : '';
    }
}
