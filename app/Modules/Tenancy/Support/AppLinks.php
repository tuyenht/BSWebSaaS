<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Shared\Support\SafeLink;

/**
 * The links to the business's own app, one for each store. A page prints them under the store's own name and
 * mark, so a link is kept and shown only when it opens that store: the exact host, never one that looks like it.
 */
final class AppLinks
{
    /** @var array<string, list<string>> */
    private const array HOSTS = [
        'app_store' => ['apps.apple.com', 'itunes.apple.com'],
        'google_play' => ['play.google.com'],
    ];

    /** The link as it is stored and printed, null when it is not a link into $store. */
    public static function link(mixed $url, string $store): ?string
    {
        $link = SafeLink::externalHttps($url);

        return $link !== null && in_array(parse_url($link, PHP_URL_HOST), self::HOSTS[$store] ?? [], true) ? $link : null;
    }
}
