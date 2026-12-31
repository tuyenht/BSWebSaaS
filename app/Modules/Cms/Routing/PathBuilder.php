<?php

namespace App\Modules\Cms\Routing;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Tenancy\Context\PermalinkConfig;
use App\Modules\Tenancy\Context\SiteLocale;
use Closure;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Composes an entry's canonical URL path (design.md §213: "path = danh mục + slug") from the
 * per-site permalink preset. A page is flat `/slug` by default (home slug → `/`); a post is flat
 * too, unless its section opts into a prefixing preset (category / category_path / base). The
 * section — and thus the preset — is derived from the post's primary category via SectionResolver.
 * Category prefixes are built from the per-locale taxonomy slug (NOT the ltree `path`, which is
 * structural/query-only) so localized URLs stay correct.
 *
 * This is the single forward-composer and the sole locale-prefix chokepoint; the storefront read
 * surfaces resolve inbound paths against the STORED routes RouteSync persists from here.
 */
final readonly class PathBuilder
{
    /** Conventional home slug → site root (matches ProvisionSite + seedHomepage). */
    public const string HOME_SLUG = 'home';

    /** The site search's results page (its own route, ahead of the storefront's content paths). */
    public const string SEARCH_PATH = '/tim-kiem';

    /** The suggestions under a search box while the visitor types (JSON, its own route). */
    public const string SUGGEST_PATH = self::SEARCH_PATH.'/goi-y';

    /**
     * The files of an official document: `/_file/{ulid of the file}{the document's own path}`, a route of its
     * own. No page, language or stored address can start with it: a slug never holds an underscore.
     */
    public const string FILE_PREFIX = '/_file';

    /** The segment every tag page sits under (forTag()). */
    public const string TAG_PREFIX = '/the';

    /**
     * The folders of the application's own files (public/). The web server tells browsers and the edge to
     * keep whatever answers 200 under /fonts/ and /build/assets/ for weeks (docker/caddy/Caddyfile), so no
     * page may stand in either folder.
     */
    public const array FILE_FOLDERS = ['/fonts', '/build'];

    /**
     * Unprefixed paths that belong to the platform: no content may take one (RouteSync). The tags'
     * segment is one: a category or page at `/the` would put its posts or sub-pages among the tags.
     */
    public const array RESERVED_PATHS = [self::SEARCH_PATH, self::SUGGEST_PATH, self::TAG_PREFIX, ...self::FILE_FOLDERS];

    public function __construct(
        private SiteLocale $siteLocale,
        private PermalinkConfig $permalinks,
        private SectionResolver $sections,
    ) {}

    /**
     * Overlay the locale prefix on an UNPREFIXED, site-relative path (design.md §10/ADR-11):
     * the single chokepoint for locale-prefixing. The site's CURRENT default locale (read
     * dynamically — no hardcoded 'vi') stays unprefixed; every other locale is prefixed
     * `/{locale}`, with the home path `/` becoming `/{locale}` (no trailing slash).
     */
    public function publicUrl(string $path, string $locale): string
    {
        if ($locale === $this->siteLocale->default()) {
            return $path;
        }

        $path = '/'.ltrim($path, '/');

        return $path === '/' ? '/'.$locale : '/'.$locale.$path;
    }

    /** Whether $path (unprefixed, as a route stores it) is the platform's, or lies in one of its file folders: content may not take it. */
    public static function isReserved(string $path): bool
    {
        $path = trim(strtolower($path), '/');

        return in_array('/'.$path, self::RESERVED_PATHS, true) || in_array('/'.explode('/', $path, 2)[0], self::FILE_FOLDERS, true);
    }

    /** The site search's results page in $locale (the default language unprefixed, the others under /{locale}). */
    public function searchUrl(string $locale): string
    {
        return $this->publicUrl(self::SEARCH_PATH, $locale);
    }

    /** The search suggestions' address in $locale, prefixed like searchUrl(). */
    public function suggestUrl(string $locale): string
    {
        return $this->publicUrl(self::SUGGEST_PATH, $locale);
    }

    /** The address on the website itself of the file $ulid of the document at $path (unprefixed) in $locale. */
    public function documentFileUrl(string $ulid, string $path, string $locale): string
    {
        return $this->publicUrl(self::FILE_PREFIX.'/'.$ulid.'/'.ltrim($path, '/'), $locale);
    }

    /**
     * What to eager-load on entries or products so composing many of their paths reads the primary
     * category (pivot position 0), its slugs and its ancestors' slugs without a query per item:
     * categoryPath() follows a loaded `parent` instead of querying it. Only the primary category is
     * loaded, so `taxonomies` holds nothing else afterwards.
     *
     * @return array<int|string, string|Closure(Relation<*, *, *>): void>
     */
    public static function primaryCategoryRelations(): array
    {
        $relations = [
            'taxonomies' => static function (Relation $query): void {
                if ($query instanceof BelongsToMany) {
                    $query->wherePivot('position', 0);
                }
            },
            'taxonomies.translations',
        ];

        $chain = 'taxonomies';
        for ($level = 2; $level <= TaxonomyRules::MAX_DEPTH; $level++) {
            $chain .= '.parent';
            $relations[] = $chain.'.translations';
        }

        return $relations;
    }

    public function forEntry(Entry $entry, string $locale, string $slug): string
    {
        $slug = trim($slug, '/');

        if ($entry->type === 'page') {
            return $this->pagePath($entry, $locale, $slug);
        }

        return $this->postPath($entry, $locale, $slug);
    }

    /**
     * A post's path per its section's permalink preset (default flat `/slug`):
     *   category      → /{primary-category}/slug
     *   category_path → /{ancestor}/…/{primary-category}/slug
     *   base          → /{configured-base}/slug
     * The section (hence the preset) is derived from the post's primary category; a post with no
     * resolvable section — or a preset whose prefix cannot be built — falls back to flat.
     */
    private function postPath(Entry $entry, string $locale, string $slug): string
    {
        $section = $this->sections->forEntry($entry);

        $pattern = $section !== null
            ? $this->permalinks->pattern($section['key'], $section['type'])
            : PermalinkConfig::DEFAULT_PATTERN;

        $prefix = match ($pattern) {
            'category' => $this->categoryPrefix($entry->primaryCategory(), $locale),
            'category_path' => $this->categoryPath($entry->primaryCategory(), $locale),
            'base' => $section !== null ? $this->basePrefix($section['key']) : '',
            default => '',
        };

        return $prefix.'/'.$slug;
    }

    /**
     * A product's path per the catalog's permalink preset (section key `products`): flat `/slug`
     * (default), `/{primary-category}/slug` (category), the full category chain (category_path), or a
     * fixed `/{base}/slug` (base). Composed from PRIMITIVES — the primary category (a Cms Taxonomy) +
     * slug — so Cms routing never depends on the Catalog Product model, keeping the module graph
     * acyclic. The caller (a Catalog service) passes the product's primary category and slug.
     */
    public function forProduct(?Taxonomy $primaryCategory, string $slug, string $locale): string
    {
        $slug = trim($slug, '/');
        $pattern = $this->permalinks->pattern('products', 'products');

        $prefix = match ($pattern) {
            'category' => $this->categoryPrefix($primaryCategory, $locale),
            'category_path' => $this->categoryPath($primaryCategory, $locale),
            'base' => $this->basePrefix('products'),
            default => '',
        };

        return $prefix.'/'.$slug;
    }

    /**
     * A page's path. Flat `/slug` (home → `/`) by default; the site's `pages` permalink preset
     * decides — `nested` prefixes the page with its parent page's path (`/dich-vu/thiet-ke-web`),
     * `base` prefixes a fixed segment (`/{base}/slug`). Under flat a `parent_id` is admin
     * tree-grouping only and never nests the URL. When nested, the chain is composed from ancestor
     * SLUGS — not the stored route — so it is correct no matter which ancestors are published yet,
     * and a visited-set guards against a parent cycle.
     *
     * @param  array<int, true>  $seen
     */
    private function pagePath(Entry $entry, string $locale, string $slug, array $seen = []): string
    {
        if ($slug === '' || $slug === self::HOME_SLUG) {
            return '/';
        }

        $pattern = $this->permalinks->pattern('pages', 'pages');

        if ($pattern === 'base') {
            return $this->basePrefix('pages').'/'.$slug;
        }

        // a page not saved yet has no id, and no page can have it as a parent
        if ($entry->exists) {
            $seen[$entry->id] = true;
        }

        $parent = $pattern === 'nested'
            && $entry->parent_id !== null
            && ! isset($seen[$entry->parent_id])
                ? $entry->parent
                : null;

        if ($parent instanceof Entry && $parent->type === 'page') {
            $translation = $parent->translationFor($locale);
            $parentSlug = $translation !== null ? trim((string) $translation->slug, '/') : '';
            $parentPath = $this->pagePath($parent, $locale, $parentSlug, $seen);

            return ($parentPath === '/' ? '' : $parentPath).'/'.$slug;
        }

        return '/'.$slug;
    }

    /**
     * A taxonomy's canonical path: flat `/slug` built from its localized slug (the
     * category-list page, e.g. `/tin-tuc`). Nested-category chains are a later step.
     */
    public function forTaxonomy(string $slug): string
    {
        return '/'.trim($slug, '/');
    }

    /**
     * A tag's page: `/the/slug`, under one fixed segment in every language (like SEARCH_PATH), so a
     * tag never takes a category's or a post's address and its slug is unique within the segment.
     */
    public function forTag(string $slug): string
    {
        return self::TAG_PREFIX.'/'.trim($slug, '/');
    }

    /** The `/primary-category` prefix (localized) for a routable's primary category, or '' when none. */
    private function categoryPrefix(?Taxonomy $primary, string $locale): string
    {
        if (! $primary instanceof Taxonomy) {
            return '';
        }

        $translation = $primary->translationFor($locale);

        return $translation !== null ? '/'.trim($translation->slug, '/') : '';
    }

    /**
     * The full ancestor chain of a routable's primary category as localized slugs (root first), e.g.
     * `/noi-that/van-phong`. Empty when there is no category. A visited-set guards a parent cycle.
     */
    private function categoryPath(?Taxonomy $primary, string $locale): string
    {
        $node = $primary;
        $segments = [];
        $seen = [];

        while ($node instanceof Taxonomy && ! isset($seen[$node->id])) {
            $seen[$node->id] = true;
            $translation = $node->translationFor($locale);

            if ($translation !== null) {
                $slug = trim((string) $translation->slug, '/');

                if ($slug !== '') {
                    array_unshift($segments, $slug);
                }
            }

            $node = match (true) {
                $node->parent_id === null => null,
                $node->relationLoaded('parent') => $node->parent,
                default => Taxonomy::query()->whereKey($node->parent_id)->first(),
            };
        }

        return $segments === [] ? '' : '/'.implode('/', $segments);
    }

    /** The `/base` prefix for the `base` preset, or '' when the section has no base configured. */
    private function basePrefix(string $section): string
    {
        $base = $this->permalinks->base($section);

        return $base !== null ? '/'.$base : '';
    }
}
