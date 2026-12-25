<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Http\Middleware;

use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\ResolvedHost;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Domains\DomainName;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A site's public pages live on ONE address, its primary domain (design.md §28). Reading them on
 * any other verified host of the site — the platform subdomain, the `www` twin — answers 301 to
 * the same path on the primary, so visitors and search engines see one website, and the canonical
 * link, sitemap and robots.txt (all built from the request's host) name the primary without
 * knowing about domains.
 *
 * The sitemap files and robots.txt stay readable on the site's other names, above all one it has moved
 * away from. They list that name's addresses, so a search engine comes back to each of them, meets the
 * 301 and moves the result to the new name; Google asks for the old list beside the new one when a site
 * moves. (robots.txt names that list unless the owner's own text names a sitemap itself.) The `www` twin
 * of the primary is a spelling, not another name: it redirects whole.
 *
 * Only the storefront's GET/HEAD routes carry this. The admin stays on the host the member signed
 * in on (cookies are per host), and a form post is never redirected.
 *
 * The redirect may be remembered for an hour, not forever: the primary can change.
 *
 * While the platform switch `tenancy.noindex_platform_subdomains` is on, a site still served on
 * its platform subdomain asks search engines not to index it. A customer's own domain never does.
 *
 * Runs before SetCurrentSite and hands it the resolved host, so the host is looked up once.
 */
final readonly class ServeOnPrimaryDomain
{
    /** The files a search engine reads to learn a host's addresses (the routes' own spellings). */
    private const string ADDRESS_LISTS = '~^(?:robots\.txt|sitemap(?:-[1-9][0-9]{0,5})?\.xml)$~D';

    /**
     * `private`: the redirect leaves through the session middleware, so it carries the visitor's
     * session and XSRF cookies — only that visitor's browser may store it, never a shared cache.
     */
    public const string REDIRECT_CACHE = 'private, max-age=3600';

    public function __construct(private SiteResolver $sites) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $host = SiteResolver::normalize($request->getHost());
        $resolved = $host === null ? null : $this->sites->resolve($host);

        if ($resolved === null) {
            return $next($request);   // SetCurrentSite answers 404
        }

        if ($resolved->primaryHost !== $host && $request->isMethodSafe() && ! self::listsOldAddresses($request, $host, $resolved)) {
            return new RedirectResponse(
                $request->getScheme().'://'.$resolved->primaryHost.$request->getRequestUri(),
                Response::HTTP_MOVED_PERMANENTLY,
                ['Cache-Control' => self::REDIRECT_CACHE],
            );
        }

        $request->attributes->set(ResolvedHost::class, $resolved);

        $response = $next($request);

        if ($resolved->isPlatformSubdomain && Cast::bool(config('tenancy.noindex_platform_subdomains'))) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }

    /** Whether this is the address list of another name of the site than its primary, `www` or not. */
    private static function listsOldAddresses(Request $request, string $host, ResolvedHost $resolved): bool
    {
        return preg_match(self::ADDRESS_LISTS, $request->path()) === 1
            && DomainName::pairKey($host) !== DomainName::pairKey($resolved->primaryHost);
    }
}
