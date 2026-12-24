<?php

use App\Modules\Admin\Livewire\Users\Index;
use App\Modules\Admin\Notifications\SupportSignInNotification;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Support\NotificationFeed;
use App\Modules\Notifications\Support\NotificationSearchText;
use App\Modules\Notifications\Support\Notify;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * A notice reads wholly in its reader's language: a role's name and a screen's name are stored as
 * codes and worded when shown, whatever language the person who caused the notice was using. A notice
 * stored with words already in it reads as it was stored.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    enableMembers();
    DB::connection('pgsql_admin')->statement('truncate site_notifications, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    config(['app.debug' => false]);
});

/** A new member of website 1 holding the role $name at $level with $permissions. */
function readerMember(string $name, int $level, array $permissions = ['media.view'], bool $system = true): User
{
    $user = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($name, $level, $permissions, $system, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $level, 'is_system' => $system])->save();
        $role->syncPermissions($permissions);
        $user->assignRole($role);
    });
    app(TeamContext::class)->forget();

    return $user->fresh() ?? $user;
}

function readerNotice(User $user): SiteNotification
{
    return app(Tenancy::class)->enter(1, fn () => SiteNotification::query()->where('user_id', $user->id)->orderByDesc('id')->firstOrFail());
}

/** Whether the Notifications page's search walk finds $user's notice by $typed. */
function readerFinds(User $user, string $typed): bool
{
    return app(Tenancy::class)->enter(1, fn (): array => app(NotificationFeed::class)
        ->matches($user, null, false, NotificationSearchText::words($typed), 10)) !== [];
}

it('words a role change in the reader\'s language, whatever language the manager used', function (string $actorLocale, string $readerLocale): void {
    $owner = readerMember('owner', 90, PermissionRegistry::TENANT_PERMISSIONS);
    $member = readerMember('viewer', 10);
    readerMember('editor', 30);
    readerMember('Kho vận', 5, system: false);

    app()->setLocale($actorLocale);
    app(Tenancy::class)->enter(1, fn () => Livewire::actingAs($owner->fresh())->test(Index::class)
        ->call('openPanel', $member->ulid)->set('panelRoles', ['editor', 'Kho vận'])->call('saveRoles'));

    $notice = readerNotice($member);
    expect($notice->data['roles'])->toBe([['name' => 'editor', 'system' => true], ['name' => 'Kho vận', 'system' => false]]);

    app()->setLocale($readerLocale);
    $label = __('rbac.role.editor');
    expect($notice->summary())->toBe(__('notifications.member.role_changed', ['actor' => $owner->name, 'roles' => $label.', Kho vận']))
        ->and($notice->summary())->not->toContain(__('rbac.role.editor', locale: $actorLocale))
        ->and(readerFinds($member, $label))->toBeTrue()
        ->and(readerFinds($member, 'kho van'))->toBeTrue()
        ->and(readerFinds($member, $label.', Kho vận'))->toBeTrue(); // as the notice shows them
})->with([['en', 'vi'], ['vi', 'en'], ['vi', 'ja'], ['en', 'zh']]);

it('finds a built-in role in every language beside long roles of the website\'s own, and leaves the language as it was', function (): void {
    $reader = readerMember('viewer', 10);
    $own = [str_repeat('Tổ kho ', 17), str_repeat('Tổ hàng ', 15)];
    app()->setLocale('ja');
    app(Tenancy::class)->enter(1, fn () => Notify::user($reader->id, 'member.role_changed', ['actor' => 'Nguyễn Văn Nam', 'roles' => [
        ['name' => $own[0], 'system' => false], ['name' => $own[1], 'system' => false], ['name' => 'editor', 'system' => true],
    ]]));

    expect(app()->getLocale())->toBe('ja');
    foreach (['vi', 'en', 'ja', 'zh'] as $locale) {
        expect(readerFinds($reader, __('rbac.role.editor', locale: $locale)))->toBeTrue("the role in {$locale}");
    }
});

it('words a request for a screen in the reader\'s language, whatever language the member used', function (string $actorLocale, string $readerLocale): void {
    $admin = readerMember('admin', 70, PermissionRegistry::TENANT_PERMISSIONS);
    $member = readerMember('media-only', 10, system: false);

    $this->actingAs($member)->withSession(['locale' => $actorLocale])
        ->post('http://a.test/admin/access-requests', ['screen' => 'admin.settings.general', 'back' => '/admin/settings/general'])
        ->assertStatus(303);

    $notice = readerNotice($admin);
    expect($notice->data['screen_route'])->toBe('admin.settings.general')
        ->and($notice->data)->not->toHaveKey('screen');

    app()->setLocale($readerLocale);
    expect($notice->summary())->toBe(__('notifications.member.access_requested', ['actor' => $member->name, 'screen' => __('admin.settings')]))
        ->and($notice->summary())->not->toContain(__('admin.settings', locale: $actorLocale))
        ->and(readerFinds($admin, __('admin.settings')))->toBeTrue();
})->with([['en', 'vi'], ['vi', 'en'], ['vi', 'ja'], ['en', 'zh']]);

it('reads a notice stored with words already in it as it was stored', function (): void {
    $reader = readerMember('viewer', 10);
    app(Tenancy::class)->enter(1, function () use ($reader): void {
        Notify::user($reader->id, 'member.role_changed', ['actor' => 'An', 'roles' => 'Biên tập viên']);
    });
    app()->setLocale('en');
    expect(readerNotice($reader)->summary())->toBe(__('notifications.member.role_changed', ['actor' => 'An', 'roles' => 'Biên tập viên']))
        ->and(readerFinds($reader, 'bien tap'))->toBeTrue();

    app(Tenancy::class)->enter(1, fn () => Notify::user($reader->id, 'member.access_requested', ['actor' => 'An', 'screen' => 'Cài đặt']));
    expect(readerNotice($reader)->summary())->toBe(__('notifications.member.access_requested', ['actor' => 'An', 'screen' => 'Cài đặt']));
});

it('still reads sensibly when the role or the screen no longer exists', function (): void {
    $reader = readerMember('viewer', 10);
    app()->setLocale('vi');

    app(Tenancy::class)->enter(1, fn () => Notify::user($reader->id, 'member.role_changed', [
        'actor' => 'An', 'roles' => [['name' => 'retired-role', 'system' => true], ['name' => 'Đã xóa', 'system' => false]],
    ]));
    expect(readerNotice($reader)->summary())->toBe(__('notifications.member.role_changed', ['actor' => 'An', 'roles' => 'retired-role, Đã xóa']));

    app(Tenancy::class)->enter(1, fn () => Notify::user($reader->id, 'member.access_requested', ['actor' => 'An', 'screen_route' => 'admin.gone.index']));
    expect(readerNotice($reader)->summary())->toBe(__('notifications.member.access_requested', ['actor' => 'An', 'screen' => __('errors.this_item')]));
});

it('names support staff without a name in the reader\'s language, on the bell and in the mail', function (): void {
    $owner = readerMember('owner', 90);
    $note = new SupportSignInNotification('', 'Lan', 'Sửa menu', '10:30 17/12/2026');

    app()->setLocale('en');
    app(Tenancy::class)->enter(1, fn () => Notify::user($owner->id, 'security.support_sign_in', $note->toSiteDatabase($owner)['data']));
    $notice = readerNotice($owner);

    foreach (['vi', 'en'] as $locale) {
        app()->setLocale($locale);
        expect($notice->summary())->toContain(__('admin.support.staff'))
            ->and(readerFinds($owner, __('admin.support.staff')))->toBeTrue()
            ->and(implode(' ', $note->toMail($owner)->introLines))->toContain(__('admin.support.staff'));
    }
});
