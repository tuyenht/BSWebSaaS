<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Routing\PathBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The public address of a page the website's own words point at (its privacy page, its terms), in the
 * first of some languages it is published in. It goes through PathBuilder (the stored route when there
 * is one, the composed path otherwise), so the language prefix is always right. One query, and two more
 * (translations, routes) only when a page is found.
 */
final readonly class PublishedPageUrl
{
    public function __construct(private PathBuilder $paths) {}

    /**
     * The first page of $pages, by its own order and then its id; null when there is none, or when it
     * has published words in none of $locales.
     *
     * @param  Builder<Entry>  $pages
     * @param  list<string>  $locales  the visitor's language first
     */
    public function first(Builder $pages, array $locales): ?string
    {
        $page = $pages
            ->select(['id', 'type', 'parent_id'])
            ->with([
                'translations' => fn (Relation $query) => $query
                    ->select(['id', 'entry_id', 'locale', 'slug'])
                    ->whereIn('locale', $locales)
                    ->where('status', 'published'),
                'routes' => fn (Relation $query) => $query
                    ->select(['id', 'entry_id', 'locale', 'path'])
                    ->whereIn('locale', $locales),
            ])
            ->orderBy('id')
            ->first();

        if (! $page instanceof Entry) {
            return null;
        }

        foreach ($locales as $candidate) {
            $translation = $page->translations->firstWhere('locale', $candidate);
            if (! $translation instanceof EntryTranslation) {
                continue;
            }
            $route = $page->routes->firstWhere('locale', $candidate);
            $path = $route instanceof SiteRoute
                ? $route->path
                : $this->paths->forEntry($page, $candidate, trim($translation->slug, '/'));

            return $this->paths->publicUrl($path, $candidate);
        }

        return null;
    }
}
