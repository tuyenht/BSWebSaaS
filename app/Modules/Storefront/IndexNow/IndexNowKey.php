<?php

declare(strict_types=1);

namespace App\Modules\Storefront\IndexNow;

use App\Modules\Shared\Support\Cast;

/**
 * A website's IndexNow key: what proves to the search engines that an announcement comes from the
 * website itself, because the website serves it at /{key}.txt. Public by design, so it is derived
 * (from the app key and the website's id) rather than stored; a new app key gives every website a
 * new key, served and sent from the same moment.
 */
final class IndexNowKey
{
    /** The shape of every key, for the route that serves it. */
    public const string PATTERN = '[0-9a-f]{32}';

    public static function of(int $siteId): string
    {
        return substr(hash_hmac('sha256', 'indexnow-key|'.$siteId, Cast::string(config('app.key'))), 0, 32);
    }
}
