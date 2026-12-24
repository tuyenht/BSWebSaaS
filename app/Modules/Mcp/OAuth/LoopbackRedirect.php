<?php

declare(strict_types=1);

namespace App\Modules\Mcp\OAuth;

/**
 * The only address a sign-in may send a code to: the application itself, listening on the person's own
 * computer (RFC 8252 §7.3), http://127.0.0.1, http://[::1] or http://localhost. It takes a free port each
 * time, so the port is the one part that may differ from what it registered.
 */
final class LoopbackRedirect
{
    public const int MAX_LENGTH = 255;

    /** Printable ASCII only; no user name, no fragment, no backslash. 1 = host, 2 = port, 3 = path and query. */
    private const string PATTERN = '~\Ahttp://(127\.0\.0\.1|\[::1\]|localhost)(?::([1-9][0-9]{0,4}))?((?:[/?][\x21\x24-\x3B\x3D\x3F-\x5B\x5D-\x7E]*)?)\z~';

    public static function accepts(string $address): bool
    {
        return self::parts($address) !== null;
    }

    /**
     * Whether $address is one of the registered ones, the port aside.
     *
     * @param  array<array-key, string>  $registered
     */
    public static function isOneOf(string $address, array $registered): bool
    {
        $asked = self::parts($address);
        if ($asked === null) {
            return false;
        }

        foreach ($registered as $one) {
            if (self::parts($one) === $asked) {
                return true;
            }
        }

        return false;
    }

    /** @return array{host: string, rest: string}|null the address without its port; null when it is not accepted */
    private static function parts(string $address): ?array
    {
        if (strlen($address) > self::MAX_LENGTH || preg_match(self::PATTERN, $address, $match) !== 1) {
            return null;
        }

        return (int) $match[2] > 65535 ? null : ['host' => $match[1], 'rest' => $match[3]];
    }
}
