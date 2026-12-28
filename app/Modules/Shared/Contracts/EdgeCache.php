<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Support\EdgePurgeAnswer;

/**
 * The shared cache in front of the public pages (a CDN edge). Pages leave the origin marked
 * `public, s-maxage=…`; after a change to what a site shows, its copies are dropped through this.
 * Lives in Shared\Contracts so the drivers can be swapped (Cloudflare, none) without the callers
 * knowing which one runs.
 */
interface EdgeCache
{
    /**
     * Drop every cached page of these host names. The answer tells a call the edge could not take
     * now (try the same one later) from one it refused (send its names apart).
     *
     * @param  list<string>  $hosts
     */
    public function purgeHosts(array $hosts): EdgePurgeAnswer;

    /**
     * Drop the cached copies of these absolute URLs only. False when they were not all purged.
     *
     * @param  list<string>  $urls
     */
    public function purgeUrls(array $urls): bool;
}
