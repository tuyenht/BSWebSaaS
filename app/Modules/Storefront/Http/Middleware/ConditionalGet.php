<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Middleware;

use App\Modules\Storefront\Support\PageCsp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Conditional GET for the public pages, sitemaps and robots.txt: a weak ETag (a hash of the
 * final body) and, when the visitor or crawler sends the same tag back in If-None-Match, a 304
 * with no body. A crawler that gets 304 skips the download and the parse, which is what lets it
 * visit more of the site per day.
 *
 * Only a finished 200 answer to GET gets a tag (the router has already emptied a HEAD answer, so
 * there is no body to hash and HEAD is left as it is): redirects, errors and anything marked
 * no-store (previews) are left alone. Nothing is kept between requests; the tag is computed from
 * the response in hand, so it is safe under Octane. Cache-Control and every other header
 * (the edge-cache header EdgeCacheHeaders sets inside this) stay as they were: a 304 keeps
 * them, only the body and the content headers go.
 *
 * Runs inside the route, after the page is rendered, so the hash covers the body the visitor gets,
 * plus the Link header (Early Hints) and the Content-Security-Policy headers the page will be sent
 * with (PageCsp; the security headers middleware sets them later, outside the route): the edge
 * revalidates its copy with this tag and, on a 304, keeps the headers it stored, so a change to the
 * hints or the policy alone must change the tag too.
 */
final class ConditionalGet
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET')) {
            return $response;
        }
        if ($response->getStatusCode() !== 200 || $response->headers->has('ETag') || $response->isRedirection()) {
            return $response;
        }
        if (str_contains((string) $response->headers->get('Cache-Control'), 'no-store')) {
            return $response;
        }

        $content = $response->getContent();
        if ($content === false || $content === '') {
            return $response; // streamed or file responses have no body in hand
        }

        $response->setEtag(hash('xxh128', $content."\0".$response->headers->get('Link', '')."\0".app(PageCsp::class)->fingerprint(200)), true);
        $response->isNotModified($request);

        return $response;
    }
}
