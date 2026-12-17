<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support;

/**
 * Whether the platform's Cloudflare Turnstile widget serves a host, so the bot check there is
 * Turnstile. Cloudflare's rule: a hostname listed on the widget covers itself and every subdomain
 * under it, and wildcards do not exist. Any other host (a customer's own domain, which points at
 * the platform without passing through our Cloudflare) gets no widget and no token is asked: the
 * widget would answer there with error 110200 and refuse every real visitor.
 *
 * The one place that decides it: the sign-in page and the storefront lead form, render and check
 * alike, ask only this class. The entries are read from config, never from a list kept by hand.
 */
final class TurnstileHosts
{
    public static function covers(string $host): bool
    {
        $host = self::normalize($host);
        if ($host === '') {
            return false;
        }

        foreach (self::bases() as $entry) {
            if ($host === $entry || str_ends_with($host, '.'.$entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The platform base domains (`tenancy.base_domains` and `tenancy.primary_base`), one entry each:
     * the hostnames listed on the widget, and the one list every other "is this the platform's own
     * zone" check reads (DomainName, the edge cache). Config only; customer domains are never added.
     *
     * @return list<string>
     */
    public static function bases(): array
    {
        $entries = [];
        foreach ([...Cast::strings(config('tenancy.base_domains')), Cast::string(config('tenancy.primary_base'))] as $raw) {
            $entry = self::normalize($raw);
            if ($entry !== '') {
                $entries[$entry] = true;
            }
        }

        return array_keys($entries);
    }

    /**
     * A host as the widget compares it: lower case, without a port or a trailing dot. An IP literal
     * or anything that is not a plain name gives '' (never covered).
     */
    private static function normalize(string $host): string
    {
        $host = strtolower(trim($host));
        if (preg_match('/^([^:\[\]]+)(?::\d*)?$/', $host, $m) !== 1) {
            return '';
        }

        return trim($m[1], '.');
    }
}
