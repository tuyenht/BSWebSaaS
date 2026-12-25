<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Support;

use App\Modules\Shared\Support\Cast;

/**
 * The address an application connects to, one per website: https://{platform host}/mcp/sites/{ulid}. It is
 * also the `resource` (RFC 8707) every request of the sign-in has to name, exactly as written here.
 */
final class ResourceAddress
{
    /** What a website's ulid looks like, as a route pattern too. */
    public const string ULID = '[0-7][0-9A-HJKMNP-TV-Z]{25}';

    /** The authorization server's own name (issuer) and the start of every address of the module. */
    public static function server(): string
    {
        return 'https://'.Cast::string(config('tenancy.platform_host'));
    }

    public static function of(string $ulid): string
    {
        return self::server().'/mcp/sites/'.$ulid;
    }

    /** Where an application reads which server signs people in for that website (RFC 9728). */
    public static function metadataOf(string $ulid): string
    {
        return self::server().'/.well-known/oauth-protected-resource/mcp/sites/'.$ulid;
    }

    public static function isUlid(string $value): bool
    {
        return preg_match('/\A'.self::ULID.'\z/', $value) === 1;
    }

    /** The website's ulid in a `resource`, or null when it is not one of these addresses to the letter. */
    public static function ulidIn(mixed $resource): ?string
    {
        if (! is_string($resource)) {
            return null;
        }
        $ulid = substr($resource, -26);

        return self::isUlid($ulid) && $resource === self::of($ulid) ? $ulid : null;
    }
}
