<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Registry;

/**
 * Source of truth for the admin-nav modules (design.md §15.2, catalog B1). Each module is a
 * key (snake_case, D7) + label in the four admin languages + an optional permission_prefix that MUST resolve to a
 * real permission in PermissionRegistry (no orphan gates) + sort order + icon + a needs_tier3 flag.
 *
 * `route` = the admin route a feature module links to — null for content slots (AdminNav fills
 * those from content_sections) and for not-yet-built modules (they stay hidden until a real route
 * exists). `nav_permission` = the nav-visibility gate (null = always visible); kept separate from
 * `permission_prefix` (the content {prefix}.view convention) because e.g. Users gates the nav on
 * `users.manage`. AdminNav (design.md §15.2) intersects this with site entitlement + RBAC.
 */
final class ModuleCatalog
{
    /**
     * @return list<array{key: string, label: array{vi: string, en: string, ja: string, zh: string}, permission_prefix: string|null, route: string|null, nav_permission: string|null, sort_order: int, icon: string, needs_tier3: bool}>
     */
    public static function all(): array
    {
        return [
            ['key' => 'dashboard', 'label' => ['vi' => 'Bảng điều khiển', 'en' => 'Dashboard', 'ja' => 'ダッシュボード', 'zh' => '概览'], 'permission_prefix' => null, 'route' => 'admin.dashboard', 'nav_permission' => null, 'sort_order' => 0, 'icon' => 'dashboard', 'needs_tier3' => false],
            ['key' => 'pages', 'label' => ['vi' => 'Trang', 'en' => 'Pages', 'ja' => 'ページ', 'zh' => '页面'], 'permission_prefix' => 'entries', 'route' => null, 'nav_permission' => null, 'sort_order' => 1, 'icon' => 'file', 'needs_tier3' => false],
            ['key' => 'posts', 'label' => ['vi' => 'Bài viết', 'en' => 'Posts', 'ja' => '投稿', 'zh' => '文章'], 'permission_prefix' => 'entries', 'route' => null, 'nav_permission' => null, 'sort_order' => 2, 'icon' => 'file-text', 'needs_tier3' => false],
            ['key' => 'catalog', 'label' => ['vi' => 'Sản phẩm', 'en' => 'Products', 'ja' => '製品', 'zh' => '产品'], 'permission_prefix' => 'catalog', 'route' => 'admin.catalog.index', 'nav_permission' => 'catalog.view', 'sort_order' => 3, 'icon' => 'cube', 'needs_tier3' => false],
            ['key' => 'media', 'label' => ['vi' => 'Thư viện', 'en' => 'Media', 'ja' => 'メディア', 'zh' => '媒体库'], 'permission_prefix' => 'media', 'route' => 'admin.media.index', 'nav_permission' => 'media.view', 'sort_order' => 3, 'icon' => 'image', 'needs_tier3' => true],
            ['key' => 'contacts', 'label' => ['vi' => 'Liên hệ', 'en' => 'Contacts', 'ja' => 'お問い合わせ', 'zh' => '联系'], 'permission_prefix' => 'forms', 'route' => 'admin.forms.index', 'nav_permission' => 'forms.view', 'sort_order' => 4, 'icon' => 'mail', 'needs_tier3' => false],
            ['key' => 'menus', 'label' => ['vi' => 'Menu', 'en' => 'Menus', 'ja' => 'メニュー', 'zh' => '菜单'], 'permission_prefix' => 'menus', 'route' => null, 'nav_permission' => null, 'sort_order' => 5, 'icon' => 'menu', 'needs_tier3' => false],
            // taxonomies/domains own `taxonomies.manage` / `domains.view|manage` so those permissions
            // fall inside a site's role ceiling (INV-R1); taxonomies stays hidden (route null) until
            // its screen ships. Domains is a page under Settings, seen with `domains.view`.
            ['key' => 'taxonomies', 'label' => ['vi' => 'Chuyên mục', 'en' => 'Categories', 'ja' => 'カテゴリ', 'zh' => '分类'], 'permission_prefix' => 'taxonomies', 'route' => null, 'nav_permission' => null, 'sort_order' => 5, 'icon' => 'folder', 'needs_tier3' => false],
            // blocks owns `blocks.manage` (the reusable block library); hidden (route null) until its
            // screen ships.
            ['key' => 'blocks', 'label' => ['vi' => 'Thư viện khối', 'en' => 'Block library', 'ja' => 'ブロックライブラリ', 'zh' => '共享区块'], 'permission_prefix' => 'blocks', 'route' => null, 'nav_permission' => null, 'sort_order' => 5, 'icon' => 'layout', 'needs_tier3' => false],
            ['key' => 'banners', 'label' => ['vi' => 'Banner', 'en' => 'Banners', 'ja' => 'バナー', 'zh' => '横幅'], 'permission_prefix' => null, 'route' => null, 'nav_permission' => null, 'sort_order' => 6, 'icon' => 'megaphone', 'needs_tier3' => false],
            ['key' => 'users', 'label' => ['vi' => 'Thành viên', 'en' => 'Members', 'ja' => 'メンバー', 'zh' => '成员'], 'permission_prefix' => 'users', 'route' => 'admin.users.index', 'nav_permission' => 'users.manage', 'sort_order' => 7, 'icon' => 'users', 'needs_tier3' => false],
            ['key' => 'roles', 'label' => ['vi' => 'Nhóm quyền', 'en' => 'Roles', 'ja' => '権限グループ', 'zh' => '权限组'], 'permission_prefix' => 'roles', 'route' => 'admin.roles.index', 'nav_permission' => 'roles.manage', 'sort_order' => 8, 'icon' => 'shield', 'needs_tier3' => false],
            ['key' => 'settings', 'label' => ['vi' => 'Cài đặt', 'en' => 'Settings', 'ja' => '設定', 'zh' => '设置'], 'permission_prefix' => 'settings', 'route' => 'admin.settings', 'nav_permission' => null, 'sort_order' => 9, 'icon' => 'settings', 'needs_tier3' => false],
            ['key' => 'domains', 'label' => ['vi' => 'Tên miền', 'en' => 'Domains', 'ja' => 'ドメイン', 'zh' => '域名'], 'permission_prefix' => 'domains', 'route' => 'admin.settings.domains', 'nav_permission' => 'domains.view', 'sort_order' => 9, 'icon' => 'ri-global', 'needs_tier3' => false],
            // billing owns `billing.manage` (paying for the website, its orders and e-invoices) so the
            // permission falls inside a site's role ceiling; hidden (route null) until its screen ships.
            ['key' => 'billing', 'label' => ['vi' => 'Thanh toán', 'en' => 'Billing', 'ja' => '支払い', 'zh' => '付款'], 'permission_prefix' => 'billing', 'route' => null, 'nav_permission' => null, 'sort_order' => 9, 'icon' => 'credit-card', 'needs_tier3' => false],
            ['key' => 'trash', 'label' => ['vi' => 'Thùng rác', 'en' => 'Trash', 'ja' => 'ゴミ箱', 'zh' => '回收站'], 'permission_prefix' => 'entries', 'route' => null, 'nav_permission' => null, 'sort_order' => 10, 'icon' => 'trash', 'needs_tier3' => false],
            ['key' => 'profile', 'label' => ['vi' => 'Hồ sơ', 'en' => 'Profile', 'ja' => 'プロフィール', 'zh' => '个人资料'], 'permission_prefix' => null, 'route' => null, 'nav_permission' => null, 'sort_order' => 11, 'icon' => 'user', 'needs_tier3' => false],
        ];
    }

    /**
     * The module key set a site_type grants (design.md §15.2 — site_modules overrides add on top).
     * GĐ1: `corporate` carries the full catalog. Unknown type → empty.
     *
     * @return list<string>
     */
    public static function modulesFor(string $siteType): array
    {
        return match ($siteType) {
            'corporate' => array_column(self::all(), 'key'),
            default => [],
        };
    }
}
