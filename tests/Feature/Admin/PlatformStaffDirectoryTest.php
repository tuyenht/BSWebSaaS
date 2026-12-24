<?php

use App\Modules\Admin\Support\Staff\PlatformStaffDirectory;
use App\Modules\Admin\Support\Staff\PlatformStaffEntry;
use App\Modules\Admin\Support\Staff\PlatformStaffPage;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->freezeSecond();
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->ha = staffListPerson('Trần Thu Hà', 'ha.tran@example.test', 'super_admin');
});

function staffListPerson(string $name, string $email, string $role): User
{
    $user = User::factory()->create(['name' => $name, 'email' => $email]);
    app(PlatformStaffRoster::class)->setRole($user, $role);

    return $user;
}

function staffListInvite(User $by, string $email, string $role, ?string $name = null): string
{
    return app(InvitePlatformStaff::class)->handle($by, $email, $role, $name)->invitation->ulid;
}

function staffListSignIn(User $user, string $at, string $action = 'auth.login.succeeded'): void
{
    DB::connection('pgsql_admin')->table('audit_logs')->insert(['ulid' => (string) Str::ulid(), 'action' => $action, 'actor_id' => $user->id, 'created_at' => $at]);
}

/** @return list<string> */
function staffListEmails(PlatformStaffPage $page): array
{
    return array_map(fn (PlatformStaffEntry $e): string => Str::before($e->email, '@'), $page->entries);
}

/** Võ Thị Hồng Nhung (support), Lê Hoàng Nam (super_admin), an invitation with a name and one without. */
function staffListSeed(User $admin): void
{
    staffListPerson('Võ Thị Hồng Nhung', 'nhung.vo@example.test', 'support');
    staffListPerson('Lê Hoàng Nam', 'nam.le@example.test', 'super_admin');
    staffListPerson('Đinh Quang Minh', 'minh.dinh@example.test', 'support');
    staffListInvite($admin, 'toan.pham@example.test', 'billing', 'Phạm Văn Toàn');
    staffListInvite($admin, 'kim@example.test', 'support');
}

it('lists people, then open invitations, the highest role first and by given name', function (): void {
    staffListSeed($this->ha);
    platformStaffListOutsiders();
    app(InvitePlatformStaff::class)->revoke($this->ha, staffListInvite($this->ha, 'gone@example.test', 'support'));
    $page = app(PlatformStaffDirectory::class)->page($this->ha);
    $last = $page->entries[5];

    expect(staffListEmails($page))->toBe(['ha.tran', 'nam.le', 'minh.dinh', 'nhung.vo', 'kim', 'toan.pham'])
        ->and($page->total)->toBe(6)
        ->and($page->entries[0]->isMe)->toBeTrue()
        ->and($page->entries[1]->isMe)->toBeFalse()
        ->and($page->entries[1]->status)->toBe(PlatformStaffEntry::ACTIVE)
        ->and($page->entries[4]->name)->toBe('kim')
        ->and($last->isInvitation())->toBeTrue()
        ->and($last->name)->toBe('Phạm Văn Toàn')
        ->and($last->status)->toBe(PlatformStaffEntry::PENDING)
        ->and($last->sentAt?->equalTo(now()))->toBeTrue()
        ->and($last->ulid)->toBe(PlatformInvitation::query()->where('email', 'toan.pham@example.test')->sole()->ulid);
});

/** A website member and a person of nothing: neither is ever on the list. */
function platformStaffListOutsiders(): void
{
    $member = User::factory()->create(['name' => 'Thành viên website']);
    app(Tenancy::class)->enter(1, fn () => grantRole($member, 'support', ['entries.view']));
    User::factory()->create();
    app(TeamContext::class)->forget();
}

it('finds by name without diacritics or by address, taking the typed signs literally', function (string $typed, array $found): void {
    staffListSeed($this->ha);

    expect(staffListEmails(app(PlatformStaffDirectory::class)->page($this->ha, search: $typed)))->toBe($found);
})->with([
    ['  hoang NAM ', ['nam.le']],
    ['đinh', ['minh.dinh']],
    ['Dinh', ['minh.dinh']],
    ['toan.PHAM@', ['toan.pham']],
    ['kim', ['kim']],
    ['%', []],
    ['_', []],
]);

it('counts the tabs under the search and role, and the roles under the search and tab', function (): void {
    staffListSeed($this->ha);
    $list = fn (string $tab, string $role, string $search = ''): PlatformStaffPage => app(PlatformStaffDirectory::class)->page($this->ha, $tab, $role, $search);

    $support = $list('invited', 'support');
    expect(staffListEmails($support))->toBe(['kim'])
        ->and($support->tabs)->toBe(['all' => 3, 'active' => 2, 'invited' => 1])
        ->and([$support->roles['super_admin'], $support->roles['support'], $support->roles['billing']])->toBe([0, 1, 1])
        ->and([$support->anyRole, $support->matching, $support->total])->toBe([2, 1, 6])
        ->and([$support->groups['super_admin'], $support->groups['support'], $support->groups['billing']])->toBe([2, 3, 1]);

    $searched = $list('active', '', 'nh');   // Nhung and Minh (Đinh)
    expect(staffListEmails($searched))->toBe(['minh.dinh', 'nhung.vo'])
        ->and($searched->tabs)->toBe(['all' => 2, 'active' => 2, 'invited' => 0])
        ->and($searched->groups['support'])->toBe(3);

    $unknown = $list('nope', 'owner');
    expect($unknown->matching)->toBe(6);
});

it('pages without losing or repeating a line, in as many statements whatever the size', function (): void {
    foreach (range(1, 23) as $_) {
        staffListPerson('Nguyễn An', Str::lower(Str::random(12)).'@example.test', 'support');   // all sort alike
    }
    $directory = app(PlatformStaffDirectory::class);
    $seen = [];
    $statements = [];
    foreach ([1, 2, 3] as $n) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = $directory->page($this->ha, page: $n, per: 10);
        $statements[] = count(DB::getQueryLog());
        DB::disableQueryLog();
        array_push($seen, ...staffListEmails($page));
    }

    expect($seen)->toHaveCount(24)->and(array_unique($seen))->toHaveCount(24)
        ->and(array_unique($statements))->toHaveCount(1)
        ->and($statements[0])->toBeLessThanOrEqual(8)
        ->and($page->pages)->toBe(3)
        ->and($directory->page($this->ha, page: 99, per: 10)->page)->toBe(3)
        ->and($directory->page($this->ha, page: -1, per: 7)->entries)->toHaveCount(20);
});

it('does not show as waiting an invitation to a role above the one its sender has now', function (): void {
    app(PlatformAccess::class)->onPlatform(fn () => Role::query()->where('site_id', 0)->where('name', 'support')->sole()
        ->givePermissionTo(PlatformStaffRoster::PERMISSION));
    $second = staffListPerson('Lê Hoàng Nam', 'nam.le@example.test', 'super_admin');
    staffListInvite($second, 'high@example.test', 'super_admin');
    staffListInvite($second, 'own@example.test', 'support');
    app(PlatformStaffRoster::class)->setRole($second, 'support');

    $entries = app(PlatformStaffDirectory::class)->page($this->ha, 'invited')->entries;
    expect(array_map(fn (PlatformStaffEntry $e): array => [$e->role, $e->status], $entries))->toBe([
        ['super_admin', PlatformStaffEntry::SENDER_LOST_RIGHT],
        ['support', PlatformStaffEntry::PENDING],
    ]);
});

it('shows an invitation as waiting only while its link would work', function (): void {
    $second = staffListPerson('Lê Hoàng Nam', 'nam.le@example.test', 'super_admin');
    $ulid = staffListInvite($second, 'toan@example.test', 'support');
    $status = fn (): string => app(PlatformStaffDirectory::class)->page($this->ha, 'invited')->entries[0]->status;
    expect($status())->toBe(PlatformStaffEntry::PENDING);

    foreach (['support', null] as $role) {
        app(PlatformStaffRoster::class)->setRole($second, $role);
        expect($status())->toBe(PlatformStaffEntry::SENDER_LOST_RIGHT);
    }
    $second->delete();
    expect($status())->toBe(PlatformStaffEntry::SENDER_LOST_RIGHT);

    $this->travel(61)->seconds();
    app(InvitePlatformStaff::class)->resend($this->ha, $ulid);   // taken over by who sends it again
    expect($status())->toBe(PlatformStaffEntry::PENDING);
    $this->travel(7 * 86400 - 1)->seconds();
    expect($status())->toBe(PlatformStaffEntry::PENDING);
    $this->travel(1)->seconds();
    expect($status())->toBe(PlatformStaffEntry::EXPIRED);
});

it('knows the senders the actions let through', function (string $role): void {
    $person = staffListPerson('Người gửi', 'gui@example.test', $role);
    $roster = app(PlatformStaffRoster::class);

    expect($roster->managers()->where('m.model_id', $person->id)->exists())->toBe($roster->mayManage($person));
})->with(['super_admin', 'support', 'billing']);

it('reads the last sign-in, and still lists everyone when that takes too long', function (): void {
    $nam = staffListPerson('Lê Hoàng Nam', 'nam.le@example.test', 'super_admin');
    staffListSignIn($this->ha, '2026-01-02 03:04:05+00');
    staffListSignIn($this->ha, '2026-01-01 00:00:00+00');
    staffListSignIn($this->ha, '2026-01-03 00:00:00+00', 'auth.login.failed');
    $page = app(PlatformStaffDirectory::class)->page($this->ha);

    expect($page->signInsKnown)->toBeTrue()
        ->and($page->entries[0]->lastSignInAt?->toIso8601String())->toBe('2026-01-02T03:04:05+00:00')
        ->and($page->entries[1]->lastSignInAt)->toBeNull();

    $this->app->instance(BoundedRead::class, new class extends BoundedRead
    {
        public function run(Closure $read, int $milliseconds = 3000): mixed
        {
            return parent::run(fn () => DB::select('select pg_sleep(2)'), 20);
        }
    });
    $page = app(PlatformStaffDirectory::class)->page($this->ha);
    expect(staffListEmails($page))->toBe(['ha.tran', 'nam.le'])
        ->and($page->signInsKnown)->toBeFalse()
        ->and($page->entries[0]->lastSignInAt)->toBeNull()
        ->and($nam->exists)->toBeTrue();
});

it('opens to no one who may not manage the staff', function (?string $role): void {
    $viewer = $role === null ? User::factory()->create() : staffListPerson('X', 'x@example.test', $role);

    expect(fn () => app(PlatformStaffDirectory::class)->page($viewer))->toThrow(AuthorizationException::class);
})->with(['support', 'billing', null]);
