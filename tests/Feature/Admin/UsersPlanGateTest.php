<?php

use App\Modules\Admin\Livewire\AcceptInvitation;
use App\Modules\Admin\Livewire\Users\Index;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Registry\ModuleCatalog;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Thành viên» on a website whose plan has no members module (board «Thành viên», the locked card).
 * The menu and the search never list the screen there; the screen itself answers with the card, reads
 * nothing of a member, a role or an invitation, and refuses every later request (livewire/update skips
 * the route). Membership itself is untouched: members keep working, an invitation sent is still answered.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    config(['support.mailbox' => 'hotro@example.test']);
    Notification::fake();
    fakePwnedVerifier();
});

afterEach(function (): void {
    app(UpgradeInvitation::class)->set(false);
});

/** A fresh user holding the corporate role template $name on site 1. */
function planGateMember(string $name, array $attributes = []): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $user = User::factory()->create($attributes);
    app(Tenancy::class)->enter(1, function () use ($name, $tpl, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
        $user->assignRole($role);
    });

    return $user;
}

/** $by invites $email to site 1 as a viewer; returns the plain token. */
function planGateInvite(User $by, string $email): string
{
    return app(Tenancy::class)->enter(1, fn (): string => app(InviteMember::class)
        ->handle($by->fresh(), $email, [Role::findByName('viewer', PermissionRegistry::GUARD)])->token);
}

/** Site 1's members module, switched on or off through site_modules (the site has no type, which grants nothing). */
function planGateModule(bool $on): void
{
    enableMembers();
    DB::connection('pgsql_admin')->table('site_modules')->where('site_id', 1)->where('module_key', 'users')->update(['enabled' => $on]);
    app()->forgetInstance(Entitlement::class);
}

/**
 * Everything the screen may change on site 1: roles held, invitations, the actor's preferences. Call inside
 * the site: what the page wrote is seen on its own connection only, before the transaction ends.
 */
function planGateStored(): string
{
    return (string) json_encode([
        DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->get(),
        DB::table('invitations')->orderBy('id')->get(),
        DB::table('invitation_roles')->orderBy('invitation_id')->orderBy('role_id')->get(),
        DB::table('users')->orderBy('id')->get(['id', 'preferences']),
    ]);
}

/** The public methods a browser may call on the screen: its own and its concerns', without Livewire's hooks. */
function planGateActions(): array
{
    $own = array_filter((new ReflectionClass(Index::class))->getMethods(ReflectionMethod::IS_PUBLIC), fn (ReflectionMethod $m): bool => ! $m->isStatic()
        && str_starts_with((string) $m->getFileName(), app_path('Modules/Admin/Livewire/Users'))
        && preg_match('/^(mount|render|updated|hydrate)/', $m->getName()) !== 1);

    return array_values($own);
}

/** The locked card of $html: its state, heading, line and links. */
function planGateCard(string $html): array
{
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
    $xp = new DOMXPath($dom);
    $card = $xp->query('//*[@data-state="plan"]')?->item(0);
    expect($card)->toBeInstanceOf(DOMElement::class, 'no plan card');
    /** @var DOMElement $card */
    $links = [];
    foreach ($xp->query('.//a', $card) ?: [] as $a) {
        /** @var DOMElement $a */
        $links[] = ['text' => trim(preg_replace('/\s+/', ' ', $a->textContent) ?? ''), 'href' => $a->getAttribute('href'), 'navigate' => $a->hasAttribute('wire:navigate')];
    }

    return [
        'upsell' => $card->getAttribute('data-upsell'),
        'h1' => trim($xp->query('//h1')?->item(0)?->textContent ?? ''),
        'h2' => trim($xp->query('.//h2', $card)?->item(0)?->textContent ?? ''),
        'p' => trim($xp->query('.//p', $card)?->item(0)?->textContent ?? ''),
        'links' => $links,
    ];
}

it('shows the locked card in the words of the platform’s upgrade invitation', function (bool $invite, string $title, string $text, array $links): void {
    app(UpgradeInvitation::class)->set($invite);
    $owner = planGateMember('owner');

    $html = (string) $this->actingAs($owner)->withSession(['locale' => 'vi'])->get('http://a.test/admin/users')->assertOk()->getContent();

    expect(planGateCard($html))->toBe(['upsell' => $invite ? '1' : '0', 'h1' => 'Thành viên', 'h2' => $title, 'p' => $text, 'links' => $links]);
})->with([
    'invitation on' => [true, 'Gói hiện tại chưa có Thành viên', 'Mời đồng nghiệp cùng viết bài, mỗi người một nhóm quyền riêng.',
        [['text' => 'Xem gói nâng cấp', 'href' => 'http://a.test/admin/settings/plan-usage#pu-plans', 'navigate' => true]]],
    'invitation off' => [false, 'Thành viên', 'Chưa bật cho website này — liên hệ hỗ trợ.', []],
]);

it('prints and reads nothing of a member, a role or an invitation, whatever the address asks for', function (): void {
    $owner = planGateMember('admin');   // the website's owner alone keeps the clean-up list
    $member = planGateMember('viewer', ['name' => 'Đỗ Thu Hà', 'email' => 'thu-ha@example.test']);
    planGateInvite($owner, 'khach-moi@example.test');

    foreach (['', '?mo='.$member->ulid, '?mo=sai', '?xem=loi-moi', '?q=thu', '?nhom[0]=viewer'] as $query) {
        $html = (string) $this->actingAs($owner)->get('http://a.test/admin/users'.$query)->assertOk()->getContent();
        expect($html)->toContain('data-state="plan"')
            ->not->toContain('Đỗ Thu Hà')->not->toContain('thu-ha')->not->toContain('khach-moi')
            ->not->toContain($member->ulid)->not->toContain(__('admin.member_not_found'));
    }

    $read = [];
    $actor = $owner->fresh();
    app(Tenancy::class)->enter(1, function () use ($actor, &$read): void {
        DB::listen(function (QueryExecuted $query) use (&$read): void {
            $read[] = $query->sql;
        });
        Livewire::actingAs($actor)->test(Index::class)->assertSeeHtml('data-state="plan"');
    });
    expect($read)->not->toBeEmpty()
        ->and(array_values(array_filter($read, fn (string $sql): bool => preg_match('/(from|join) "(users|invitations|invitation_roles|member_category_scopes)"/', $sql) === 1)))->toBe([]);
});

it('refuses every public method of the screen, and any value sent to it', function (): void {
    $owner = planGateMember('admin');   // the website's owner alone keeps the clean-up list
    $member = planGateMember('viewer');
    planGateInvite($owner, 'khach-moi@example.test');
    planGateModule(true);
    $actor = $owner->fresh();
    $actions = planGateActions();
    expect(array_map(fn (ReflectionMethod $m): string => $m->getName(), $actions))
        ->toContain('saveRoles', 'confirmRemove', 'sendInvites', 'resendInvitation', 'confirmRevoke', 'openBulkPanel', 'undo', 'closePanel');

    app(Tenancy::class)->enter(1, function () use ($actor, $member, $actions): void {
        $open = Livewire::actingAs($actor)->test(Index::class)->assertSee($member->name);
        // the same page, its website's plan changed meanwhile; and the locked card's own page
        planGateModule(false);
        $locked = Livewire::actingAs($actor)->test(Index::class);
        $before = planGateStored();

        foreach ([$open, $locked] as $page) {
            foreach ($actions as $method) {
                $args = array_map(fn (ReflectionParameter $p): mixed => match ((string) $p->getType()) {
                    'array' => [$member->ulid],
                    'int' => 0,
                    default => $member->ulid,
                }, array_filter($method->getParameters(), fn (ReflectionParameter $p): bool => ! $p->isOptional()));
                (clone $page)->call($method->getName(), ...$args)->assertForbidden();
            }
            foreach (['search' => 'a', 'per' => 50, 'tab' => 'loi-moi', 'panelFor' => $member->ulid, 'inviteOpen' => true] as $property => $value) {
                (clone $page)->set($property, $value)->assertForbidden();
            }
            (clone $page)->call('$refresh')->assertForbidden();
        }
        expect(planGateStored())->toBe($before);
    });
});

it('writes nothing for a change prepared before the plan lost the module, and the same change goes through with it', function (string $call, Closure $prepare): void {
    $owner = planGateMember('admin');   // the website's owner alone keeps the clean-up list
    planGateMember('editor');
    $member = planGateMember('viewer');
    planGateInvite($owner, 'khach-moi@example.test');
    $this->travel(InviteMember::RESEND_COOLDOWN_SECONDS + 1)->seconds();
    planGateModule(true);
    $actor = $owner->fresh();

    app(Tenancy::class)->enter(1, function () use ($actor, $member, $call, $prepare): void {
        $invitation = Invitation::query()->where('email', 'khach-moi@example.test')->value('ulid');
        $page = Livewire::actingAs($actor)->test(Index::class);
        $args = $prepare($page, $member->ulid, $invitation) ?? [];
        $before = planGateStored();

        planGateModule(false);
        (clone $page)->call($call, ...$args)->assertForbidden();
        expect(planGateStored())->toBe($before);
        Notification::assertNothingSent();

        planGateModule(true);
        (clone $page)->call($call, ...$args)->assertOk();
        expect(planGateStored())->not->toBe($before);
    });
})->with([
    'the roles of one member' => ['saveRoles', function (Testable $page, string $member): void {
        $page->call('openPanel', $member)->set('panelRoles', ['editor']);
    }],
    'the roles of the ticked members' => ['saveRoles', function (Testable $page, string $member): void {
        $page->call('togglePick', [$member])->call('openBulkPanel')->set('panelRoles', ['editor']);
    }],
    'a removal' => ['confirmRemove', function (Testable $page, string $member): void {
        $page->call('askRemove', $member);
    }],
    'the removal of the ticked members' => ['confirmRemove', function (Testable $page, string $member): void {
        $page->call('togglePick', [$member])->call('askRemovePicked');
    }],
    'an invitation withdrawn' => ['confirmRevoke', function (Testable $page, string $member, string $invitation): void {
        $page->call('askRevoke', $invitation);
    }],
    'an invitation sent again' => ['resendInvitation', fn (Testable $page, string $member, string $invitation): array => [$invitation]],
]);

it('sends no invitation', function (): void {
    $owner = planGateMember('owner');
    planGateMember('viewer');
    planGateModule(true);
    $actor = $owner->fresh();

    app(Tenancy::class)->enter(1, function () use ($actor): void {
        $page = Livewire::actingAs($actor)->test(Index::class)->call('openInvite')->assertSet('inviteOpen', true)
            ->set('inviteEmail', 'moi@example.test')->set('inviteRoles', ['viewer']);
        planGateModule(false);
        $page->call('sendInvites')->assertForbidden();
        expect(Invitation::query()->count())->toBe(0);
    });
    Notification::assertNothingSent();
});

it('works as before once the module is switched on for the website, and on a company website', function (Closure $grant): void {
    $owner = planGateMember('owner');
    $member = planGateMember('viewer', ['name' => 'Đỗ Thu Hà']);
    planGateMember('editor');
    $grant();
    app()->forgetInstance(Entitlement::class);

    $this->actingAs($owner)->get('http://a.test/admin/users')->assertOk()
        ->assertSee('Đỗ Thu Hà')->assertDontSee('data-state="plan"', false);

    app(Tenancy::class)->enter(1, function () use ($owner, $member): void {
        Livewire::actingAs($owner->fresh())->test(Index::class)
            ->call('openPanel', $member->ulid)->set('panelRoles', ['editor'])->call('saveRoles')->assertHasNoErrors();
        expect($member->fresh()->roles()->pluck('name')->all())->toBe(['editor']);
    });
})->with([
    'switched on' => [fn () => planGateModule(true)],
    'company website' => [function (): void {
        $db = DB::connection('pgsql_admin');
        $db->table('sites')->where('id', 1)->update(['site_type_id' => $db->table('site_types')->where('key', 'corporate')->value('id')]);
    }],
]);

it('tells a member without the permission about the permission first, then the plan', function (): void {
    app(UpgradeInvitation::class)->set(true);
    $viewer = planGateMember('viewer');

    $this->actingAs($viewer)->get('http://a.test/admin/users')->assertOk()
        ->assertSee(__('admin.members.noperm_title'))
        ->assertDontSee('data-state="plan"', false)->assertDontSee(__('admin.members.plan_up_title'));
});

it('answers an update sent to the website’s own address in the same order: the permission, then the plan', function (string $role, string $page): void {
    config(['app.debug' => false]);
    $member = planGateMember($role);
    $snapshot = screenSnapshot((string) $this->actingAs($member)->withSession(['locale' => 'vi'])->get('http://a.test/admin/users')->assertOk()->getContent(), 'admin.users.index');

    $body = (string) postLivewire('http://a.test/livewire/update', $snapshot, 'openInvite')->assertForbidden()->getContent();

    expect($body)->toContain('data-te-page="'.$page.'"');
    $page === 'lock'
        ? expect($body)->toContain(__('errors.lock.title', ['module' => 'Thành viên']))
        : expect($body)->not->toContain(__('errors.lock.line'));
})->with([
    'the owner' => ['owner', 'lock'],
    'a member who may not manage members' => ['viewer', 'noperm'],
]);

it('shows platform staff the card too, and refuses their later requests', function (): void {
    $member = planGateMember('viewer', ['name' => 'Đỗ Thu Hà']);
    $staff = User::factory()->create();
    app(PlatformAccess::class)->onPlatform(fn () => $staff->assignRole('super_admin'));
    app(PlatformAccess::class)->forgetMemo();

    app(Tenancy::class)->enter(1, function () use ($staff, $member): void {
        Livewire::actingAs($staff->fresh())->test(Index::class)
            ->assertSeeHtml('data-state="plan"')->assertDontSee($member->name)
            ->call('openPanel', $member->ulid)->assertForbidden();
    });
});

it('names the members and roles screens on the refusal page as the menu does, in every admin language', function (string $locale): void {
    $labels = array_column(ModuleCatalog::all(), 'label', 'key');

    expect($labels['users'][$locale])->toBe(__('admin.members.title', [], $locale))
        ->and($labels['roles'][$locale])->toBe(__('admin.roles.title', [], $locale));
})->with(['vi', 'en', 'ja', 'zh']);

it('takes nobody’s place on the website away: members keep working and an invitation sent is still accepted', function (): void {
    $owner = planGateMember('owner');
    $viewer = planGateMember('viewer');
    $token = planGateInvite($owner, 'khach-moi@example.test');
    $invited = User::factory()->create(['email' => 'khach-moi@example.test']);

    $this->actingAs($viewer)->get('http://a.test/admin')->assertOk();

    app(Tenancy::class)->enter(1, function () use ($invited, $token): void {
        Livewire::actingAs($invited)->test(AcceptInvitation::class, ['token' => $token])->call('join')->assertHasNoErrors();
        expect($invited->fresh()->roles()->pluck('name')->all())->toBe(['viewer']);
    });
});
