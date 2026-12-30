<?php

use App\Modules\Admin\Livewire\Roles\Index as RolesIndex;
use App\Modules\Admin\Livewire\Users\Index as MembersIndex;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteFeature;
use App\Modules\Tenancy\Registry\ModuleCatalog;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Tools\AdminPreview\Preview;

return function (Preview $preview): void {
    $dir = $preview->dir;
    $owner = $preview->owner;
    $withSnapshot = $preview->withSnapshot;
    $swap = $preview->swap;

    // The members screen with a realistic team: several roles, one member in two of them, a very long name and
    // email, a member at the owner's level (no buttons, says why). Then the roles panel and the invite dialog open.
    $people = app(Tenancy::class)->enter(1, function (): array {
        $made = [];
        foreach ([
            ['Trần Thị Thu Hà', 'ha.tran@congtydemo.vn', ['editor', 'author']],
            ['Lê Văn Đức', 'duc.le@congtydemo.vn', ['admin']],
            ['Phạm Minh Tâm', 'tam.pham@congtydemo.vn', ['viewer']],
            ['Nguyễn Hoàng Bảo Ngọc Phương Thảo Trịnh Thị Minh Nguyệt', 'nguyet.trinh.thi.minh.phong.kinh.doanh@congtydemo.vn', ['contributor']],
            ['Võ Quốc Việt', 'viet.vo@congtydemo.vn', ['owner']],
        ] as [$name, $email, $roles]) {
            $user = User::factory()->create(['name' => $name, 'email' => $email]);
            foreach ($roles as $role) {
                $user->assignRole(Role::findByName($role, PermissionRegistry::GUARD));
            }
            $made[$name] = $user->ulid;
        }

        return $made;
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/users')->assertOk()->getContent();
    expect($html)->toContain('Trần Thị Thu Hà', __('admin.members.why_level'));
    file_put_contents($dir.'/members.html', $html);
    $members = fn () => Livewire::actingAs($owner)->test(MembersIndex::class);
    $panel = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()->call('openPanel', $people['Trần Thị Thu Hà'])->set('panelRoles', ['editor'])));
    expect($panel)->toContain(__('admin.members.panel_title', ['name' => 'Trần Thị Thu Hà']));
    file_put_contents($dir.'/members-panel.html', $swap($html, $panel, 'admin\\.users\\.index'));
    $invite = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()->call('openInvite')));
    file_put_contents($dir.'/members-invite.html', $swap($html, $invite, 'admin\\.users\\.index'));
    // «Nhóm này làm được gì?» over the roles panel (opened from «Xem chi tiết»), and a message about a role gone
    // meanwhile with its «Tải lại».
    $explain = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()->call('openPanel', $people['Trần Thị Thu Hà'])->call('openExplain', 'editor')));
    expect($explain)->toContain(e(__('admin.members.x_title', ['role' => __('rbac.role.editor')])));
    file_put_contents($dir.'/members-explain.html', $swap($html, $explain, 'admin\\.users\\.index'));
    $gone = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()->call('openExplain', 'nhom-da-xoa')));
    expect($gone)->toContain(__('admin.members.x_gone'), __('admin.members.reload'));
    file_put_contents($dir.'/members-stale.html', $swap($html, $gone, 'admin\\.users\\.index'));
    // The ticked members with the bulk bar, then the bulk roles panel for the ones the owner may change.
    $bulk = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot($members()
        ->call('togglePick', [$people['Trần Thị Thu Hà'], $people['Phạm Minh Tâm'], $people['Võ Quốc Việt']])->call('openBulkPanel')->set('panelRoles', ['author'])));
    expect($bulk)->toContain(__('admin.members.panel_title_many', ['n' => 2]));
    file_put_contents($dir.'/members-bulk.html', $swap($html, $bulk, 'admin\\.users\\.index'));
    // "Phạm vi làm việc" on both axes: a member limited to a post and a product category, their panel
    // with the product tree open, and the invite dialog with an editor ticked and products on "only"
    // (the plan's feature switched on for the site from here on).
    [$scopePanel, $scopeInvite] = app(Tenancy::class)->enter(1, function () use ($members, $people, $withSnapshot): array {
        $member = (int) User::query()->where('ulid', $people['Trần Thị Thu Hà'])->value('id');
        $post = (int) Taxonomy::query()->where('vocabulary', 'post_cat')->orderBy('id')->value('id');
        $products = Taxonomy::query()->where('vocabulary', 'product_cat')->orderBy('id')->limit(2)->get(['id', 'ulid']);
        foreach ([$post, (int) $products[0]->id] as $taxonomyId) {
            DB::table('member_category_scopes')->insert(['site_id' => 1, 'user_id' => $member, 'taxonomy_id' => $taxonomyId]);
        }
        SiteFeature::query()->updateOrCreate(['feature_key' => 'rbac.category_scopes'], ['value' => true]);
        app(CategoryScopes::class)->forget();

        return [
            $withSnapshot($members()->call('openPanel', $people['Trần Thị Thu Hà'])->set('panelCategories.product_cat', [$products[0]->ulid, $products[1]->ulid])),
            $withSnapshot($members()->call('openInvite')->set('inviteRoles', ['editor'])->set('inviteScope.product_cat', 'only')),
        ];
    });
    file_put_contents($dir.'/members-panel-scope.html', $swap($html, $scopePanel, 'admin\\.users\\.index'));
    file_put_contents($dir.'/members-invite-scope.html', $swap($html, $scopeInvite, 'admin\\.users\\.index'));
    expect($scopePanel)->toContain(__('admin.members.sc_pr_only'))
        ->and($scopeInvite)->toContain(__('admin.members.sc_pr_tree'));

    // The invitations: one waiting with a message, one about to expire, one carrying a role at the
    // owner's level (says why it cannot be re-sent), one withdrawn.
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $invite = app(InviteMember::class);
        $role = fn (string $name): Role => Role::findByName($name, PermissionRegistry::GUARD);
        $invite->handle($owner, 'tam.ngo@gmail.com', [$role('author')], 'Chị Tâm phụ trách mục Tin tức và Sự kiện giúp em nhé.');
        $invite->handle($owner, 'khanhlinh.tonnu.hoangphuongthao@gmail.com', [$role('viewer')]);
        $invite->handle($owner, 'minh.chau@anvinh.vn', [$role('editor'), $role('author')]);
        $invite->handle($owner, 'dat.vo@gmail.com', [$role('author')]);
        Invitation::query()->where('email', 'khanhlinh.tonnu.hoangphuongthao@gmail.com')->update(['expires_at' => now()->addHours(20), 'sent_at' => now()->subDays(6)]);
        Invitation::query()->where('email', 'dat.vo@gmail.com')->update(['revoked_at' => now()]);
    });
    $this->flushSession();
    $invitations = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/users?xem=loi-moi')->assertOk()->getContent();
    expect($invitations)->toContain('tam.ngo@', __('admin.members.inv_resend_note', ['days' => InviteMember::VALID_DAYS]));
    file_put_contents($dir.'/members-invitations.html', $invitations);

    // The same address, and the roles screen, on a website whose plan has everything but that one module: the
    // locked card in the usual menu. The website's own modules come back whatever happens in between.
    $without = function (string $module, Closure $page): string {
        $db = DB::connection('pgsql_admin');
        $site = $db->table('sites')->where('id', 1);
        $modules = $db->table('site_modules')->where('site_id', 1);
        $type = (clone $site)->value('site_type_id');
        $own = (clone $modules)->get()->map(fn (object $row): array => (array) $row)->all();
        try {
            // a website type grants all of its modules, so every other one is switched on by itself instead
            (clone $site)->update(['site_type_id' => null]);
            (clone $modules)->delete();
            (clone $modules)->insert(array_map(fn (string $key): array => ['site_id' => 1, 'module_key' => $key, 'enabled' => $key !== $module, 'created_at' => now(), 'updated_at' => now()],
                ModuleCatalog::modulesFor('corporate')));
            app()->forgetInstance(Entitlement::class);   // it remembers its answer for one request, and the test is one process
            $this->flushSession();

            return (string) $page();
        } finally {
            (clone $site)->update(['site_type_id' => $type]);
            (clone $modules)->delete();
            (clone $modules)->insert($own);
            app()->forgetInstance(Entitlement::class);
        }
    };
    $open = fn (User $as, string $path): Closure => fn (): string => (string) $this->actingAs($as)->get('http://'.ADMIN_PREVIEW_HOST.$path)->assertOk()->getContent();
    // a manager reads the card alone; the website's owner also has what can still be tidied up under it
    $manager = User::factory()->create(['name' => 'Lê Minh Quản']);
    app(Tenancy::class)->enter(1, function () use ($manager): void {
        $role = Role::findOrCreate('admin', PermissionRegistry::GUARD);
        if ($role->permissions()->doesntExist()) {
            $role->forceFill(['level' => 70, 'is_system' => true])->save();
            $role->syncPermissions(array_diff(PermissionRegistry::TENANT_PERMISSIONS, PermissionRegistry::ADMIN_EXCLUDED));
        }
        $manager->assignRole($role);
    });
    $html = $without('users', $open($manager, '/admin/users'));
    expect($html)->toContain('data-state="plan"', route('admin.roles.index'))->not->toContain('members-clean-h');
    file_put_contents($dir.'/members-plan.html', $html);
    $html = $without('roles', $open($manager, '/admin/roles'));
    expect($html)->toContain('data-state="plan"', route('admin.users.index'))->not->toContain('roles-clean-h');
    file_put_contents($dir.'/roles-plan.html', $html);
    app(Tenancy::class)->enter(1, fn () => $manager->syncRoles([]));
    $cleanUp = $without('users', $open($owner, '/admin/users'));
    expect($cleanUp)->toContain('members-clean-h', e(__('admin.members.clean_remove')), e(__('admin.members.rv_ok')));
    file_put_contents($dir.'/members-cleanup.html', $cleanUp);
    // more members and invitations than one page of each part holds, and the question before a removal there
    [$long, $remove] = json_decode($without('users', fn (): string => app(Tenancy::class)->enter(1, function () use ($owner, $manager, $withSnapshot): string {
        DB::beginTransaction();
        try {
            $viewer = Role::findByName('viewer', PermissionRegistry::GUARD);
            foreach (['Nguyễn Văn An', 'Trần Thị Bích', 'Lê Minh Châu', 'Phạm Quốc Dũng', 'Hoàng Thu Hà', 'Vũ Đức Khánh', 'Đặng Thảo Linh', 'Bùi Ngọc Mai', 'Đỗ Tuấn Nam', 'Ngô Phương Oanh', 'Dương Hữu Phúc'] as $n => $name) {
                $member = User::factory()->create(['name' => $name]);
                DB::table('model_has_roles')->insert(['role_id' => $viewer->getKey(), 'model_type' => User::class, 'model_id' => $member->id, 'site_id' => 1]);
                Invitation::query()->create(['email' => "ctv{$n}@congty.vn", 'token_hash' => hash('sha256', "ctv{$n}"), 'invited_by' => $manager->id, 'sent_at' => now(), 'expires_at' => now()->addDays(7)])
                    ->roles()->attach($viewer->getKey(), ['site_id' => 1]);
            }
            $page = Livewire::actingAs($owner)->test(MembersIndex::class);
            $long = $withSnapshot($page);
            $member = collect($page->viewData('cleanUp')['members'])->firstWhere('why', null)['ulid'];

            return json_encode([$long, $withSnapshot($page->call('askRemove', $member))], JSON_THROW_ON_ERROR);
        } finally {
            DB::rollBack();
        }
    })), true, flags: JSON_THROW_ON_ERROR);
    expect($long)->toContain('members-clean-m', 'members-clean-i', '1–10 / ')
        ->and($remove)->toContain(e(__('admin.members.rm_l3_off')), 'wire:click="confirmRemove"');
    file_put_contents($dir.'/members-cleanup-long.html', $swap($cleanUp, $long, 'admin\\.users\\.index'));
    file_put_contents($dir.'/members-cleanup-remove.html', $swap($cleanUp, $remove, 'admin\\.users\\.index'));
    // opened from the roles screen for one role: the filter line, and each count against all of its part
    $filtered = $without('users', $open($owner, '/admin/users?nhom%5B0%5D=viewer'));
    expect($filtered)->toContain('wire:click="showAllCleanUp"', e(__('admin.members.clean_filtered', ['role' => __('rbac.role.viewer')])));
    file_put_contents($dir.'/members-cleanup-filtered.html', $filtered);
    // the same website with its owner alone, for this one page
    $alone = $without('users', fn (): string => app(Tenancy::class)->enter(1, function () use ($owner, $withSnapshot): string {
        DB::beginTransaction();
        try {
            DB::table('model_has_roles')->where('site_id', 1)->where('model_id', '<>', $owner->id)->delete();
            DB::table('invitations')->where('site_id', 1)->update(['revoked_at' => now()]);

            return $withSnapshot(Livewire::actingAs($owner)->test(MembersIndex::class));
        } finally {
            DB::rollBack();
        }
    }));
    expect($alone)->toContain(e(__('admin.members.clean_empty')));
    file_put_contents($dir.'/members-cleanup-empty.html', $swap($cleanUp, $alone, 'admin\\.users\\.index'));

    // The roles screen (board «Nhóm quyền»): the system roles of the team above and one of the website's own,
    // then one role read-only and «Nhóm này làm được gì?» in the side panel.
    app(Tenancy::class)->enter(1, function (): void {
        $own = Role::findOrCreate('Duyệt tin tức và sự kiện của công ty', PermissionRegistry::GUARD);
        $own->forceFill(['level' => 40, 'is_system' => false])->save();
        $own->syncPermissions(['entries.view', 'entries.review', 'entries.approve', 'forms.view']);
    });
    $this->flushSession();
    $html = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/roles')->assertOk()->getContent();
    expect($html)->toContain(e('Duyệt tin tức và sự kiện của công ty'), __('admin.roles.chip_cust'));
    file_put_contents($dir.'/roles.html', $html);
    $this->flushSession();
    $view = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/roles?nhom=editor&che=xem')->assertOk()->getContent();
    expect($view)->toContain(e(__('admin.roles.ro_title', ['role' => __('rbac.role.editor')])), e(__('admin.roles.ro_system')));
    file_put_contents($dir.'/roles-view.html', $view);
    $rolesExplain = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(RolesIndex::class)->call('openExplain', 'author')));
    expect($rolesExplain)->toContain(e(__('admin.members.x_title', ['role' => __('rbac.role.author')])));
    file_put_contents($dir.'/roles-explain.html', $swap($html, $rolesExplain, 'admin\\.roles\\.index'));

    // The write side: the editor of the website's own role, a new role started from «Biên tập» (with
    // custom roles in the plan), and the list just after a delete, «Hoàn tác» in its message.
    $ownName = 'Duyệt tin tức và sự kiện của công ty';
    $this->flushSession();
    $edit = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/roles?'.http_build_query(['nhom' => $ownName, 'che' => 'sua']))->assertOk()->getContent();
    expect($edit)->toContain(e(__('admin.roles.edit_title', ['role' => $ownName])), e(__('admin.roles.pv_title')), e(__('admin.roles.save')));
    file_put_contents($dir.'/roles-edit.html', $edit);
    // the plan without the roles screen, for the website's owner: the roles that can go, and «Bớt quyền»
    $cleanUp = $without('roles', $open($owner, '/admin/roles'));
    expect($cleanUp)->toContain('roles-clean-h', e(__('admin.roles.trim_aria', ['role' => $ownName])));
    file_put_contents($dir.'/roles-cleanup.html', $cleanUp);
    $trim = $without('roles', fn (): string => app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(RolesIndex::class)->call('openTrim', $ownName))));
    expect($trim)->toContain(e(__('admin.roles.trim_title', ['role' => $ownName])), 'readonly');
    file_put_contents($dir.'/roles-trim.html', $swap($cleanUp, $trim, 'admin\\.roles\\.index'));
    // the plan without the members screen: a role someone holds stays; the owner is led to the clean-up list, a manager only closes
    $holder = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($holder, $manager, $ownName): void {
        $holder->assignRole($ownName);
        $manager->syncRoles(['admin']);
    });
    $inUse = fn (User $as): string => $without('users', fn (): string => app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($as->fresh())->test(RolesIndex::class)->call('askDelete', $ownName))));
    $forOwner = $inUse($owner);
    $forManager = $inUse($manager);
    app(Tenancy::class)->enter(1, function () use ($holder, $manager): void {
        $holder->syncRoles([]);
        $manager->syncRoles([]);
    });
    expect($forOwner)->toContain(e(__('admin.roles.inuse_title')), 'wire:click="confirmAsk"')
        ->and($forManager)->toContain(e(__('admin.roles.inuse_title')))->not->toContain('wire:click="confirmAsk"');
    file_put_contents($dir.'/roles-delete-nomembers.html', $swap((string) file_get_contents($dir.'/roles.html'), $forOwner, 'admin\\.roles\\.index'));
    file_put_contents($dir.'/roles-delete-nomembers-manager.html', $swap((string) file_get_contents($dir.'/roles.html'), $forManager, 'admin\\.roles\\.index'));
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->updateOrCreate(['feature_key' => 'rbac.custom_roles'], ['value' => true]));
    $this->flushSession();
    $new = $this->actingAs($owner)->get('http://'.ADMIN_PREVIEW_HOST.'/admin/roles?nhom=editor&che=moi')->assertOk()->getContent();
    expect($new)->toContain(e(__('admin.roles.from', ['role' => __('rbac.role.editor')])), e(__('admin.roles.save_new')));
    file_put_contents($dir.'/roles-new.html', $new);
    $rolesDeleted = app(Tenancy::class)->enter(1, fn (): string => $withSnapshot(Livewire::actingAs($owner)->test(RolesIndex::class)->call('askDelete', $ownName)));
    expect($rolesDeleted)->toContain(e(__('admin.roles.deleted', ['role' => $ownName])), __('admin.undo'));
    file_put_contents($dir.'/roles-deleted.html', $swap($html, $rolesDeleted, 'admin\\.roles\\.index'));
    app(Tenancy::class)->enter(1, function () use ($ownName): void {
        Role::onlyTrashed()->where('site_id', 1)->where('name', $ownName)->restore();
        SiteFeature::query()->where('feature_key', 'rbac.custom_roles')->delete();
    });
};
