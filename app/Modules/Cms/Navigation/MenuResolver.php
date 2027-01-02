<?php

namespace App\Modules\Cms\Navigation;

use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\MenuItemTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\ReusableBlockExpander;
use App\Modules\Shared\Support\MenuPath;
use App\Modules\Tenancy\Context\OwnHosts;
use App\Modules\Theme\Rendering\BlockRenderer;
use App\Modules\Theme\Rendering\PageRenderer;
use App\Modules\Theme\Theming\MenuAreas;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Resolves the menu bound to a theme region for the active locale into a primitive tree
 * the theme renders (design.md §13). Picks the menu via menu_assignments (region × locale,
 * falling back to the site's default locale so an untranslated region is never a dead-end),
 * BATCH-resolves each internal target's URL through the routes table in one query (no N+1),
 * drops items whose target a visitor cannot open — no route, or a page taken offline or
 * trashed, whose route row stays behind — and builds a depth-guarded tree. Link kinds owned
 * by other modules (Catalog's `product`) come in through {@see MenuTargets}, so Cms imports
 * none of them. Returns nested arrays (NOT Cms models) so the Theme module stays
 * Cms-agnostic. Every query is RLS-scoped to the current site.
 *
 * An item the editor hid (meta.hidden) is left out with everything under it. A special link
 * (MenuRules::DYNAMIC) leads where SpecialLinks says from the site's own details ($contact); one
 * with nothing behind it is left out like an unpublished page. Each node also carries the item's
 * display options for this language and this moment (MenuItemOptions::forRender): icon,
 * description, button style, large-panel columns, a badge not past its end date, device.
 *
 * A top-level item whose large panel shows one of the website's shared blocks gets `panel`: the
 * block drawn for the page's language (else the default one), or null when it cannot be shown (a
 * draft, gone, of another website, with neither language): the item is then a plain link, its
 * children still in the phone menu. The panels of every region are read in ONE query with the
 * page's own references (ReusableBlockExpander, kept for the request) and drawn in ONE pass
 * (BlockRenderer::renderBodies: one lookup per kind of picture, page and file, none when they hold
 * none; no panel takes the page's high-priority image). Both are taken from the container at each
 * call, never kept: this reader lives as long as the worker that holds it (Octane).
 */
final readonly class MenuResolver
{
    /** Nesting cap — also the cycle guard for a malformed parent_id chain. */
    public function __construct(
        private PathBuilder $paths,
        private MenuTargets $targets,
        private SpecialLinks $specials,
    ) {}

    /**
     * @param  array<string, mixed>  $contact  the site's details in the page's language (SiteIdentity::for), for the special links
     * @return list<array<string, mixed>> nodes: {label, url, active, attrs, icon, auto_icon, description, cta, mega, panel, badge, device, children}, a top-level one also `code` (MenuGroupCodes)
     */
    public function resolve(string $region, string $locale, string $defaultLocale, string $currentPath = '/', array $contact = []): array
    {
        return $this->resolveMany([$region], $locale, $defaultLocale, $currentPath, $contact)[$region] ?? [];
    }

    /**
     * Several regions at once (the header's and the footer's menus): one assignments query for all
     * of them, one items query (+ translations) for every chosen menu, and the URL/title lookups
     * batched per language — so a second region costs no extra round trips for its lookups.
     *
     * @param  list<string>  $regions
     * @param  array<string, mixed>  $contact  the site's details in the page's language, for the special links
     * @return array<string, list<array<string, mixed>>> region → its tree (empty when no menu is bound)
     */
    public function resolveMany(array $regions, string $locale, string $defaultLocale, string $currentPath = '/', array $contact = []): array
    {
        $regions = array_values(array_unique($regions));
        $trees = array_fill_keys($regions, []);
        $chosen = $this->menusFor($regions, $locale, $defaultLocale);

        if ($chosen === []) {
            return $trees;
        }

        /** @var Collection<int, MenuItem> $items */
        $items = MenuItem::query()
            ->whereIn('menu_id', array_values(array_unique(array_column($chosen, 'menu'))))
            ->with('translations')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        // Resolve labels + URLs in the locale each chosen menu is actually assigned under: a
        // default-locale fallback menu must be rendered in the default locale, not the
        // requested one (otherwise every label/URL would miss and the menu would drop out).
        $lookups = [];   // effective locale → [urls, titles]
        foreach (array_unique(array_column($chosen, 'locale')) as $effective) {
            $menuIds = array_column(array_filter($chosen, fn (array $pick): bool => $pick['locale'] === $effective), 'menu');
            $subset = $items->whereIn('menu_id', $menuIds);
            $lookups[$effective] = [$this->resolveUrls($subset, $effective, $contact), $this->resolveFallbackTitles($subset, $effective)];
        }

        $now = CarbonImmutable::now();
        // The page the visitor is on, as a plain path, matched against each link the same way (MenuPath).
        $host = request()->getHost();
        $here = MenuPath::normalize($currentPath, $host);
        foreach ($chosen as $region => $pick) {
            [$urls, $titles] = $lookups[$pick['locale']];
            $menuItems = $items->where('menu_id', $pick['menu'])->values();
            $trees[$region] = $this->buildTree($menuItems, null, $pick['locale'], $here, $host, $urls, $titles, 0, $now);
        }

        return $this->withPanels($trees, $locale);
    }

    /**
     * One menu by its ulid, whatever region it is assigned to (or none): in the page's language, else in the
     * default one when nothing in it has a label and an address in the page's language. No large panels: the
     * nodes come without `panel`. An unknown, malformed or foreign ulid gives an empty list (RLS and the
     * site scope).
     *
     * @param  array<string, mixed>  $contact  the site's details in the page's language, for the special links
     * @return list<array<string, mixed>>
     */
    public function one(string $ulid, string $locale, string $defaultLocale, array $contact = []): array
    {
        $menu = Menu::query()->where('ulid', strtoupper($ulid))->value('id');
        if (! is_numeric($menu)) {
            return [];
        }
        $items = MenuItem::query()->where('menu_id', (int) $menu)->with('translations')->orderBy('position')->orderBy('id')->get();
        if ($items->isEmpty()) {
            return [];
        }
        $now = CarbonImmutable::now();
        foreach (array_unique([$locale, $defaultLocale]) as $effective) {
            $tree = $this->buildTree($items, null, $effective, null, request()->getHost(), $this->resolveUrls($items, $effective, $contact), $this->resolveFallbackTitles($items, $effective), 0, $now);
            if ($tree !== []) {
                return $tree;
            }
        }

        return [];
    }

    /**
     * Each top-level node's `mega_block` (the ulid its large panel shows) turned into `panel`: the
     * shared block's drawing, or null. One read and one drawing for all the regions; a block several
     * items (or regions) show is drawn once.
     *
     * @param  array<string, list<array<string, mixed>>>  $trees
     * @return array<string, list<array<string, mixed>>>
     */
    private function withPanels(array $trees, string $locale): array
    {
        $ulids = [];
        foreach ($trees as $region => $nodes) {
            // Only an area that draws large panels pays for them (a menu moved to the footer keeps its choice).
            if (! MenuAreas::mega((string) $region)) {
                continue;
            }
            foreach ($nodes as $node) {
                if (is_string($node['mega_block'] ?? null)) {
                    $ulids[] = $node['mega_block'];
                }
            }
        }
        $html = [];
        $scripts = [];
        $blocks = $ulids === [] ? [] : app(ReusableBlockExpander::class)->panels($ulids, $locale);
        if ($blocks !== []) {
            $drawn = app(BlockRenderer::class)->renderBodies(array_map(fn (array $list): array => ['blocks' => $list], array_values($blocks)), [], false);
            foreach (array_keys($blocks) as $i => $ulid) {
                $one = trim($drawn[$i]['html'] ?? '');
                if ($one !== '') {
                    $html[$ulid] = new HtmlString($one);
                    // The scripts the panel's blocks need load on every page that shows the panel (PageChrome).
                    $scripts[$ulid] = app(PageRenderer::class)->scriptFlags(['blocks' => $blocks[$ulid]], $one) + (($drawn[$i]['bgVideo'] ?? false) ? ['bgVideoScript' => true] : []);
                }
            }
        }
        foreach ($trees as $region => $nodes) {
            foreach ($nodes as $i => $node) {
                if (array_key_exists('mega_block', $node)) {
                    $ulid = MenuAreas::mega((string) $region) && is_string($node['mega_block']) ? $node['mega_block'] : null;
                    $trees[$region][$i]['panel'] = $ulid === null ? null : ($html[$ulid] ?? null);
                    if ($ulid !== null && isset($html[$ulid])) {
                        $trees[$region][$i]['panel_scripts'] = $scripts[$ulid];
                    }
                    unset($trees[$region][$i]['mega_block']);
                }
            }
        }

        return $trees;
    }

    /**
     * The menu each region shows for the active locale, plus the locale it was found under. The
     * region's own row is taken for the active locale, else the site's default, so an untranslated
     * region is never a dead-end. A row with a menu shows that menu. A row that follows another
     * region ("Dùng trình đơn chung") shows what the followed region shows to this visitor: its own
     * menu in the active locale, else in the default one — so a follow set up in the default
     * language still shows the followed region's menu in the visitor's language. One hop only: a
     * followed row that itself follows is not walked. When the follow finds nothing, the region's
     * row for the next locale is tried. One query for every region and every region they follow
     * (in either locale). A region with no menu at all is left out.
     *
     * @param  list<string>  $regions
     * @return array<string, array{menu: int, locale: string}>
     */
    private function menusFor(array $regions, string $locale, string $defaultLocale): array
    {
        $locales = array_values(array_unique([$locale, $defaultLocale]));
        $rows = $this->assignments($regions, $locales);

        $chosen = [];
        foreach ($regions as $region) {
            $found = self::choose($rows, $region, $locales);
            if ($found !== null) {
                $chosen[$region] = $found;
            }
        }

        return $chosen;
    }

    /**
     * The menu a visitor of each language gets in one area, chosen as above; a language without one is left
     * out. One query, whatever the number of languages.
     *
     * @param  list<string>  $locales
     * @return array<string, int> language → menu id
     */
    public function menusIn(string $region, array $locales, string $defaultLocale): array
    {
        $rows = $this->assignments([$region], array_values(array_unique([...$locales, $defaultLocale])));

        $menus = [];
        foreach ($locales as $locale) {
            $found = self::choose($rows, $region, array_values(array_unique([$locale, $defaultLocale])));
            if ($found !== null) {
                $menus[$locale] = $found['menu'];
            }
        }

        return $menus;
    }

    /**
     * @param  list<string>  $regions
     * @param  list<string>  $locales
     * @return array<string, array<string, MenuAssignment>> region → locale → its row, the regions followed too
     */
    private function assignments(array $regions, array $locales): array
    {
        $assignments = MenuAssignment::query()
            ->whereIn('locale', $locales)
            ->where(fn (Builder $query) => $query
                ->whereIn('region_key', $regions)
                ->orWhereIn('region_key', MenuAssignment::query()
                    ->whereIn('region_key', $regions)
                    ->whereIn('locale', $locales)
                    ->whereNotNull('same_as_region')
                    ->select('same_as_region')))
            ->orderBy('id')
            ->get(['region_key', 'locale', 'menu_id', 'same_as_region']);

        $rows = [];
        foreach ($assignments as $assignment) {
            $rows[$assignment->region_key][$assignment->locale] ??= $assignment;
        }

        return $rows;
    }

    /**
     * @param  array<string, array<string, MenuAssignment>>  $rows
     * @param  list<string>  $locales  the visitor's, then the default one
     * @return array{menu: int, locale: string}|null
     */
    private static function choose(array $rows, string $region, array $locales): ?array
    {
        foreach ($locales as $own) {
            $row = $rows[$region][$own] ?? null;
            if ($row?->menu_id !== null) {
                return ['menu' => $row->menu_id, 'locale' => $own];
            }
            if ($row?->same_as_region === null) {
                continue;
            }
            foreach ($locales as $candidate) {
                $followed = $rows[$row->same_as_region][$candidate] ?? null;
                if ($followed?->menu_id !== null) {
                    return ['menu' => $followed->menu_id, 'locale' => $candidate];
                }
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, MenuItem>  $items
     * @param  array<string, mixed>  $contact
     * @return array<int, string|null> itemId → resolved URL (null = unresolved/orphan/unreachable)
     */
    private function resolveUrls(Collection $items, string $locale, array $contact): array
    {
        $targets = [];   // link type → target ids
        foreach ($items as $item) {
            if ($item->routable_id !== null && $this->routeColumn($item->link_type) !== null) {
                $targets[$item->link_type][] = $item->routable_id;
            }
        }

        $paths = $this->loadRoutePaths($targets, $locale);

        $urls = [];
        foreach ($items as $item) {
            $urls[$item->id] = match (true) {
                $item->link_type === 'url' => $this->sanitizeUrl($item->url),   // external link — never locale-prefixed
                $item->link_type === 'dynamic' => $this->specialUrl($item->dynamic_key, $locale, $contact),
                $item->routable_id !== null => $this->internalUrl($paths[$item->link_type][$item->routable_id] ?? null, $locale),
                default => null,
            };
        }

        return $urls;
    }

    /** Apply the locale prefix to an internal (site-relative) path via the single chokepoint. */
    private function internalUrl(?string $path, string $locale): ?string
    {
        return $path === null ? null : $this->paths->publicUrl($path, $locale);
    }

    /** The routes column naming a link kind's target; null for a kind with no route (url, dynamic, unknown). */
    private function routeColumn(string $linkType): ?string
    {
        return match ($linkType) {
            'entry' => 'entry_id',
            'taxonomy' => 'taxonomy_id',
            default => $this->targets->all()[$linkType]['column'] ?? null,
        };
    }

    /**
     * One routes query for every internal target in the menu, each kind narrowed to targets a
     * visitor can open in this locale (see reachable()).
     *
     * @param  array<string, list<int>>  $targets  link type → target ids
     * @return array<string, array<int, string>> link type → [target id → unprefixed path]
     */
    private function loadRoutePaths(array $targets, string $locale): array
    {
        $columns = [];   // link type → routes column
        foreach (array_keys($targets) as $linkType) {
            $column = $this->routeColumn($linkType);
            if ($column !== null) {
                $columns[$linkType] = $column;
            }
        }

        if ($columns === []) {
            return [];
        }

        $routes = SiteRoute::query()
            ->where('locale', $locale)
            ->where(function (Builder $query) use ($targets, $columns, $locale): void {
                foreach ($columns as $linkType => $column) {
                    $query->orWhere(function (Builder $branch) use ($linkType, $column, $targets, $locale): void {
                        $branch->whereIn($column, $targets[$linkType]);
                        $this->reachable($branch, $linkType, $locale);
                    });
                }
            })
            ->get(['path', ...array_values($columns)]);

        $paths = [];
        foreach ($routes as $route) {
            foreach ($columns as $linkType => $column) {
                $targetId = $route->getAttribute($column);
                if (is_numeric($targetId)) {
                    $paths[$linkType][(int) $targetId] = $route->path;
                }
            }
        }

        return $paths;
    }

    /**
     * Narrow one kind's routes to targets a visitor can open. A page taken offline or moved to the
     * Trash keeps its route row, so a bare route lookup would put a 404 in the main navigation:
     * an entry must be published AND have its translation in this locale published — the same test
     * the storefront applies before rendering. A category needs its translation in this locale. Neither
     * may be one the website's plan hides (HiddenSections) or belong to the «Văn bản» section while the plan
     * leaves it out. A kind another module registered (Catalog's product) applies its own rule.
     *
     * @param  Builder<SiteRoute>  $routes
     */
    private function reachable(Builder $routes, string $linkType, string $locale): void
    {
        if ($linkType === 'entry') {
            $routes->whereHas('entry', fn (Builder $entry) => $entry
                ->where('status', 'published')
                ->tap(static fn (Builder $visible) => app(HiddenSections::class)->exceptPosts($visible))
                ->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id'))
                ->whereHas('translations', fn (Builder $translation) => $translation
                    ->where('locale', $locale)
                    ->where('status', 'published')));

            return;
        }

        if ($linkType === 'taxonomy') {
            $routes->whereHas('taxonomy', fn (Builder $taxonomy) => $taxonomy
                ->tap(static fn (Builder $visible) => app(HiddenSections::class)->exceptCategories($visible))
                ->whereRaw(...app(LegalDocumentSection::class)->openCategory('taxonomies.id'))
                ->whereHas('translations', fn (Builder $translation) => $translation->where('locale', $locale)));

            return;
        }

        $registered = $this->targets->all()[$linkType]['reachable'] ?? null;
        if ($registered !== null) {
            $registered($routes);
        }
    }

    /**
     * Fallback display titles for items whose per-locale label is empty (§13: empty label →
     * routable's translated title). Batched per target kind; runs no query when every item
     * already has a label.
     *
     * @param  Collection<int, MenuItem>  $items
     * @return array<int, string> itemId → fallback title
     */
    private function resolveFallbackTitles(Collection $items, string $locale): array
    {
        $unlabelled = [];   // link type → [target id → list<item id>]

        foreach ($items as $item) {
            if ($item->routable_id === null) {
                continue;
            }
            $translation = $item->translationFor($locale);
            if ($translation !== null && $translation->label !== '') {
                continue;
            }
            $unlabelled[$item->link_type][$item->routable_id][] = $item->id;
        }

        $titles = [];
        foreach ($unlabelled as $linkType => $itemsByTarget) {
            foreach ($this->targetTitles($linkType, array_keys($itemsByTarget), $locale) as $targetId => $title) {
                foreach ($itemsByTarget[$targetId] ?? [] as $itemId) {
                    $titles[$itemId] = $title;
                }
            }
        }

        return $titles;
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string> target id → its name in the locale
     */
    private function targetTitles(string $linkType, array $ids, string $locale): array
    {
        $titles = [];

        if ($linkType === 'entry') {
            foreach (EntryTranslation::query()->whereIn('entry_id', $ids)->where('locale', $locale)->get(['entry_id', 'title']) as $row) {
                $titles[$row->entry_id] = $row->title;
            }

            return $titles;
        }

        if ($linkType === 'taxonomy') {
            foreach (TaxonomyTranslation::query()->whereIn('taxonomy_id', $ids)->where('locale', $locale)->get(['taxonomy_id', 'name']) as $row) {
                $titles[$row->taxonomy_id] = $row->name;
            }

            return $titles;
        }

        $registered = $this->targets->all()[$linkType]['titles'] ?? null;

        return $registered !== null ? $registered($ids, $locale) : [];
    }

    /**
     * @param  Collection<int, MenuItem>  $items
     * @param  array<int, string|null>  $urls
     * @param  array<int, string>  $titles
     * @return list<array<string, mixed>>
     */
    private function buildTree(Collection $items, ?int $parentId, string $locale, ?string $here, string $host, array $urls, array $titles, int $depth, CarbonImmutable $now): array
    {
        if ($depth >= MenuRules::MAX_DEPTH) {
            return [];
        }

        $codes = $depth === 0 ? MenuGroupCodes::of($items->whereNull('parent_id')->mapWithKeys(static fn (MenuItem $item): array => [$item->id => $item->meta])->all()) : [];
        $nodes = [];
        foreach ($items as $item) {
            if ($item->parent_id !== $parentId || ($item->meta['hidden'] ?? false) === true) {
                continue;   // another branch, or hidden by the editor with everything under it
            }

            $url = $urls[$item->id] ?? null;
            if ($url === null) {
                continue;   // unresolved/orphan target → omit (no dead link)
            }

            $label = $this->labelFor($item, $locale, $titles);
            if ($label === '') {
                continue;   // no usable label → omit
            }

            $options = MenuItemOptions::forRender($item->meta ?? [], $locale, $now);
            $panelBlock = $options['mega_block'];
            unset($options['mega_block']);
            $node = [
                'label' => $label,
                'url' => $url,
                'active' => $here !== null && MenuPath::normalize($url, $host) === $here,
                'attrs' => $this->attrs($item),
                ...$options,
                'panel' => null,
                // Only the phone menu draws it, on top-level rows: the icon it picks for a row whose editor chose none
                // (and did not turn icons off), from the link kind, else the label's words.
                'auto_icon' => $depth === 0 && $options['icon'] === null && ! $options['cta'] && ! MenuItemOptions::iconOff($item->meta ?? [])
                    ? MenuIconGuess::for($item->link_type, $item->dynamic_key, $label)
                    : null,
                'children' => $this->buildTree($items, $item->id, $locale, $here, $host, $urls, $titles, $depth + 1, $now),
            ];
            // what a footer's group of links is pointed at by
            if (isset($codes[$item->id])) {
                $node['code'] = $codes[$item->id];
            }
            // a large panel opens from the top level only (withPanels() draws it)
            if ($depth === 0 && $panelBlock !== null) {
                $node['mega_block'] = $panelBlock;
            }
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * @param  array<int, string>  $titles
     */
    private function labelFor(MenuItem $item, string $locale, array $titles): string
    {
        $translation = $item->translationFor($locale);
        if ($translation instanceof MenuItemTranslation && $translation->label !== '') {
            return $translation->label;
        }

        return $titles[$item->id] ?? '';
    }

    /**
     * @return array<string, string>
     */
    private function attrs(MenuItem $item): array
    {
        $attrs = [];
        $target = $item->meta['target'] ?? null;
        if ($target === '_blank') {
            $attrs['target'] = '_blank';
            $attrs['rel'] = 'noopener noreferrer';   // tab-nabbing guard for external links
        }

        return $attrs;
    }

    private function sanitizeUrl(?string $url): ?string
    {
        $safe = MenuRules::safeUrl($url);

        return $safe === null ? null : app(OwnHosts::class)->relative($safe);
    }

    /**
     * @param  array<string, mixed>  $contact
     */
    private function specialUrl(?string $key, string $locale, array $contact): ?string
    {
        $link = $key === null ? null : $this->specials->resolve($key, $contact);
        if ($link === null) {
            return null;
        }

        return $link['internal'] ? $this->internalUrl($link['href'], $locale) : $link['href'];
    }
}
