<?php

use App\Modules\Admin\Livewire\Platform\Sites\Detail;
use App\Modules\Admin\Livewire\Platform\Sites\Index;
use App\Modules\Admin\Livewire\Platform\Support\StartDialog;
use App\Modules\Admin\Support\SupportAccess;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Fixtures\LastPlaceTaken;

/*
 * Starting a support sign-in from the console (design 20's box, opened from design 04's website list
 * and website page): only staff with platform.sites.impersonate see the button or reach the box; the
 * box lists only the website's own members (never the staff member, never platform staff), says when
 * nobody may be signed in, asks for a reason and a duration, and sends the browser to a single-use
 * link on the website's platform subdomain — never on a domain the customer owns. A website that
 * refuses the link or ends the session sends the browser back, and the box opens again where it was.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy(); // customer T1 with websites A (a.test) and B (b.test), each with a verified platform subdomain
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users, site_settings, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app(PlatformAccess::class)->forgetMemo();
    app()->setLocale('vi');
    Notification::fake();
    Mail::fake();
    $admin = DB::connection('pgsql_admin');
    foreach ([1, 2] as $id) {
        $admin->table('sites')->where('id', $id)->update(['ulid' => (string) Str::ulid()]);
    }
    // the box answers on the console's host only: Livewire's test requests are built on this one
    $this->app->instance('request', Request::create(stHost().'/sites'));
});

function stStaff(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create(['name' => 'Staff '.$role]);
    app(PlatformAccess::class)->onPlatform(fn () => $user->assignRole($role));
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** Platform staff who may see the websites and nothing more (billing, given the websites to look at). */
function stViewer(): User
{
    $user = User::factory()->withAuthenticatorApp()->create(['name' => 'Staff viewer']);
    app(PlatformAccess::class)->onPlatform(function () use ($user): void {
        $user->assignRole('billing');
        $user->givePermissionTo('platform.sites.view');
    });
    app(PlatformAccess::class)->forgetMemo();

    return $user->fresh();
}

/** A user holding the corporate role template $role on website $site. */
function stMember(int $site, string $role, ?string $name = null, ?User $user = null): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$role];
    $perms = $tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions'];
    $user ??= User::factory()->create($name === null ? [] : ['name' => $name]);

    app(Tenancy::class)->enter($site, function () use ($role, $tpl, $perms, $user): void {
        $r = Role::findOrCreate($role, PermissionRegistry::GUARD);
        $r->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $r->syncPermissions($perms);
        $user->assignRole($r);
    });
    app(TeamContext::class)->forget();

    return $user;
}

/** $n more editors on website $site, written in one go. */
function stManyEditors(int $site, int $n): void
{
    stMember($site, 'editor', 'Seed editor');
    $roleId = (int) DB::connection('pgsql_admin')->table('roles')->where('site_id', $site)->where('name', 'editor')->value('id');
    $users = User::factory()->count($n)->create();
    DB::connection('pgsql_admin')->table('model_has_roles')->insert($users->map(fn (User $u): array => [
        'role_id' => $roleId, 'model_type' => User::class, 'model_id' => $u->id, 'site_id' => $site,
    ])->all());
}

function stUlid(int $site): string
{
    return (string) DB::connection('pgsql_admin')->table('sites')->where('id', $site)->value('ulid');
}

function stHost(): string
{
    return 'http://'.config('tenancy.platform_host');
}

/** The box, opened on website $site by $staff. */
function stBox(User $staff, int $site = 1): mixed
{
    return Livewire::actingAs($staff)->test(StartDialog::class)->call('open', stUlid($site));
}

function stIssued(): int
{
    return AuditLog::query()->where('action', 'support.session.issued')->count();
}

// ── who may start one ───────────────────────────────────────────────────────────────

it('draws «Đăng nhập hỗ trợ» and the box only for staff who may sign in as a customer', function (): void {
    stMember(1, 'owner');
    $ulid = stUlid(1);

    foreach (['support', 'super_admin'] as $role) {
        $staff = stStaff($role);
        $this->actingAs($staff)->get(stHost().'/sites')->assertOk()
            ->assertSee('data-sup-btn', false)->assertSee('data-xm="rb"', false)->assertSee('data-support-start', false)
            ->assertSee(__('admin.support.start_title'))
            // the row's button names its website for a screen reader, and says the session is logged
            ->assertSee('aria-label="'.e(__('admin.psites.support_aria', ['name' => (string) DB::connection('pgsql_admin')->table('sites')->where('id', 1)->value('name')])).'"', false)
            ->assertSee('title="'.e(__('admin.psites.support_hint')).'"', false);
        $this->actingAs($staff)->get(stHost().'/sites/'.$ulid)->assertOk()
            ->assertSee('data-sup-btn', false)->assertSee('data-support-start', false);
    }

    $viewer = stViewer();
    $this->actingAs($viewer)->get(stHost().'/sites')->assertOk()->assertSee('a.test')
        ->assertDontSee('data-sup-btn', false)->assertDontSee('data-support-start', false)->assertDontSee(__('admin.support.start_title'));
    $this->actingAs($viewer)->get(stHost().'/sites/'.$ulid)->assertOk()
        ->assertDontSee('data-sup-btn', false)->assertDontSee('data-support-start', false);
    Livewire::actingAs($viewer)->test(Index::class)->assertDontSeeHtml('data-sup-btn');
    Livewire::actingAs($viewer)->test(Detail::class, ['ulid' => $ulid])->assertDontSeeHtml('data-sup-btn');
});

it('refuses the box and every one of its actions to staff without the right', function (string $who): void {
    $owner = stMember(1, 'owner');
    $staff = $who === 'billing' ? stStaff('billing') : stViewer();

    Livewire::actingAs($staff)->test(StartDialog::class)->assertForbidden();

    // a staff member who loses the right with the box open can do nothing more in it
    $support = stStaff('support');
    $box = stBox($support)->assertSet('isOpen', true)->set('reason', 'Sửa menu');
    app(PlatformAccess::class)->onPlatform(fn () => $support->removeRole('support'));
    app(PlatformAccess::class)->forgetMemo();
    $support->unsetRelation('roles')->unsetRelation('permissions');

    $box->call('submit')->assertForbidden();
    Livewire::actingAs($support->fresh())->test(StartDialog::class)->assertForbidden();
    expect(stIssued())->toBe(0)
        ->and($owner->exists)->toBeTrue();
})->with(['billing', 'view only']);

it('is not there on a website\'s own host, whoever is signed in', function (): void {
    stMember(1, 'owner');
    $staff = stStaff('super_admin');
    $this->app->instance('request', Request::create('http://a.test/admin'));

    Livewire::actingAs($staff)->test(StartDialog::class)->assertNotFound();
    expect(stIssued())->toBe(0);
});

it('answers none of the box\'s actions on a website\'s own host, even for a box opened on the console', function (): void {
    stMember(1, 'owner');
    $staff = stStaff('super_admin');
    $box = stBox($staff)->assertSet('isOpen', true)->set('reason', 'Sửa menu');

    $this->app->instance('request', Request::create('http://a.test/admin'));

    $box->call('submit')->assertNotFound();
    expect(stIssued())->toBe(0);
});

// ── the members it offers ───────────────────────────────────────────────────────────

it('offers only the website\'s own members: the owner first, then by role, then by name; never the staff member or platform staff', function (): void {
    $staff = stStaff('support');
    stMember(1, 'viewer', 'Ánh Viewer');
    stMember(1, 'editor', 'Bình Editor');
    stMember(1, 'editor', 'An Editor');
    $owner = stMember(1, 'owner', 'Zô Owner');
    stMember(2, 'owner', 'Owner of B');
    stMember(1, 'admin', 'Staff on A', $staff);                       // the staff member is also on A
    stMember(1, 'owner', 'Billing on A', stStaff('billing'));         // platform staff on A
    // a member whose only role is in the trash is not a member
    $gone = User::factory()->create(['name' => 'Trashed role']);
    app(Tenancy::class)->enter(1, function () use ($gone): void {
        $role = Role::findOrCreate('thu-tu-cu', PermissionRegistry::GUARD);
        $role->forceFill(['level' => 10])->save();
        $gone->assignRole($role);
    });
    app(TeamContext::class)->forget();
    DB::connection('pgsql_admin')->table('roles')->where('site_id', 1)->where('name', 'thu-tu-cu')->update(['deleted_at' => now()]);
    // nor is one who holds another website's role here: the link would refuse them
    $foreign = stMember(2, 'editor', 'Role of B');
    $admin = DB::connection('pgsql_admin');
    $admin->table('model_has_roles')->insert(['site_id' => 1] + (array) $admin->table('model_has_roles')->where(['site_id' => 2, 'model_id' => $foreign->id])->first(['role_id', 'model_type', 'model_id']));

    $box = stBox($staff)->assertSet('lock', '')->assertSet('memberTotal', 4)->assertSet('member', $owner->ulid);
    $names = array_column($box->get('members'), 'name');

    expect($names)->toBe(['Zô Owner', 'An Editor', 'Bình Editor', 'Ánh Viewer'])
        ->and($names)->not->toContain('Owner of B')->not->toContain('Staff on A')->not->toContain('Billing on A')->not->toContain($gone->name)->not->toContain('Role of B');
    $box->assertSee('Zô Owner')->assertSee($owner->email)->assertDontSee(__('admin.support.start_member_cap', ['n' => 4, 'cap' => 50]));
});

it('shows at most 50 members and says how many there are', function (): void {
    $staff = stStaff('support');
    stMember(1, 'owner', 'Chủ website');
    stManyEditors(1, 55);

    $box = stBox($staff)->assertSet('memberTotal', 57);

    expect($box->get('members'))->toHaveCount(StartDialog::MEMBER_CAP)
        ->and($box->get('members')[0]['name'])->toBe('Chủ website');
    $box->assertSee(__('admin.support.start_member_cap', ['n' => '57', 'cap' => '50']));
});

it('reads the members in the same number of queries for 3 members as for 30', function (): void {
    $staff = stStaff('support');
    stMember(1, 'owner');
    stManyEditors(1, 1);
    stMember(2, 'owner');
    stManyEditors(2, 28);

    $count = function (int $site) use ($staff): int {
        $box = Livewire::actingAs($staff)->test(StartDialog::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $box->call('open', stUlid($site));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    // remembered lookups (the platform address) warm up for both websites first
    $count(1);
    $count(2);
    $small = $count(1);
    $large = $count(2);

    expect(count(Livewire::actingAs($staff)->test(StartDialog::class)->call('open', stUlid(2))->get('members')))->toBe(30)
        ->and($large)->toBe($small)
        ->and($large)->toBeLessThanOrEqual(12);
});

// ── when nobody may be signed in ────────────────────────────────────────────────────

it('says why nobody may be signed in, offers no members and issues nothing', function (string $case): void {
    $owner = stMember(1, 'owner');
    $staff = stStaff('support');
    match ($case) {
        'switched off' => app(Tenancy::class)->enter(1, fn () => app(SupportAccess::class)->set($owner, false)),
        'paused' => DB::connection('pgsql_admin')->table('sites')->where('id', 1)->update(['status' => 'suspended']),
        'no platform address' => DB::connection('pgsql_admin')->table('domains')->where('site_id', 1)->where('kind', 'subdomain')->update(['verified_at' => null]),
    };
    app(TeamContext::class)->forget();
    $code = $case === 'switched off' ? 'switched_off' : 'site_inactive';

    stBox($staff)
        ->assertSet('isOpen', true)->assertSet('lock', $code)->assertSet('members', [])
        ->assertSee(__('admin.support.'.$code))->assertSee(__('admin.support.start_lock_more_'.$code))
        ->assertSeeHtml('aria-describedby="sup-why"')
        ->set('reason', 'Sửa menu')->call('submit')
        ->assertNoRedirect();

    expect(stIssued())->toBe(0)->and(RateLimiter::attempts('support-issue:'.$staff->id))->toBe(0);
})->with(['switched off', 'paused', 'no platform address']);

// ── what it asks for ────────────────────────────────────────────────────────────────

it('asks for a reason before making a link', function (): void {
    stMember(1, 'owner');
    stBox(stStaff('support'))
        ->set('reason', '   ')->call('submit')
        ->assertSet('tried', true)->assertSet('isOpen', true)->assertNoRedirect()
        ->assertSee(__('admin.support.reason_required'));

    expect(stIssued())->toBe(0);
});

it('takes only a member shown in the list, a fixed duration and the website it opened on', function (): void {
    stMember(1, 'owner');
    $editor = stMember(1, 'editor');
    $ownerB = stMember(2, 'owner');
    $billing = stStaff('billing');
    stMember(1, 'owner', null, $billing);
    $staff = stStaff('support');

    foreach ([$ownerB->ulid, $billing->ulid, $staff->ulid, 'not-a-ulid'] as $ulid) {
        stBox($staff)->set('reason', 'Sửa menu')->set('member', $ulid)->call('submit')
            ->assertSet('failure', 'member_invalid')->assertNoRedirect()
            ->assertSee(__('admin.support.member_invalid'))->assertSee(__('admin.support.start_more_member_invalid'));
    }
    stBox($staff)->call('pickMinutes', 45)->assertSet('minutes', 30)->call('pickMinutes', 15)->assertSet('minutes', 15);

    expect(fn () => stBox($staff)->set('minutes', 45))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => stBox($staff)->set('siteUlid', stUlid(2)))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(fn () => stBox($staff)->set('members', [['ulid' => $ownerB->ulid, 'name' => 'x', 'email' => 'x', 'roles' => 'x']]))->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(stIssued())->toBe(0);

    // a reason longer than the box takes is cut to it, never stored longer
    stBox($staff)->set('member', $editor->ulid)->set('reason', str_repeat('a', 520))->call('submit')->assertRedirectContains('/admin/support/enter?token=');
    expect(mb_strlen((string) AuditLog::query()->where('action', 'support.session.issued')->sole()->meta['reason']))->toBe(StartDialog::REASON_MAX);
});

it('refuses a real member of the website who was not in the list the box showed', function (): void {
    stMember(1, 'owner');
    $staff = stStaff('support');
    $box = stBox($staff);
    // joined after the box opened, so not in the list it shows (the same as the 51st member past the cap)
    $late = stMember(1, 'editor', 'Vào sau');

    $box->set('reason', 'Sửa menu')->set('member', $late->ulid)->call('submit')
        ->assertSet('failure', 'member_invalid')->assertNoRedirect();

    expect(stIssued())->toBe(0)
        ->and(RateLimiter::attempts('support-issue:'.$staff->id))->toBe(0);
});

// ── the link ────────────────────────────────────────────────────────────────────────

it('sends the browser to a one-time link on the website\'s platform subdomain, even when the customer\'s own domain is the main one', function (): void {
    stMember(1, 'owner');
    $editor = stMember(1, 'editor', 'Biên tập');
    $staff = stStaff('support');
    $admin = DB::connection('pgsql_admin');
    $admin->table('domains')->where('site_id', 1)->update(['is_primary' => false]);
    $admin->table('domains')->insert([
        'site_id' => 1, 'hostname' => 'congty-anvinh.vn', 'kind' => 'custom', 'is_primary' => true,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $box = stBox($staff)->assertSet('siteHost', 'congty-anvinh.vn')
        ->set('member', $editor->ulid)->set('reason', '  Khách nhờ sửa menu  ')->call('pickMinutes', 15)
        // what the box says while the link is being made (drawn by the browser while it waits)
        ->assertSee(__('admin.support.start_busy', ['site' => 'A', 'member' => 'Biên tập']))
        ->call('submit')
        ->assertSet('busy', true);

    $link = (string) $box->effects['redirect'];
    expect(parse_url($link, PHP_URL_HOST))->toBe('a.test')
        ->and(parse_url($link, PHP_URL_PATH))->toBe('/admin/support/enter')
        ->and($link)->not->toContain('congty-anvinh.vn');

    // the issued row, and what is kept for a way back
    $row = AuditLog::query()->where('action', 'support.session.issued')->sole();
    expect($row->actor_id)->toBe($staff->id)
        ->and($row->site_id)->toBe(1)
        ->and($row->meta)->toBe(['member' => $editor->email, 'reason' => 'Khách nhờ sửa menu', 'minutes' => 15])
        ->and(session(StartDialog::PENDING))->toMatchArray(['site' => stUlid(1), 'member' => $editor->ulid, 'reason' => '  Khách nhờ sửa menu  ', 'minutes' => 15]);

    // the link signs the same browser in (the test client's own user agent, as the box's request had), on the website's host
    $this->get($link)->assertRedirect(route('admin.dashboard'))->assertStatus(303);
    $this->assertAuthenticatedAs($editor);
});

it('makes no link when another ask at the same moment took the last one', function (): void {
    stMember(1, 'owner');
    $staff = stStaff('support');
    LastPlaceTaken::on('support-issue:'.$staff->id, StartDialog::TRIES, 600);

    stBox($staff)->set('reason', 'Lần cuối')->call('submit')->assertNoRedirect()->assertSet('failure', 'rate_limited');
    expect(stIssued())->toBe(0);
});

it('stops a staff member who asks for more than 10 links in 10 minutes, keeping what they wrote', function (): void {
    $owner = stMember(1, 'owner');
    $staff = stStaff('support');

    for ($i = 1; $i <= StartDialog::TRIES; $i++) {
        stBox($staff)->set('reason', 'Lần '.$i)->call('submit')->assertRedirectContains('/admin/support/enter?token=');
    }
    stBox($staff)->set('reason', 'Lần 11')->call('submit')
        ->assertNoRedirect()->assertSet('failure', 'rate_limited')->assertSet('reason', 'Lần 11')->assertSet('isOpen', true)
        ->assertSee(__('admin.support.start_rate_limited'))->assertSee(__('admin.support.start_more_rate_limited'));

    expect(stIssued())->toBe(StartDialog::TRIES);

    $this->travel(StartDialog::TRIES_WINDOW + 1)->seconds();
    stBox($staff)->set('reason', 'Sau 10 phút')->call('submit')->assertRedirectContains('/admin/support/enter?token=');
    expect(stIssued())->toBe(StartDialog::TRIES + 1)->and($owner->exists)->toBeTrue();
});

it('makes one link when the same click arrives twice at once', function (): void {
    stMember(1, 'owner');
    $staff = stStaff('support');
    $box = stBox($staff)->set('reason', 'Sửa menu');

    // the first submit holds the lock while it makes its link
    $first = Cache::lock('support-issue-run:'.$staff->id, 10);
    expect($first->get())->toBeTrue();
    $box->call('submit')->assertNoRedirect()->assertSet('busy', false)->assertSet('failure', '');
    expect(stIssued())->toBe(0)->and(RateLimiter::attempts('support-issue:'.$staff->id))->toBe(0);
    $first->release();

    $box->call('submit')->assertRedirectContains('/admin/support/enter?token=')->assertSet('busy', true);
    // a second press while it is on its way makes no other link
    $box->call('submit');
    expect(stIssued())->toBe(1);
});

// ── the way back ────────────────────────────────────────────────────────────────────

it('opens the box again, the reason kept, when a website sends the browser back', function (string $code): void {
    stMember(1, 'owner');
    $editor = stMember(1, 'editor', 'Biên tập');
    $staff = stStaff('support');
    $pending = ['site' => stUlid(1), 'member' => $editor->ulid, 'reason' => 'Khách nhờ sửa menu', 'minutes' => 60, 'until' => now()->addMinutes(5)->getTimestamp()];

    $this->actingAs($staff)->withSession([StartDialog::PENDING => $pending])
        ->get(stHost().'/support/back?e='.$code.'&s='.stUlid(1))
        ->assertRedirect(route('platform.sites.index'))
        ->assertSessionHas(StartDialog::BACK, $code)
        ->assertSessionMissing('admin.notice');

    session()->flash(StartDialog::BACK, $code);
    Livewire::actingAs($staff)->test(StartDialog::class)
        ->assertSet('isOpen', true)->assertSet('siteUlid', stUlid(1))
        ->assertSet('reason', 'Khách nhờ sửa menu')->assertSet('minutes', 60)->assertSet('member', $editor->ulid)
        ->assertSet('failure', $code)
        ->assertSee(__('admin.support.'.$code))->assertSee(__('admin.support.start_more_'.$code));
})->with(['link_invalid', 'ended', 'member_invalid']);

it('opens the box again only once: the same way back a second time is the plain list', function (): void {
    $owner = stMember(1, 'owner');
    $staff = stStaff('support');
    $back = stHost().'/support/back?e=link_invalid&s='.stUlid(1);
    session()->put(StartDialog::PENDING, ['site' => stUlid(1), 'member' => $owner->ulid, 'reason' => 'Sửa', 'minutes' => 30, 'until' => now()->addMinutes(5)->getTimestamp()]);

    $this->actingAs($staff)->get($back)->assertSessionHas(StartDialog::BACK, 'link_invalid');
    $this->actingAs($staff)->get(stHost().'/sites')->assertOk()->assertSee(__('admin.support.start_more_link_invalid'));
    expect(session(StartDialog::PENDING))->toBeNull();

    $this->actingAs($staff)->get($back)->assertRedirect(route('platform.sites.index'))->assertSessionMissing(StartDialog::BACK);
    $this->actingAs($staff)->get(stHost().'/sites')->assertOk()->assertDontSee(__('admin.support.start_more_link_invalid'));
});

it('says the session ended on the plain list when there is no box to open again', function (string $case): void {
    $owner = stMember(1, 'owner');
    $staff = stStaff('support');
    $pending = ['site' => stUlid(1), 'member' => $owner->ulid, 'reason' => 'Sửa', 'minutes' => 30, 'until' => now()->addMinutes(5)->getTimestamp()];
    $session = $case === 'nothing pending' ? [] : [StartDialog::PENDING => $pending];
    $site = $case === 'another website' ? stUlid(2) : stUlid(1);

    $this->actingAs($staff)->withSession($session)->get(stHost().'/support/back?e=ended&s='.$site)
        ->assertRedirect(route('platform.sites.index'))
        ->assertSessionMissing(StartDialog::BACK)
        ->assertSessionHas('admin.notice', __('admin.support.ended'));
    // the frame shows it once, as a toast
    $this->actingAs($staff)->get(stHost().'/sites')->assertOk()->assertSee(substr(Js::from(['notice' => __('admin.support.ended')])->toHtml(), strlen("JSON.parse('{"), -strlen("}')")), false);

    // a refused link with nothing to open again says nothing
    $this->actingAs($staff)->get(stHost().'/support/back?e=link_invalid&s='.stUlid(1))->assertSessionMissing('admin.notice');
})->with(['nothing pending', 'another website']);

it('opens the box again on the website\'s lock when it was switched off or paused meanwhile', function (): void {
    $owner = stMember(1, 'owner');
    $staff = stStaff('support');
    app(Tenancy::class)->enter(1, fn () => app(SupportAccess::class)->set($owner, false));
    app(TeamContext::class)->forget();

    session()->put(StartDialog::PENDING, ['site' => stUlid(1), 'member' => $owner->ulid, 'reason' => 'Sửa', 'minutes' => 30, 'until' => now()->addMinutes(5)->getTimestamp()]);
    session()->flash(StartDialog::BACK, 'switched_off');

    $this->actingAs($staff)->get(stHost().'/sites')->assertOk()
        ->assertSee(__('admin.support.switched_off'))->assertSee(__('admin.support.start_lock_more_switched_off'));
});

it('goes to the plain website list when nothing is pending, the code is unknown, the website is not the one pending or the staff member may not start one', function (string $case): void {
    $owner = stMember(1, 'owner');
    $staff = $case === 'no right' ? stViewer() : stStaff('support');
    $pending = ['site' => stUlid(1), 'member' => $owner->ulid, 'reason' => 'Sửa', 'minutes' => 30, 'until' => now()->addMinutes(5)->getTimestamp()];
    $session = match ($case) {
        'nothing pending' => [],
        'pending too old' => [StartDialog::PENDING => ['until' => now()->subSecond()->getTimestamp()] + $pending],
        default => [StartDialog::PENDING => $pending],
    };
    $code = $case === 'unknown code' ? 'expired' : 'link_invalid';
    $site = match ($case) {
        'another website' => '&s='.stUlid(2),
        'no website' => '',
        default => '&s='.stUlid(1),
    };

    $this->actingAs($staff)->withSession($session)->get(stHost().'/support/back?e='.$code.$site)
        ->assertRedirect(route('platform.sites.index'))
        ->assertSessionMissing(StartDialog::BACK);
    $this->actingAs($staff)->get(stHost().'/support/back?e[]=link_invalid')
        ->assertRedirect(route('platform.sites.index'))->assertSessionMissing(StartDialog::BACK);

    if ($case !== 'no right') {
        Livewire::actingAs($staff)->test(StartDialog::class)->assertSet('isOpen', false)->assertSet('siteUlid', '');
    }
})->with(['nothing pending', 'pending too old', 'unknown code', 'no right', 'another website', 'no website']);
