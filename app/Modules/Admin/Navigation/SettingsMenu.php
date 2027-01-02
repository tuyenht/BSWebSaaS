<?php

declare(strict_types=1);

namespace App\Modules\Admin\Navigation;

use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Settings\SiteChromeAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteOwner;
use App\Modules\Admin\Support\TenantMailer;
use App\Modules\Billing\Policies\CustomerBillingPolicy;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteSetting;
use App\Modules\Theme\Chrome\SiteVerification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;

/**
 * The settings sections the signed-in member may open, in the groups of the design board
 * («Khung quản trị», settings pane): Chung · Nội dung · Tiếp thị & Kết nối · Hệ thống · Nâng cao
 * (folded until opened), each item with its icon and its one-line description (the menu's search
 * also matches it). The member's own account («Tài khoản của tôi», with its «Bảo mật») is not
 * listed here: as on the board, the way in is the user-name menu in the top bar.
 * A screen of its own under a section (`sub`: that section's key) has no line in the column: a search there
 * shows it, also by the `words` people look for it with, and its section is marked while it is open.
 * The settings frame draws this list; the main menu's «Cài đặt» opens it through entryUrl().
 * Hiding an item is navigation only: every route carries its own `can:` check.
 */
final class SettingsMenu
{
    /** The address ending that opens the frame as the list of sections below 768px (admin-settings-nav.js). */
    public const LIST_HASH = '#settings-menu';

    /**
     * `$active` is the section the frame shows (its key): that section stays in the menu even where
     * the menu would leave it out, decided from the page and not from the request's route, which on
     * a Livewire round trip is the update endpoint.
     *
     * @return list<array{key: string, label: string, fold: bool, items: list<array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}>}>
     */
    public static function groups(string $active = ''): array
    {
        $groups = AdminPlane::isPlatform() ? self::platform() : self::site($active);

        return self::markUnconfigured(array_values(array_filter($groups, static fn (array $group): bool => $group['items'] !== [])));
    }

    /**
     * Every section the member may open, in menu order, without the «Chưa cấu hình» dots (nothing read
     * past the rights): what the admin search matches its words against.
     *
     * @return list<array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}>
     */
    public static function sections(): array
    {
        $groups = AdminPlane::isPlatform() ? self::platform() : self::site('');

        return array_merge([], ...array_column($groups, 'items'));
    }

    /**
     * The board's orange dot («Chưa cấu hình») on a section that still needs setting up: Email while
     * no mail can leave (no sender of the site's own and none from the platform), «Email hệ thống»
     * while the platform has no sender, Tích hợp & Theo dõi while no service is on with a valid code.
     * Each is read only when its item is in the menu.
     *
     * @param  list<array{key: string, label: string, fold: bool, items: list<array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}>}>  $groups
     * @return list<array{key: string, label: string, fold: bool, items: list<array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}>}>
     */
    private static function markUnconfigured(array $groups): array
    {
        $shown = array_column(array_merge([], ...array_column($groups, 'items')), 'key');
        $mailer = app(TenantMailer::class);
        $pending = [];
        if (in_array('system-email', $shown, true) && ! $mailer->canSendWith(null)) {
            $pending[] = 'system-email';
        }
        $site = array_values(array_intersect(['email', 'integrations'], $shown));
        if ($site !== []) {
            // the site's two rows in one read; the platform's sender only when the site has none that works
            $rows = SiteSetting::query()->select(['group_name', 'key', 'value'])
                ->where(fn (Builder $q) => $q->where(fn (Builder $r) => $r->where('group_name', 'email')->where('key', 'config'))
                    ->orWhere(fn (Builder $r) => $r->where('group_name', 'storefront')->where('key', 'verification')))
                ->get()->keyBy('group_name');
            /** @var mixed $stored */
            $stored = $rows->get('email')?->getAttribute('value');
            /** @var array<string, mixed>|null $own a stored scalar counts as nothing set up */
            $own = is_array($stored) ? $stored : null;
            if (in_array('email', $site, true) && ! $mailer->canSendWith($own)) {
                $pending[] = 'email';
            }
            if (in_array('integrations', $site, true) && SiteVerification::tags($rows->get('storefront')?->value) === []) {
                $pending[] = 'integrations';
            }
        }
        if ($pending === []) {
            return $groups;
        }

        foreach ($groups as &$group) {
            foreach ($group['items'] as &$item) {
                $item['dot'] = in_array($item['key'], $pending, true);
            }
            unset($item);
        }
        unset($group);

        return $groups;
    }

    /**
     * Where the main menu's «Cài đặt» (and /admin/settings) leads: the first site-wide section,
     * opened on phones as the list of sections (LIST_HASH); a member who manages no site-wide
     * setting goes to Tên miền when that is theirs to read, else to «Thanh toán & hóa đơn» when the
     * menu lists it for them, else to their own «Bảo mật».
     */
    public static function entryUrl(bool $manage, bool $domains): string
    {
        if ($manage && Route::has('admin.settings.general')) {
            return route('admin.settings.general').self::LIST_HASH;
        }
        if ($domains && Route::has('admin.settings.domains')) {
            return route('admin.settings.domains');
        }
        if (self::billing() && Route::has('admin.billing.index')) {
            return route('admin.billing.index');
        }

        return AdminPlane::route('account', ['tab' => 'security']);
    }

    /** entryUrl() for the signed-in member (the /admin/settings address). */
    public static function entryUrlForMember(): string
    {
        return self::entryUrl(
            Gate::allows('settings.manage'),
            Gate::allows('domains.view') && in_array('domains', app(Entitlement::class)->entitledModuleKeys(), true),
        );
    }

    /**
     * @return list<array{key: string, label: string, fold: bool, items: list<array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}>}>
     */
    private static function platform(): array
    {
        return [
            self::group('platform', [
                self::item('system-info', 'platform.settings.general', 'admin.system_info', 'ri-information-2'),
                self::item('branding', 'platform.settings.branding', 'admin.system_branding', 'ri-palette'),
            ]),
            self::group('ops', [
                self::item('system-email', 'platform.settings.email', 'admin.system_email', 'ri-mail-send'),
                self::item('system-social', 'platform.settings.social', 'admin.system_social', 'ri-shield-user'),
            ]),
            self::group('advanced', [
                self::item('login-security', 'platform.settings.security', 'admin.system_login_security', 'ri-lock-2'),
            ], fold: true),
        ];
    }

    /**
     * @return list<array{key: string, label: string, fold: bool, items: list<array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}>}>
     */
    private static function site(string $active): array
    {
        $groups = [];

        // Site-wide settings only for holders of `settings.manage` (owner/admin/super_admin).
        $manage = Gate::allows('settings.manage');
        // Tên miền reads with domains.view alone (changes need domains.manage on the page), on a site
        // entitled to its own domains — entitlement before RBAC, as the main menu does. The page itself
        // refuses a site that is not entitled, so there it is not asked twice.
        $domains = Gate::allows('domains.view') && ($active === 'domains'
            || in_array('domains', app(Entitlement::class)->entitledModuleKeys(), true));
        // Bảo mật & Nâng cao is in the menu for the owner only (maintenance and the other switches
        // only the owner changes); another holder of settings.manage who opens the address reads it.
        $advanced = $manage && ($active === 'advanced' || SiteOwner::is(auth()->user()));

        // Đầu trang & chân trang is for the platform's super admins, support sessions of theirs included,
        // until it is redesigned for customers; the page refuses everyone else.
        $chrome = app(SiteChromeAccess::class)->allowed();

        // Thanh toán & hóa đơn: the page itself opens for any member and tells whom to ask, so it stays while
        // it is open.
        $billing = $active === 'billing' || self::billing();

        $groups[] = self::group('general', $manage ? [
            self::item('general', 'admin.settings.general', 'admin.gs.title', 'ri-information-2'),
            self::item('places', 'admin.settings.places', 'admin.places.title', 'ri-building-4', sub: 'general'),
            $chrome ? self::item('chrome', 'admin.settings.chrome', 'admin.chrome.title', 'ri-layout-top-2') : null,
            self::item('appearance', 'admin.settings.appearance', 'admin.website_look', 'ri-palette'),
            self::item('admin-ui', 'admin.settings.admin-ui', 'admin.admin_ui', 'ri-layout-4'),
            self::item('langs', 'admin.settings.languages', 'admin.lng.title', 'ri-translate-2'),
        ] : []);
        // Văn phong thương hiệu while the website may have AI write its posts; the page itself stays while it is
        // open, so that what is stored can be deleted. The refusal asks the switch first, without a query.
        $voice = $manage && ($active === 'ai-voice' || app(AiPostDrafts::class)->siteRefusal() === null);

        $groups[] = self::group('content', $manage ? [
            self::item('permalinks', 'admin.settings.permalinks', 'admin.pl.title', 'ri-links'),
            self::item('catalog', 'admin.settings.catalog', 'admin.catalog_settings', 'ri-box-3'),
            $voice ? self::item('ai-voice', 'admin.settings.ai-voice', 'admin.voice.title', 'ri-quill-pen') : null,
        ] : []);
        $groups[] = self::group('marketing', $manage ? [
            self::item('seo', 'admin.settings.seo', 'admin.seoset.title', 'ri-search-eye'),
            self::item('redirects', 'admin.settings.redirects', 'admin.rd.title', 'ri-route'),
            self::item('integrations', 'admin.settings.integrations', 'admin.int.title', 'ri-plug-2'),
            self::item('floating', 'admin.settings.floating-contact', 'admin.fc.title', 'ri-customer-service-2'),
        ] : []);
        $groups[] = self::group('system', [
            $domains ? self::item('domains', 'admin.settings.domains', 'admin.domains', 'ri-global') : null,
            $manage ? self::item('email', 'admin.settings.email', 'admin.email_settings', 'ri-mail-send') : null,
            $manage ? self::item('social', 'admin.settings.social', 'admin.social_login', 'ri-shield-user') : null,
            $manage ? self::item('quota', 'admin.settings.plan-usage', 'admin.pu.title', 'ri-sparkling-2') : null,
            $billing ? self::item('billing', 'admin.billing.index', 'admin.bl.title', 'ri-bank-card') : null,
        ]);
        $groups[] = self::group('advanced', [
            $advanced ? self::item('advanced', 'admin.settings.advanced', 'admin.adv.title', 'ri-lock-2') : null,
            // Dữ liệu & Phục hồi: only for who may take the content or the library out; the page tells another
            // holder of settings.manage what is missing.
            $manage && self::export() ? self::item('backup', 'admin.settings.backup', 'site_export.screen.title', 'ri-history') : null,
        ], fold: true);

        return $groups;
    }

    /** Whether «Dữ liệu & Phục hồi» is listed: for who may take out the library, or the content, which a member limited to some categories may not. */
    private static function export(): bool
    {
        $user = auth()->user();

        return $user instanceof User && (Gate::check(SiteExportAccess::LIBRARY_PERMISSIONS)
            || (Gate::check(SiteExportAccess::PERMISSIONS) && ! app(SiteExportAccess::class)->limited($user)));
    }

    /**
     * Whether «Thanh toán & hóa đơn» is listed: for who may read what the website pays, once there is something
     * to pay (an order, or customers may open one); never on the console, which has no website. The member's
     * permissions, already read for this page, are asked first: only who holds this one costs a query.
     */
    private static function billing(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(CurrentSite::class)->hasId() && $user->can(CustomerBillingPolicy::PERMISSION)
            && app(CustomerBilling::class)->onMenu($user);
    }

    /**
     * @param  list<array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}|null>  $items
     * @return array{key: string, label: string, fold: bool, items: list<array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}>}
     */
    private static function group(string $key, array $items, bool $fold = false): array
    {
        return ['key' => $key, 'label' => __('admin.set.g.'.$key), 'fold' => $fold, 'items' => array_values(array_filter($items))];
    }

    /**
     * An item whose route exists (a section not built on this install is left out).
     *
     * @return array{key: string, route: string, label: string, icon: string, desc: string, dot: bool, sub: string, words: string}|null
     */
    private static function item(string $key, string $route, string $labelKey, string $icon, string $sub = ''): ?array
    {
        if (! Route::has($route)) {
            return null;
        }

        return [
            'key' => $key,
            'route' => $route,
            'label' => __($labelKey),
            'icon' => $icon,
            'desc' => Lang::has('admin.set.sd.'.$key) ? __('admin.set.sd.'.$key) : '',
            'dot' => false,
            'sub' => $sub,
            'words' => Lang::has('admin.set.kw.'.$key) ? __('admin.set.kw.'.$key) : '',
        ];
    }
}
