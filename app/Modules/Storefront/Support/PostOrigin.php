<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Tenancy\Context\SiteResolver;
use Illuminate\Http\Request;

/**
 * Whether a post to one of a website's public endpoints came from the website's own pages, for the
 * endpoints with no CSRF token (their pages are cached at the edge): the lead forms and the page-view
 * beacons. Read from what the browser says of the post, never from its body.
 */
final readonly class PostOrigin
{
    public function __construct(private SiteResolver $sites) {}

    /**
     * A post another website than $siteId sent: the browser says so (`Sec-Fetch-Site: cross-site`), or
     * names an origin whose host is not this one. A missing header or `Origin: null` names no website: not
     * another one, except after `Sec-Fetch-Site: same-site`, which must name one of this website's own hosts.
     */
    public function isAnotherWebsite(Request $request, int $siteId): bool
    {
        $fetchSite = strtolower((string) $request->headers->get('Sec-Fetch-Site'));
        if ($fetchSite === 'cross-site') {
            return true;
        }
        $origin = trim((string) $request->headers->get('Origin'));
        $opaque = $origin === '' || strtolower($origin) === 'null';
        $host = $opaque ? null : parse_url($origin, PHP_URL_HOST);

        if ($fetchSite === 'same-site') {
            // A sibling page (another website under the same base, which may hide itself behind
            // `Origin: null`): only one of this website's own hosts is let through.
            return ! is_string($host) || ! (self::isThisHost($host, $request) || $this->sites->resolve($host)?->siteId === $siteId);
        }
        if ($opaque) {
            return false;
        }

        return ! is_string($host) || ! self::isThisHost($host, $request);
    }

    private static function isThisHost(string $host, Request $request): bool
    {
        return strcasecmp(rtrim($host, '.'), rtrim($request->getHost(), '.')) === 0;
    }
}
