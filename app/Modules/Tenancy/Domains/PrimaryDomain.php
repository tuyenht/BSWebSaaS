<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Domains;

use App\Modules\Tenancy\Models\Domain;
use App\Modules\Tenancy\Models\Site;

/**
 * A site always has exactly one primary domain. When the domain that was primary goes away, the
 * site's platform subdomain — which cannot be removed — takes over, so the site never ends up
 * without an address. Call inside the transaction that removes the old primary, once it holds the
 * site: every step that changes a primary takes the site's row first and its domain rows after.
 */
final class PrimaryDomain
{
    /**
     * Hold the sites whose primary may change until the transaction ends, for a step the platform
     * takes itself. It waits for, and is waited for by, the steps a person takes (they lock the same
     * rows FOR UPDATE), while other writes that only refer to the site go on. Lowest id first, so
     * two steps over the same sites never wait for each other.
     *
     * @param  list<int>  $siteIds
     */
    public static function hold(array $siteIds): void
    {
        Site::query()->withTrashed()->whereIn('id', $siteIds)->orderBy('id')->lock('for no key update')->pluck('id');
    }

    public static function fallBackToSubdomain(int $siteId): void
    {
        $hasPrimary = Domain::query()->where('site_id', $siteId)->where('is_primary', true)->exists();

        if ($hasPrimary) {
            return;
        }

        $subdomain = Domain::query()
            ->where('site_id', $siteId)
            ->where('kind', 'subdomain')
            ->orderBy('id')
            ->first();

        if ($subdomain !== null) {
            $subdomain->forceFill(['is_primary' => true])->save();
        }
    }
}
