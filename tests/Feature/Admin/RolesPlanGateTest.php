<?php

use App\Modules\Admin\Livewire\Roles\Index;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteFeature;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Nhóm quyền» on a website whose plan has no roles module: the locked card the members screen draws,
 * nothing of the website's roles read or printed, and every later request refused (livewire/update skips
 * the route), the permission asked before the plan. The roles members hold keep working. With roles in
 * the plan and members not, nothing on the screen leads to the locked members screen.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['app.debug' => false, 'support.mailbox' => 'hotro@example.test']);
});

afterEach(function (): void {
    app(UpgradeInvitation::class)->set(false);
});

/** A fresh user holding the corporate role template $name on site 1. */
function rolesGateMember(string $name): User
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

/** A role of site 1's own, held by nobody. */
function rolesGateCustom(string $name): void
{
    app(Tenancy::class)->enter(1, function () use ($name): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => 40, 'is_system' => false])->save();
        $role->syncPermissions(['entries.view']);
    });
}

/** Site 1's $module, switched on or off through site_modules (the site has no type, which grants nothing). */
function rolesGateModule(bool $on, string $module = 'roles'): void
{
    DB::connection('pgsql_admin')->table('site_modules')->upsert(
        [['site_id' => 1, 'module_key' => $module, 'enabled' => $on, 'created_at' => now(), 'updated_at' => now()]],
        ['site_id', 'module_key'],
        ['enabled'],
    );
    app()->forgetInstance(Entitlement::class);
}

/** Every role of site 1 with its permissions, the trash included; call inside the site. */
function rolesGateStored(): string
{
    return (string) json_encode([
        DB::table('roles')->where('site_id', 1)->orderBy('id')->get(),
        DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->get(),
    ]);
}

/** The public methods a browser may call on the screen, without Livewire's hooks. */
function rolesGateActions(): array
{
    return array_values(array_filter((new ReflectionClass(Index::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn (ReflectionMethod $m): bool => ! $m->isStatic()
        && str_starts_with((string) $m->getFileName(), app_path('Modules/Admin/Livewire/Roles'))
        && preg_match('/^(mount|render|updated|hydrate)/', $m->getName()) !== 1));
}

it('shows the locked card, naming the screen, in the words of the platform’s upgrade invitation', function (bool $invite, string $title, string $text): void {
    app(UpgradeInvitation::class)->set($invite);
    $owner = rolesGateMember('owner');

    $html = (string) $this->actingAs($owner)->withSession(['locale' => 'vi'])->get('http://a.test/admin/roles')->assertOk()->getContent();

    $card = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-state="plan"]');
    expect($card)->not->toBeNull()
        ->and($card->getAttribute('data-upsell'))->toBe($invite ? '1' : '0')
        ->and(trim((string) $card->querySelector('h2')?->textContent))->toBe($title)
        ->and(trim((string) $card->querySelector('p')?->textContent))->toBe($text)
        ->and($card->querySelector('a')?->getAttribute('href'))->toBe($invite ? 'http://a.test/admin/settings/plan-usage#pu-plans' : null);
})->with([
    'invitation on' => [true, 'Gói hiện tại chưa có Nhóm quyền', 'Các nhóm đang gán cho thành viên vẫn có hiệu lực; chỉ việc quản lý nhóm bị khóa.'],
    'invitation off' => [false, 'Nhóm quyền', 'Chưa bật cho website này — liên hệ hỗ trợ. Các nhóm đang gán cho thành viên vẫn có hiệu lực; chỉ việc quản lý nhóm bị khóa.'],
]);

it('prints and counts nothing of the website’s roles, whatever the address asks for', function (): void {
    $owner = rolesGateMember('admin');   // the website's owner alone keeps the clean-up list
    rolesGateCustom('Duyệt tin');

    foreach (['', '?nhom=Duy%E1%BB%87t%20tin&che=xem', '?nhom=Duy%E1%BB%87t%20tin&che=sua', '?che=moi'] as $query) {
        $page = $this->actingAs($owner)->get('http://a.test/admin/roles'.$query)->assertOk()
            ->assertSee('data-state="plan"', false)
            ->assertDontSee(__('admin.roles.col_typical'))->assertDontSee(__('admin.roles.new_title'))
            ->assertDontSee(__('admin.roles.ro_title', ['role' => 'Duyệt tin']));
        // nor does the state the browser keeps carry the role behind the card
        $data = json_decode(screenSnapshot((string) $page->getContent(), 'admin.roles.index'), true)['data'];
        expect($data['origName'])->toBe('')->and($data['sel'][0] ?? null)->toBe([])->and($data['base'][0] ?? null)->toBe([]);
    }

    $read = [];
    $actor = $owner->fresh();
    app(Tenancy::class)->enter(1, function () use ($actor, &$read): void {
        DB::listen(function (QueryExecuted $query) use (&$read): void {
            $read[] = $query->sql;
        });
        Livewire::actingAs($actor)->test(Index::class)->assertSeeHtml('data-state="plan"');
    });
    // the member's own roles are read for the permission; the list, its members and its invitations are not
    expect($read)->not->toBeEmpty()
        ->and(array_values(array_filter($read, fn (string $sql): bool => str_contains($sql, 'forked_from_role_id') || preg_match('/(from|join) "(invitations|invitation_roles)"/', $sql) === 1)))->toBe([]);
});

it('refuses every public method of the screen, and any value sent to it', function (): void {
    $owner = rolesGateMember('admin');   // the website's owner alone keeps the clean-up list
    rolesGateCustom('Duyệt tin');
    rolesGateModule(true);
    $actor = $owner->fresh();
    $actions = rolesGateActions();
    expect(array_map(fn (ReflectionMethod $m): string => $m->getName(), $actions))
        ->toContain('openRole', 'newRole', 'copyRole', 'save', 'askDelete', 'confirmAsk', 'undoDelete', 'openExplain', 'reloadEditor');

    app(Tenancy::class)->enter(1, function () use ($actor, $actions): void {
        $open = Livewire::actingAs($actor)->test(Index::class)->assertSee('Duyệt tin');
        // the same page, its website's plan changed meanwhile; and the locked card's own page
        rolesGateModule(false);
        $locked = Livewire::actingAs($actor)->test(Index::class);
        $before = rolesGateStored();

        foreach ([$open, $locked] as $page) {
            foreach ($actions as $method) {
                $args = array_map(fn (ReflectionParameter $p): mixed => (string) $p->getType() === 'int' ? 25 : 'Duyệt tin',
                    array_filter($method->getParameters(), fn (ReflectionParameter $p): bool => ! $p->isOptional()));
                (clone $page)->call($method->getName(), ...$args)->assertForbidden();
            }
            foreach (['search' => 'a', 'kind' => 'cust', 'mode' => 'sua', 'role' => 'Duyệt tin', 'name' => 'Khác', 'asking' => true] as $property => $value) {
                (clone $page)->set($property, $value)->assertForbidden();
            }
            (clone $page)->call('$refresh')->assertForbidden();
        }
        expect(rolesGateStored())->toBe($before);
    });
});

it('writes nothing for a change prepared before the plan lost the module, and the same change goes through with it', function (string $call, Closure $prepare): void {
    $owner = rolesGateMember('admin');   // the website's owner alone keeps the clean-up list
    rolesGateCustom('Duyệt tin');
    rolesGateModule(true);
    rolesGateModule(true, 'pages');   // the entries permissions belong to a module of the plan too
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'rbac.custom_roles', 'value' => true]));
    $actor = $owner->fresh();

    app(Tenancy::class)->enter(1, function () use ($actor, $call, $prepare): void {
        $page = Livewire::actingAs($actor)->test(Index::class);
        $args = $prepare($page) ?? [];
        $before = rolesGateStored();

        rolesGateModule(false);
        (clone $page)->call($call, ...$args)->assertForbidden();
        expect(rolesGateStored())->toBe($before);

        rolesGateModule(true);
        (clone $page)->call($call, ...$args)->assertOk();
        expect(rolesGateStored())->not->toBe($before);
    });
})->with([
    'a new role' => ['save', function (Testable $page): void {
        $page->call('newRole')->set('name', 'Trực trang');
    }],
    'a change of a role' => ['save', function (Testable $page): void {
        $page->call('openRole', 'Duyệt tin')->set('name', 'Duyệt bài');
    }],
    'a delete' => ['askDelete', fn (Testable $page): array => ['Duyệt tin']],
    'a delete undone' => ['undoDelete', function (Testable $page): void {
        $page->call('askDelete', 'Duyệt tin')->assertSet('toastUndo', true);
    }],
]);

it('tells a member without the permission about the permission first, then the plan', function (): void {
    app(UpgradeInvitation::class)->set(true);
    $viewer = rolesGateMember('viewer');

    $this->actingAs($viewer)->get('http://a.test/admin/roles')->assertOk()
        ->assertSee(__('admin.roles.noperm_title'))
        ->assertDontSee('data-state="plan"', false)->assertDontSee(__('admin.roles.screen_plan_up_title'));
});

it('answers an update sent to the website’s own address in the same order: the permission, then the plan', function (string $role, string $page): void {
    $member = rolesGateMember($role);
    $snapshot = screenSnapshot((string) $this->actingAs($member)->withSession(['locale' => 'vi'])->get('http://a.test/admin/roles')->assertOk()->getContent(), 'admin.roles.index');

    $body = (string) postLivewire('http://a.test/livewire/update', $snapshot, 'setKind', ['cust'])->assertForbidden()->getContent();

    expect($body)->toContain('data-te-page="'.$page.'"');
    $page === 'lock'
        ? expect($body)->toContain(__('errors.lock.title', ['module' => 'Nhóm quyền']))
        : expect($body)->not->toContain(__('errors.lock.line'));
})->with([
    'the owner' => ['owner', 'lock'],
    'a member who may not manage roles' => ['viewer', 'noperm'],
]);

it('opens as before once the module is switched on for the website, and on a company website', function (Closure $grant): void {
    $owner = rolesGateMember('owner');
    rolesGateCustom('Duyệt tin');
    $grant();
    app()->forgetInstance(Entitlement::class);

    $this->actingAs($owner)->get('http://a.test/admin/roles')->assertOk()
        ->assertSee('Duyệt tin')->assertDontSee('data-state="plan"', false);
})->with([
    'switched on' => [fn () => rolesGateModule(true)],
    'company website' => [function (): void {
        $db = DB::connection('pgsql_admin');
        $db->table('sites')->where('id', 1)->update(['site_type_id' => $db->table('site_types')->where('key', 'corporate')->value('id')]);
    }],
]);

it('shows platform staff the card too, and refuses their later requests', function (): void {
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    app(Tenancy::class)->enter(1, function () use ($staff): void {
        Livewire::actingAs($staff->fresh())->test(Index::class)
            ->assertSeeHtml('data-state="plan"')
            ->call('openRole', 'owner')->assertForbidden();
    });
});

it('leads nowhere from the member counts while the plan has no members screen', function (): void {
    $owner = rolesGateMember('owner');
    rolesGateMember('editor');
    rolesGateModule(true);
    $link = route('admin.users.index', ['nhom' => ['editor']]);

    app(Tenancy::class)->enter(1, function () use ($owner, $link): void {
        Livewire::actingAs($owner->fresh())->test(Index::class)
            ->assertSee(trans_choice('admin.members.x_members', 1, ['n' => 1]))
            ->assertDontSeeHtml($link)->assertDontSeeHtml('data-guide="members"');

        rolesGateModule(true, 'users');
        Livewire::actingAs($owner->fresh())->test(Index::class)
            ->assertSeeHtml($link)->assertSeeHtml('data-guide="members"');
    });
});

it('says why a role in use stays while the plan has no members screen, and leads only the owner to what can still be done there', function (): void {
    $owner = rolesGateMember('owner');
    $admin = rolesGateMember('admin');
    rolesGateCustom('Duyệt tin');
    app(Tenancy::class)->enter(1, fn () => User::factory()->create()->assignRole('Duyệt tin'));
    rolesGateModule(true);

    app(Tenancy::class)->enter(1, function () use ($owner, $admin): void {
        Livewire::actingAs($owner->fresh())->test(Index::class)
            ->call('askDelete', 'Duyệt tin')->assertSet('ask', 'inuse')
            ->assertSee('Nhóm “Duyệt tin” còn 1 thành viên. Gói hiện tại không gồm Thành viên nên không chuyển họ sang nhóm khác được. Gỡ họ khỏi website hoặc hủy lời mời ở màn Thành viên (mục «Việc dọn dẹp còn làm được»), rồi quay lại xóa nhóm. Trong lúc chờ, nhóm vẫn có hiệu lực với những người này.')
            ->assertSee(__('admin.roles.inuse_ok'))->assertSeeHtml('wire:click="confirmAsk"')
            ->call('confirmAsk')->assertRedirect(route('admin.users.index', ['nhom' => ['Duyệt tin']]));

        $page = Livewire::actingAs($admin->fresh())->test(Index::class)
            ->call('askDelete', 'Duyệt tin')->assertSet('ask', 'inuse')
            ->assertSee(__('admin.roles.inuse_title'))
            ->assertSee('Nhóm “Duyệt tin” còn 1 thành viên. Gói hiện tại không gồm Thành viên nên không chuyển họ sang nhóm khác được. Chủ website gỡ được họ hoặc hủy lời mời ở màn Thành viên; xong việc đó mới xóa được nhóm. Trong lúc chờ, nhóm vẫn có hiệu lực với những người này.')->assertSee(__('admin.close'))
            ->assertDontSee(__('admin.roles.inuse_ok'))->assertDontSeeHtml('wire:click="confirmAsk"');
        $page->call('confirmAsk')->assertNoRedirect()->assertSet('ask', '')->assertSet('asking', false);
    });
});
