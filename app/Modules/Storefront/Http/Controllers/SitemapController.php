<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Http\Middleware\StorefrontSession;
use App\Modules\Storefront\Support\RawQuery;
use App\Modules\Storefront\Support\SitemapRoutes;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Theming\SiteSeo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tenant-scoped sitemap.xml: lists every route on this site a visitor can actually open (the
 * filter lives in SitemapRoutes). Runs inside the tenant context (SetCurrentSite + RLS) so
 * BelongsToSite global scopes ensure no cross-tenant leakage. Locale-prefixed absolute URLs are
 * built by the shared PathBuilder (the same chokepoint used by the storefront controller).
 *
 * sitemaps.org caps one file at `cms.sitemap.max_urls` (50,000) URLs:
 *  - at or under it, /sitemap.xml is a single <urlset> — read with LIMIT max + 1, so a small
 *    site needs no count, no cache and no second query;
 *  - over it, /sitemap.xml is a <sitemapindex> of /sitemap-{n}.xml, each a keyset slice of at
 *    most max URLs. n is the page position, never a route id; out of range → 404.
 *
 * This request is its own hot path — queries here are not subject to the per-page hot-path
 * Query Budget, but N+1 is still avoided: one query per file, the checks being correlated
 * subqueries rather than id lists loaded into PHP.
 *
 * A long file (`cms.sitemap.keep_from`) is kept a few minutes, so a client asking again and again reads the
 * kept copy; an address with a query string is sent to the plain one, which the edge can keep.
 *
 * A site whose search settings hide it from Google, or turn the sitemap off, has none: every
 * sitemap address answers 404 (SiteSeo, read without a new query).
 */
final readonly class SitemapController
{
    private const string XMLNS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private const string XMLNS_IMAGE = 'http://www.google.com/schemas/sitemap-image/1.1';

    /** The width a page's main picture is listed at (a whitelisted width, like the og:image). */
    private const int IMAGE_WIDTH = 1280;

    public function __construct(
        private PathBuilder $paths,
        private SitemapRoutes $routes,
        private SiteSeo $seo,
        private MediaUrlResolver $media,
        private CurrentSite $site,
    ) {}

    public function __invoke(Request $request): Response
    {
        abort_unless($this->seo->sitemapOn(), 404);
        if (($whole = $this->plainAddress($request) ?? $this->kept($request, 0)) !== null) {
            return $whole;
        }
        $max = $this->routes->maxUrls();
        $plan = $this->routes->cachedPlan();

        if ($plan === null || count($plan) <= 1) {
            $routes = $this->routes->slice(null, $max + 1);
            if (count($routes) <= $max) {
                return $this->urlset($request, $routes, 0);
            }

            // The probe proved more than one file; a one-page plan still cached from when the
            // site was small is stale, so rebuild it rather than truncate the sitemap.
            $plan = $this->routes->plan();
            if (count($plan) <= 1) {
                $plan = $this->routes->freshPlan();
            }
            if (count($plan) <= 1) {
                // The site shrank between the two reads: still one file.
                return $this->urlset($request, array_slice($routes, 0, $max), 0);
            }
        }

        $base = $this->base($request);
        $xml = '<?xml version="1.0" encoding="UTF-8"?><sitemapindex xmlns="'.self::XMLNS.'">';
        foreach (array_keys($plan) as $i) {
            $xml .= '<sitemap><loc>'.$this->escape($base.'/sitemap-'.($i + 1).'.xml').'</loc></sitemap>';
        }

        return $this->xml($xml.'</sitemapindex>');
    }

    public function page(Request $request, string $page): Response
    {
        abort_unless($this->seo->sitemapOn(), 404);
        $n = (int) $page;
        if (($whole = $this->plainAddress($request) ?? $this->kept($request, $n)) !== null) {
            return $whole;
        }
        $plan = $this->routes->plan();

        // A site that fits in one file has no numbered pages: /sitemap.xml is all of it.
        abort_if(count($plan) <= 1 || $n < 1 || $n > count($plan), 404);

        // A page the cached plan still lists but the site no longer fills (it shrank): a urlset
        // must hold at least one <url>, so it is gone rather than empty.
        $routes = $this->routes->slice($plan[$n - 1], $this->routes->maxUrls(), $plan[$n] ?? null);
        abort_if($routes === [], 404);

        return $this->urlset($request, $routes, $n);
    }

    /**
     * @param  list<array{path: string, locale: string, lastmod: string|null, image: string|null}>  $routes
     * @param  int  $file  the n of /sitemap-{n}.xml, 0 for /sitemap.xml
     */
    private function urlset(Request $request, array $routes, int $file): Response
    {
        $base = $this->base($request);
        $xml = '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="'.self::XMLNS.'" xmlns:image="'.self::XMLNS_IMAGE.'">';

        foreach ($routes as $route) {
            $xml .= '<url><loc>'.$this->escape($base.$this->paths->publicUrl($route['path'], $route['locale'])).'</loc>';
            if ($route['lastmod'] !== null) {
                $xml .= '<lastmod>'.$this->escape($route['lastmod']).'</lastmod>';
            }
            if ($route['image'] !== null) {
                $image = str_contains($route['image'], '://') ? $route['image'] : $this->media->url($route['image'], self::IMAGE_WIDTH);
                $xml .= '<image:image><image:loc>'.$this->escape($image).'</image:loc></image:image>';
            }
            $xml .= '</url>';
        }

        $xml .= '</urlset>';
        if (count($routes) >= Cast::int(config('cms.sitemap.keep_from'), 1000)) {
            Cache::put($this->keepKey($request, $file), gzencode($xml, 6), Cast::int(config('cms.sitemap.keep_seconds'), 300));
        }

        return $this->xml($xml);
    }

    /** A sitemap has one address: with a query string, which no edge keeps, it answers with that address. */
    private function plainAddress(Request $request): ?Response
    {
        return RawQuery::of($request) === '' ? null : redirect()->to($request->url(), 301);
    }

    /**
     * The file as it was built within `cms.sitemap.keep_seconds`, when it was long enough to keep. The edge may
     * not share it: a publish empties the edge, which then takes a freshly built file only.
     */
    private function kept(Request $request, int $file): ?Response
    {
        $kept = Cache::get($this->keepKey($request, $file));
        $xml = is_string($kept) ? @gzdecode($kept) : false;

        return is_string($xml) ? $this->xml($xml, ['Cache-Control' => StorefrontSession::PRIVATE]) : null;
    }

    /** One key a file, however its address was written: the website, the address its links start with, the file's number, what its plan hides. */
    private function keepKey(Request $request, int $file): string
    {
        return 'sitemap-file:'.$this->site->id().':'.$file.':'.sha1($this->base($request)).app(HiddenSections::class)->cacheKey();
    }

    private function base(Request $request): string
    {
        return $request->getScheme().'://'.$request->getHost();
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** @param  array<string, string>  $headers */
    private function xml(string $xml, array $headers = []): Response
    {
        return response($xml, 200, ['Content-Type' => 'application/xml', ...$headers]);
    }
}
