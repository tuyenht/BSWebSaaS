<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Site;

/**
 * Whether an address is already in the domains table, for screens that make a website (resolving a request
 * stays SiteResolver's): `domains` is platform-wide (D6), read without a site context, one indexed lookup.
 */
final class HostnameRegistry
{
    /** Any row for the address: a website's, or one waiting on its verification. */
    public static function isTaken(string $host): bool
    {
        return Domain::query()->where('hostname', $host)->exists();
    }

    /** The website the address is verified for, or null. */
    public static function verifiedSiteId(string $host): ?int
    {
        $id = Domain::query()->where('hostname', $host)->whereNotNull('verified_at')->value('site_id');

        return $id === null ? null : Cast::int($id);
    }

    /**
     * The address of the customer's first website, or null: a customer made by a run of «Tạo website»
     * gets its first website in the same transaction, so this is the address that run made it at. That
     * is the website's platform subdomain, made with it and never removed, whichever domain is primary
     * since (a customer's own domain may have become primary before the run is finished).
     */
    public static function firstSiteHost(int $tenantId): ?string
    {
        $host = Domain::query()->whereNotNull('verified_at')->where('kind', 'subdomain')
            ->whereIn('site_id', Site::query()->where('tenant_id', $tenantId)->select('id'))
            ->orderBy('site_id')->orderBy('id')->value('hostname');

        return is_string($host) ? $host : null;
    }
}
