<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Markdown;

use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * The two addresses a page's head names for AI tools: its own Markdown reading and the llms.txt of its
 * language. Given only where those addresses answer (the conditions of ServePageFormat), from what the page has
 * already read: no query of its own.
 */
final class PageReadings
{
    /**
     * @param  mixed  $index  the path of the llms.txt in the page's language
     * @param  bool  $readable  the website lets AI tools read it (SiteSeo::readableByAi) and the page is a visitor's, no preview or error
     * @return array{markdown: string, index: string}|null
     */
    public static function of(mixed $canonical, mixed $robots, mixed $index, bool $readable): ?array
    {
        if (! $readable || ! is_string($index) || ! is_string($canonical) || PageFormat::origin($canonical) === '') {
            return null;
        }
        if (is_string($robots) && preg_match('/\b(?:noindex|none)\b/i', $robots) === 1) {
            return null;
        }

        return ['markdown' => PageFormat::url($canonical, PageFormat::MARKDOWN), 'index' => PageFormat::origin($canonical).$index];
    }

    /** The llms.txt that covers a page: its language's when visitors may open that language, else the default one. */
    public static function index(string $canonical, string $language): string
    {
        $locales = app(SiteLocale::class);

        return PageFormat::origin($canonical).app(PathBuilder::class)->publicUrl(PageFormat::INDEX_PATH, $locales->isPublic($language) ? $language : $locales->default());
    }
}
