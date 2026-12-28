<?php

use App\Modules\Admin\Livewire\Platform\Staff\Index;
use App\Modules\Admin\Notifications\PlatformStaffInvitationNotification;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\AcceptPlatformInvitation;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\Tenancy;
use Dom\HTMLDocument;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->freezeSecond();
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    Notification::fake();
    $this->host = 'http://'.config('tenancy.platform_host');
    $this->ha = staffScreenPerson('Trần Thu Hà', 'ha.tran@example.test', 'super_admin');
    $this->nhung = staffScreenPerson('Võ Thị Hồng Nhung', 'nhung.vo@example.test', 'support');
});

function staffScreenPerson(string $name, string $email, ?string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create(['name' => $name, 'email' => $email]);
    if ($role !== null) {
        app(PlatformStaffRoster::class)->setRole($user, $role);
    }
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

function staffScreenInvite(string $email, string $role = 'support'): PlatformInvitation
{
    return app(InvitePlatformStaff::class)->handle(test()->ha, $email, $role, null)->invitation;
}

function staffScreen(?User $as = null): Testable
{
    return Livewire::actingAs($as ?? test()->ha)->test(Index::class);
}

function staffRoleNow(User $user): ?string
{
    return app(PlatformStaffRoster::class)->roleOf($user);
}

it('is reached by those who manage the staff, from the menu too; other operators read why not', function (): void {
    $path = $this->host.'/staff';
    $this->get($path)->assertRedirect(route('platform.login'));

    $page = $this->actingAs($this->ha)->get($path)->assertOk()->assertSee('nhung.vo@example.test');
    expect($page->getContent())->toContain('href="'.route('platform.staff.index').'"');

    foreach (['support', 'billing'] as $role) {
        $other = staffScreenPerson('Lê Văn Khác', $role.'@example.test', $role);
        $this->flushSession();
        $this->actingAs($other)->get($path)->assertOk()
            ->assertSee(__('staff.noperm_title'))
            ->assertSee(__('staff.noperm_text', ['group' => PlatformStaffWords::group($role)]))
            ->assertDontSee('nhung.vo@example.test')
            ->assertDontSee('href="'.route('platform.staff.index').'"', false);
    }

    $this->flushSession();
    $this->actingAs(staffScreenPerson('Người ngoài', 'ngoai@example.test', null))->get($path)->assertForbidden();
});

/** Every action a browser can call, with the arguments it would send. */
dataset('staff actions', [
    'older' => ['older', ['2']],
    'newer' => ['newer', ['1']],
    'pickRole' => ['pickRole', ['support']],
    'clearFilters' => ['clearFilters', []],
    'openInvite' => ['openInvite', []],
    'sendInvite' => ['sendInvite', []],
    'resend' => ['resend', ['{invitation}']],
    'openGroup' => ['openGroup', ['{person}']],
    'changeGroup' => ['changeGroup', []],
    'undoGroup' => ['undoGroup', []],
    'openRemove' => ['openRemove', ['{person}']],
    'cancelRemove' => ['cancelRemove', []],
    'remove' => ['remove', []],
    'dismissToast' => ['dismissToast', []],
]);

it('covers every action of the screen', function (): void {
    $own = array_filter((new ReflectionClass(Index::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        fn (ReflectionMethod $m): bool => $m->class === Index::class && $m->getFileName() === (new ReflectionClass(Index::class))->getFileName());
    $names = array_values(array_diff(array_map(fn (ReflectionMethod $m): string => $m->name, $own), ['boot', 'mount', 'updated', 'render']));
    sort($names);
    $tested = ['older', 'newer', 'pickRole', 'clearFilters', 'openInvite', 'sendInvite', 'resend', 'openGroup', 'changeGroup', 'undoGroup', 'openRemove', 'cancelRemove', 'remove', 'dismissToast'];
    sort($tested);

    expect($names)->toBe($tested);
});

it('refuses each action to support and billing staff, and to an administrator removed meanwhile', function (string $method, array $args): void {
    $invitation = staffScreenInvite('moi@example.test');
    $args = str_replace(['{invitation}', '{person}'], [$invitation->ulid, $this->nhung->ulid], $args);
    foreach (['support', 'billing'] as $role) {
        staffScreen(staffScreenPerson('Lê Khác', $role.'@example.test', $role))->call($method, ...$args)->assertForbidden();
    }

    foreach (['billing', null] as $left) {
        $gone = staffScreenPerson('Đỗ Vừa Rời', Str::random(8).'@example.test', 'super_admin');
        $open = staffScreen($gone)->set('inviteEmail', 'x@example.test');
        app(PlatformStaffRoster::class)->setRole($gone, $left);
        app(PlatformAccess::class)->forgetMemo();
        $open->call($method, ...$args)->assertForbidden();
    }

    expect(staffRoleNow($this->nhung))->toBe('support')
        ->and(PlatformInvitation::query()->count())->toBe(1)
        ->and($invitation->fresh()?->isOpen())->toBeTrue();
})->with('staff actions');

it('refuses each action to someone signed out', function (string $method, array $args): void {
    $open = staffScreen();
    auth()->logout();
    $open->call($method, ...str_replace(['{invitation}', '{person}'], [(string) Str::ulid(), $this->nhung->ulid], $args))->assertForbidden();
})->with('staff actions');

it('refuses a changed filter once the right is gone', function (): void {
    staffScreen($this->nhung)->set('search', 'ha')->assertForbidden();
});

it('lists people and invitations with their group, second step and status, and no internal number', function (): void {
    $invitation = staffScreenInvite('moi.vao@example.test', 'billing');
    DB::connection('pgsql_admin')->table('users')->where('id', $this->nhung->id)->update(['id' => 987654321]);
    app(PlatformAccess::class)->forgetMemo();
    $html = staffScreen()
        ->assertSee(['moi.vao', __('staff.status_pending'), __('staff.step2_first'), __('staff.step2_app'), __('staff.you')])
        ->assertSee(__('staff.invited_on', ['date' => now(config('app.display_timezone', 'Asia/Ho_Chi_Minh'))->format('d/m/Y')]))
        ->html();
    $hash = (string) DB::connection('pgsql_admin')->table('platform_invitations')->where('id', $invitation->id)->value('token_hash');

    expect($html)->not->toContain('987654321')->and($hash)->not->toBe('')->and($html)->not->toContain($hash);
});

it('says why a row is locked: yourself, and the last administrator', function (): void {
    $html = staffScreen()->assertSee(__('staff.lock_self_change'))->assertSee(__('staff.lock_self_remove'))->html();
    $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
    $locked = $page->querySelector('[data-row-btn][aria-disabled="true"]');
    expect($page->querySelectorAll('[data-row-btn][aria-disabled="true"]'))->toHaveCount(1)
        ->and($page->getElementById((string) $locked?->getAttribute('aria-describedby'))?->textContent)->toContain(__('staff.lock_self_change'));

    // a second manager looks at the one administrator who can really sign in
    $other = staffScreenPerson('Lê Hoàng Nam', 'nam.le@example.test', 'super_admin');
    $other->forceFill(['email_verified_at' => null])->save();
    staffScreen($other)->assertSee(__('staff.lock_last_admin', ['name' => 'Trần Thu Hà']))
        ->call('openGroup', $this->ha->ulid)->assertSet('groupOpen', false)
        ->assertSet('toast', __('staff.lock_last_admin', ['name' => 'Trần Thu Hà']));
});

it('filters by tab, group and search, keeps the page size, and puts all of it back', function (): void {
    staffScreenInvite('toan@example.test', 'billing');
    staffScreen()
        ->set('tab', 'invited')->assertSee('toan@example.test')->assertDontSee('nhung.vo@example.test')
        ->set('tab', 'all')->call('pickRole', 'support')->assertSet('role', 'support')
        ->assertSee('nhung.vo@example.test')->assertDontSee('toan@example.test')
        ->assertSee(__('staff.matching', ['n' => 1, 'total' => 3]))
        ->call('pickRole', 'support')->assertSet('role', '')
        ->set('search', 'hong nhung')->assertSee('nhung.vo@example.test')->assertDontSee('toan@example.test')
        ->set('search', 'khong-co-ai')->assertSee(__('staff.nomatch_title'))
        ->set('per', 10)
        ->call('clearFilters')->assertSet('search', '')->assertSet('tab', 'all')->assertSet('per', 10)->assertSee('toan@example.test')
        ->set('tab', 'x')->assertSet('tab', 'all')->set('per', 7)->assertSet('per', 20)->call('pickRole', 'owner')->assertSet('role', '');

    expect(data_get($this->ha->fresh()?->preferences, ['lists', Index::PREFS, 'per']))->toBe(20);
});

it('pages the list and reads a page past the end as the last one', function (): void {
    foreach (range(1, 11) as $n) {
        staffScreenPerson('Người '.$n, 'p'.$n.'@example.test', 'support');
    }
    staffScreen()->set('per', 10)->assertSee(__('staff.page_of', ['page' => 1, 'pages' => 2]))
        ->call('older', '2')->assertSee(__('staff.page_of', ['page' => 2, 'pages' => 2]))
        ->call('older', '99')->assertSet('pageNo', 2)
        ->call('newer', '1')->assertSet('pageNo', 1);
});

it('says it is only you while nobody else is there', function (): void {
    app(PlatformStaffRoster::class)->setRole($this->nhung, null);
    staffScreen()->assertSee(__('staff.alone_title'))->assertSee('ha.tran@example.test');
});

it('invites, mails after the invitation is saved, and shows everyone again', function (): void {
    staffScreen()->set('search', 'zzz')->call('openInvite')->assertSet('inviteOpen', true)
        ->set('inviteEmail', 'moi@example.test')->set('inviteName', 'Lý Mới')->set('inviteRole', 'billing')
        ->call('sendInvite')->assertHasNoErrors()->assertSet('inviteOpen', false)->assertSet('search', '')
        ->assertSet('toast', __('staff.invited_toast', ['email' => 'moi@example.test', 'group' => PlatformStaffWords::group('billing')]))
        ->assertSee('Lý Mới');

    expect(PlatformInvitation::query()->sole()->role)->toBe('billing');
    Notification::assertSentOnDemandTimes(PlatformStaffInvitationNotification::class, 1);
});

it('ends the session, and sends nothing, when the account got another password while the invitation was sent', function (Closure $sends): void {
    $invitation = staffScreenInvite('cho@example.test');
    $invitation->forceFill(['sent_at' => now()->subHour()])->save();
    $screen = staffScreen();
    $came = justBeforeMemberLock(fn () => DB::table('users')->where('id', $this->ha->id)->update(['password' => Hash::make('mat-khau-khac-13579')]));

    expect(fn () => $sends($screen, $invitation))->toThrow(AuthenticationException::class);

    expect($came())->toBeTrue()
        ->and(PlatformInvitation::query()->pluck('email')->all())->toBe(['cho@example.test'])
        ->and($invitation->fresh()->sent_at->equalTo(now()->subHour()))->toBeTrue();
    Notification::assertNothingSent();
})->with([
    'a new one' => [fn (Testable $screen) => $screen->call('openInvite')->set('inviteEmail', 'moi@example.test')->set('inviteRole', 'billing')->call('sendInvite')],
    'one mailed again' => [fn (Testable $screen, PlatformInvitation $invitation) => $screen->call('resend', $invitation->ulid)],
]);

it('says what is wrong with an address at its field and sends nothing', function (string $email, string $error): void {
    staffScreenInvite('cho@example.test');
    $member = staffScreenPerson('Thành viên', 'tv@example.test', null);
    User::factory()->unverified()->create(['email' => 'chua@example.test']);
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'support', ['entries.view']));
    app(TeamContext::class)->forget();

    staffScreen()->call('openInvite')->set('inviteEmail', $email)->call('sendInvite')
        ->assertHasErrors('inviteEmail')->assertSee(__($error, ['example' => PlatformStaffWords::exampleEmail()]))->assertSet('inviteOpen', true);
    Notification::assertNothingSent();
})->with([
    'empty' => ['', 'staff.email_missing'],
    'not an address' => ['nhung', 'staff.error_invalid_email'],
    'on the staff' => ['nhung.vo@example.test', 'staff.error_already_staff'],
    'invited' => ['cho@example.test', 'staff.error_already_invited'],
    'on a website' => ['tv@example.test', 'staff.error_website_account'],
    'an account never confirmed' => ['chua@example.test', 'staff.error_account_unconfirmed'],
]);

it('refuses a group that does not exist', function (): void {
    staffScreen()->call('openInvite')->set('inviteEmail', 'a@example.test')->set('inviteRole', 'owner')->call('sendInvite')->assertHasErrors('inviteRole');
    staffScreen()->call('openGroup', $this->nhung->ulid)->set('newRole', 'owner')->call('changeGroup')
        ->assertSet('groupError', __('staff.error_unknown_role'));

    expect(PlatformInvitation::query()->count())->toBe(0)->and(staffRoleNow($this->nhung))->toBe('support');
});

it('keeps the invitation and says so when the mail cannot be handed over', function (): void {
    $broken = Mockery::mock(Dispatcher::class);
    $broken->shouldReceive('send')->andThrow(new RuntimeException('smtp.example.test refused'));
    $broken->shouldReceive('sendNow')->andThrow(new RuntimeException('smtp.example.test refused'));
    app()->instance(Dispatcher::class, $broken);

    staffScreen()->call('openInvite')->set('inviteEmail', 'moi@example.test')->call('sendInvite')
        ->assertSet('toast', __('staff.invited_not_mailed', ['email' => 'moi@example.test']))->assertSet('toastTone', 'error')
        ->assertDontSee('refused');
    $invitation = PlatformInvitation::query()->sole();
    expect($invitation->isOpen())->toBeTrue();

    $this->travel(2)->minutes();
    staffScreen()->call('resend', $invitation->ulid)->assertSet('toast', __('staff.resent_not_mailed', ['email' => 'moi@example.test']));
    expect($invitation->fresh()?->isOpen())->toBeTrue();
});

it('mails an invitation again after a minute, not before', function (): void {
    $invitation = staffScreenInvite('moi@example.test');
    staffScreen()->call('resend', $invitation->ulid)->assertSet('toast', __('staff.error_resend_too_soon'))->assertSet('toastTone', 'error');
    Notification::assertNothingSent();

    $this->travel(2)->minutes();
    staffScreen()->call('resend', $invitation->ulid)->assertSet('toast', __('staff.resent_toast', ['email' => 'moi@example.test']));
    Notification::assertSentOnDemandTimes(PlatformStaffInvitationNotification::class, 1);
    $this->travel(2)->minutes();
    User::factory()->unverified()->create(['email' => 'moi@example.test']);   // signed up meanwhile, address not confirmed
    staffScreen()->call('resend', $invitation->ulid)->assertSet('toast', __('staff.error_account_unconfirmed'));
    Notification::assertSentOnDemandTimes(PlatformStaffInvitationNotification::class, 1);
    // a person is not an invitation, whatever the browser asks for
    staffScreen()->call('resend', $this->nhung->ulid)->assertSet('toastTone', 'error');
});

it('changes a person\'s group and takes the change back', function (): void {
    $screen = staffScreen()->call('openGroup', $this->nhung->ulid)->assertSet('groupOpen', true)->assertSee(__('staff.group_same'))
        ->set('newRole', 'billing')->call('changeGroup')->assertSet('groupOpen', false)
        ->assertSet('toast', __('staff.moved_toast', ['name' => 'Võ Thị Hồng Nhung', 'group' => PlatformStaffWords::group('billing')]))
        ->assertSee(__('admin.undo'));
    expect(staffRoleNow($this->nhung))->toBe('billing');

    $screen->call('undoGroup')->assertSet('undoTarget', '');
    expect(staffRoleNow($this->nhung))->toBe('support');
    // once only
    $screen->call('undoGroup');
    expect(staffRoleNow($this->nhung))->toBe('support');
});

it('does not take back a change someone else has changed since', function (): void {
    $screen = staffScreen()->call('openGroup', $this->nhung->ulid)->set('newRole', 'billing')->call('changeGroup');
    app(PlatformStaffRoster::class)->setRole($this->nhung, 'super_admin');

    $screen->call('undoGroup')->assertSet('toast', __('staff.undo_late'))->assertSet('toastTone', 'error');
    expect(staffRoleNow($this->nhung))->toBe('super_admin');
});

it('changes nothing over a change someone else made while the box was open', function (): void {
    $invitation = staffScreenInvite('moi@example.test');
    $person = staffScreen()->call('openGroup', $this->nhung->ulid)->set('newRole', 'billing');
    $invited = staffScreen()->call('openGroup', $invitation->ulid)->set('newRole', 'billing');
    $removal = staffScreen()->call('openRemove', $this->nhung->ulid);
    app(PlatformStaffRoster::class)->setRole($this->nhung, 'super_admin');
    app(InvitePlatformStaff::class)->changeRole($this->ha, $invitation->ulid, 'support', 'super_admin');

    foreach ([$person, $invited] as $screen) {
        $screen->call('changeGroup')->assertSet('groupOpen', true)->assertSet('undoTarget', '')
            ->assertSet('groupError', __('staff.error_changed_meanwhile'));
    }
    $removal->call('remove')->assertSet('toast', __('staff.error_changed_meanwhile'))->assertSet('toastTone', 'error');
    expect(staffRoleNow($this->nhung))->toBe('super_admin')->and($invitation->fresh()?->role)->toBe('super_admin');
});

it('changes the group of an open invitation, records it, and takes it back', function (): void {
    $invitation = staffScreenInvite('moi@example.test');
    $hash = DB::connection('pgsql_admin')->table('platform_invitations')->value('token_hash');
    $screen = staffScreen()->call('openGroup', $invitation->ulid)->set('newRole', 'billing')->call('changeGroup');
    $row = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'platform.staff.role_changed')->sole();

    expect($invitation->fresh()?->role)->toBe('billing')
        ->and(DB::connection('pgsql_admin')->table('platform_invitations')->value('token_hash'))->toBe($hash)
        ->and(json_decode((string) $row->meta, true))->toEqual(['email' => 'moi@example.test', 'from' => 'support', 'role' => 'billing']);

    $screen->call('undoGroup');
    expect($invitation->fresh()?->role)->toBe('support');
});

it('does not open or change a row that is gone, unknown or your own', function (): void {
    $gone = staffScreenInvite('gone@example.test');
    app(InvitePlatformStaff::class)->revoke($this->ha, $gone->ulid);
    $outsider = staffScreenPerson('Người ngoài', 'ngoai@example.test', null);

    staffScreen()->call('openGroup', $gone->ulid)->assertSet('groupOpen', false)->assertSet('toast', PlatformStaffWords::refused('revoked'));
    staffScreen()->call('openRemove', $gone->ulid)->assertSet('removeOpen', false)->assertSet('toast', PlatformStaffWords::refused('revoked'));
    foreach ([$outsider->ulid, (string) Str::ulid(), 'x', (string) $this->nhung->id] as $id) {
        staffScreen()->call('openGroup', $id)->assertSet('groupOpen', false)->assertSet('toast', __('staff.error_not_staff'));
        staffScreen()->call('openRemove', $id)->assertSet('removeOpen', false);
    }
    staffScreen()->call('openGroup', $this->ha->ulid)->assertSet('toast', __('staff.lock_self_change'));
    staffScreen()->call('openRemove', $this->ha->ulid)->assertSet('toast', __('staff.lock_self_remove'));
});

it('takes a person off the staff, and withdraws an invitation', function (): void {
    $invitation = staffScreenInvite('moi@example.test');
    staffScreen()->call('openRemove', $this->nhung->ulid)->assertSee(__('staff.remove_title', ['name' => 'Võ Thị Hồng Nhung']))
        ->call('cancelRemove')->assertSet('removeOpen', false)->call('remove');
    expect(staffRoleNow($this->nhung))->toBe('support');

    staffScreen()->call('openRemove', $this->nhung->ulid)->call('remove')
        ->assertSet('toast', __('staff.removed_toast', ['name' => 'Võ Thị Hồng Nhung']))->assertDontSee('nhung.vo@example.test');
    staffScreen()->call('openRemove', $invitation->ulid)->call('remove')
        ->assertSet('toast', __('staff.revoked_toast', ['email' => 'moi@example.test']))->assertSet('toastTone', 'success')
        ->assertDontSee(__('staff.status_pending'));

    expect(staffRoleNow($this->nhung))->toBeNull()->and($invitation->fresh()?->isOpen())->toBeFalse();
});

/** The text of one row of the list, its menu included: the menu waits in a template, whose tags are taken off so that it is read. */
function staffScreenRow(Testable $screen, string $ulid): string
{
    $html = preg_replace('/<\/?template\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>/', '', $screen->html());
    $page = HTMLDocument::createFromString((string) $html, LIBXML_NOERROR);
    foreach ($page->querySelectorAll('*') as $element) {
        if ($element->getAttribute('wire:key') === 'staff-'.$ulid) {
            return (string) $element->textContent;
        }
    }

    return '';
}

it('offers to withdraw an invitation, waiting or run out, and to remove the access of a member', function (): void {
    $waiting = staffScreenInvite('cho@example.test');
    $expired = staffScreenInvite('het@example.test');
    DB::connection('pgsql_admin')->table('platform_invitations')->where('id', $expired->id)->update(['expires_at' => now()->subMinute()]);
    $screen = staffScreen();

    foreach ([$waiting->ulid, $expired->ulid] as $ulid) {
        expect(staffScreenRow($screen, $ulid))->toContain(__('staff.revoke_menu'))->not->toContain(__('staff.remove_menu'));
    }
    expect(staffScreenRow($screen, $this->nhung->ulid))->toContain(__('staff.remove_menu'))->not->toContain(__('staff.revoke_menu'));
});

it('words the two dialogs for an invitation, and keeps a member\'s words for a member', function (): void {
    $invitation = staffScreenInvite('moi@example.test', 'billing');
    $email = ['email' => 'moi@example.test'];
    $name = ['name' => 'Võ Thị Hồng Nhung'];
    $invited = [__('staff.revoke_title', $email), __('staff.revoke_text', $email), __('staff.revoke_ok')];
    $moveInvited = __('staff.group_sub_invite', ['group' => PlatformStaffWords::group('billing')]);
    $member = [__('staff.remove_title', $name), __('staff.remove_text', $name), __('staff.remove_ok')];

    $asked = function (string $ulid): string {
        $html = staffScreen()->call('openRemove', $ulid)->html();

        return (string) HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[role="alertdialog"]')?->textContent;
    };

    expect($asked($invitation->ulid))->toContain(...$invited)->not->toContain(__('staff.remove_ok'))
        ->and($asked($this->nhung->ulid))->toContain(...$member)->not->toContain(__('staff.revoke_ok'));
    staffScreen()->call('openGroup', $invitation->ulid)->assertSee($moveInvited);
    staffScreen()->call('openGroup', $this->nhung->ulid)
        ->assertSee(__('staff.group_sub', ['group' => PlatformStaffWords::group('support')]))
        ->assertDontSee(__('staff.group_sub_invite', ['group' => PlatformStaffWords::group('support')]));
    // once it has run out, nothing says that its link still works
    DB::connection('pgsql_admin')->table('platform_invitations')->where('id', $invitation->id)->update(['expires_at' => now()->subMinute()]);
    staffScreen()->call('openGroup', $invitation->ulid)
        ->assertSee(__('staff.group_sub_expired', ['group' => PlatformStaffWords::group('billing')]))->assertDontSee($moveInvited);
    // the invitation's words do not stay behind for the next row
    staffScreen()->call('openRemove', $invitation->ulid)->call('cancelRemove')->call('openRemove', $this->nhung->ulid)
        ->assertSet('targetEmail', '')->assertSee($member[0])->assertDontSee($invited[0]);
});

it('says the invitation was already accepted when that happened while a dialog was open', function (): void {
    $issued = app(InvitePlatformStaff::class)->handle($this->ha, 'moi@example.test', 'support', null);
    $ulid = $issued->invitation->ulid;
    $removal = staffScreen()->call('openRemove', $ulid);
    $move = staffScreen()->call('openGroup', $ulid)->set('newRole', 'billing');
    app(AcceptPlatformInvitation::class)->withNewAccount($issued->token, 'Lý Mới', 'mat-khau-rat-dai-1');
    app(PlatformAccess::class)->forgetMemo();

    $removal->call('remove')->assertSet('toast', PlatformStaffWords::refused('used'))->assertSet('toastTone', 'error');
    $move->call('changeGroup')->assertSet('groupOpen', true)->assertSet('groupError', PlatformStaffWords::refused('used'))->assertSet('undoTarget', '');
    expect(staffRoleNow(User::query()->where('email', 'moi@example.test')->sole()))->toBe('support');
});

/** The line under the title of the open group dialog; '' when it has none. */
function staffGroupSubtitle(Testable $screen): string
{
    $page = HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR);
    foreach ($page->querySelectorAll('[role="dialog"] h2') as $title) {
        if (str_starts_with(trim((string) $title->textContent), Str::before(__('staff.group_title', ['name' => '|']), '|'))) {
            return trim((string) $title->nextElementSibling?->textContent);
        }
    }

    throw new RuntimeException('The group dialog is not on the page.');
}

it('says what became of an invitation when its old row is opened or its move is taken back', function (string $end, string $reason): void {
    $issued = app(InvitePlatformStaff::class)->handle($this->ha, 'moi@example.test', 'support', null);
    $ulid = $issued->invitation->ulid;
    $row = staffScreen();
    $moved = staffScreen()->call('openGroup', $ulid)->set('newRole', 'billing')->call('changeGroup')->assertSet('undoTarget', $ulid);
    $end === 'accepted'
        ? app(AcceptPlatformInvitation::class)->withNewAccount($issued->token, 'Lý Mới', 'mat-khau-rat-dai-1')
        : app(InvitePlatformStaff::class)->revoke($this->ha, $ulid);
    app(PlatformAccess::class)->forgetMemo();
    $said = PlatformStaffWords::refused($reason);

    $row->call('openGroup', $ulid)->assertSet('groupOpen', false)->assertSet('toast', $said)->assertSet('toastTone', 'error')
        ->call('dismissToast')
        ->call('openRemove', $ulid)->assertSet('removeOpen', false)->assertSet('toast', $said);
    $moved->call('undoGroup')->assertSet('toast', $said)->assertSet('toastTone', 'error')->assertSet('undoTarget', '');
    expect(PlatformInvitation::query()->sole()->role)->toBe('billing');
})->with([
    'accepted' => ['accepted', 'used'],
    'withdrawn' => ['withdrawn', 'revoked'],
]);

it('says the link works only while accepting it would, also when that ends with the box open', function (): void {
    $sender = staffScreenPerson('Lê Gửi', 'gui@example.test', 'super_admin');
    $byOther = app(InvitePlatformStaff::class)->handle($sender, 'moi@example.test', 'support', null)->invitation;
    $byMe = staffScreenInvite('toi@example.test');
    $group = ['group' => PlatformStaffWords::group('support')];
    [$works, $ranOut] = [__('staff.group_sub_invite', $group), __('staff.group_sub_expired', $group)];
    $other = staffScreen()->call('openGroup', $byOther->ulid);
    $mine = staffScreen()->call('openGroup', $byMe->ulid);
    expect(staffGroupSubtitle($other))->toBe($works)->and(staffGroupSubtitle($mine))->toBe($works);

    app(PlatformStaffRoster::class)->setRole($sender, 'support');
    DB::connection('pgsql_admin')->table('platform_invitations')->where('id', $byMe->id)->update(['expires_at' => now()->subMinute()]);

    expect(staffGroupSubtitle($other->set('newRole', 'billing')))->toBe($ranOut)
        ->and(staffGroupSubtitle($mine->set('newRole', 'billing')))->toBe($ranOut)
        ->and(staffGroupSubtitle(staffScreen()->call('openGroup', $byOther->ulid)))->toBe($ranOut);
});

it('does not say the link works beside a refusal', function (): void {
    $changed = staffScreenInvite('doi@example.test');
    $withdrawn = staffScreenInvite('rut@example.test');
    $issued = app(InvitePlatformStaff::class)->handle($this->ha, 'nhan@example.test', 'support', null);
    [$first, $second, $third] = array_map(
        fn (string $ulid): Testable => staffScreen()->call('openGroup', $ulid)->set('newRole', 'billing'),
        [$changed->ulid, $withdrawn->ulid, $issued->invitation->ulid],
    );
    app(InvitePlatformStaff::class)->changeRole($this->ha, $changed->ulid, 'support', 'super_admin');
    app(InvitePlatformStaff::class)->revoke($this->ha, $withdrawn->ulid);
    app(AcceptPlatformInvitation::class)->withNewAccount($issued->token, 'Lý Mới', 'mat-khau-rat-dai-1');
    app(PlatformAccess::class)->forgetMemo();

    $first->call('changeGroup')->assertSet('groupError', __('staff.error_changed_meanwhile'));
    $second->call('changeGroup')->assertSet('groupError', PlatformStaffWords::refused('revoked'));
    $third->call('changeGroup')->assertSet('groupError', PlatformStaffWords::refused('used'));
    expect(staffGroupSubtitle($first))->toBe(__('staff.group_sub_expired', ['group' => PlatformStaffWords::group('support')]))
        ->and(staffGroupSubtitle($second))->toBe('')
        ->and(staffGroupSubtitle($third))->toBe('');
});

it('reads an invitation again only while its group box is open', function (): void {
    $invitation = staffScreenInvite('moi@example.test');
    $reads = 0;
    DB::listen(function (QueryExecuted $q) use (&$reads): void {
        $reads += preg_match('/from "platform_invitations" where "ulid" =/', $q->sql);
    });
    $during = function (Testable $screen) use (&$reads): int {
        $reads = 0;
        $screen->call('$refresh')->assertOk();

        return $reads;
    };

    expect($during(staffScreen()))->toBe(0)
        ->and($during(staffScreen()->call('openGroup', $this->nhung->ulid)))->toBe(0)
        ->and($during(staffScreen()->call('openRemove', $invitation->ulid)))->toBe(0)
        ->and($during($open = staffScreen()->call('openGroup', $invitation->ulid)))->toBe(1)
        ->and($during($open->set('groupOpen', false)))->toBe(0);
});

it('shows a link whose sender may no longer invite as run out', function (): void {
    $sender = staffScreenPerson('Lê Gửi', 'gui@example.test', 'super_admin');
    app(InvitePlatformStaff::class)->handle($sender, 'moi@example.test', 'support', null);
    app(PlatformStaffRoster::class)->setRole($sender, null);

    staffScreen()->assertSee(__('staff.status_expired'))->assertDontSee(__('staff.status_pending'));
});

it('reads the page in the same number of statements for one row and for fifty', function (): void {
    $count = function (): int {
        $n = 0;
        $on = true;
        DB::listen(function (QueryExecuted $q) use (&$n, &$on): void {
            $n += $on ? 1 : 0;
        });
        staffScreen()->assertOk();
        $on = false;

        return $n;
    };
    $this->ha->forceFill(['preferences' => ['lists' => [Index::PREFS => ['per' => 50]]]])->save();
    app(PlatformStaffRoster::class)->setRole($this->nhung, null);
    $count();   // fills the caches both counts then read from
    $one = $count();
    foreach (range(1, 48) as $n) {
        staffScreenPerson('Người '.$n, 'p'.$n.'@example.test', 'support');
    }
    staffScreenInvite('moi@example.test');

    expect($count())->toBe($one)->and($one)->toBeLessThanOrEqual(12);
});

it('draws the failed card with a retry when the list cannot be read, and shows it once it can', function (): void {
    $fail = true;
    DB::beforeExecuting(function (string $query) use (&$fail): void {
        if ($fail && str_contains($query, 'platform_invitations')) {
            $fail = false;
            DB::select('select 1 / 0');
        }
    });

    staffScreen()->assertOk()->assertSee(__('staff.failed_title'))->assertDontSee('nhung.vo@example.test')
        ->call('$refresh')->assertDontSee(__('staff.failed_title'))->assertSee('nhung.vo@example.test');
});

it('has a sentence for every refusal in every language', function (string $locale): void {
    app()->setLocale($locale);
    preg_match_all("/PlatformStaffRejectedException\('([a-z_]+)'\)/", implode('', array_map(
        fn (string $file): string => (string) file_get_contents($file),
        [...glob(app_path('Modules/Rbac/Actions/*.php')), ...glob(app_path('Modules/Rbac/Support/*.php'))],
    )), $thrown);
    $reasons = array_unique([...$thrown[1], 'invalid', 'expired', 'revoked', 'used', 'wrong_account', 'account_exists', 'no_longer_valid', 'self', 'last_admin', 'daily_limit']);

    expect(count($reasons))->toBeGreaterThanOrEqual(19);
    foreach ($reasons as $reason) {
        expect(PlatformStaffWords::refused($reason))->not->toBe(__('staff.error_other'), $reason)->not->toContain($reason.' ')->not->toContain('staff.');
    }
    expect(PlatformStaffWords::refused('not_a_reason'))->toBe(__('staff.error_other'));
})->with(['vi', 'en', 'ja', 'zh']);
