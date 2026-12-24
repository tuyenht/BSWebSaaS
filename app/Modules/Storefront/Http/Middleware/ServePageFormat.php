<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Middleware;

use App\Modules\Shared\Support\PreviewMode;
use App\Modules\Storefront\Markdown\PageDocument;
use App\Modules\Storefront\Markdown\PageFormat;
use App\Modules\Storefront\Markdown\PageReadings;
use App\Modules\Theme\Theming\SiteSeo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * A public page as Markdown for AI tools: `?format=markdown` (its content) and `?format=llms` (its title,
 * summary and links), made from the finished HTML of the very same address, so it can never show what a
 * visitor could not open.
 *
 * Only a finished page with a canonical address and no noindex is turned, and only while the website lets
 * search engines and AI tools read it (SiteSeo::readableByAi). Every other HTML page answers these two values with a
 * plain 404 no cache keeps; a redirect, an error and a file that is no page (robots.txt, the sitemap) pass
 * unchanged, and so does every request that names no format or another one.
 *
 * Sits outside EdgeCacheHeaders (the caching rules are the page's own) and inside ConditionalGet, so the
 * tag is a hash of the Markdown. `?format=md` is the short spelling: a 301 to `?format=markdown`.
 */
final readonly class ServePageFormat
{
    /**
     * @param  Closure(Request): SymfonyResponse  $next
     */
    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        if (! $request->isMethodCacheable()) {
            return $next($request);
        }
        if (($request->query->all()[PageFormat::KEY] ?? null) === PageFormat::SHORT) {
            return $this->toFullSpelling($request);
        }
        $format = PageFormat::of($request);
        if ($format === null) {
            return $next($request);
        }

        // the router empties the answer to a HEAD before it gets here: the page is asked for as a GET, so
        // a HEAD tells exactly what the GET would
        $head = $request->isMethod('HEAD');
        if ($head) {
            $request->setMethod('GET');
        }
        try {
            $response = $next($request);
        } finally {
            if ($head) {
                $request->setMethod('HEAD');
            }
        }

        $response = $this->turn($request, $response, $format);
        if ($head) {
            $response->setContent('');
        }

        return $response;
    }

    private function turn(Request $request, SymfonyResponse $response, string $format): SymfonyResponse
    {
        $type = (string) $response->headers->get('Content-Type');
        if (! $response instanceof Response || $response->getStatusCode() !== 200 || ($type !== '' && ! str_starts_with($type, 'text/html'))) {
            return $response;
        }

        $page = $this->personal($request) || ! app(SiteSeo::class)->readableByAi() ? null : PageDocument::read((string) $response->getContent());
        if ($page === null) {
            return response('Not Found', 404, [
                'Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => StorefrontSession::PRIVATE,
            ]);
        }

        $response->setContent($format === PageFormat::LLMS ? $page->links() : $page->markdown());
        $index = PageReadings::index($page->canonical, $page->language);
        $response->headers->add([
            'Content-Type' => 'text/markdown; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Link' => '<'.self::inHeader($page->canonical).'>; rel="canonical", <'.self::inHeader($index).'>; rel="describedby"',
        ]);
        if ($page->language !== '') {
            $response->headers->set('Content-Language', $page->language);
        }

        return $response;
    }

    /**
     * Whether the page in hand was made for one visitor: a preview, or a page that shows what this
     * visitor just did (the outcome of a sent form travels in the session's flash data).
     */
    private function personal(Request $request): bool
    {
        return PreviewMode::on() || ($request->hasSession() && $request->session()->get('_flash.old', []) !== []);
    }

    /** The same address on this same host with the full spelling, its other query keys kept. */
    private function toFullSpelling(Request $request): SymfonyResponse
    {
        $query = [...$request->query->all(), PageFormat::KEY => PageFormat::MARKDOWN];
        $address = $request->getSchemeAndHttpHost().'/'.ltrim($request->getPathInfo(), '/').'?'.http_build_query($query, encoding_type: PHP_QUERY_RFC3986);

        return redirect()->away($address, 301, ['Cache-Control' => StorefrontSession::PRIVATE]);
    }

    /** An address as it may stand between a header's angle brackets. */
    private static function inHeader(string $address): string
    {
        return (string) preg_replace_callback('/[^\x21-\x7E]|[<>"\\\\]/', static fn (array $match): string => rawurlencode($match[0]), $address);
    }
}
