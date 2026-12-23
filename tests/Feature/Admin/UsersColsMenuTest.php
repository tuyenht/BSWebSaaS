<?php

use App\Modules\Admin\Livewire\Users\Index;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * «Cột» on the members screen: each tab's table has its own optional columns, all shown by default,
 * saved per person. Hiding is a mark on the list (data-hide) that the stylesheet honours from the
 * table width only, so the cards keep every field.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableMembers();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Notification::fake();
    app(Tenancy::class)->enter(1, fn () => SiteFeature::query()->create(['feature_key' => 'users.max', 'value' => 100]));
});

/** An owner of site 1, or (with no permissions) a member who may not manage members. */
function colsActor(bool $owner = true): User
{
    $name = $owner ? 'owner' : 'viewer';
    $user = User::factory()->create(['name' => 'Cols '.$name, 'email' => 'cols-'.$name.'@example.test']);
    app(Tenancy::class)->enter(1, function () use ($user, $owner, $name): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $owner ? PermissionRegistry::tenantRoleTemplates('corporate')['owner']['level'] : 10, 'is_system' => true])->save();
        $role->syncPermissions($owner ? PermissionRegistry::TENANT_PERMISSIONS : []);
        $user->assignRole($role);
    });

    return $user;
}

/** The screen as $actor sees it on site 1, then $then runs in the same site context. */
function colsPage(User $actor, Closure $then): mixed
{
    return app(Tenancy::class)->enter(1, fn () => $then(Livewire::actingAs($actor->fresh())->test(Index::class)));
}

/** @return array<string, mixed> the stored choices of the members screen */
function colsStored(User $user): array
{
    // on the app's own connection: the write is still inside the request's transaction
    $raw = DB::table('users')->where('id', $user->id)->value('preferences');

    return json_decode((string) $raw, true)['lists'][Index::PREFS] ?? [];
}

/** The text of the first row's card line: the one the narrow forms draw instead of the columns. */
function colsCardLine(string $html): string
{
    preg_match('/<p class="list-line m-0">(.*?)<\/p>/s', $html, $line);

    return strip_tags($line[1] ?? '');
}

it('shows every column of both tabs by default', function (): void {
    colsPage(colsActor(), fn (Testable $page) => $page
        ->assertSet('memberCols', Index::MEMBER_COLS)
        ->assertSet('inviteCols', Index::INVITE_COLS)
        ->assertSeeHtml('data-cols="people" data-hide=""')
        ->assertSeeHtml('id="members-cols"')
        ->set('tab', 'loi-moi')
        ->assertSeeHtml('data-cols="invites" data-hide=""')
        ->assertSeeHtml('id="invites-cols"'));
});

it('saves what is hidden per person and per tab, and leaves the cards every field', function (): void {
    $owner = colsActor();
    app(Tenancy::class)->enter(1, fn () => app(InviteMember::class)->handle($owner, 'moi@example.test', [Role::findOrCreate('viewer', PermissionRegistry::GUARD)]));

    colsPage($owner, function (Testable $page) use ($owner): void {
        $page->set('memberCols', ['status'])
            ->assertSeeHtml('data-hide="email"')
            // the copy under the name is the one the table hides
            ->assertSeeHtml('<p class="list-sub m-0" data-col="email">');
        expect(colsCardLine($page->html()))->toContain('cols-owner@', __('admin.members.status_active'));
        expect(colsStored($owner))->toMatchArray(['cols' => ['status']])
            ->and(colsStored($owner))->not->toHaveKey('invite_cols');

        $page->set('memberCols', [])->assertSeeHtml('data-hide="email status"')
            ->set('tab', 'loi-moi')
            ->assertSeeHtml('data-hide=""')
            ->set('inviteCols', ['by'])
            ->assertSeeHtml('data-hide="roles sent"')
            ->assertSeeHtml('<p class="list-sub m-0" data-col="by">');
        expect(trim(colsCardLine($page->html())))->not->toBe('');
        expect(colsStored($owner))->toMatchArray(['cols' => [], 'invite_cols' => ['by']]);
    });

    colsPage($owner, fn (Testable $page) => $page->assertSet('memberCols', [])->assertSet('inviteCols', ['by']));

    $other = User::factory()->create(['name' => 'Other']);
    app(Tenancy::class)->enter(1, fn () => $other->assignRole(Role::findByName('owner', PermissionRegistry::GUARD)));
    colsPage($other, fn (Testable $page) => $page->assertSet('memberCols', Index::MEMBER_COLS)->assertSet('inviteCols', Index::INVITE_COLS));
});

it('keeps the page, the search and the ticked rows when the columns change', function (): void {
    $owner = colsActor();
    $member = User::factory()->create(['name' => 'Cols thanh vien']);
    app(Tenancy::class)->enter(1, function () use ($member): void {
        $role = Role::findOrCreate('viewer', PermissionRegistry::GUARD);
        $role->forceFill(['level' => 10])->save();
        $member->assignRole($role);
    });
    $after = strtoupper((string) $owner->ulid);

    colsPage($owner, fn (Testable $page) => $page
        ->set('search', 'cols')
        ->set('after', $after)
        ->set('picked', [$member->ulid])
        ->set('memberCols', ['email'])
        ->assertSet('search', 'cols')
        ->assertSet('after', $after)
        ->assertSet('picked', [$member->ulid]));
});

it('drops unknown keys from the browser and from the stored choice, in the fixed order', function (): void {
    $owner = colsActor();
    DB::connection('pgsql_admin')->table('users')->where('id', $owner->id)->update(['preferences' => json_encode(
        ['lists' => [Index::PREFS => ['cols' => ['status', 'name', 7, 'email'], 'invite_cols' => ['nope', 'sent']]]],
    )]);

    colsPage($owner, fn (Testable $page) => $page
        ->assertSet('memberCols', ['email', 'status'])
        ->assertSet('inviteCols', ['sent'])
        ->set('memberCols', ['status', 'roles', '<x>', 'email'])
        ->assertSet('memberCols', ['email', 'status'])
        ->set('inviteCols', ['sent', 'email', 'roles'])
        ->assertSet('inviteCols', ['roles', 'sent']));
    expect(colsStored($owner))->toMatchArray(['cols' => ['email', 'status'], 'invite_cols' => ['roles', 'sent']]);
});

it('offers no way to hide a required column', function (): void {
    colsPage(colsActor(), function (Testable $page): void {
        $html = $page->html();
        preg_match_all('/value="([a-z]+)" wire:model\.live="memberCols"/', $html, $offered);
        expect($offered[1])->toBe(Index::MEMBER_COLS)
            ->and(substr_count($html, 'checked disabled'))->toBe(2);
    });
});

it('refuses a member who may not manage members', function (): void {
    $viewer = colsActor(false);

    colsPage($viewer, fn (Testable $page) => $page->set('memberCols', [])->assertForbidden());
    expect(colsStored($viewer))->toBe([]);
});

it('hides each column only from the table width', function (): void {
    $css = (string) file_get_contents(resource_path('css/admin-list.css'));
    $at = strpos($css, "[data-cols='people'][data-hide~='email'] [data-col='email']");
    expect($at)->not->toBeFalse();
    // the block it stands in, then the one rule every selector below shares
    $before = substr($css, 0, (int) $at);
    expect(substr($before, (int) strrpos($before, '@container')))->toStartWith('@container list (width >= 56.25rem)');
    expect(preg_match('/^([^{}]*)\{([^{}]*)\}/', substr($css, (int) $at), $rule))->toBe(1)
        ->and(trim($rule[2]))->toBe('display: none;');

    foreach ([
        "[data-cols='people'][data-hide~='email'] [data-col='email']", "[data-cols='people'][data-hide~='status'] .list-c-st",
        "[data-cols='invites'][data-hide~='roles'] .list-c-f1", "[data-cols='invites'][data-hide~='by'] [data-col='by']",
        "[data-cols='invites'][data-hide~='sent'] .list-c-f2",
    ] as $selector) {
        expect($rule[1])->toContain($selector);
    }
});

it('names the support filter in the audit guide step, in every language', function (string $locale): void {
    $words = json_decode((string) file_get_contents(lang_path($locale.'.json')), true);

    expect($words['guide.audit.support'])->toContain('«'.$words['admin.audit.support_only'].'»');
})->with(['vi', 'en', 'ja', 'zh']);
