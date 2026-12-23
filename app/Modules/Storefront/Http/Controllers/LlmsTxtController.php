<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Http\Controllers;

use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Markdown\MarkdownWriter;
use App\Modules\Storefront\Markdown\PageDocument;
use App\Modules\Storefront\Markdown\PageFormat;
use App\Modules\Storefront\Support\SitemapRoutes;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteDirectory;
use App\Modules\Tenancy\Context\SiteIdentity;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Theming\SiteSeo;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /llms.txt (llmstxt.org): one language of the website in one short text for AI tools — its name and
 * description, how to read any page as Markdown, then its main pages, its categories, the newest posts
 * and products, and the sitemap. Lists only what a visitor can open (SitemapRoutes), each list bounded
 * and read in one query. The default language is unprefixed, every other public one has its own under
 * /{locale}, like every address of the website.
 *
 * A website hidden from search engines, or closed to AI tools, has none (SiteSeo::readableByAi).
 */
final readonly class LlmsTxtController
{
    /** Information pages listed, and categories. */
    private const int GROUP = 50;

    /** Newest posts listed, and products. */
    private const int NEWEST = 20;

    public function __construct(
        private SitemapRoutes $routes,
        private SiteSeo $seo,
        private SiteIdentity $identity,
        private SiteLocale $locales,
        private SiteDirectory $directory,
        private CurrentSite $current,
        private PathBuilder $paths,
    ) {}

    public function __invoke(Request $request, ?string $locale = null): Response
    {
        $default = $this->locales->default();
        if ($locale !== null) {
            $locale = strtolower($locale);
            if ($locale === $default) {
                // the default language has no prefix: one address per file
                return redirect()->to(PageFormat::INDEX_PATH, 301);
            }
            if (! $this->locales->isPublic($locale)) {
                // no language of the website: an ordinary address, a stored redirect or a 404
                return app(StorefrontController::class)($request);
            }
        }
        $locale ??= $default;
        abort_unless($this->seo->readableByAi(), 404);

        $brand = $this->identity->for($locale) ?? [];
        $name = MarkdownWriter::text(Cast::string($brand['name'] ?? null) ?: $this->directory->nameOfCurrent($this->current));
        $description = MarkdownWriter::text($this->seo->description(null, $locale) ?? Cast::string($brand['description'] ?? null));
        $base = $request->getSchemeAndHttpHost();

        $blocks = ['# '.($name !== '' ? $name : MarkdownWriter::text($request->getHost()))];
        if ($description !== '') {
            $blocks[] = '> '.MarkdownWriter::lineStart($description);
        }
        $blocks[] = self::say($locale, 'how', ['markdown' => '`?format='.PageFormat::MARKDOWN.'`', 'llms' => '`?format='.PageFormat::LLMS.'`']);

        foreach ([
            'pages' => $this->routes->pages($locale, self::GROUP),
            'categories' => $this->routes->categories($locale, self::GROUP),
            'posts' => $this->routes->newestPosts($locale, self::NEWEST),
            'products' => $this->routes->newestProducts($locale, self::NEWEST),
        ] as $group => $links) {
            if ($links !== []) {
                $blocks[] = '## '.self::say($locale, $group);
                $blocks[] = implode("\n", array_map(fn (array $link): string => '- ['.MarkdownWriter::text($link['title']).']('.$base.$this->paths->publicUrl($link['path'], $locale).')', $links));
            }
        }
        if ($this->seo->sitemapOn()) {
            $blocks[] = '## '.self::say($locale, 'sitemap');
            $blocks[] = '- [sitemap.xml]('.$base.'/sitemap.xml)';
        }

        return response(PageDocument::join($blocks), 200, [
            'Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff', 'Content-Language' => $locale,
        ]);
    }

    /** @param array<string, string> $with */
    private static function say(string $locale, string $key, array $with = []): string
    {
        return trans('storefront.markdown.'.$key, $with, $locale);
    }
}
