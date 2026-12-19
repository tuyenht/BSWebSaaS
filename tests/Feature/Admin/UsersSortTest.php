<?php

use App\Modules\Admin\Livewire\Users\Index;
use App\Modules\Admin\Support\Members\InvitationDirectory;
use App\Modules\Admin\Support\Members\MemberDirectory;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * «Sắp xếp» on the members screen. Members: the highest role level first (the default), then the name
 * A → Z or Z → A in the Vietnamese alphabet (the given name, i.e. the last word, then the full name),
 * always ending on id. Invitations: last sent first (default), soonest expiry first, email A → Z. Paging is a keyset on the same columns and the same collation, so
 * a name tie or a name that only differs by an accent never skips or repeats a row.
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

/** A member of $site holding a role named $role of level $level (the role is made on first use). */
function sortMember(string $name, string $role = 'viewer', int $level = 10, int $site = 1): User
{
    $user = User::factory()->create(['name' => $name]);
    app(Tenancy::class)->enter($site, function () use ($user, $role, $level): void {
        $r = Role::findOrCreate($role, PermissionRegistry::GUARD);
        $r->forceFill(['level' => $level])->save();
        $user->assignRole($r);
    });

    return $user;
}

/** The screen's actor: an owner of site 1 (one word, so that it sorts last by name). */
function sortOwner(): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')['owner'];
    $user = User::factory()->create(['name' => 'Zzz']);
    app(Tenancy::class)->enter(1, function () use ($user, $tpl): void {
        $role = Role::findOrCreate('owner', PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions(PermissionRegistry::TENANT_PERMISSIONS);
        $user->assignRole($role);
    });

    return $user;
}

/** @return list<string> the names of the members the directory lists on site 1, in order, over every page */
function sortNames(string $sort, int $per = 100): array
{
    return app(Tenancy::class)->enter(1, function () use ($sort, $per): array {
        $names = [];
        $after = '';
        do {
            $page = app(MemberDirectory::class)->page('', [], $per, $after, '', false, $sort);
            foreach ($page['rows'] as $row) {
                $names[] = $row->name;
            }
            $after = $page['older'] ?? '';
        } while ($after !== '');

        return $names;
    });
}

it('sorts the members by name in the Vietnamese alphabet, both ways', function (): void {
    sortOwner();
    foreach (['Đặng', 'Dương', 'Ánh', 'Anh', 'Bình'] as $name) {
        sortMember($name);
    }

    $az = sortNames(MemberDirectory::SORT_AZ);
    expect($az)->toBe(['Anh', 'Ánh', 'Bình', 'Dương', 'Đặng', 'Zzz'])
        ->and(sortNames(MemberDirectory::SORT_ZA))->toBe(array_reverse($az));
});

it('sorts the members by their highest role level first, then name', function (): void {
    sortOwner();
    sortMember('Cường', 'viewer', 10);
    sortMember('Bảo', 'viewer', 10);
    $both = sortMember('Hùng', 'viewer', 10);
    app(Tenancy::class)->enter(1, function () use ($both): void {
        $top = Role::findOrCreate('lead', PermissionRegistry::GUARD);
        $top->forceFill(['level' => 70])->save();
        $both->assignRole($top);   // the highest of his two roles counts
    });
    sortMember('An', 'editor', 40);

    expect(sortNames(MemberDirectory::SORT_LEVEL))->toBe(['Zzz', 'Hùng', 'An', 'Bảo', 'Cường']);
});

it('sorts a name by its given name (the last word), then the full name, and Z → A is the exact reverse', function (): void {
    sortOwner();
    foreach (['Trần Văn An', 'Nguyễn Thị Bình', 'Lê Thị An', 'Bùi An', 'Phạm Hoa'] as $name) {
        sortMember($name);
    }

    $az = sortNames(MemberDirectory::SORT_AZ);
    // given names An, An, An, Bình, Hoa (Zzz last); the three Ans fall back to the full name
    expect($az)->toBe(['Bùi An', 'Lê Thị An', 'Trần Văn An', 'Nguyễn Thị Bình', 'Phạm Hoa', 'Zzz'])
        ->and(array_search('Trần Văn An', $az, true))->toBeLessThan((int) array_search('Nguyễn Thị Bình', $az, true))
        ->and(sortNames(MemberDirectory::SORT_ZA))->toBe(array_reverse($az))
        ->and(sortNames(MemberDirectory::SORT_AZ, 2))->toBe($az)
        ->and(sortNames(MemberDirectory::SORT_ZA, 2))->toBe(array_reverse($az));
});

it('places a member by the level on this site only, whatever role he holds on another site', function (): void {
    sortOwner();
    $spy = sortMember('An', 'viewer', 10);   // a viewer here ...
    app(Tenancy::class)->enter(2, function () use ($spy): void {   // ... and the top level on another site
        $admin = Role::findOrCreate('admin2', PermissionRegistry::GUARD);
        $admin->forceFill(['level' => 90])->save();
        $spy->assignRole($admin);
    });
    sortMember('Bình', 'viewer', 10);
    sortMember('Zed', 'editor', 40);

    expect(sortNames(MemberDirectory::SORT_LEVEL))->toBe(['Zzz', 'Zed', 'An', 'Bình']);
});

it('pages names whose Vietnamese order differs from the database default one row at a time, each exactly once both ways', function (array $names): void {
    sortOwner();
    foreach ([1, 2, 0] as $i) {
        sortMember($names[$i]);
    }

    $az = [...$names, 'Zzz'];
    foreach ([MemberDirectory::SORT_AZ => $az, MemberDirectory::SORT_ZA => array_reverse($az)] as $sort => $expected) {
        app(Tenancy::class)->enter(1, function () use ($sort, $expected): void {
            $directory = app(MemberDirectory::class);
            $forward = [];
            $after = '';
            do {
                $page = $directory->page('', [], 1, $after, '', false, $sort);
                array_push($forward, ...$page['rows']->pluck('name')->all());
                $after = $page['older'] ?? '';
            } while ($after !== '');
            $backward = [];
            $before = $page['newer'] ?? '';
            // from the last page, walk back: every earlier member once, in reverse
            $last = $page['rows']->first();
            $backward[] = $last->name;
            while ($before !== '') {
                $page = $directory->page('', [], 1, '', $before, false, $sort);
                array_push($backward, ...$page['rows']->pluck('name')->all());
                $before = $page['newer'] ?? '';
            }
            expect($forward)->toBe($expected)->and($backward)->toBe(array_reverse($expected));
        });
    }
})->with([
    'one-word names' => [['Dũng', 'Dương', 'Đặng']],
    'one given name, the full name decides' => [['Dũng An', 'Dương An', 'Đặng An']],
]);

it('pages every order across names that are equal without skipping or repeating a member', function (): void {
    sortOwner();
    foreach (range(1, 7) as $i) {
        sortMember('Lan', 'viewer', 10 + ($i % 2));
    }
    sortMember('Lân', 'viewer', 10);
    $all = 9;

    foreach (MemberDirectory::SORTS as $sort) {
        $seen = [];
        app(Tenancy::class)->enter(1, function () use ($sort, &$seen): void {
            $directory = app(MemberDirectory::class);
            $after = '';
            do {
                $page = $directory->page('', [], 3, $after, '', false, $sort);
                array_push($seen, ...$page['rows']->pluck('id')->all());
                $after = $page['older'] ?? '';
            } while ($after !== '');
            // and back again from the last page
            $back = [];
            $before = $page['newer'] ?? '';
            while ($before !== '') {
                $page = $directory->page('', [], 3, '', $before, false, $sort);
                array_unshift($back, ...$page['rows']->pluck('id')->all());
                $before = $page['newer'] ?? '';
            }
            expect(array_slice($seen, 0, count($back)))->toBe($back);
        });
        expect($seen)->toHaveCount($all)->and(array_unique($seen))->toHaveCount($all);
    }
});

it('reads an unknown order as the default and shows no member of another site', function (): void {
    $owner = sortOwner();
    sortMember('Ánh');
    sortMember('Người Lạ', 'viewer', 10, 2);

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        $page = Livewire::actingAs($owner->fresh())->test(Index::class)
            ->set('sort', 'drop table')
            ->assertSet('sort', MemberDirectory::SORT_LEVEL)
            ->assertSee('Ánh')
            ->assertDontSee('Người Lạ');
        $page->call('setSort', 'nonsense')->assertSet('sort', MemberDirectory::SORT_LEVEL);
    });
    // an unknown order and no order at all both read as the screen's default
    $unspecified = app(Tenancy::class)->enter(1, fn (): array => app(MemberDirectory::class)->page('', [], 100, '', '', false)['rows']->pluck('name')->all());
    expect(sortNames('nonsense'))->toBe(sortNames(MemberDirectory::SORT_LEVEL))
        ->and($unspecified)->toBe(sortNames(MemberDirectory::SORT_LEVEL))
        ->and(sortNames(MemberDirectory::SORT_AZ))->not->toContain('Người Lạ');
});

/** @return list<string> the member ulids of the rows on the screen, top to bottom */
function sortRowUlids(string $html): array
{
    preg_match_all('/<[^>]* id="member-([0-9A-Z]{26})"/', $html, $m);

    return $m[1];
}

it('shows the chosen member order on the screen and goes back to the first page when the order is set', function (): void {
    $owner = sortOwner();
    $by = [];
    foreach (['Đặng', 'Dương', 'Anh', 'Ánh'] as $name) {
        $by[$name] = sortMember($name)->ulid;
    }
    $by['Lan'] = $other = sortMember('Lan')->ulid;

    app(Tenancy::class)->enter(1, function () use ($owner, $by, $other): void {
        $page = Livewire::actingAs($owner->fresh())->test(Index::class)->call('setSort', MemberDirectory::SORT_AZ);
        $ulids = fn (array $names): array => array_map(fn (string $n): string => $by[$n], $names);
        expect($page->get('sort'))->toBe('az')
            ->and(array_slice(sortRowUlids($page->html()), 0, 5))->toBe($ulids(['Anh', 'Ánh', 'Dương', 'Đặng', 'Lan']));
        $page->call('setSort', MemberDirectory::SORT_ZA);
        expect(array_slice(sortRowUlids($page->html()), 1, 5))->toBe($ulids(['Lan', 'Đặng', 'Dương', 'Ánh', 'Anh']));
        $page->set('after', $other)
            ->call('setSort', MemberDirectory::SORT_AZ)
            ->assertSet('after', '')
            ->set('after', $other)->set('before', $other)
            ->set('sort', MemberDirectory::SORT_ZA)
            ->assertSet('after', '')->assertSet('before', '');
    });
});

/** Mail an invitation to $email as $owner on site 1 and set its stored times. */
function sortInvite(User $owner, string $email, array $times = []): void
{
    app(Tenancy::class)->enter(1, function () use ($owner, $email, $times): void {
        app(InviteMember::class)->handle($owner->fresh(), $email, [Role::findByName('viewer', PermissionRegistry::GUARD)]);
        if ($times !== []) {
            Invitation::query()->where('email', $email)->update($times);
        }
    });
}

/** @return list<string> the emails of the pending invitations on site 1, in order, over every page */
function sortEmails(string $sort, int $per = 100): array
{
    return app(Tenancy::class)->enter(1, function () use ($sort, $per): array {
        $emails = [];
        $after = '';
        do {
            $page = app(InvitationDirectory::class)->page('pending', '', [], $per, $after, '', $sort);
            foreach ($page['rows'] as $row) {
                $emails[] = $row->email;
            }
            $after = $page['older'] ?? '';
        } while ($after !== '');

        return $emails;
    });
}

it('sorts the invitations last sent first, soonest expiry first, or by email', function (): void {
    $owner = sortOwner();
    sortMember('Viewer Mẫu');
    $base = now()->startOfSecond();
    // created in the opposite order of being sent, so only sent_at can give the expected order
    sortInvite($owner, 'b@example.test', ['created_at' => $base->copy()->subDays(1), 'sent_at' => $base->copy()->subDays(3), 'expires_at' => $base->copy()->addDays(5)]);
    sortInvite($owner, 'c@example.test', ['created_at' => $base->copy()->subDays(3), 'sent_at' => $base->copy()->subDays(1), 'expires_at' => $base->copy()->addDays(2)]);
    sortInvite($owner, 'a@example.test', ['created_at' => $base->copy()->subDays(2), 'sent_at' => $base->copy()->subDays(2), 'expires_at' => $base->copy()->addDays(9)]);

    expect(sortEmails(InvitationDirectory::SORT_SENT))->toBe(['c@example.test', 'a@example.test', 'b@example.test'])
        ->and(sortEmails(InvitationDirectory::SORT_EXPIRES))->toBe(['c@example.test', 'b@example.test', 'a@example.test'])
        ->and(sortEmails(InvitationDirectory::SORT_EMAIL))->toBe(['a@example.test', 'b@example.test', 'c@example.test'])
        ->and(sortEmails('nonsense'))->toBe(sortEmails(InvitationDirectory::SORT_SENT));
});

it('moves a resent old invitation to the top of the last-sent order', function (): void {
    $owner = sortOwner();
    sortMember('Viewer Mẫu');
    $base = now()->startOfSecond();
    sortInvite($owner, 'old@example.test', ['created_at' => $base->copy()->subDays(9), 'sent_at' => $base->copy()->subDays(9)]);
    sortInvite($owner, 'mid@example.test', ['created_at' => $base->copy()->subDays(5), 'sent_at' => $base->copy()->subDays(5)]);
    sortInvite($owner, 'new@example.test', ['created_at' => $base->copy()->subDays(2), 'sent_at' => $base->copy()->subDays(2)]);
    expect(sortEmails(InvitationDirectory::SORT_SENT))->toBe(['new@example.test', 'mid@example.test', 'old@example.test']);

    sortInvite($owner, 'old@example.test');   // the same address again: the invitation is mailed anew and keeps its row

    expect(app(Tenancy::class)->enter(1, fn (): int => Invitation::query()->where('email', 'old@example.test')->count()))->toBe(1)
        ->and(sortEmails(InvitationDirectory::SORT_SENT))->toBe(['old@example.test', 'new@example.test', 'mid@example.test'])
        ->and(sortEmails(InvitationDirectory::SORT_SENT, 1))->toBe(['old@example.test', 'new@example.test', 'mid@example.test']);
});

it('pages each invitation order by keyset across equal keys', function (): void {
    $owner = sortOwner();
    sortMember('Viewer Mẫu');
    $same = now()->startOfSecond()->addDays(4);
    foreach (range(1, 7) as $i) {
        sortInvite($owner, sprintf('m%d@example.test', $i), ['expires_at' => $same]);
    }

    foreach (InvitationDirectory::SORTS as $sort) {
        $all = sortEmails($sort);
        expect($all)->toHaveCount(7)->and(array_unique($all))->toHaveCount(7)
            ->and(sortEmails($sort, 3))->toBe($all);
    }
});

it('keeps the invitation order apart from the member order, resets paging, and falls back on an unknown value', function (): void {
    $owner = sortOwner();
    sortMember('Ánh');
    sortInvite($owner, 'zed@example.test');
    sortInvite($owner, 'abe@example.test');

    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Livewire::actingAs($owner->fresh())->test(Index::class)
            ->set('tab', 'loi-moi')
            ->call('setSort', InvitationDirectory::SORT_EMAIL)
            ->assertSet('invSort', 'em')->assertSet('sort', MemberDirectory::SORT_LEVEL)
            ->assertSeeInOrder(['abe@', 'zed@'], false)
            ->set('after', '01JABCDEFGHJKMNPQRSTVWXYZ0')
            ->set('invSort', InvitationDirectory::SORT_EXPIRES)
            ->assertSet('after', '')
            ->call('setSort', 'nonsense')
            ->assertSet('invSort', InvitationDirectory::SORT_SENT)
            ->set('invSort', 'nonsense')
            ->assertSet('invSort', InvitationDirectory::SORT_SENT);
    });
});

it('reads the members with the same number of queries whatever their number or order', function (): void {
    $owner = sortOwner();
    $count = function (string $sort) use ($owner): int {
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        app(Tenancy::class)->enter(1, function () use ($owner, $sort): void {
            Livewire::actingAs($owner->fresh())->test(Index::class)->call('setSort', $sort);
        });

        return $n;
    };

    sortMember('Ánh');
    $count(MemberDirectory::SORT_AZ);   // the first render fills the role and permission caches
    $few = array_map($count, MemberDirectory::SORTS);
    foreach (range(1, 12) as $i) {
        sortMember('Thành viên '.$i, 'viewer', 10 + $i);
    }
    $count(MemberDirectory::SORT_AZ);   // new roles reset the role cache once
    $many = array_map($count, MemberDirectory::SORTS);

    expect($many)->toBe($few);
});
