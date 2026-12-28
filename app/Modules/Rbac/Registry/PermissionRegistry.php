<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Registry;

/**
 * Single source of truth for permissions + system role templates (design.md §15).
 * `rbac:sync` materializes permissions + platform roles from here; ProvisionSite
 * instantiates the tenant role templates per-site. Add capability = edit here.
 */
final class PermissionRegistry
{
    /** Platform scope sentinel — never a real site_id (identity starts at 1). */
    public const int PLATFORM_TEAM_ID = 0;

    public const string GUARD = 'web';

    /** @var list<string> tenant-scoped permissions (resource.action) */
    public const array TENANT_PERMISSIONS = [
        'entries.view',
        'entries.create',
        'entries.edit.own',
        'entries.edit.any',
        'entries.delete.own',
        'entries.delete.any',
        'entries.submit',
        'entries.review',
        'entries.approve',
        'entries.publish',
        'media.view',
        'media.upload',
        // Sending files to the Trash and taking them back out: «own» = only files this person
        // uploaded, not used anywhere, and back out only what they put in; «any» = every file.
        'media.delete.own',
        'media.delete.any',
        // Creating (and later renaming, moving or removing) media folders: only whoever runs the
        // website — moving files into a folder that exists stays with media.upload.
        'media.folders',
        // Deleting files in the Trash for good, one by one or all at once: only whoever runs the
        // website; anyone else's trashed files go by themselves after the retention period.
        'media.purge',
        'taxonomies.manage',
        'menus.manage',
        // Building, renaming, publishing, copying and deleting the website's reusable blocks (the
        // block library): one change shows on every page that uses the block. Placing a block in a
        // page or a menu needs no more than writing that page or menu.
        'blocks.manage',
        'forms.view',
        'forms.manage',
        // Downloading the files visitors send with a lead (a CV, a drawing): apart from reading the
        // lead, so a member who may only read leads does not take the files by default.
        'forms.files',
        'catalog.view',
        'catalog.manage',
        'settings.manage',
        // Reading the website's own activity log (who did what, support staff included) and taking its
        // file: only whoever runs the website by default.
        'activity.view',
        'users.invite',
        'users.manage',
        'roles.manage',
        'domains.view',
        'domains.manage',
        // Paying for the website and reading its orders and e-invoices («Thanh toán»): the customer's
        // money and the buyer's tax data, so only the website's owner holds it by default; the owner
        // can give it to someone else (an accountant) in «Nhóm quyền». The website's admin does not
        // take it with the rest (see ADMIN_EXCLUDED).
        'billing.manage',
    ];

    /**
     * Tenant permissions the `admin` template leaves out of "every tenant permission": they stay with
     * the owner unless the owner gives them away.
     *
     * @var list<string>
     */
    public const array ADMIN_EXCLUDED = ['billing.manage'];

    /** @var list<string> platform-scoped (Bảo Sơn operator) permissions */
    public const array PLATFORM_PERMISSIONS = [
        'platform.tenants.view',
        'platform.tenants.manage',
        'platform.sites.view',
        'platform.sites.manage',
        'platform.sites.impersonate',
        'platform.entitlements.manage',
        'platform.workflows.manage',
        'platform.site_types.manage',
        'platform.themes.manage',
        'platform.billing.manage',
        // Reading customers' orders, payments, billing accounts and e-invoices without changing them.
        'platform.billing.view',
        'platform.users.manage',
        'platform.audit.view',
        // The console's AI screen: changing the AI catalog, and reading what a staff group may read of it.
        'platform.ai.manage',
        'platform.ai.view',
        // Customers' requests for more AI words or images: reading, taking and closing them, one right for all three.
        'platform.ai.requests',
    ];

    /**
     * What holding a permission requires alongside it (INV-R5): acting on a resource means seeing
     * it. A custom role is normalized through {@see withImplied()} on save, so no role ever carries
     * `catalog.manage` without `catalog.view`. The shipped templates are already closed under this
     * map (PermissionCatalogTest) — a fork therefore normalizes to exactly its source.
     *
     * @var array<string, list<string>>
     */
    public const array IMPLIES = [
        'entries.create' => ['entries.view'],
        'entries.edit.own' => ['entries.view'],
        'entries.edit.any' => ['entries.view'],
        'entries.delete.own' => ['entries.view'],
        'entries.delete.any' => ['entries.view'],
        'entries.submit' => ['entries.view'],
        'entries.review' => ['entries.view'],
        'entries.approve' => ['entries.view'],
        'entries.publish' => ['entries.view'],
        'media.upload' => ['media.view'],
        'media.delete.own' => ['media.view'],
        'media.delete.any' => ['media.view'],
        'media.folders' => ['media.view'],
        // Purging acts on the Trash, and only those who may send files there see it. Implied
        // lists stay flat (withImplied() goes one level), so media.view is named here too.
        'media.purge' => ['media.delete.any', 'media.view'],
        'forms.manage' => ['forms.view'],
        'forms.files' => ['forms.view'],
        'catalog.manage' => ['catalog.view'],
        'domains.manage' => ['domains.view'],
    ];

    /**
     * @return list<string>
     */
    public static function permissions(): array
    {
        return [...self::TENANT_PERMISSIONS, ...self::PLATFORM_PERMISSIONS];
    }

    /**
     * Permissions that belong to another resource's module and group: the activity log comes with the
     * website's settings, not as a module of its own.
     *
     * @var array<string, string> first part of the name => the resource it belongs to
     */
    private const array BELONGS_TO = ['activity' => 'settings'];

    /** The resource a permission acts on (`entries.edit.own` → `entries`) — the module-ownership key. */
    public static function prefixOf(string $permission): string
    {
        $prefix = explode('.', $permission, 2)[0];

        return self::BELONGS_TO[$prefix] ?? $prefix;
    }

    /**
     * $permissions plus everything they imply, de-duplicated (one level is enough: implied
     * permissions imply nothing further).
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function withImplied(array $permissions): array
    {
        $closed = $permissions;
        foreach ($permissions as $permission) {
            array_push($closed, ...(self::IMPLIES[$permission] ?? []));
        }

        return array_values(array_unique($closed));
    }

    /**
     * Names a custom role may never take: every system role template and every platform role —
     * code resolves those by name (`assignRole('owner')`, the platform gate), so a look-alike
     * custom role would be read as the real one. Compared case-insensitively by the callers.
     *
     * @return list<string>
     */
    public static function reservedRoleNames(): array
    {
        return [...self::platformRoleNames(), ...array_keys(self::corporateRoleTemplates())];
    }

    /** The highest level a tenant template grants — nothing custom may sit at or above it. */
    public static function topTenantLevel(): int
    {
        return max(0, ...array_column(self::corporateRoleTemplates(), 'level'));
    }

    /**
     * Platform roles (site_id = PLATFORM_TEAM_ID). '*' resolves to every permission.
     *
     * @return array<string, array{level: int, permissions: list<string>|'*'}>
     */
    public static function platformRoles(): array
    {
        return [
            'super_admin' => ['level' => 100, 'permissions' => '*'],
            'support' => ['level' => 50, 'permissions' => [
                'platform.tenants.view', 'platform.sites.view', 'platform.audit.view', 'platform.sites.impersonate',
                'platform.billing.view', 'platform.ai.view', 'platform.ai.requests',
            ]],
            'billing' => ['level' => 40, 'permissions' => [
                'platform.billing.manage', 'platform.billing.view', 'platform.tenants.view', 'platform.ai.view',
                'platform.ai.requests',
            ]],
        ];
    }

    /**
     * The platform role names — the operator set that gates the platform plane. Derived from
     * platformRoles() so the login gate and EnsurePlatformAccess share one definition and can
     * never drift when a role is added or removed.
     *
     * @return list<string>
     */
    public static function platformRoleNames(): array
    {
        return array_keys(self::platformRoles());
    }

    /**
     * Tenant role templates for a site_type, instantiated per-site by ProvisionSite (team = site_id).
     * Keyed by site_type (design.md §15.2); GĐ1 ships only `corporate`. An unknown type yields an
     * empty set so a caller never silently inherits the wrong shape. '*' = every TENANT permission
     * (never platform permissions).
     *
     * @return array<string, array{level: int, permissions: list<string>|'*'}>
     */
    public static function tenantRoleTemplates(string $siteType): array
    {
        return match ($siteType) {
            'corporate' => self::corporateRoleTemplates(),
            default => [],
        };
    }

    /**
     * The `corporate` functional shape — the six baseline tenant roles (An Vinh = B2B cơ khí).
     *
     * @return array<string, array{level: int, permissions: list<string>|'*'}>
     */
    private static function corporateRoleTemplates(): array
    {
        return [
            'owner' => ['level' => 90, 'permissions' => '*'],
            'admin' => ['level' => 70, 'permissions' => array_values(array_diff(self::TENANT_PERMISSIONS, self::ADMIN_EXCLUDED))],
            'editor' => ['level' => 50, 'permissions' => [
                'entries.view', 'entries.create', 'entries.edit.any', 'entries.delete.any',
                'entries.submit', 'entries.review', 'entries.approve', 'entries.publish',
                'media.view', 'media.upload', 'media.delete.any',
                'taxonomies.manage', 'menus.manage', 'blocks.manage', 'forms.view', 'forms.manage', 'forms.files',
                'catalog.view', 'catalog.manage', 'domains.view',
            ]],
            'author' => ['level' => 30, 'permissions' => [
                'entries.view', 'entries.create', 'entries.edit.own', 'entries.delete.own',
                'entries.submit', 'media.view', 'media.upload', 'media.delete.own',
            ]],
            'contributor' => ['level' => 20, 'permissions' => [
                'entries.view', 'entries.create', 'entries.edit.own', 'entries.submit', 'media.view',
            ]],
            'viewer' => ['level' => 10, 'permissions' => [
                'entries.view', 'media.view', 'forms.view', 'catalog.view', 'domains.view',
            ]],
        ];
    }
}
