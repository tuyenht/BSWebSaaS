<?php

declare(strict_types=1);

namespace App\Modules\Admin\Navigation;

use App\Modules\Admin\Http\Middleware\RequireWebsiteAuthenticator;
use App\Modules\Admin\Support\SectionWords;
use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Workflow\Services\ReviewQueue;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The tenant admin menu (design.md §15.2) as a NESTED tree. Content sections become
 * expandable groups of {Add new · List}; feature modules are leaves; Settings is a group of
 * tabs. Three-ring gating (§2.7): a feature module shows only if the SITE is entitled to it
 * AND the user is PERMITTED (RBAC) — while the routes carry `can:` middleware as the real
 * access boundary (nav hiding is UX, not security). Iterating content_sections directly (not
 * the flat catalog) surfaces every provisioned type — pages, posts AND the collections that
 * used to be invisible (services/products/projects). Fail-closed: no user → empty menu.
 */
final class AdminNav
{
    /**
     * A sensible default glyph per known content-section key, so each type reads distinctly in
     * the sidebar instead of sharing one generic document icon. A section's own DB icon still
     * wins when set; an unknown key falls back to the document glyph.
     *
     * @var array<string, string>
     */
    private const SECTION_ICONS = [
        'pages' => 'ri-file-text',
        'posts' => 'ri-newspaper',
        'news' => 'ri-newspaper',
        'services' => 'ri-briefcase',
        'products' => 'ri-box-3',
        'projects' => 'ri-folder-2',
        'careers' => 'ri-user-search',
        'jobs' => 'ri-user-search',
        'documents' => 'ri-scales-3',
        LegalDocumentSection::KEY => 'ri-scales-3',
    ];

    /** A content section's glyph: its own when set, else the default for its key, else the document glyph. */
    public static function sectionIcon(?ContentSection $section): string
    {
        if ($section === null) {
            return 'ri-file-text';
        }

        return $section->icon ?: (self::SECTION_ICONS[$section->key] ?? 'ri-file-text');
    }

    /**
     * Which headed group of the sidebar each top-level entry belongs to. Every key missing here
     * falls into "content": content sections carry their own keys (site data, never listed here),
     * and on the board only the dashboard sits in the untitled top group.
     *
     * @var array<string, string>
     */
    private const GROUP_OF = [
        'catalog' => 'content',
        'review-inbox' => 'content',
        'media' => 'tools',
        'contacts' => 'tools',
        'forms' => 'tools',
        'menus' => 'tools',
        'blocks' => 'tools',
        'users' => 'system',
        'roles' => 'system',
        'activity' => 'system',
        'settings' => 'system',
    ];

    /** Heading order of the sidebar: the untitled top (dashboard), then the three headed groups. */
    private const GROUPS = ['top', 'content', 'tools', 'system'];

    /**
     * Screens the shell draws no trail above: the dashboard and the screens that carry their own
     * header (review inbox, component gallery), as on the shell board; and the screens that draw
     * their own trail in their header (content lists and editors, products, every settings
     * screen, the forms list and editor, and the screens on the shared screen head: categories,
     * menus, the media library, the leads inbox with a lead open in it, the members list and the
     * activity log), so no page shows two.
     */
    private const NO_SHELL_TRAIL = [
        'admin.dashboard', 'admin.entries.review', 'admin.gallery',
        'admin.entries.index', 'admin.entries.create', 'admin.entries.edit',
        'admin.catalog.*', 'admin.settings.*', 'admin.billing.*', 'platform.settings.*', 'admin.form-builder.create', 'admin.form-builder.edit',
        'admin.form-builder.index', 'admin.forms.index', 'admin.forms.show', 'admin.taxonomies.index', 'admin.menus.index', 'admin.media.index', 'admin.users.index',
        'admin.activity.index',
    ];

    /**
     * The top-level screens that are one whatever the reader may do: the shell board (shell-screens.js)
     * marks them `lvl1` (the leads inbox, a lead open in it, the members list) or always heads them
     * with a short main button (categories, the forms list).
     */
    private const TOP_LEVEL_SCREENS = [
        'admin.forms.index', 'admin.forms.show', 'admin.users.index', 'admin.taxonomies.index', 'admin.form-builder.index',
    ];

    /**
     * The same menu as items(), cut into the sidebar's headed groups (Content · Tools · System).
     * A group with no visible entry is left out, so a heading never stands alone.
     *
     * @return list<NavSection>
     */
    public function sections(?Authenticatable $user): array
    {
        $buckets = array_fill_keys(self::GROUPS, []);

        foreach ($this->items($user) as $item) {
            $group = match (true) {
                $item->key === 'dashboard' => 'top',
                isset(self::GROUP_OF[$item->key]) => self::GROUP_OF[$item->key],
                default => 'content', // a content section (pages, posts, services…)
            };
            $buckets[$group][] = $item;
        }

        $sections = [];
        foreach ($buckets as $key => $items) {
            if ($items !== []) {
                $sections[] = new NavSection(
                    key: $key,
                    label: match ($key) {
                        'content' => Cast::string(__('admin.nav_group.content')),
                        'tools' => Cast::string(__('admin.nav_group.tools')),
                        'system' => Cast::string(__('admin.nav_group.system')),
                        default => null,
                    },
                    items: $items,
                );
            }
        }

        return $sections;
    }

    /**
     * The page's trail under ⌂, read from the menu the sidebar already built (no query of its
     * own): the active entry, then its active child, the entry linking to its list when that is
     * not the page itself. A page outside the menu, the member's account among them, is named
     * by its title; so are a category's band editor, which leads with its own way back, and the page that
     * makes a further website, whose entry («Cài đặt») does not name it.
     *
     * @param  iterable<NavItem>  $items
     * @return list<array{label: string, url: ?string}>
     */
    public function trail(iterable $items, ?string $title = null): array
    {
        $request = request();
        if ($request->routeIs(...self::NO_SHELL_TRAIL)) {
            return [];
        }

        if (! $request->routeIs('admin.account', 'platform.account', 'admin.taxonomies.band', 'admin.websites.new')) {
            foreach ($items as $item) {
                if (! $item->active) {
                    continue;
                }
                $child = collect($item->children)->first(fn (NavItem $c): bool => $c->active);
                if ($child === null) {
                    return [['label' => $item->label, 'url' => null]];
                }
                $list = collect($item->children)->first(fn (NavItem $c): bool => str_ends_with($c->key, '.list'));

                return [
                    ['label' => $item->label, 'url' => $list === null || $list === $child ? null : $list->url],
                    ['label' => $child->label, 'url' => null],
                ];
            }
        }

        return $title === null || $title === '' ? [] : [['label' => $title, 'url' => null]];
    }

    /**
     * Whether this request is a top-level screen, as the shell board counts them (`data-ls`): one it
     * marks `lvl1`, or one whose head carries a short main button («Thêm», «Tải lên», «Mời») for this
     * reader — the content and product lists for whoever may add, the library for whoever may upload,
     * the domains for whoever may add one under the plan. Below 600px (and on a short landscape
     * screen) such a screen sits 12px under the bar and its trail steps aside: the way back is the menu.
     */
    public function onTopLevelScreen(): bool
    {
        $request = request();

        return match (true) {
            $request->routeIs(...self::TOP_LEVEL_SCREENS) => true,
            $request->routeIs('admin.entries.index') => Gate::allows('entries.create'),
            $request->routeIs('admin.catalog.index') => Gate::allows('create', Product::class),
            $request->routeIs('admin.media.index') => Gate::allows('media.upload'),
            $request->routeIs('admin.settings.domains') => Gate::allows('domains.manage')
                && (int) app(Entitlement::class)->featureValue('custom_domains.max') > 0,
            default => false,
        };
    }

    /**
     * @return list<NavItem>
     */
    public function items(?Authenticatable $user): array
    {
        if (! $user instanceof Authenticatable) {
            return [];
        }

        $gate = Gate::forUser($user);
        $can = static fn (?string $permission): bool => $permission === null || $gate->allows($permission);
        $entitled = app(Entitlement::class)->entitledModuleKeys();
        $request = request();

        $items = [];

        // Dashboard — always.
        $items[] = new NavItem(
            key: 'dashboard',
            label: __('admin.dashboard'),
            url: route('admin.dashboard'),
            icon: 'ri-dashboard-2',
            active: $request->routeIs('admin.dashboard'),
        );

        // Content sections → an expandable group each, of {Add new, List, (Categories)}. A section
        // EXISTS only if provisioned for this site (its presence is the entitlement); RBAC gates
        // per-section by its OWN permission_prefix (defaults to 'entries'). A section that owns a
        // taxonomy also gets a Categories child scoped to that section (?section=…), so each type's
        // categories never mix — and Pages, which has no taxonomy, gets none. Parent is a toggle.
        $sections = ContentSection::query()->orderBy('sort_order')->orderBy('id')->get();
        $pages = $sections->firstWhere('entry_type', 'page');

        foreach ($sections as $section) {
            // Products now live in the Catalog feature module (leaf below), so the legacy 'products'
            // content_section is filtered here to avoid a double surface until P3 ETL removes the data.
            if ($section->key === 'products') {
                continue;
            }

            // A section the website's plan does not include is hidden; its posts stay stored.
            if (app(LegalDocumentSection::class)->hides($section->key)) {
                continue;
            }

            $prefix = $section->permission_prefix ?: 'entries';

            if (! $can("{$prefix}.view")) {
                continue; // user cannot view this section
            }

            $here = $this->markedIn($section->key, $section === $pages);

            // Order: Add new · List · Categories (action-forward — owner preference). Add new shows
            // only when the user can create, so a view-only member simply sees List first.
            $children = [];

            if ($can("{$prefix}.create")) {
                $children[] = new NavItem(
                    key: "{$section->key}.create",
                    label: __('admin.add_new'),
                    url: route('admin.entries.create', ['section' => $section->key]),
                    active: $here === MenuPlace::CREATE,
                    permission: "{$prefix}.create",
                );
            }

            $children[] = new NavItem(
                key: "{$section->key}.list",
                label: __('admin.list'),
                url: route('admin.entries.index', ['section' => $section->key]),
                active: $here === MenuPlace::LISTING,
                permission: "{$prefix}.view",
                isPage: $request->routeIs('admin.entries.index'),
            );

            // Categories belong UNDER their content type (never a shared top-level list). Only for
            // sections that own a taxonomy; scoped by section so they never mix. Points at the
            // placeholder until the real taxonomy UI ships.
            if ($section->taxonomy_id !== null && $can('taxonomies.manage')) {
                $children[] = new NavItem(
                    key: "{$section->key}.taxonomy",
                    label: SectionWords::text($section->key, 'admin.categories'),
                    url: route('admin.taxonomies.index', ['section' => $section->key]),
                    active: $here === MenuPlace::TAXONOMY,
                    permission: 'taxonomies.manage',
                    isPage: $request->routeIs('admin.taxonomies.index'),
                );
            }

            $items[] = new NavItem(
                key: $section->key,
                label: $section->localizedLabel(),
                icon: self::sectionIcon($section),
                active: $here !== null,
                children: $children,
                permission: "{$prefix}.view",
            );
        }

        // Catalog (Sản phẩm) — a full content-style GROUP like the sections above (Thêm mới ·
        // Danh sách · Chuyên mục), not a feature leaf: products are a first-class content
        // surface with their own CRUD + trash. Entitled per site_type; each child gates on its
        // own ability, so a view-only member sees just the list. Chuyên mục points at the
        // taxonomies placeholder scoped ?section=catalog — when the real taxonomy UI ships it
        // maps that scope to the product_cat vocabulary.
        if (in_array('catalog', $entitled, true) && $can('catalog.view')) {
            $inCatalogTaxonomy = $this->markedIn('catalog') === MenuPlace::TAXONOMY;

            $children = [];
            if ($can('catalog.manage')) {
                $children[] = new NavItem(
                    key: 'catalog.create',
                    label: __('admin.add_new'),
                    url: route('admin.catalog.create'),
                    active: $request->routeIs('admin.catalog.create'),
                    permission: 'catalog.manage',
                );
            }
            $children[] = new NavItem(
                key: 'catalog.list',
                label: __('admin.list'),
                url: route('admin.catalog.index'),
                active: $request->routeIs('admin.catalog.index', 'admin.catalog.edit'),
                permission: 'catalog.view',
                isPage: $request->routeIs('admin.catalog.index'),
            );
            if ($can('taxonomies.manage')) {
                $children[] = new NavItem(
                    key: 'catalog.taxonomy',
                    label: __('admin.categories'),
                    url: route('admin.taxonomies.index', ['section' => 'catalog']),
                    active: $inCatalogTaxonomy,
                    permission: 'taxonomies.manage',
                    isPage: $request->routeIs('admin.taxonomies.index'),
                );
            }

            $items[] = new NavItem(
                key: 'catalog',
                label: __('admin.catalog'),
                icon: 'ri-box-3',
                active: $request->routeIs('admin.catalog.*') || $inCatalogTaxonomy,
                children: $children,
                permission: 'catalog.view',
            );
        }

        // Review inbox. Two conditions, not one: the person must be able to approve something,
        // AND this site must actually run an approval flow. Workflows are off by default, so
        // without the second test every site would carry a menu entry that can only ever be
        // empty — and the owner of a one-person site would be sent to an inbox for work that
        // cannot exist. Nor on the account page of a member who has to turn the authenticator app on first:
        // that page tells nothing of the website's work.
        $held = $request->attributes->has(RequireWebsiteAuthenticator::HELD);
        $queue = ! $held && ($can('entries.review') || $can('entries.approve')) ? $this->reviewQueue($user) : null;
        if ($queue !== null) {
            $items[] = new NavItem(
                key: 'review-inbox',
                label: __('admin.inbox.title'),
                url: route('admin.entries.review'),
                icon: 'ri-inbox-archive',
                active: $request->routeIs('admin.entries.review'),
                badge: $queue > 0 ? $queue : null,   // a zero is not worth a red dot
            );
        }

        // Feature leaves. entitlementKey = the ModuleCatalog key to check site entitlement
        // against (null = a core capability, not a per-site module → RBAC only). Categories +
        // Menu builder point at placeholder pages until their real UIs ship.
        $features = [
            // [key, labelKey, route, icon, permission, entitlementKey]. Categories are NOT here —
            // they live per content type (see the section loop above), scoped so they never mix.
            ['media', 'admin.media', 'admin.media.index', 'ri-image-2', 'media.view', 'media'],
            ['contacts', 'admin.contacts', 'admin.forms.index', 'ri-mail', 'forms.view', 'contacts'],
            ['forms', 'form_builder.title', 'admin.form-builder.index', 'ri-survey', 'forms.manage', 'contacts'],
            ['menus', 'admin.menu_builder', 'admin.menus.index', 'ri-node-tree', 'menus.manage', 'menus'],
            // the block library asks its policy: `blocks.manage`, for a member not limited to some categories
            ['blocks', 'blocks.title', 'admin.blocks.index', 'ri-stack', ['create', ContentBlock::class], 'blocks'],
            ['users', 'admin.users', 'admin.users.index', 'ri-team', 'users.manage', 'users'],
            ['roles', 'admin.roles', 'admin.roles.index', 'ri-shield-user', 'roles.manage', 'roles'],
            // the log is no module of its own: it comes with the settings every website has
            ['activity', 'admin.activity.title', 'admin.activity.index', 'ri-history', 'activity.view', 'settings'],
        ];

        foreach ($features as [$key, $labelKey, $routeName, $icon, $permission, $entitlementKey]) {
            if (! in_array($entitlementKey, $entitled, true)) {
                continue; // site not entitled to this module
            }
            if (is_array($permission) ? ! $gate->allows(...$permission) : ! $can($permission)) {
                continue; // user not permitted
            }

            $items[] = new NavItem(
                key: $key,
                label: __($labelKey),
                url: route($routeName),
                icon: $icon,
                active: $request->routeIs(str_replace('.index', '', $routeName).'*'),
                permission: is_array($permission) ? $key.'.manage' : $permission,
                isPage: $request->routeIs($routeName),
            );
        }

        // Settings → one item, as on the design board: the sections are listed by the settings
        // frame itself (SettingsMenu). Shown if the site carries the settings module (corporate
        // always does). Security is every-member, so a plain member's «Cài đặt» opens their own
        // «Bảo mật»; a holder of settings.manage lands on the first section (the list on phones), and one
        // who may only pay for the website on «Thanh toán & hóa đơn».
        if (in_array('settings', $entitled, true)) {
            $url = SettingsMenu::entryUrl(
                $can('settings.manage'),
                in_array('domains', $entitled, true) && $can('domains.view'),
            );
            $items[] = new NavItem(
                key: 'settings',
                label: __('admin.settings'),
                url: $url,
                icon: 'ri-settings-4',
                // The member's own account page (opened from the user-name menu) belongs to no menu entry.
                // «Tạo website mới» opens from «Gói & mức dùng», a section of these settings.
                active: $request->routeIs('admin.settings*', 'admin.billing.*', 'admin.websites.new'),
                isPage: Str::before($url, '#') === $request->url(),
            );
        }

        return $items;
    }

    /**
     * The entry of the group with $key the open screen belongs to (a MenuPlace child), or null when it is not
     * this group's: what the screen said, else the section its address names (?section=).
     */
    private function markedIn(string $key, bool $pages = false): ?string
    {
        $place = app(MenuPlace::class);
        if ($place->said()) {
            return $place->in($key, $pages);
        }

        $request = request();

        return $request->query('section') !== $key ? null : match (true) {
            $request->routeIs('admin.entries.create') => MenuPlace::CREATE,
            $request->routeIs('admin.entries.index') => MenuPlace::LISTING,
            $request->routeIs('admin.taxonomies.*') => MenuPlace::TAXONOMY,
            default => null,
        };
    }

    /**
     * How many posts are waiting for this person — or null when this site runs no approval flow
     * they can act on, which is the signal to leave the menu entry out entirely.
     *
     * Cached for a minute per (site, user): the sidebar renders on every admin page, and a live
     * count on each navigation would put two queries on pages that have nothing to do with
     * reviewing. A minute late on a badge costs nothing; the inbox itself is always exact.
     */
    private function reviewQueue(Authenticatable $user): ?int
    {
        if (! $user instanceof User) {
            return null;
        }

        $siteId = app(CurrentSite::class)->hasId() ? app(CurrentSite::class)->id() : 0;

        // The key carries a VERSION because the cached shape changed (a bare int → this array).
        // Without it, a value left by the previous deploy would be read as an array and take
        // every admin page down for a minute — the cache outlives the code that wrote it.
        /** @var array{has: bool, count: int} $state */
        $state = Cache::remember(
            'review-inbox:v2:'.$siteId.':'.$user->id,
            now()->addMinute(),
            function () use ($user): array {
                $stages = app(ReviewQueue::class)->actionableStageKeys($user);

                return $stages === []
                    ? ['has' => false, 'count' => 0]
                    // a post approved for later stays at its stage but waits for nobody (ReviewWaiting)
                    : ['has' => true, 'count' => Entry::query()->whereIn('workflow_state', $stages)->whereNull('scheduled_by')->count()];
            },
        );

        // Cast: a cache store may hand the number back as a string (Valkey), and a nav badge
        // must never be the thing that 500s an admin page.
        return $state['has'] ? (int) $state['count'] : null;
    }
}
