<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

/**
 * The parameters of an OAuth request read from its raw text (a query string or a form body): each name at
 * most once (RFC 6749 §3.1) and each value exactly as sent. Laravel's own input keeps the last of a repeated
 * name and trims values, `state` among them.
 */
final class OAuthParameters
{
    /** @return array<string, string>|null null when a name comes twice */
    public static function parse(string $raw): ?array
    {
        $given = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_map(urldecode(...), [...explode('=', $pair, 2), '']);
            if (array_key_exists($name, $given)) {
                return null;
            }
            $given[$name] = $value;
        }

        return $given;
    }
}
