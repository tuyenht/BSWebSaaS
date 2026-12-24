<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Users\Index;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * «Việc dọn dẹp còn làm được» under the members screen's locked card (board «Thành viên»): on a website
 * whose plan has no members module, its owner still removes a member and withdraws a waiting invitation,
 * and nothing else; everyone else has the card alone.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['app.debug' => false]);
    Notification::fake();
});

/** A fresh user holding the corporate role template $name on site $site. */
function memberCleanUpUser(string $name, array $attributes = [], int $site = 1): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $user = User::factory()->create($attributes);
    app(Tenancy::class)->enter($site, function () use ($name, $tpl, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        $user->assignRole($role);
    });

    return $user;
}

/** The ulid of a waiting invitation to $email as a viewer of site $site. */
function memberCleanUpInvite(User $by, string $email, int $site = 1): string
{
    return app(Tenancy::class)->enter($site, function () use ($by, $email): string {
        app(InviteMember::class)->handle($by->fresh(), $email, [Role::findByName('viewer', PermissionRegistry::GUARD)]);

        return (string) Invitation::query()->where('email', $email)->value('ulid');
    });
}

function memberCleanUpModule(bool $on): void
{
    enableMembers();
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->where('module_key', 'users')->update(['enabled' => $on]);
    app()->forgetInstance(Entitlement::class);
}

/** Support staff signed in as $member on site 1, for the requests that follow. */
function memberCleanUpSupport(User $member): void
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

it('lists for the owner each member with a way out or the reason, and each waiting invitation', function (): void {
    $owner = memberCleanUpUser('owner', ['name' => 'Trần Chủ']);
    $second = memberCleanUpUser('owner', ['name' => 'Phạm Đồng Chủ']);
    $member = memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);
    $invitation = memberCleanUpInvite($owner, 'khach-moi@example.test');

    $this->actingAs($owner)->withSession(['locale' => 'vi'])->get('http://a.test/admin/users')->assertOk()
        ->assertSee('data-state="plan"', false)
        ->assertSee('Việc dọn dẹp còn làm được')
        ->assertSeeInOrder(['Đây là bạn.', 'Gỡ Đỗ Thu Hà khỏi website', 'Lời mời đang chờ · '.__('rbac.role.viewer'), 'Hủy lời mời gửi tới khach-moi@example.test'])
        ->assertSee('Người này cùng cấp hoặc cao hơn bạn.')
        ->assertSee('askRemove(', false)->assertSee($member->ulid)->assertSee($invitation)
        ->assertDontSee("askRemove('".$second->ulid, false)
        ->assertDontSee(__('admin.members.invite'))->assertDontSee('openPanel', false);
});

it('says there is nothing left when the owner is alone, and keeps a second owner on the list', function (): void {
    $owner = memberCleanUpUser('owner');
    $this->actingAs($owner)->withSession(['locale' => 'vi'])->get('http://a.test/admin/users')->assertOk()
        ->assertSee('Chỉ còn bạn và không có lời mời nào đang chờ — không còn gì cần dọn.')->assertDontSee('Đây là bạn.');

    memberCleanUpUser('owner', ['name' => 'Phạm Đồng Chủ']);
    $this->get('http://a.test/admin/users')->assertOk()->assertDontSee(__('admin.members.clean_empty'))->assertSee('Phạm Đồng Chủ');
});

it('gives everyone but the owner the card alone', function (): void {
    $owner = memberCleanUpUser('owner');
    $admin = memberCleanUpUser('admin');
    $member = memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);
    $invitation = memberCleanUpInvite($owner, 'khach-moi@example.test');

    $this->actingAs($admin)->get('http://a.test/admin/users')->assertOk()
        ->assertSee('data-state="plan"', false)->assertDontSee('members-clean-h')->assertDontSee('Đỗ Thu Hà')->assertDontSee('khach-moi');
    app(Tenancy::class)->enter(1, function () use ($admin, $member, $invitation): void {
        $page = Livewire::actingAs($admin->fresh())->test(Index::class);
        (clone $page)->call('askRemove', $member->ulid)->assertForbidden();
        (clone $page)->call('askRevoke', $invitation)->assertForbidden();
        (clone $page)->call('older', $member->ulid)->assertForbidden();
        (clone $page)->call('showAllCleanUp')->assertForbidden();
    });
});

it('gives support staff signed in as the owner the card alone', function (): void {
    $owner = memberCleanUpUser('owner');
    $member = memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);

    app(Tenancy::class)->enter(1, function () use ($owner, $member): void {
        $page = Livewire::actingAs($owner->fresh())->test(Index::class)->call('askRemove', $member->ulid);
        memberCleanUpSupport($owner);
        (clone $page)->call('confirmRemove')->assertForbidden();
        Livewire::actingAs($owner->fresh())->test(Index::class)->assertDontSee('Đỗ Thu Hà')->assertDontSeeHtml('members-clean-h');
        expect($member->fresh()->roles()->count())->toBe(1);
    });
});

it('removes a member as the screen does: their roles go and the removal is on record', function (): void {
    $owner = memberCleanUpUser('owner');
    $member = memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);

    app(Tenancy::class)->enter(1, function () use ($owner, $member): void {
        Livewire::actingAs($owner->fresh())->test(Index::class)
            ->call('askRemove', $member->ulid)->assertSet('confirmOpen', true)
            ->assertSee(__('admin.members.rm_title', ['name' => 'Đỗ Thu Hà']))
            ->assertSee('Việc này không vào Thùng rác. Muốn mời lại, website cần gói có Thành viên.')->assertDontSee(__('admin.members.rm_l3'))
            ->call('confirmRemove')->assertOk()
            ->assertSee('Đã gỡ Đỗ Thu Hà khỏi website. Muốn mời lại, website cần gói có Thành viên.')->assertDontSee('Mời thành viên')->assertSee(__('admin.members.clean_empty'));
        expect(DB::table('model_has_roles')->where('site_id', 1)->where('model_id', $member->id)->exists())->toBeFalse()
            ->and(DB::table('audit_logs')->where('action', 'rbac.role.revoked')->exists())->toBeTrue();
    });
});

it('withdraws a waiting invitation, on record', function (): void {
    $owner = memberCleanUpUser('owner');
    memberCleanUpUser('viewer');
    $invitation = memberCleanUpInvite($owner, 'khach-moi@example.test');

    app(Tenancy::class)->enter(1, function () use ($owner, $invitation): void {
        Livewire::actingAs($owner->fresh())->test(Index::class)
            ->call('askRevoke', $invitation)->assertSee(__('admin.members.rv_title', ['email' => 'khach-moi@example.test']))
            ->assertSee('Không hoàn tác được. Muốn mời lại, website cần gói có Thành viên.')->assertDontSee(__('admin.members.rv_body'))
            ->call('confirmRevoke')->assertOk()->assertSee(__('admin.members.inv_revoked', ['email' => 'khach-moi@example.test']));
        expect(Invitation::query()->where('ulid', $invitation)->value('revoked_at'))->not->toBeNull()
            ->and(DB::table('audit_logs')->where('action', 'rbac.invitation.revoked')->exists())->toBeTrue();
    });
});

it('lets the browser close either question, and nothing is removed', function (): void {
    $owner = memberCleanUpUser('owner');
    $member = memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);
    $invitation = memberCleanUpInvite($owner, 'khach-moi@example.test');

    app(Tenancy::class)->enter(1, function () use ($owner, $member, $invitation): void {
        $page = Livewire::actingAs($owner->fresh())->test(Index::class);
        // Esc and a click outside write the property, they call no method
        (clone $page)->call('askRemove', $member->ulid)->assertViewHas('cleanUp', fn (array $list): bool => $list['removeMember'] !== null)
            ->set('confirmOpen', false)->assertOk()->assertViewHas('cleanUp', fn (array $list): bool => $list['removeMember'] === null);
        (clone $page)->call('askRevoke', $invitation)->assertViewHas('cleanUp', fn (array $list): bool => $list['revoking'] !== null)
            ->set('revokeOpen', false)->assertOk()->assertViewHas('cleanUp', fn (array $list): bool => $list['revoking'] === null);
        expect($member->fresh()->roles()->pluck('name')->all())->toBe(['viewer'])
            ->and(Invitation::query()->where('ulid', $invitation)->value('revoked_at'))->toBeNull();
    });
});

it('says how to let someone back in as before while the plan has the screen', function (): void {
    $owner = memberCleanUpUser('owner');
    $member = memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);
    $invitation = memberCleanUpInvite($owner, 'khach-moi@example.test');
    memberCleanUpModule(true);

    app(Tenancy::class)->enter(1, function () use ($owner, $member, $invitation): void {
        Livewire::actingAs($owner->fresh())->test(Index::class)
            ->call('askRevoke', $invitation)->assertSee(__('admin.members.rv_body'))->call('cancelRevoke')
            ->call('askRemove', $member->ulid)->assertSee(__('admin.members.rm_l3'))
            ->call('confirmRemove')->assertSee(__('admin.members.removed', ['name' => 'Đỗ Thu Hà']));
    });
});

it('keeps to the holders of the role the roles screen asks about, says so and counts them against everyone', function (): void {
    $owner = memberCleanUpUser('owner', ['name' => 'Trần Chủ']);
    memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);
    memberCleanUpUser('editor', ['name' => 'Lê Biên Tập']);
    $invitation = memberCleanUpInvite($owner, 'khach-moi@example.test');

    app(Tenancy::class)->enter(1, function () use ($owner, $invitation): void {
        $names = fn ($page): array => array_column($page->viewData('cleanUp')['members'], 'name');
        $page = Livewire::withQueryParams(['nhom' => ['editor']])->actingAs($owner->fresh())->test(Index::class);
        expect($names($page))->toBe(['Lê Biên Tập'])->and($page->viewData('cleanUp')['total'])->toBe(1)->and($page->viewData('cleanUp')['invitations'])->toBe([]);
        $role = __('rbac.role.editor');
        $page->assertSeeHtml('wire:key="cl-filter" role="status"')->assertSee('Đang lọc theo nhóm “'.$role.'” — chỉ hiện người và lời mời của nhóm này.')
            ->assertSeeHtml(['wire:click="showAllCleanUp"', '>1 / 3</span>'])->assertSee(__('admin.ntf.see_all'))
            ->assertDontSee(__('admin.members.chip_role_aria', ['role' => $role]))   // the button is named by the words on it
            ->assertDontSeeHtml('id="members-clean-i"');   // a part with nothing in it is not drawn

        $viewers = Livewire::withQueryParams(['nhom' => ['viewer']])->actingAs($owner->fresh())->test(Index::class);
        expect($names($viewers))->toBe(['Đỗ Thu Hà'])->and(array_column($viewers->viewData('cleanUp')['invitations'], 'ulid'))->toBe([$invitation]);
        $viewers->assertSeeHtmlInOrder(['id="members-clean-m"', '>1 / 3</span>', 'id="members-clean-i"', '>1 / 1</span>'])
            ->call('showAllCleanUp')->assertOk()->assertSet('groups', [])
            ->assertDontSee('Đang lọc theo nhóm')->assertDontSeeHtml(' / 3</span>');
        expect((string) json_encode($viewers->effects['xjs'] ?? []))->toContain('members-clean-h')   // the button is gone: the focus goes to the heading
            ->and($names($viewers))->toBe(['Trần Chủ', 'Lê Biên Tập', 'Đỗ Thu Hà']);

        $two = Livewire::withQueryParams(['nhom' => ['khong-co', 'editor', 'viewer']])->actingAs($owner->fresh())->test(Index::class)
            ->assertSet('groups', ['editor'])->assertSee('Đang lọc theo nhóm “'.__('rbac.role.editor').'”');
        expect($names($two))->toBe(['Lê Biên Tập']);
    });
});

it('says that no one matches once the role has nobody left, and «Xem tất cả» brings the list back', function (): void {
    $owner = memberCleanUpUser('owner', ['name' => 'Trần Chủ']);
    memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);
    $editor = memberCleanUpUser('editor', ['name' => 'Lê Biên Tập']);

    app(Tenancy::class)->enter(1, function () use ($owner, $editor): void {
        $page = Livewire::withQueryParams(['nhom' => ['editor']])->actingAs($owner->fresh())->test(Index::class)
            ->assertDontSee(__('admin.members.nomatch'))
            ->call('askRemove', $editor->ulid)->call('confirmRemove')
            ->assertSet('groups', ['editor'])->assertSee('Đang lọc theo nhóm')->assertSee(__('admin.members.nomatch'))
            ->assertDontSee(__('admin.members.clean_empty'))->assertDontSee('Đỗ Thu Hà')->assertDontSeeHtml('id="members-clean-m"')
            ->call('showAllCleanUp')->assertSet('groups', [])->assertDontSee(__('admin.members.nomatch'));
        expect(array_column($page->viewData('cleanUp')['members'], 'name'))->toBe(['Trần Chủ', 'Đỗ Thu Hà']);
    });
});

it('shows the holders of the role even when none of them can be removed, each with why', function (): void {
    $owner = memberCleanUpUser('owner', ['name' => 'Trần Chủ']);
    memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::withQueryParams(['nhom' => ['owner']])->actingAs($owner->fresh())->test(Index::class)
            ->assertSee('Đang lọc theo nhóm “'.__('rbac.role.owner').'”')
            ->assertSeeHtmlInOrder(['id="members-clean-m"', '>1 / 2</span>', 'Trần Chủ', __('admin.members.why_you')])
            ->assertDontSee(__('admin.members.nomatch'))->assertDontSee(__('admin.members.clean_empty'))
            ->call('showAllCleanUp')->assertSet('groups', [])->assertSee('Đỗ Thu Hà');
    });

    memberCleanUpUser('owner', ['name' => 'Phạm Đồng Chủ']);
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::withQueryParams(['nhom' => ['owner']])->actingAs($owner->fresh())->test(Index::class)
            ->assertSee('Phạm Đồng Chủ')->assertSee(__('admin.members.why_level'))->assertSee(__('admin.members.why_you'))
            ->assertSeeHtml('>2 / 3</span>')->assertDontSeeHtml('wire:click="askRemove(');
    });
});

it('starts both parts from their first page when the filter comes off', function (): void {
    $owner = memberCleanUpUser('owner');
    $first = memberCleanUpUser('viewer', ['name' => 'Đỗ Thu An']);
    memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Bình']);
    memberCleanUpInvite($owner, 'khach-mot@example.test');
    $newest = memberCleanUpInvite($owner, 'khach-hai@example.test');
    DB::connection('pgsql_admin')->table('invitations')->where('ulid', $newest)->update(['sent_at' => now()->addMinute()]);

    app(Tenancy::class)->enter(1, function () use ($owner, $first, $newest): void {
        Livewire::withQueryParams(['nhom' => ['viewer']])->actingAs($owner->fresh())->test(Index::class)
            ->call('older', $first->ulid)->call('olderInvitations', $newest)
            ->assertSet('after', $first->ulid)->assertSet('invAfter', $newest)
            ->call('showAllCleanUp')
            ->assertSet('after', '')->assertSet('before', '')->assertSet('invAfter', '')->assertSet('invBefore', '');
    });
});

it('keeps the filter for a role whose Vietnamese name is long in bytes', function (): void {
    $owner = memberCleanUpUser('owner');
    $holder = memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);
    $name = trim(str_repeat('Biên tập viên ', 8));
    expect(strlen($name))->toBeGreaterThan(125)->and(mb_strlen($name))->toBeLessThanOrEqual(125);

    app(Tenancy::class)->enter(1, function () use ($owner, $holder, $name): void {
        $holder->assignRole(Role::findOrCreate($name, PermissionRegistry::GUARD));
        Livewire::withQueryParams(['nhom' => [$name]])->actingAs($owner->fresh())->test(Index::class)
            ->assertSet('groups', [$name])->assertSee('Đang lọc theo nhóm “'.$name.'”')->assertSee('Đỗ Thu Hà');
    });
});

it('leaves a role the website does not have out of the filter, and never names another website\'s role', function (): void {
    $owner = memberCleanUpUser('owner', ['name' => 'Trần Chủ']);
    memberCleanUpUser('viewer', ['name' => 'Đỗ Thu Hà']);
    app(Tenancy::class)->enter(2, fn () => Role::findOrCreate('Nhóm Website Khác', PermissionRegistry::GUARD));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        foreach (['Nhóm Website Khác', 'khong-co'] as $name) {
            $page = Livewire::withQueryParams(['nhom' => [$name]])->actingAs($owner->fresh())->test(Index::class)
                ->assertSet('groups', [])->assertSee('Đỗ Thu Hà')
                ->assertDontSee('Đang lọc theo nhóm')->assertDontSee(__('admin.members.nomatch'));
            expect($page->html())->not->toContain('Nhóm Website Khác');
        }
    });
});

it('removes neither the owner themselves, nor another owner, nor anyone or anything of another website', function (): void {
    $owner = memberCleanUpUser('owner');
    $second = memberCleanUpUser('owner');
    $elsewhere = memberCleanUpUser('owner', ['name' => 'Người Website Khác'], 2);
    memberCleanUpUser('viewer', [], 2);
    $foreign = memberCleanUpInvite($elsewhere, 'website-khac@example.test', 2);
    $before = fn (): string => (string) json_encode(DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->get());

    app(Tenancy::class)->enter(1, function () use ($owner, $second, $elsewhere, $foreign, $before): void {
        $stored = $before();
        $page = Livewire::actingAs($owner->fresh())->test(Index::class)->assertDontSee('Người Website Khác')->assertDontSee('website-khac');
        foreach ([$owner->ulid, $second->ulid, $elsewhere->ulid, 'sai'] as $ulid) {
            (clone $page)->call('askRemove', $ulid)->assertSet('confirmOpen', false)->call('confirmRemove');
        }
        (clone $page)->call('askRevoke', $foreign)->assertSet('revokeOpen', false)->assertDontSee('website-khac');
        expect($before())->toBe($stored);
    });
    expect(app(Tenancy::class)->enter(2, fn () => Invitation::query()->where('ulid', $foreign)->value('revoked_at')))->toBeNull();
});

it('refuses the owner everything else, and any other value', function (): void {
    $owner = memberCleanUpUser('owner');
    $member = memberCleanUpUser('viewer');
    $invitation = memberCleanUpInvite($owner, 'khach-moi@example.test');
    $cleanUp = ['askRemove', 'confirmRemove', 'askRevoke', 'confirmRevoke', 'older', 'newer', 'olderInvitations', 'newerInvitations', 'reloadList', 'showAllCleanUp'];
    // these only close or empty what the page itself holds
    $harmless = ['cancelRemove', 'cancelRevoke', 'closePanel', 'closeInvite', 'closeExplain', 'dismissToast', 'discardDraft'];
    $actions = array_filter((new ReflectionClass(Index::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn (ReflectionMethod $m): bool => ! $m->isStatic()
        && str_starts_with((string) $m->getFileName(), app_path('Modules/Admin/Livewire/Users'))
        && preg_match('/^(mount|render|updated|hydrate)/', $m->getName()) !== 1
        && ! in_array($m->getName(), [...$cleanUp, ...$harmless], true));
    expect(array_map(fn (ReflectionMethod $m): string => $m->getName(), $actions))->toContain('saveRoles', 'sendInvites', 'resendInvitation', 'reinvite', 'undo', 'askRemovePicked');

    app(Tenancy::class)->enter(1, function () use ($owner, $member, $invitation, $actions): void {
        memberCleanUpModule(true);
        $ticked = Livewire::actingAs($owner->fresh())->test(Index::class)->call('togglePick', [$member->ulid])->call('askRemovePicked');
        memberCleanUpModule(false);
        $ticked->call('confirmRemove')->assertForbidden();   // several at once is the screen's own, not the clean-up's

        $page = Livewire::actingAs($owner->fresh())->test(Index::class);
        foreach ($actions as $method) {
            $args = array_map(fn (ReflectionParameter $p): mixed => match (true) {
                (string) $p->getType() === 'array' => [$member->ulid],
                (string) $p->getType() === 'int' => 0,
                str_contains($method->getName(), 'nvit') => $invitation,
                default => $member->ulid,
            }, array_filter($method->getParameters(), fn (ReflectionParameter $p): bool => ! $p->isOptional()));
            (clone $page)->call($method->getName(), ...$args)->assertForbidden();
        }
        foreach (['search' => 'a', 'per' => 50, 'groups' => ['viewer'], 'tab' => 'loi-moi', 'panelFor' => $member->ulid, 'removeFor' => $member->ulid, 'removeBulk' => true, 'inviteOpen' => true, 'undoRoles' => ['ulid' => $member->ulid, 'roles' => ['owner']]] as $property => $value) {
            (clone $page)->set($property, $value)->assertForbidden();
        }
        expect($member->fresh()->roles()->pluck('name')->all())->toBe(['viewer']);
    });
});

it('follows the plan as it is at the click, for the owner and for the others', function (): void {
    $owner = memberCleanUpUser('owner');
    $admin = memberCleanUpUser('admin');
    $member = memberCleanUpUser('viewer');

    app(Tenancy::class)->enter(1, function () use ($owner, $admin, $member): void {
        $locked = Livewire::actingAs($owner->fresh())->test(Index::class);
        memberCleanUpModule(true);
        $locked->call('askRemove', $member->ulid)->assertSet('confirmOpen', true)->assertDontSeeHtml('members-clean-h');

        $open = Livewire::actingAs($admin->fresh())->test(Index::class)->call('askRemove', $member->ulid);
        memberCleanUpModule(false);
        $open->call('confirmRemove')->assertForbidden();
        expect($member->fresh()->roles()->count())->toBe(1);
    });
});

it('opens the list whatever the address says about the roles and the page', function (): void {
    $owner = memberCleanUpUser('owner', ['name' => 'Trần Chủ']);
    memberCleanUpUser('viewer', ['name' => 'Thành viên Một']);

    $this->actingAs($owner)->get('http://a.test/admin/users?nhom[0][]=a&nhom[0][]=b&after=xx&before=1')
        ->assertOk()->assertSee('Thành viên Một');
});

it('reads the members and the invitations page by page on a flat query budget', function (): void {
    $owner = memberCleanUpUser('owner', ['name' => 'Trần Chủ']);
    DB::connection('pgsql_admin')->table('site_features')->insert(['site_id' => 1, 'feature_key' => 'users.max', 'value' => '100', 'created_at' => now(), 'updated_at' => now()]);
    $more = function (int $from, int $to) use ($owner): void {
        foreach (range($from, $to) as $n) {
            memberCleanUpUser('viewer', ['name' => sprintf('Thành viên %02d', $n)]);
            memberCleanUpInvite($owner, sprintf('khach%02d@example.test', $n));
        }
    };
    $more(1, 2);
    $url = 'http://a.test/admin/users';
    $this->actingAs($owner)->get($url)->assertOk();
    $few = countQueries(fn () => $this->actingAs($owner)->get($url)->assertOk());
    $filtered = $url.'?nhom%5B0%5D=viewer';
    $fewFiltered = countQueries(fn () => $this->actingAs($owner)->get($filtered)->assertOk());
    $more(3, 24);
    $this->actingAs($owner)->get($url)->assertOk();   // changing a role empties the permission cache; this request fills it again
    $many = countQueries(fn () => $this->actingAs($owner)->get($url)->assertOk());
    $manyFiltered = countQueries(fn () => $this->actingAs($owner)->get($filtered)->assertOk()->assertSee(' / 25'));
    expect($many)->toBeLessThanOrEqual($few + 1)->and($manyFiltered)->toBeLessThanOrEqual($fewFiltered + 1);

    // a later page counts the rows before it: the same number of statements on the second page as on the third
    [$second, $third] = app(Tenancy::class)->enter(1, function () use ($owner): array {
        $page = Livewire::actingAs($owner->fresh())->test(Index::class);
        $second = $page->viewData('cleanUp')['older'];

        return [$second, $page->call('older', $second)->viewData('cleanUp')['older']];
    });
    $later = fn (string $after): int => countQueries(fn () => $this->actingAs($owner)->get($url.'?after='.$after)->assertOk()->assertSee(' / 25'));
    expect($later($third))->toBe($later($second));

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $page = Livewire::actingAs($owner->fresh())->test(Index::class);
        $view = $page->viewData('cleanUp');
        expect($view['members'])->toHaveCount(10)->and($view['invitations'])->toHaveCount(10)
            ->and($view['older'])->not->toBeNull()->and($view['invOlder'])->not->toBeNull();
        $page->assertSeeHtmlInOrder(['1–10 / 25', '1–10 / 24'])->assertSeeHtml(['aria-label="Phân trang thành viên"', 'aria-label="Phân trang lời mời"'])->assertDontSeeHtml('wire:model.live="per"');
        $next = $page->call('older', $view['older'])->call('olderInvitations', $view['invOlder'])->assertSeeHtmlInOrder(['11–20 / 25', '11–20 / 24'])->viewData('cleanUp');
        expect($next['members'])->toHaveCount(10)->and($next['invitations'])->toHaveCount(10)
            ->and(array_intersect(array_column($view['members'], 'ulid'), array_column($next['members'], 'ulid')))->toBe([])
            ->and($next['newer'])->not->toBeNull()->and($next['invNewer'])->not->toBeNull();
        $last = $page->call('older', $next['older'])->call('olderInvitations', $next['invOlder'])->assertSeeHtmlInOrder(['21–25 / 25', '21–24 / 24'])->viewData('cleanUp');
        expect($last['older'])->toBeNull()->and($last['invOlder'])->toBeNull();
        $page->call('newer', $last['newer'])->call('newerInvitations', $last['invNewer'])->assertSeeHtmlInOrder(['11–20 / 25', '11–20 / 24']);
    });

    // last, because the address a Livewire test is given stays for the ones after it: under a filter a later page keeps the counts, and «Xem tất cả» goes back to the first page of everyone
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $page = Livewire::withQueryParams(['nhom' => ['viewer']])->actingAs($owner->fresh())->test(Index::class);
        $view = $page->viewData('cleanUp');
        $page->call('older', $view['older'])->call('olderInvitations', $view['invOlder'])
            ->assertSeeHtmlInOrder(['>24 / 25</span>', '11–20 / 24', '>24 / 24</span>', '11–20 / 24'])
            ->call('showAllCleanUp')->assertSeeHtmlInOrder(['1–10 / 25', '1–10 / 24']);
    });
});
