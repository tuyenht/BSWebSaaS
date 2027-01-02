<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Support;

use App\Modules\Admin\Support\Settings\SetSiteChrome;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\PauseIdleTrialSites;
use App\Modules\Billing\Actions\ReopenPaidSites;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Catalog\Support\ContactPageSetting;
use App\Modules\Cms\Actions\Menus\Concerns\EditsMenuTree;
use App\Modules\Cms\Actions\Menus\SaveMenu;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Exceptions\MenuChangeRejectedException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\MenuAssignment;
use App\Modules\Cms\Models\MenuItem;
use App\Modules\Cms\Models\MenuItemTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Navigation\MenuItemOptions;
use App\Modules\Cms\Navigation\MenuLimits;
use App\Modules\Cms\Navigation\MenuRules;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Provisioning\Data\WebsiteLook;
use App\Modules\Provisioning\Data\WebsiteLookItem;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\OwnHosts;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Tenancy\Support\CustomerWebsites;
use App\Modules\Tenancy\Support\SiteWriteLock;
use App\Modules\Theme\Theming\HeadingDecor;
use App\Modules\Theme\Theming\MenuAreas;
use App\Modules\Theme\Theming\StorefrontSettings;
use App\Modules\Theme\Theming\ThemeResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Gives a website that never opened the look of another website of the same customer, in one language: the design
 * tokens, the heading decoration, two switches of the header and the menus the theme's areas show. No content,
 * no picture and no contact detail goes along.
 *
 * The source is read inside its own tenant context into plain values (WebsiteLook); the new website is written
 * inside its own, in one transaction: all of it or nothing. No query names both. Written once: the marker, which
 * names the source, is in the same transaction. Only a website nobody could have changed is written: one still
 * being made, or one paused by the run that made it instead of being opened (its admin opens to nobody before
 * the website does). One that is open, or was, is left alone.
 *
 * What an item leads to decides whether it goes along:
 *  - a special link: as it is (the new website answers it from its own details);
 *  - an address: one outside every website of the customer and the media libraries, or a path the new website has;
 *  - a category: made there, empty, with the ones above it; one with the same slug is used as it is;
 *  - the contact page: the new website's own. Any other page, post or product stays behind.
 * An item left behind gives its children to its parent, as narrowly shown as it was itself. One deeper than
 * every area showing the menu is made for stays behind, with what is under it.
 *
 * @phpstan-import-type Options from WebsiteLook
 * @phpstan-import-type To from WebsiteLookItem
 *
 * @phpstan-type Targets array{own: array<string, true>, categories: array<int, int>, contact: int|null, paths: array<string, true>}
 */
final readonly class CopyWebsiteLook
{
    use EditsMenuTree;

    public const string ACTION = 'provisioning.site.look_copied';

    /** The marker (site_settings group and key): the look was copied, never to be again. */
    public const string GROUP = 'general';

    public const string KEY = 'look_copied';

    /** More design tokens or categories (the ones above them counted too) than any website's menus hold; the rest stays behind. */
    private const int TOKENS_MAX = 200;

    private const int CATEGORIES_MAX = 100;

    private const array VOCABULARIES = ['post_cat', 'product_cat'];

    public function __construct(
        private Tenancy $tenancy,
        private CreateTaxonomy $createCategory,
        private SaveMenu $saveMenu,
        private StorefrontSettings $settings,
        private SiteTime $time,
    ) {}

    /** Whether website $target got the look of another website, by any call: it keeps it, whatever became of that one since. */
    public function hasOne(int $target): bool
    {
        return $this->tenancy->enter($target, static fn (): bool => self::copiedFrom() !== null);
    }

    /**
     * Whether website $target, of customer $customerId, has the look of $source now (copied by this call or an
     * earlier one). False, nothing written, when $source is no live website of that customer (any more), or
     * $target has the look of another one, or may have been changed already.
     */
    public function handle(string $source, int $target, int $customerId, string $locale, int $actorId): bool
    {
        $from = CustomerWebsites::find($customerId, $source);
        if ($from === null || $from['id'] === $target) {
            return false;
        }
        $look = $this->tenancy->enter($from['id'], fn (): WebsiteLook => $this->read($locale));
        $own = self::ownHosts($look, $customerId) + self::mediaHosts();

        $kept = false;
        $copied = $this->tenancy->enter($target, function () use ($look, $own, $locale, $source, $target, $customerId, $actorId, &$kept): bool {
            DB::afterCommit(static function () use (&$kept): void {
                $kept = true;
            });

            return $this->write($look, $own, $locale, $source, $target, $customerId, $actorId);
        });
        if (! $kept) {
            // a failed statement caught on the way: the transaction was rolled back without a word
            throw new RuntimeException('The look of a website was not kept.');
        }

        return $copied;
    }

    /** Inside the source: everything that may go along, bounded. */
    private function read(string $locale): WebsiteLook
    {
        $settings = SiteSetting::query()->where(static fn ($query) => $query
            ->where(static fn ($q) => $q->where('group_name', 'theme')->whereIn('key', ['tokens', 'heading_decor']))
            ->orWhere(static fn ($q) => $q->where('group_name', 'storefront')->where('key', 'header'))
            ->orWhere(static fn ($q) => $q->where('group_name', ContactPageSetting::GROUP)->where('key', ContactPageSetting::KEY)))
            ->get(['group_name', 'key', 'value'])->mapWithKeys(static fn (SiteSetting $row): array => [$row->group_name.'.'.$row->key => $row->value]);
        $header = $settings->get('storefront.header');

        $areas = [];
        $follows = [];
        foreach (MenuAssignment::query()->where('locale', $locale)->whereIn('region_key', MenuAreas::keys())->orderBy('id')
            ->get(['region_key', 'menu_id', 'same_as_region']) as $row) {
            if ($row->menu_id !== null) {
                $areas[$row->menu_id][] = $row->region_key;
            } elseif ($row->same_as_region !== null && MenuAreas::canSame($row->region_key) === $row->same_as_region) {
                $follows[$row->region_key] = $row->same_as_region;
            }
        }

        $contact = self::contactPage();
        $menus = [];
        $wanted = [];
        $names = $areas === [] ? collect() : Menu::query()->whereKey(array_keys($areas))->pluck('name', 'id');
        $itemsOf = [];
        $speaking = [];
        foreach ($areas as $menuId => $regions) {
            $itemsOf[$menuId] = MenuItem::query()->where('menu_id', $menuId)->orderBy('position')->orderBy('id')->limit(MenuRules::ITEMS_MAX)
                ->with(['translations' => static fn ($query) => $query->where('locale', $locale)])
                ->get(['id', 'site_id', 'parent_id', 'link_type', 'routable_type', 'routable_id', 'url', 'dynamic_key', 'meta']);
            // a menu of nothing but pages, posts and products that stay behind is not there on the new website
            if ($itemsOf[$menuId]->contains(static fn (MenuItem $item): bool => $item->link_type !== 'entry' && $item->link_type !== 'product'
                || ($contact !== null && $item->link_type === 'entry' && $item->routable_id === $contact))) {
                array_push($speaking, ...$regions);
            }
        }

        // an area with nothing of its own to show, no menu or one without an item, shows the menu of the one it can follow
        $silent = [];
        foreach (array_diff(MenuAreas::keys(), $speaking, array_keys($follows)) as $area) {
            $shows = MenuAreas::canSame($area);
            if ($shows !== null) {
                $silent[$area] = $shows;
            }
        }

        foreach ($areas as $menuId => $regions) {
            $depth = self::depth([...$regions, ...array_keys(array_intersect($follows + $silent, $regions))]);
            $items = $itemsOf[$menuId];
            $menus[] = ['name' => Cast::string($names->get($menuId)), 'areas' => $regions,
                'items' => self::nodes($items->groupBy(static fn (MenuItem $item): int => $item->parent_id ?? 0), 0, $depth, $locale, $contact, $wanted)];
        }

        return new WebsiteLook(
            tokens: self::tokens($settings->get('theme.tokens')),
            decor: self::decor($settings->get('theme.heading_decor')),
            header: array_filter(is_array($header) ? array_intersect_key($header, ['sticky' => 1, 'text_size' => 1]) : [], is_bool(...)),
            menus: $menus,
            follows: $follows,
            categories: self::categories(array_keys($wanted), $locale),
        );
    }

    /**
     * The levels of the one of $areas that is made for the most.
     *
     * @param  non-empty-list<string>  $areas
     */
    private static function depth(array $areas): int
    {
        return min(MenuRules::MAX_DEPTH, max(array_map(static fn (string $area): int => MenuAreas::depth($area) ?? MenuAreas::FALLBACK_DEPTH, $areas)));
    }

    /**
     * The items under $parent, $levels deep, as the website walks them: from the top, so one under a trashed
     * item or in a loop is not among them.
     *
     * @param  Collection<int, \Illuminate\Database\Eloquent\Collection<int, MenuItem>>  $byParent
     * @param  array<int, true>  $wanted  the categories met, in the menu's order
     * @return list<WebsiteLookItem>
     */
    private static function nodes(Collection $byParent, int $parent, int $levels, string $locale, ?int $contact, array &$wanted): array
    {
        $nodes = [];
        foreach ($levels < 1 ? [] : $byParent->get($parent, []) as $item) {
            $category = $item->link_type === 'taxonomy' ? $item->routable_id : null;
            if ($category !== null) {
                $wanted[$category] = true;
            }
            $nodes[] = new WebsiteLookItem(
                type: $item->link_type,
                dynamic: $item->dynamic_key,
                url: $item->link_type === 'url' ? MenuRules::safeUrl($item->url) : null,
                category: $category,
                contact: $item->link_type === 'entry' && $contact !== null && $item->routable_id === $contact,
                label: $item->translationFor($locale)->label ?? '',
                options: self::options($item->meta ?? [], $locale),
                children: self::nodes($byParent, $item->id, $levels - 1, $locale, $contact, $wanted),
            );
        }

        return $nodes;
    }

    /**
     * The display options that mean the same on another website, in the screen's shape: a large panel that shows
     * a shared block of the source, a description in another language and any key the menu does not own stay.
     *
     * @param  array<string, mixed>  $meta
     * @return Options
     */
    private static function options(array $meta, string $locale): array
    {
        $options = MenuItemOptions::forScreen($meta);
        $mega = $options['mega'];

        return [
            ...$options,
            'description' => array_map(static fn (string $text): string => mb_substr($text, 0, MenuItemOptions::DESCRIPTION_MAX),
                array_intersect_key($options['description'], [$locale => 1])),
            'mega' => $mega !== null && $mega['type'] === MenuItemOptions::MEGA_COLUMNS_TYPE ? $mega : null,
        ];
    }

    /**
     * Categories $ids and every one above them, a parent before its children, siblings in their order. One the
     * source does not write in $locale is not among them, nor one under it; nor is one that would take them,
     * those above it counted, past CATEGORIES_MAX.
     *
     * @param  list<int>  $ids
     * @return array<int, array{parent: int|null, vocabulary: string, name: string, slug: string}>
     */
    private static function categories(array $ids, string $locale): array
    {
        [$wanted, $rows] = [$ids, []];
        for ($level = 0; $ids !== [] && $level < TaxonomyRules::MAX_DEPTH; $level++) {
            $above = [];
            foreach (Taxonomy::query()->whereKey($ids)->whereIn('vocabulary', self::VOCABULARIES)->get(['id', 'parent_id', 'vocabulary', 'position']) as $row) {
                $rows[$row->id] = $row;
                if ($row->parent_id !== null) {
                    $above[$row->parent_id] = true;
                }
            }
            $ids = array_values(array_diff(array_keys($above), array_keys($rows)));
        }
        if ($rows === []) {
            return [];
        }
        $words = TaxonomyTranslation::query()->where('locale', $locale)->whereIn('taxonomy_id', array_keys($rows))->get(['taxonomy_id', 'name', 'slug'])->keyBy('taxonomy_id');
        $kept = [];
        foreach ($wanted as $id) {
            $chain = [];
            for ($up = $id; $up !== null && ! isset($kept[$up]) && ! isset($chain[$up]); $up = $rows[$up]->parent_id) {
                if (! isset($rows[$up]) || ! $words->has($up)) {
                    continue 2;
                }
                $chain[$up] = $rows[$up];
            }
            if (count($kept) + count($chain) <= self::CATEGORIES_MAX) {
                $kept += $chain;
            }
        }
        $rows = $kept;
        uasort($rows, static fn (Taxonomy $a, Taxonomy $b): int => [$a->position, $a->id] <=> [$b->position, $b->id]);

        $out = [];
        do {
            $before = count($out);
            foreach ($rows as $id => $row) {
                if (! isset($out[$id]) && ($row->parent_id === null || isset($out[$row->parent_id]))) {
                    $out[$id] = ['parent' => $row->parent_id, 'vocabulary' => $row->vocabulary, 'name' => $words[$id]->name, 'slug' => $words[$id]->slug];
                }
            }
        } while (count($out) > $before);

        return $out;
    }

    /** @return array<string, string> */
    private static function tokens(mixed $stored): array
    {
        $tokens = [];
        foreach (array_slice(is_array($stored) ? $stored : [], 0, self::TOKENS_MAX, true) as $key => $value) {
            if (ThemeResolver::acceptsToken((string) $key, $value)) {
                $tokens[(string) $key] = $value;
            }
        }

        return $tokens;
    }

    /**
     * The decoration without the uploaded picture, which is the source library's: its shape, or the rule every
     * heading starts with where the picture was the shape.
     *
     * @return array<string, mixed>
     */
    private static function decor(mixed $stored): array
    {
        if (! is_array($stored) || $stored === []) {
            return [];
        }
        $decor = [...HeadingDecor::clean($stored), 'mask_ulid' => '', 'mask_keep_color' => false];
        $decor['gradient'] = $decor['gradient'] && $decor['custom_color_2'] !== '';

        return $decor;
    }

    /**
     * The hosts named by the menus' addresses that belong to a website of the customer, one in the trash and one
     * not verified yet included, with and without `www.`.
     *
     * @return array<string, true>
     */
    private static function ownHosts(WebsiteLook $look, int $customerId): array
    {
        $hosts = [];
        foreach (self::addresses($look) as $url) {
            $host = self::outsideHost($url);
            if ($host !== null) {
                $bare = Str::chopStart($host, 'www.');
                $hosts[$bare] = $hosts['www.'.$bare] = true;
            }
        }
        $own = [];
        foreach (array_chunk(array_map(strval(...), array_keys($hosts)), 1000) as $chunk) {
            foreach (DB::table('domains as d')->join('sites as s', 's.id', '=', 'd.site_id')->where('s.tenant_id', $customerId)->whereIn('d.hostname', $chunk)->pluck('d.hostname') as $host) {
                $bare = Str::chopStart(mb_strtolower(Cast::string($host)), 'www.');
                $own[$bare] = $own['www.'.$bare] = true;
            }
        }

        return $own;
    }

    /**
     * The hosts of the media libraries, which no website has as its own, with and without `www.`: an address
     * there names a file of the source, gone once the source deletes it.
     *
     * @return array<string, true>
     */
    private static function mediaHosts(): array
    {
        $hosts = [];
        foreach (OwnHosts::mediaHosts() as $host) {
            $bare = Str::chopStart($host, 'www.');
            $hosts[$bare] = $hosts['www.'.$bare] = true;
        }

        return $hosts;
    }

    /** @return list<string> every address the menus' items lead to */
    private static function addresses(WebsiteLook $look): array
    {
        $urls = [];
        $left = array_merge(...array_column($look->menus, 'items'));
        while (($item = array_pop($left)) !== null) {
            if ($item->url !== null) {
                $urls[] = $item->url;
            }
            array_push($left, ...$item->children);
        }

        return $urls;
    }

    /** The host of a plain http(s) address, as domains are stored; null for anything else, one with a sign-in in it too. */
    private static function outsideHost(string $url): ?string
    {
        $parts = preg_match('~\Ahttps?://[^\s\\\\]+\z~i', $url) === 1 ? parse_url($url) : false;
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $host = rtrim(mb_strtolower(rawurldecode($parts['host'] ?? '')), '.');
        $ascii = $host === '' ? false : idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        return $ascii === false ? null : $ascii;
    }

    /**
     * Inside the new website, in its transaction: with its row locked, so that a run beside this one waits and
     * then finds the marker.
     *
     * @param  array<string, true>  $own
     */
    private function write(WebsiteLook $look, array $own, string $locale, string $source, int $target, int $customerId, int $actorId): bool
    {
        SiteWriteLock::take();
        $from = self::copiedFrom();
        if ($from !== null) {
            return $from === $source;
        }
        $status = DB::table('sites')->where('id', $target)->where('tenant_id', $customerId)->whereNull('deleted_at')->value('status');
        if (! is_string($status) || ! self::neverOpened($target, $status)) {
            return false;
        }

        $this->put('theme', 'tokens', $look->tokens);
        $this->put('theme', 'heading_decor', $look->decor);
        $this->put('storefront', 'header', $look->header);

        [$categories, $made] = $this->makeCategories($look->categories, $locale);
        $targets = ['own' => $own, 'categories' => $categories, 'contact' => self::contactPage(), 'paths' => self::paths($look, $locale)];
        $areas = [];
        $items = 0;
        foreach ($look->menus as $menu) {
            $kept = self::kept($menu['items'], $targets);
            if ($kept !== []) {
                $items += $this->replace($menu['name'], $menu['areas'], $look->follows, $kept, $locale);
                array_push($areas, ...$menu['areas']);
            }
        }
        foreach ($look->follows as $area => $followed) {
            MenuAssignment::query()->updateOrCreate(['region_key' => $area, 'locale' => $locale], ['menu_id' => null, 'same_as_region' => $followed]);
        }

        SiteSetting::query()->create(['group_name' => self::GROUP, 'key' => self::KEY, 'value' => ['from' => $source]]);
        Audit::record(self::ACTION, [
            'site_id' => $target, 'auditable_type' => Site::class, 'auditable_id' => $target, 'actor_id' => $actorId,
            'meta' => ['from' => $source, 'tokens' => count($look->tokens), 'areas' => count($areas) + count($look->follows), 'items' => $items, 'categories' => $made],
        ]);
        $this->settings->forget();
        event(new PublicSiteChanged($target));

        return true;
    }

    /** The source (a ulid) of the look the current website got, or null when it got none. */
    private static function copiedFrom(): ?string
    {
        $marker = SiteSetting::query()->where('group_name', self::GROUP)->where('key', self::KEY)->first(['value'])?->value;

        return $marker === null ? null : Cast::string($marker['from'] ?? null);
    }

    /**
     * Whether website $target, which has status $status, was never open: the newest pause or opening on record is the
     * pause put on it in place of opening it, or there is none and it is still being made (a run takes a paused one
     * back to that when its setup is not done, whatever it was before). An opening, and a pause of an open website, is
     * a later row, of another kind or without that `via`. (audit_logs has no row security: the website is a condition here.)
     */
    public static function neverOpened(int $target, string $status): bool
    {
        if (! in_array($status, ['provisioning', 'paused'], true)) {
            return false;
        }
        $last = AuditLog::query()->where('site_id', $target)
            ->whereIn('action', [TrialSiteGuard::AUDIT, PauseIdleTrialSites::AUDIT, ResumeIdleSite::AUDIT, ReopenPaidSites::AUDIT])
            ->orderByDesc('created_at')->orderByDesc('id')->first(['action', 'meta']);

        return $last === null ? $status === 'provisioning' : $last->action === TrialSiteGuard::AUDIT && ($last->meta['via'] ?? null) === PaidWebsites::PAUSED_VIA;
    }

    /** @param  array<string, mixed>  $value  what goes over the keys the new website has; its header no longer says who saved it */
    private function put(string $group, string $key, array $value): void
    {
        if ($value === []) {
            return;
        }
        $row = SiteSetting::query()->firstOrNew(['group_name' => $group, 'key' => $key]);
        $row->fill(['value' => [...($row->exists ? SetSiteChrome::unmarked($row->value) : []), ...$value]])->save();
    }

    /**
     * The categories on the new website: the one there with the same slug, else a new, empty one. One it refuses
     * is left out, with those under it.
     *
     * @param  array<int, array{parent: int|null, vocabulary: string, name: string, slug: string}>  $categories
     * @return array{0: array<int, int>, 1: int} the source's id → the new website's, and how many were made
     */
    private function makeCategories(array $categories, string $locale): array
    {
        if ($categories === []) {
            return [[], 0];
        }
        $there = TaxonomyTranslation::query()->where('locale', $locale)->whereIn('slug', array_column($categories, 'slug'))->pluck('taxonomy_id', 'slug');
        $there = $there->mapWithKeys(static fn (mixed $id, mixed $slug): array => [mb_strtolower((string) $slug) => Cast::int($id)]);
        $rows = Taxonomy::query()->whereKey($there->values()->all())->get()->keyBy('id');
        $ids = [];
        $made = 0;
        foreach ($categories as $id => $category) {
            $parent = $category['parent'] === null ? null : $rows->get($ids[$category['parent']] ?? 0);
            if ($category['parent'] !== null && $parent === null) {
                continue;
            }
            $row = $rows->get($there->get(mb_strtolower($category['slug']), 0));
            if ($row === null || $row->vocabulary !== $category['vocabulary']) {
                try {
                    $row = $this->createCategory->handle($category['vocabulary'], $parent, new TaxonomyData(names: [$locale => $category['name']], slugs: [$locale => $category['slug']]));
                } catch (TaxonomyChangeRejectedException) {
                    continue;
                }
                $made++;
                $rows->put($row->id, $row);
            }
            $ids[$id] = $row->id;
        }

        return [$ids, $made];
    }

    /**
     * The paths among the menus' addresses that the new website has.
     *
     * @return array<string, true>
     */
    private static function paths(WebsiteLook $look, string $locale): array
    {
        $asked = [];
        foreach (self::addresses($look) as $url) {
            if (str_starts_with($url, '/')) {
                $asked[self::path($url)] = true;
            }
        }
        $found = [];
        foreach (array_chunk(array_map(strval(...), array_keys($asked)), 1000) as $chunk) {
            foreach (SiteRoute::query()->where('locale', $locale)->whereIn('path', $chunk)->pluck('path') as $path) {
                $found[Cast::string($path)] = true;
            }
        }

        return $found;
    }

    private static function path(string $url): string
    {
        $path = rtrim(Str::before(Str::before($url, '#'), '?'), '/');

        return $path === '' ? '/' : $path;
    }

    /**
     * The items that lead somewhere on the new website, each with what it leads to.
     *
     * @param  list<WebsiteLookItem>  $items
     * @param  Targets  $targets
     * @return list<WebsiteLookItem>
     */
    private static function kept(array $items, array $targets): array
    {
        $kept = [];
        foreach ($items as $item) {
            $children = self::kept($item->children, $targets);
            $to = self::target($item, $targets);
            // a label that goes nowhere is there for what is under it
            $label = $to !== null && ($to['dynamic_key'] === 'group' || str_starts_with($to['url'] ?? '', '#'));
            if ($to !== null && ! ($label && $children === [])) {
                $kept[] = $item->leading($to, $children);
            } else {
                array_push($kept, ...array_map(static fn (WebsiteLookItem $child): WebsiteLookItem => $child->without($item), $children));
            }
        }

        return $kept;
    }

    /**
     * What an item leads to on the new website, as its columns; null when it leads nowhere there.
     *
     * @param  Targets  $targets
     * @return To|null
     */
    private static function target(WebsiteLookItem $item, array $targets): ?array
    {
        $none = ['routable_type' => null, 'routable_id' => null, 'url' => null, 'dynamic_key' => null];
        if ($item->type === 'dynamic') {
            return $item->dynamic !== null && array_key_exists($item->dynamic, MenuRules::DYNAMIC) ? ['link_type' => 'dynamic', ...$none, 'dynamic_key' => $item->dynamic] : null;
        }
        if ($item->type === 'url' && $item->url !== null) {
            $url = $item->url;
            $host = self::outsideHost($url);
            $leads = match (true) {
                str_starts_with($url, '#') => true,
                str_starts_with($url, '/') => isset($targets['paths'][self::path($url)]),
                default => $host !== null && ! isset($targets['own'][$host]),
            };

            return $leads ? ['link_type' => 'url', ...$none, 'url' => $url] : null;
        }
        [$type, $id] = match (true) {
            $item->type === 'taxonomy' => ['taxonomy', $targets['categories'][$item->category ?? 0] ?? null],
            $item->contact => ['entry', $targets['contact']],
            default => ['', null],
        };

        return $id === null ? null : ['link_type' => $type, ...$none, 'routable_type' => $type, 'routable_id' => $id];
    }

    /**
     * One menu with $items, shown by $areas: in place of the menu that was there for these areas alone (its row
     * is taken over, so none is left behind, and its group codes go to no other group), else a new one. How many items
     * it holds.
     *
     * @param  list<string>  $areas
     * @param  array<string, string>  $follows
     * @param  list<WebsiteLookItem>  $items
     *
     * @throws MenuChangeRejectedException
     */
    private function replace(string $name, array $areas, array $follows, array $items, string $locale): int
    {
        $there = MenuAssignment::query()->whereIn('region_key', $areas)->where('locale', $locale)->whereNotNull('menu_id')->orderBy('id')->value('menu_id');
        if ($there !== null && MenuAssignment::query()->where('menu_id', $there)->where(static fn ($query) => $query->whereNotIn('region_key', $areas)->orWhere('locale', '!=', $locale))->exists()) {
            $there = null;
        }
        $menu = $this->saveMenu->handle($there === null ? null : Menu::query()->whereKey($there)->firstOrFail(), $name);
        foreach ($areas as $area) {
            MenuAssignment::query()->updateOrCreate(['region_key' => $area, 'locale' => $locale], ['menu_id' => $menu->id, 'same_as_region' => null]);
        }

        $mega = MenuLimits::fromAreas([...$areas, ...array_keys(array_intersect($follows, $areas))])['mega'];

        return $this->replaceRows($menu->id, fn (): int => self::insertTree($menu, $items, $locale, $mega, $this->time->zone()));
    }

    /**
     * The items as the rows of $menu, level by level. How many they are.
     *
     * @param  list<WebsiteLookItem>  $items
     */
    private static function insertTree(Menu $menu, array $items, string $locale, bool $mega, string $zone): int
    {
        $count = 0;
        $level = [[null, $items]];
        for ($depth = 1; $level !== []; $depth++) {
            $rows = [];
            $placed = [];
            foreach ($level as [$parent, $children]) {
                foreach ($children as $position => $item) {
                    $count++;
                    $ulid = (string) Str::ulid();
                    $meta = self::meta($item->options, $locale, $depth === 1 && $mega, $zone);
                    $rows[] = ['ulid' => $ulid, 'site_id' => $menu->site_id, 'menu_id' => $menu->id, 'parent_id' => $parent, 'position' => $position, ...($item->to ?? []),
                        'meta' => json_encode((object) $meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now()];
                    $placed[$ulid] = $item;
                }
            }
            $level = self::insert($rows, $placed, $locale);
        }

        return $count;
    }

    /**
     * The options as they are stored, checked the way the menu screen's are.
     *
     * @param  Options  $options
     * @return array<string, mixed>
     */
    private static function meta(array $options, string $locale, bool $mega, string $zone): array
    {
        try {
            return MenuItemOptions::normalize([], $options, [$locale], $mega, $mega, $zone);
        } catch (MenuChangeRejectedException) {
            // only an unreadable last day of a badge is left to refuse: such a badge is not shown either
            return MenuItemOptions::normalize([], ['badge' => null] + $options, [$locale], $mega, $mega, $zone);
        }
    }

    /**
     * One level of a menu, with its labels: one write and one read for the whole level (in parts of 500).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, WebsiteLookItem>  $placed  a row's ulid → its item
     * @return list<array{0: int, 1: list<WebsiteLookItem>}> the next level: a row's id, and the items under it
     */
    private static function insert(array $rows, array $placed, string $locale): array
    {
        $next = [];
        foreach (array_chunk($rows, 500) as $chunk) {
            MenuItem::query()->insert($chunk);
            $words = [];
            foreach (MenuItem::query()->whereIn('ulid', array_column($chunk, 'ulid'))->get(['id', 'ulid', 'site_id']) as $row) {
                $item = $placed[$row->ulid ?? ''];
                if ($item->label !== '') {
                    $words[] = ['site_id' => $row->site_id, 'menu_item_id' => $row->id, 'locale' => $locale, 'label' => $item->label, 'created_at' => now(), 'updated_at' => now()];
                }
                if ($item->children !== []) {
                    $next[] = [$row->id, $item->children];
                }
            }
            if ($words !== []) {
                MenuItemTranslation::query()->insert($words);
            }
        }

        return $next;
    }

    /** The current website's contact page (an entry's id), or null. */
    private static function contactPage(): ?int
    {
        $ulid = ContactPageSetting::ulid(SiteSetting::query()->where('group_name', ContactPageSetting::GROUP)->where('key', ContactPageSetting::KEY)->first(['value'])?->value);
        $id = $ulid === null ? null : Entry::query()->where('ulid', $ulid)->value('id');

        return $id === null ? null : Cast::int($id);
    }
}
