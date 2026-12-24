<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Roles\Index;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Actions\UpdateCustomRole;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Exceptions\RoleChangeRejectedException;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Việc dọn dẹp còn làm được» under the roles screen's locked card (board «Nhóm quyền»): on a website
 * whose plan has no roles module, its owner still takes permissions away from a role of the site's own
 * and deletes it, and nothing else; everyone else has the card alone.
 */

const ROLE_CLEAN_UP_NAME = 'Duyệt tin';

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['app.debug' => false]);
    roleCleanUpModule(true, 'pages');   // the entries permissions belong to a module of the plan
});

/** A fresh user holding the corporate role template $name on site 1. */
function roleCleanUpUser(string $name): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($name, $tpl, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        $user->assignRole($role);
    });

    return $user;
}

/** @param  list<string>  $permissions */
function roleCleanUpRole(array $permissions = ['entries.view', 'entries.review', 'entries.approve'], string $name = ROLE_CLEAN_UP_NAME, int $level = 40, int $site = 1): void
{
    app(Tenancy::class)->enter($site, function () use ($permissions, $name, $level): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $level, 'is_system' => false])->save();
        $role->syncPermissions($permissions);
    });
}

function roleCleanUpModule(bool $on, string $module = 'roles'): void
{
    DB::connection('pgsql_admin')->table('site_modules')->upsert(
        [['site_id' => 1, 'module_key' => $module, 'enabled' => $on, 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'module_key'],
        ['enabled'],
    );
    app()->forgetInstance(Entitlement::class);
}

/** @return array{name: string, level: int, permissions: list<string>}|null the role as stored on the current site */
function roleCleanUpStored(string $name = ROLE_CLEAN_UP_NAME): ?array
{
    $role = Role::query()->where('site_id', 1)->where('name', $name)->first();

    return $role instanceof Role ? ['name' => $role->name, 'level' => $role->level, 'permissions' => $role->permissions()->orderBy('name')->pluck('name')->all()] : null;
}

function roleCleanUpPage(User $user): Testable
{
    return Livewire::actingAs($user->fresh())->test(Index::class);
}

/** Support staff signed in as $member on site 1, for the requests that follow. */
function roleCleanUpSupport(User $member): void
{
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    app()->rebinding('request', function ($app, Request $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    app(SupportSession::class)->start(User::factory()->create(), $member, 1, 'Hỗ trợ kiểm tra lỗi', now()->addMinutes(30));
}

it('lists for the owner each role of the site’s own with its two ways out, or the reason', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();
    roleCleanUpRole(['entries.view'], 'Nhóm ngang cấp', 90);

    $this->actingAs($owner)->withSession(['locale' => 'vi'])->get('http://a.test/admin/roles')->assertOk()
        ->assertSee('data-state="plan"', false)->assertSee('Việc dọn dẹp còn làm được')
        ->assertSeeInOrder(['Nhóm ngang cấp', 'Nhóm này ngang hoặc cao hơn cấp của bạn.', ROLE_CLEAN_UP_NAME, '0 thành viên', 'Bớt quyền của nhóm Duyệt tin', 'Xóa nhóm Duyệt tin'])
        ->assertDontSee('Bớt quyền của nhóm Nhóm ngang cấp')
        ->assertDontSee(__('admin.roles.create'))->assertDontSee('copyRole', false)->assertDontSee('newRole', false);
});

it('says there is nothing to tidy up on a website without roles of its own', function (): void {
    $this->actingAs(roleCleanUpUser('owner'))->withSession(['locale' => 'vi'])->get('http://a.test/admin/roles')->assertOk()
        ->assertSee('Website không có nhóm tự tạo nào — không còn gì cần dọn.');
});

it('gives everyone but the owner the card alone, support staff signed in as them included', function (): void {
    $owner = roleCleanUpUser('owner');
    $admin = roleCleanUpUser('admin');
    roleCleanUpRole();

    app(Tenancy::class)->enter(1, function () use ($owner, $admin): void {
        $page = roleCleanUpPage($admin)->assertSeeHtml('data-state="plan"')->assertDontSee(ROLE_CLEAN_UP_NAME)->assertDontSeeHtml('roles-clean-h');
        foreach (['openTrim', 'askDelete'] as $method) {
            (clone $page)->call($method, ROLE_CLEAN_UP_NAME)->assertForbidden();
        }

        $trim = roleCleanUpPage($owner)->call('openTrim', ROLE_CLEAN_UP_NAME)->call('toggle', 'entries.approve');
        roleCleanUpSupport($owner);
        $trim->call('save')->assertForbidden();
        roleCleanUpPage($owner)->assertDontSee(ROLE_CLEAN_UP_NAME)->assertDontSeeHtml('roles-clean-h');
        expect(roleCleanUpStored()['permissions'])->toContain('entries.approve');
    });
});

it('takes permissions away and leaves the name and the level, on record', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        roleCleanUpPage($owner)->call('openTrim', ROLE_CLEAN_UP_NAME)
            ->assertSee('Bớt quyền: Duyệt tin')->assertSee(__('admin.roles.trim_desc'))
            ->assertSeeHtml('readonly aria-readonly="true"')->assertSee('Không đổi tên khi bớt quyền.')->assertDontSee(__('admin.roles.name_hint'))
            ->assertDontSeeHtml('wire:click="pickLevel')->assertViewHas('editor', fn (array $editor): bool => array_column($editor['levels'], 'level') === [40])
            ->assertSee('Vị trí cấp giữ nguyên khi bớt quyền. Gói hiện tại không gồm mục này nên chỉ bỏ bớt quyền được.')
            ->call('toggle', 'entries.approve')->call('save')->assertOk()
            ->assertSet('mode', '')->assertSet('trim', false)->assertSeeHtml('roles-clean-h');
        expect(roleCleanUpStored())->toBe(['name' => ROLE_CLEAN_UP_NAME, 'level' => 40, 'permissions' => ['entries.review', 'entries.view']]);
        $meta = json_decode((string) DB::table('audit_logs')->where('action', 'rbac.role.updated')->value('meta'), true);
        expect($meta['removed'])->toBe(['entries.approve'])->and($meta['added'])->toBe([]);
    });
});

it('ticks nothing in that editor, one by one or a whole area, and says why', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $page = roleCleanUpPage($owner)->call('openTrim', ROLE_CLEAN_UP_NAME);
        foreach ([['toggle', 'entries.publish'], ['toggleArea', 'entries']] as [$method, $arg]) {
            $next = (clone $page)->call($method, $arg)->assertSee('Gói hiện tại không gồm mục này nên chỉ bỏ bớt quyền được, không thêm quyền.');
            expect($next->get('sel'))->toBe($page->get('sel'));
        }
        foreach (['name' => 'Tên khác', 'mode' => 'moi', 'role' => 'editor'] as $property => $value) {
            (clone $page)->set($property, $value)->assertForbidden();
        }
        (clone $page)->call('pickLevel', 60)->assertForbidden();
    });
});

it('keeps only what the role holds as it is stored: anything more is refused and nothing is written', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $before = roleCleanUpStored();
        $role = Role::findByName(ROLE_CLEAN_UP_NAME, PermissionRegistry::GUARD);
        expect(fn () => app(UpdateCustomRole::class)->takeAway($owner->fresh(), $role, ['entries.view', 'entries.publish']))
            ->toThrow(RoleChangeRejectedException::class, 'only_removes');
        expect(roleCleanUpStored())->toBe($before);

        // $role still has in memory what someone else took away meanwhile: the stored set decides
        $role->load('permissions');
        Role::findByName(ROLE_CLEAN_UP_NAME, PermissionRegistry::GUARD)->syncPermissions(['entries.view']);
        expect(fn () => app(UpdateCustomRole::class)->takeAway($owner->fresh(), $role, ['entries.view', 'entries.approve']))
            ->toThrow(RoleChangeRejectedException::class, 'only_removes');
        expect(roleCleanUpStored()['permissions'])->toBe(['entries.view']);
    });
    // a role kept without what one of its permissions implies does not gain it
    roleCleanUpRole(['entries.review', 'entries.approve'], 'Thiếu quyền xem');
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        app(UpdateCustomRole::class)->takeAway($owner->fresh(), Role::findByName('Thiếu quyền xem', PermissionRegistry::GUARD), ['entries.review']);
        expect(roleCleanUpStored('Thiếu quyền xem')['permissions'])->toBe(['entries.review']);
    });
});

it('drops with the save what belongs to an area the plan has switched off, and says so before it', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpModule(false, 'contacts');
    roleCleanUpRole(['entries.view', 'entries.review', 'forms.view']);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        roleCleanUpPage($owner)->call('openTrim', ROLE_CLEAN_UP_NAME)
            ->assertViewHas('editor', fn (array $editor): bool => $editor['pv']['drop'] === __('admin.members.perm.forms.view') && $editor['pv']['rem'] === '')
            ->assertSee(__('admin.roles.pv_drop_text', ['list' => __('admin.members.perm.forms.view')]))
            ->call('toggle', 'entries.review')
            ->assertViewHas('editor', fn (array $editor): bool => $editor['pv']['drop'] === __('admin.members.perm.forms.view') && $editor['pv']['rem'] === __('admin.members.perm.entries.review'))
            ->call('save')->assertOk()->assertSet('trim', false);
        expect(roleCleanUpStored()['permissions'])->toBe(['entries.view']);
        $meta = json_decode((string) DB::table('audit_logs')->where('action', 'rbac.role.updated')->value('meta'), true);
        expect($meta['removed'])->toEqualCanonicalizing(['entries.review', 'forms.view'])->and($meta['added'])->toBe([]);
    });
});

it('takes nothing from a system role, a role at the owner’s level or a role of another website', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpUser('viewer');
    roleCleanUpRole(['entries.view', 'entries.review'], 'Nhóm ngang cấp', 90);
    roleCleanUpRole(['entries.view', 'entries.review'], 'Nhóm website khác', 40, 2);
    $foreign = app(Tenancy::class)->enter(2, fn (): Role => Role::findByName('Nhóm website khác', PermissionRegistry::GUARD));

    app(Tenancy::class)->enter(1, function () use ($owner, $foreign): void {
        $page = roleCleanUpPage($owner)->assertDontSee('Nhóm website khác');
        (clone $page)->call('openTrim', 'viewer')->assertForbidden();
        (clone $page)->call('askDelete', 'viewer')->assertForbidden();
        foreach (['Nhóm ngang cấp', 'Nhóm website khác'] as $name) {
            (clone $page)->call('openTrim', $name)->assertSet('mode', '')->assertSet('toastTone', 'error');
            (clone $page)->call('askDelete', $name)->assertSet('ask', '')->assertSet('toastTone', 'error');
        }
        foreach ([Role::findByName('Nhóm ngang cấp', PermissionRegistry::GUARD), $foreign] as $role) {
            expect(fn () => app(UpdateCustomRole::class)->takeAway($owner->fresh(), $role, []))->toThrow(AuthorizationException::class);
        }
    });
    expect(DB::table('role_has_permissions')->where('role_id', $foreign->getKey())->count())->toBe(2);
});

it('refuses a save over a change someone else made meanwhile', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $page = roleCleanUpPage($owner)->call('openTrim', ROLE_CLEAN_UP_NAME)->call('toggle', 'entries.approve');
        Role::findByName(ROLE_CLEAN_UP_NAME, PermissionRegistry::GUARD)->syncPermissions(['entries.view', 'entries.review']);
        $page->call('save')->assertSet('trim', true)->assertSet('toastReload', true);
        expect(roleCleanUpStored()['permissions'])->toBe(['entries.review', 'entries.view']);
        $page->call('reloadList')->assertSet('trim', true)->assertSet('sel', ['entries.view', 'entries.review']);
    });
});

it('asks before a delete, which has no way back there, and moves the role to the trash', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        roleCleanUpPage($owner)->call('askDelete', ROLE_CLEAN_UP_NAME)->assertSet('ask', 'delete')
            ->assertSee(__('admin.roles.delete_off_title', ['role' => ROLE_CLEAN_UP_NAME]))
            ->assertSee('Gói hiện tại không gồm Nhóm quyền nên không khôi phục được nhóm này sau khi xóa.')->assertDontSee(__('admin.roles.delete_off_text'))
            ->call('confirmAsk')->assertOk()->assertSet('undoKey', '')->assertSee(__('admin.roles.clean_empty'));
        expect(roleCleanUpStored())->toBeNull()
            ->and(DB::table('audit_logs')->where('action', 'rbac.role.deleted')->exists())->toBeTrue();
    });
});

it('lets the browser close the question and search the permissions of the open editor', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        // Esc and a click outside write the property, they call no method
        roleCleanUpPage($owner)->call('askDelete', ROLE_CLEAN_UP_NAME)->assertSet('asking', true)->set('asking', false)->assertOk()->assertSeeHtml('roles-clean-h');
        roleCleanUpPage($owner)->call('openTrim', ROLE_CLEAN_UP_NAME)->set('permSearch', 'duyệt')->assertOk()->assertSet('trim', true)->assertSet('permSearch', 'duyệt');
        expect(roleCleanUpStored())->not->toBeNull();
    });
});

it('refuses the owner everything else, and an editor opened before the plan changed', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();
    $cleanUp = ['openTrim', 'askDelete', 'confirmAsk', 'cancelAsk', 'reloadList', 'dismissToast'];
    $actions = array_filter((new ReflectionClass(Index::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn (ReflectionMethod $m): bool => ! $m->isStatic()
        && str_starts_with((string) $m->getFileName(), app_path('Modules/Admin/Livewire/Roles'))
        && preg_match('/^(mount|render|updated|hydrate)/', $m->getName()) !== 1
        && ! in_array($m->getName(), $cleanUp, true));
    expect(array_map(fn (ReflectionMethod $m): string => $m->getName(), $actions))->toContain('save', 'toggle', 'newRole', 'copyRole', 'openRole', 'undoDelete', 'pickLevel');

    app(Tenancy::class)->enter(1, function () use ($owner, $actions): void {
        roleCleanUpModule(true);
        $editor = roleCleanUpPage($owner)->call('openRole', ROLE_CLEAN_UP_NAME)->call('toggle', 'entries.publish')->assertSet('trim', false);
        roleCleanUpModule(false);
        $before = roleCleanUpStored();

        foreach ([$editor, roleCleanUpPage($owner)] as $page) {
            foreach ($actions as $method) {
                $args = array_map(fn (ReflectionParameter $p): mixed => (string) $p->getType() === 'int' ? 25 : ROLE_CLEAN_UP_NAME,
                    array_filter($method->getParameters(), fn (ReflectionParameter $p): bool => ! $p->isOptional()));
                (clone $page)->call($method->getName(), ...$args)->assertForbidden();
            }
            foreach (['search' => 'a', 'kind' => 'cust', 'mode' => 'sua', 'role' => ROLE_CLEAN_UP_NAME, 'name' => 'Khác', 'permSearch' => 'a'] as $property => $value) {
                (clone $page)->set($property, $value)->assertForbidden();
            }
        }
        expect(roleCleanUpStored())->toBe($before);
    });
});

it('reads the list on a flat query budget, whatever the number of roles', function (): void {
    $owner = roleCleanUpUser('owner');
    roleCleanUpRole();
    $url = 'http://a.test/admin/roles';
    $this->actingAs($owner)->get($url)->assertOk();
    $few = countQueries(fn () => $this->actingAs($owner)->get($url)->assertOk());
    foreach (range(1, 12) as $n) {
        roleCleanUpRole(['entries.view'], "Nhóm {$n}");
    }
    $this->actingAs($owner)->get($url)->assertOk();   // changing a role empties the permission cache; this request fills it again
    $many = countQueries(fn () => $this->actingAs($owner)->get($url)->assertOk());
    expect($many)->toBeLessThanOrEqual($few + 1);
});
