<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\AssignRole;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleCeiling;
use App\Modules\Rbac\Support\RoleHierarchyGuard;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/*
 * Tầng-2 spine — the role.level grant≤self guard. Escalation invariant (design.md §15.1/§15.3, §2):
 * an actor may grant a role only if it is STRICTLY BELOW their own level AND its permissions are a
 * subset of theirs, within their own site team (= site_id). role.level was inert (stored, never
 * compared) — this is its first enforcement. Every user-facing grant routes through AssignRole.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
});

/** Materialize a tenant role template (canonical level + perms) inside $site's team. */
function templateRole(int $site, string $name): Role
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $perms = $tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions'];

    return app(Tenancy::class)->enter($site, function () use ($name, $tpl, $perms): Spatie\Permission\Contracts\Role {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($perms);

        return $role;
    });
}

/** A fresh user carrying the named role template in $site. */
function userWithRole(int $site, string $name): User
{
    $role = templateRole($site, $name);
    $user = User::factory()->create();
    app(Tenancy::class)->enter($site, fn () => $user->assignRole($role));

    return $user;
}

it('lets owner grant a strictly-lower role (editor)', function (): void {
    $owner = userWithRole(1, 'owner');
    $editor = templateRole(1, 'editor');

    $granted = app(Tenancy::class)->enter(1, function () use ($owner, $editor): true {
        app(RoleHierarchyGuard::class)->assertCanGrant($owner->fresh(), $editor);

        return true;
    });

    expect($granted)->toBeTrue();
});

it('rejects granting a higher-level role (editor → admin = escalation)', function (): void {
    $editor = userWithRole(1, 'editor');
    $admin = templateRole(1, 'admin');

    app(Tenancy::class)->enter(1, fn () => app(RoleHierarchyGuard::class)->assertCanGrant($editor->fresh(), $admin));
})->throws(AuthorizationException::class);

it('rejects granting a same-level role (strict-lower: editor → editor)', function (): void {
    $editor = userWithRole(1, 'editor');
    $peer = templateRole(1, 'editor');

    app(Tenancy::class)->enter(1, fn () => app(RoleHierarchyGuard::class)->assertCanGrant($editor->fresh(), $peer));
})->throws(AuthorizationException::class);

it('rejects granting permissions the actor does not hold (perms-subset)', function (): void {
    $editor = userWithRole(1, 'editor'); // editor template lacks users.manage

    // A role LOWER in level (40 < 50) but carrying a permission the editor does not hold.
    $privileged = app(Tenancy::class)->enter(1, function (): Spatie\Permission\Contracts\Role {
        $role = Role::findOrCreate('site_manager', PermissionRegistry::GUARD);
        $role->forceFill(['level' => 40, 'is_system' => true])->save();
        $role->syncPermissions(['users.manage']);

        return $role;
    });

    app(Tenancy::class)->enter(1, fn () => app(RoleHierarchyGuard::class)->assertCanGrant($editor->fresh(), $privileged));
})->throws(AuthorizationException::class);

it('exposes only strictly-lower, perms-subset roles via assignableRoles (visibility)', function (): void {
    $editor = userWithRole(1, 'editor');
    templateRole(1, 'admin');   // level 70 — above
    templateRole(1, 'owner');   // level 90 — above
    templateRole(1, 'viewer');  // level 10 — below, perms ⊆ editor

    $names = app(Tenancy::class)->enter(1, fn () => app(RoleHierarchyGuard::class)->assignableRoles($editor->fresh())->pluck('name'));

    expect($names)->toContain('viewer')
        ->not->toContain('admin')
        ->not->toContain('owner')
        ->not->toContain('editor'); // same level excluded
});

it('rejects granting a role that belongs to another site team', function (): void {
    $owner1 = userWithRole(1, 'owner');     // high level, but...
    $editorSite2 = templateRole(2, 'editor'); // ...this role lives in site 2

    app(Tenancy::class)->enter(1, fn () => app(RoleHierarchyGuard::class)->assertCanGrant($owner1->fresh(), $editorSite2));
})->throws(AuthorizationException::class);

it('refuses a platform super_admin with no role on the site a grant of the site\'s roles', function (): void {
    $super = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $super->assignRole('super_admin'));
    $owner = templateRole(1, 'owner');

    expect(fn () => app(Tenancy::class)->enter(1, fn () => app(RoleHierarchyGuard::class)->assertCanGrant($super->fresh(), $owner)))
        ->toThrow(AuthorizationException::class, __('admin.staff.locked'));
});

it('ranks a platform super_admin above the other platform roles', function (): void {
    $super = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $super->assignRole('super_admin'));
    $support = app(PlatformAccess::class)->onPlatform(fn () => Role::query()->withoutGlobalScopes()->where('site_id', 0)->where('name', 'support')->firstOrFail());

    app(PlatformAccess::class)->onPlatform(fn () => app(RoleHierarchyGuard::class)->assertCanGrant($super->fresh(), $support));

    expect(true)->toBeTrue();
});

it('measures a platform super_admin who is a member of the site by that membership', function (): void {
    $super = userWithRole(1, 'editor');
    app(PlatformAccess::class)->onPlatform(fn () => $super->assignRole('super_admin'));
    $viewer = templateRole(1, 'viewer');
    $owner = templateRole(1, 'owner');

    $names = app(Tenancy::class)->enter(1, function () use ($super, $viewer): array {
        app(RoleHierarchyGuard::class)->assertCanGrant($super->fresh(), $viewer);

        return app(RoleHierarchyGuard::class)->assignableRoles($super->fresh())->pluck('name')->all();
    });

    expect($names)->not->toContain('owner')->not->toContain('editor')
        ->and(fn () => app(Tenancy::class)->enter(1, fn () => app(RoleHierarchyGuard::class)->assertCanGrant($super->fresh(), $owner)))
        ->toThrow(AuthorizationException::class);
});

it('AssignRole grants the role through the guard and writes an audit trail', function (): void {
    $owner = userWithRole(1, 'owner');
    $target = User::factory()->create();
    $editor = templateRole(1, 'editor');

    app(Tenancy::class)->enter(1, fn () => app(AssignRole::class)->handle($owner->fresh(), $target, $editor));

    $assigned = app(Tenancy::class)->enter(1, fn () => $target->fresh()->hasRole('editor'));

    expect($assigned)->toBeTrue()
        ->and(AuditLog::query()->where('action', 'rbac.role.assigned')->exists())->toBeTrue();
});

it('refuses, without an error, a role carrying a permission newer than the cached catalog', function (): void {
    $owner = userWithRole(1, 'owner');
    $editor = templateRole(1, 'editor');
    app(PermissionRegistrar::class)->getPermissions(); // this worker's catalog, loaded once

    // rbac:sync on another process adds a permission and gives it to the editor; this worker has not reloaded
    $id = DB::connection('pgsql_admin')->table('permissions')
        ->insertGetId(['name' => 'later.permission', 'guard_name' => PermissionRegistry::GUARD, 'created_at' => now(), 'updated_at' => now()]);
    DB::connection('pgsql_admin')->table('role_has_permissions')->insert(['permission_id' => $id, 'role_id' => $editor->id]);

    app(Tenancy::class)->enter(1, fn () => expect(fn () => app(RoleHierarchyGuard::class)->assertCanGrant($owner->fresh(), $editor->fresh()))
        ->toThrow(AuthorizationException::class));
});

it('treats a permission the code has but the catalog does not yet (before rbac:sync) as not held in the role editor', function (): void {
    $owner = userWithRole(1, 'owner');
    // the release is live, rbac:sync has not run yet: billing.manage is in the code (the site's ceiling) only
    DB::connection('pgsql_admin')->table('permissions')->where('name', 'billing.manage')->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        // a site entitled to the billing module (every corporate site) has it in its ceiling
        $grantable = app(RoleCeiling::class)->grantableBy($owner->fresh() ?? $owner, ['entries.view', 'billing.manage']);

        expect($grantable)->toBe(['entries.view']);
    });
});
