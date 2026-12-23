<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Markdown;

use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Theme\Theming\SiteSeo;

/**
 * The two addresses a page's head names for AI tools: its own Markdown reading and the llms.txt of its
 * language. Given only where those addresses answer (the conditions of ServePageFormat), from what the page has
 * already read: no query of its own.
 */
final class PageReadings
{
    /** @return array{markdown: string, index: string}|null */
    public static function of(mixed $canonical, mixed $robots, mixed $language, bool $unlisted): ?array
    {
        if ($unlisted || ! is_string($canonical) || PageFormat::origin($canonical) === '') {
            return null;
        }
        if ((is_string($robots) && preg_match('/\b(?:noindex|none)\b/i', $robots) === 1) || ! app(SiteSeo::class)->readableByAi()) {
            return null;
        }

        return ['markdown' => PageFormat::url($canonical, PageFormat::MARKDOWN), 'index' => self::index($canonical, is_string($language) ? $language : '')];
    }

    /** The llms.txt that covers a page: its language's when visitors may open that language, else the default one. */
    public static function index(string $canonical, string $language): string
    {
        $locales = app(SiteLocale::class);

        return PageFormat::origin($canonical).app(PathBuilder::class)->publicUrl(PageFormat::INDEX_PATH, $locales->isPublic($language) ? $language : $locales->default());
    }
}
