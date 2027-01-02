<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Search\ProductGroup;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Query\JoinClause;

/**
 * The "Sản phẩm" tab of the phone menu: the product category tree under the products section,
 * three levels of categories (a top row, its children and theirs), shaped like menu nodes so the drawer draws it with the same rows as the menu.
 *
 * Two reads for the whole tree (the categories below the products section, then their names and
 * addresses in the page's language and the site's default, from the routes), none at all unless the site has a product
 * list and a category under it. Names fall back to the site's default language per category, with
 * that language's address. A category with no route or no name in either language is left out together with its subtree.
 * The category column beside the home slider (SliderSideLists) draws the same tree: branch() is worked out once per
 * site and language for a request or job. A SCOPED binding like ProductIndexLink: flushed with the request (Octane).
 */
final class DrawerProducts
{
    /** Most categories read for the tree, the top level first. */
    public const int MAX_CATEGORIES = 200;

    /** Levels of categories shown under the products section. */
    private const int DEPTH = 3;

    /** @var array<string, array{url: string, items: list<array{label: string, url: string, value: string|null, cover: int|null, children: list<array<string, mixed>>}>}|null> per "site id|language|default language" */
    private array $branches = [];

    public function __construct(
        private readonly ProductIndexLink $products,
        private readonly PathBuilder $paths,
        private readonly CurrentSite $site,
    ) {}

    /**
     * @param  string  $requestPath  the page's prefixed path: the category it is on is marked
     * @return array{url: string, items: list<array<string, mixed>>}|null null when there is no product list or no category under it
     */
    public function tree(string $locale, string $default, string $requestPath): ?array
    {
        $branch = $this->branch($locale, $default);

        return $branch === null ? null : ['url' => $branch['url'], 'items' => $this->rows($branch['items'], 1, $requestPath)];
    }

    /**
     * The categories for the rows of a header: those right under the products section, and the ones further
     * down apart (`below`), each with the address of its own page whether or not it has others under it.
     *
     * @return array{url: string, items: list<array{label: string, url: string, active: bool, value: string|null}>, below: list<array{label: string, url: string, active: bool, value: string|null}>}|null null as in tree()
     */
    public function groups(string $locale, string $default, string $requestPath): ?array
    {
        $branch = $this->branch($locale, $default);
        if ($branch === null) {
            return null;
        }
        $row = static fn (array $group): array => [
            'label' => Cast::string($group['label'] ?? null), 'url' => Cast::string($group['url'] ?? null),
            'active' => ($group['url'] ?? null) === $requestPath, 'value' => is_string($group['value'] ?? null) ? $group['value'] : null,
        ];
        $below = [];
        $next = array_merge(...array_column($branch['items'], 'children'));
        while (($group = array_shift($next)) !== null) {
            $group = Cast::arr($group);
            $below[] = $row($group);
            array_push($next, ...array_values(Cast::arr($group['children'] ?? null)));
        }

        return ['url' => $branch['url'], 'items' => array_map($row, $branch['items']), 'below' => $below];
    }

    /**
     * The categories under the products section as plain data: each its name, its address, its picture's media id
     * and the categories below it, and the product list's own address. `value` names it in a search kept to one
     * group (ProductGroup); null when it has no page in the page's language.
     *
     * @return array{url: string, items: list<array{label: string, url: string, value: string|null, cover: int|null, children: list<array<string, mixed>>}>}|null null when there is no product list or no category under it
     */
    public function branch(string $locale, string $default): ?array
    {
        $key = ($this->site->hasId() ? $this->site->id() : 0).'|'.$locale.'|'.$default;
        if (! array_key_exists($key, $this->branches)) {
            $this->branches[$key] = $this->read($locale, $default);
        }

        return $this->branches[$key];
    }

    /**
     * @return array{url: string, items: list<array{label: string, url: string, value: string|null, cover: int|null, children: list<array<string, mixed>>}>}|null
     */
    private function read(string $locale, string $default): ?array
    {
        // The cheapest question first: a site with no products section stops after one read.
        $root = $this->products->catalogRoot();
        $url = $root === null ? null : $this->products->for($locale);
        if ($root === null || $url === null) {
            return null;
        }

        // The root's path is joined in (with its site) instead of read apart or inlined in the filters.
        $rows = Taxonomy::query()
            ->join('taxonomies as root', function (JoinClause $join) use ($root): void {
                $join->on('root.site_id', '=', 'taxonomies.site_id')->where('root.id', '=', $root);
            })
            ->whereRaw('taxonomies.path <@ root.path')
            ->whereRaw('nlevel(taxonomies.path) between nlevel(root.path) + 1 and nlevel(root.path) + ?', [self::DEPTH])
            ->orderByRaw('nlevel(taxonomies.path)')
            ->orderBy('taxonomies.position')
            ->orderBy('taxonomies.id')
            ->limit(self::MAX_CATEGORIES)
            ->get(['taxonomies.id', 'taxonomies.parent_id', 'taxonomies.cover_media_id']);
        if ($rows->isEmpty()) {
            return null;
        }

        // One entry per category: its name and address in the page's language, else the default's. Only a
        // language that has both a non-empty name and a route counts, like a menu link to a category.
        /** @var array<int, array{locale: string, name: string, path: string}> $names */
        $names = [];
        $found = SiteRoute::query()
            ->join('taxonomy_translations as tt', function (JoinClause $join): void {
                $join->on('tt.taxonomy_id', '=', 'routes.taxonomy_id')
                    ->on('tt.locale', '=', 'routes.locale')
                    ->on('tt.site_id', '=', 'routes.site_id');
            })
            ->whereIn('routes.taxonomy_id', $rows->pluck('id')->all())
            ->whereIn('routes.locale', array_values(array_unique([$locale, $default])))
            ->where('tt.name', '<>', '')
            ->get(['routes.taxonomy_id', 'routes.locale', 'routes.path', 'tt.name']);
        foreach ($found as $route) {
            $id = (int) $route->taxonomy_id;
            $name = $route->getAttribute('name');   // from the joined translation
            if (is_string($name) && (! isset($names[$id]) || $route->locale === $locale)) {
                $names[$id] = ['locale' => $route->locale, 'name' => $name, 'path' => $route->path];
            }
        }

        $children = [];
        $covers = [];
        foreach ($rows as $row) {
            $children[(int) $row->parent_id][] = (int) $row->id;
            $covers[(int) $row->id] = $row->cover_media_id;
        }

        $items = $this->level($children[$root] ?? [], 1, $children, $names, $covers, $locale);

        return $items === [] ? null : ['url' => $url, 'items' => $items];
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, list<int>>  $children
     * @param  array<int, array{locale: string, name: string, path: string}>  $names
     * @param  array<int, int|null>  $covers
     * @return list<array{label: string, url: string, value: string|null, cover: int|null, children: list<array<string, mixed>>}>
     */
    private function level(array $ids, int $depth, array $children, array $names, array $covers, string $locale): array
    {
        $items = [];
        foreach ($ids as $id) {
            $translation = $names[$id] ?? null;
            if ($translation === null) {
                continue;   // no name or no route in either language: the row is left out, with what is under it
            }
            $items[] = [
                'label' => $translation['name'],
                'url' => $this->paths->publicUrl($translation['path'], $translation['locale']),
                'value' => $translation['locale'] === $locale ? ProductGroup::named($translation['path']) : null,
                'cover' => $covers[$id] ?? null,
                'children' => $depth < self::DEPTH ? $this->level($children[$id] ?? [], $depth + 1, $children, $names, $covers, $locale) : [],
            ];
        }

        return $items;
    }

    /**
     * The categories as rows of the phone menu.
     *
     * @param  array<mixed>  $categories
     * @return list<array<string, mixed>>
     */
    private function rows(array $categories, int $depth, string $requestPath): array
    {
        $items = [];
        foreach ($categories as $category) {
            if (! is_array($category)) {
                continue;
            }
            $url = $category['url'] ?? '';
            $sub = $this->rows(is_array($category['children'] ?? null) ? $category['children'] : [], $depth + 1, $requestPath);
            $item = ['label' => $category['label'] ?? '', 'url' => $url, 'active' => $url === $requestPath, 'children' => $sub];
            if ($depth <= 2 && $sub !== []) {
                // A row with children opens its sub-list (a button); its own page is the first row inside.
                $item['url'] = '#';
                $item['active'] = false;
                array_unshift($item['children'], [
                    'label' => __('storefront.category_all', ['name' => Cast::string($item['label'])]),
                    'url' => $url, 'active' => $url === $requestPath, 'children' => [],
                ]);
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * The phone menu's own tab without the product groups the "Sản phẩm" tab already lists: a top-level
     * item loses the children the tree lists when its page is the product list (any other child stays), and
     * all of them when every child is a page of the product tree. With none left it is a plain link (a "#"
     * item links to the product list instead, so it is never dropped). The desktop menu is not passed
     * through here.
     *
     * @param  list<array<string, mixed>>  $menu
     * @param  array{url: string, items: list<array<string, mixed>>}  $tree
     * @return list<array<string, mixed>>
     */
    public static function withoutProductGroups(array $menu, array $tree): array
    {
        $listPath = self::pathOf($tree['url']);
        $known = [];
        self::collectPaths($tree['items'], $known);

        foreach ($menu as $i => $item) {
            $children = $item['children'] ?? [];
            if (! is_array($children) || $children === []) {
                continue;
            }
            $url = is_string($item['url'] ?? null) ? $item['url'] : '#';
            $isList = $url !== '#' && self::pathOf($url) === $listPath;
            // The children the product tree does not list (a price list, a single product page) stay.
            $others = [];
            foreach ($children as $child) {
                $childUrl = is_array($child) && is_string($child['url'] ?? null) ? $child['url'] : '#';
                if ($childUrl === '#' || ! isset($known[self::pathOf($childUrl)])) {
                    $others[] = $child;
                }
            }
            if (! $isList && $others !== []) {
                continue;
            }
            $item['children'] = $others;
            if ($url === '#') {
                $item['url'] = $tree['url'];
            }
            $menu[$i] = $item;
        }

        return $menu;
    }

    /**
     * @param  array<mixed>  $items
     * @param  array<string, true>  $into
     */
    private static function collectPaths(array $items, array &$into): void
    {
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (is_string($item['url'] ?? null) && $item['url'] !== '#') {
                $into[self::pathOf($item['url'])] = true;
            }
            if (! empty($item['children']) && is_array($item['children'])) {
                self::collectPaths($item['children'], $into);
            }
        }
    }

    private static function pathOf(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return rtrim(is_string($path) ? $path : $url, '/') ?: '/';
    }
}
