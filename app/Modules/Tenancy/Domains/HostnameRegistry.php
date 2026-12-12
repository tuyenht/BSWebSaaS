<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\Domain;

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
}
