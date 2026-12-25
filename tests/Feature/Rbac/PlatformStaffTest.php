<?php

use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Actions\AcceptPlatformInvitation;
use App\Modules\Rbac\Actions\AssignRole;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Actions\ManagePlatformStaff;
use App\Modules\Rbac\Actions\RevokeRole;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    $this->freezeSecond();
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    $this->admin = platformStaffMember('super_admin');
});

function platformStaffMember(string $role, array $with = []): User
{
    $user = User::factory()->create($with);
    app(PlatformStaffRoster::class)->setRole($user, $role);

    return $user;
}

/** The refusal's reason, 'forbidden' for a missing right, 'ok' when it went through. */
function platformStaffResult(Closure $do): string
{
    try {
        $do();
    } catch (PlatformStaffRejectedException $e) {
        return $e->reason;
    } catch (AuthorizationException) {
        return 'forbidden';
    }

    return 'ok';
}

function platformStaffInvite(User $by, string $email = 'nhung@example.test', string $role = 'support'): string
{
    return app(InvitePlatformStaff::class)->handle($by, $email, $role, 'Nhung')->token;
}

function platformStaffAccept(string $token): User
{
    return app(AcceptPlatformInvitation::class)->withNewAccount($token, 'Nhung', 'mat-khau-rat-dai-1');
}

/** A person with a role on website 1. */
function platformStaffWebsiteRole(User $user): void
{
    app(Tenancy::class)->enter(1, fn () => grantRole($user, 'viewer', ['entries.view']));
}

/** The three platform roles as they are, but «support» may manage the staff too. */
function platformStaffSupportMayManage(): void
{
    app(PlatformAccess::class)->onPlatform(fn () => Role::query()->where('site_id', 0)->where('name', 'support')->sole()
        ->givePermissionTo(PlatformStaffRoster::PERMISSION));
}

it('gives an invited person the role of the row, once', function (): void {
    $token = platformStaffInvite($this->admin, ' NHUNG@example.test ');
    $user = platformStaffAccept($token);
    $row = PlatformInvitation::query()->sole();

    expect($user->email)->toBe('nhung@example.test')
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and(app(PlatformStaffRoster::class)->roleOf($user))->toBe('support')
        ->and($row->accepted_user_id)->toBe($user->id)
        ->and($row->token_hash)->toBe(hash('sha256', $token))
        ->and(platformStaffResult(fn () => platformStaffAccept($token)))->toBe('used')
        ->and(platformStaffResult(fn () => app(AcceptPlatformInvitation::class)->asSignedInUser($token, $user)))->toBe('used')
        ->and(DB::table('model_has_roles')->where('model_id', $user->id)->count())->toBe(1);
});

it('refuses support and billing staff, and a person of no staff, on every action', function (string $role): void {
    $actor = $role === 'none' ? User::factory()->create() : platformStaffMember($role);
    $person = platformStaffMember('support');
    platformStaffInvite($this->admin);
    $ulid = PlatformInvitation::query()->sole()->ulid;
    $this->travel(5)->minutes();

    expect(platformStaffResult(fn () => platformStaffInvite($actor, 'x@example.test')))->toBe('forbidden')
        ->and(platformStaffResult(fn () => app(InvitePlatformStaff::class)->resend($actor, $ulid)))->toBe('forbidden')
        ->and(platformStaffResult(fn () => app(InvitePlatformStaff::class)->revoke($actor, $ulid)))->toBe('forbidden')
        ->and(platformStaffResult(fn () => app(ManagePlatformStaff::class)->changeRole($actor, $person, 'support', 'billing')))->toBe('forbidden')
        ->and(platformStaffResult(fn () => app(ManagePlatformStaff::class)->remove($actor, $person, 'support')))->toBe('forbidden')
        ->and(app(PlatformStaffRoster::class)->roleOf($person))->toBe('support');
})->with(['support', 'billing', 'none']);

it('names why an address cannot be invited', function (): void {
    $member = User::factory()->create(['email' => 'member@example.test']);
    platformStaffWebsiteRole($member);
    $customer = User::factory()->create(['email' => 'customer@example.test']);
    DB::connection('pgsql_admin')->table('tenant_users')->insert(['tenant_id' => DB::connection('pgsql_admin')->table('tenants')->min('id'), 'user_id' => $customer->id]);
    platformStaffInvite($this->admin);
    $invite = fn (string $email, string $role = 'support'): string => platformStaffResult(fn () => platformStaffInvite($this->admin, $email, $role));

    expect($invite('member@example.test'))->toBe('website_account')
        ->and($invite('customer@example.test'))->toBe('website_account')
        ->and($invite($this->admin->email))->toBe('already_staff')
        ->and($invite('Nhung@example.test'))->toBe('already_invited')
        ->and($invite('not an address'))->toBe('invalid_email')
        ->and($invite('x@example.test', 'owner'))->toBe('unknown_role');
});

it('refuses at acceptance an account that joined a website since', function (): void {
    $user = User::factory()->create(['email' => 'nhung@example.test']);
    $token = platformStaffInvite($this->admin);
    platformStaffWebsiteRole($user);
    $accept = fn (User $as): string => platformStaffResult(fn () => app(AcceptPlatformInvitation::class)->asSignedInUser($token, $as));

    expect($accept(User::factory()->create()))->toBe('wrong_account')
        ->and($accept($user))->toBe('website_account')
        ->and(platformStaffResult(fn () => platformStaffAccept($token)))->toBe('account_exists')
        ->and(app(PlatformStaffRoster::class)->roleOf($user))->toBeNull()
        ->and(PlatformInvitation::query()->sole()->accepted_at)->toBeNull();
});

it('kills the old link when the invitation is mailed again, and every link when it is withdrawn', function (): void {
    $old = platformStaffInvite($this->admin);
    $ulid = PlatformInvitation::query()->sole()->ulid;
    $resend = fn () => app(InvitePlatformStaff::class)->resend($this->admin, $ulid);

    expect(platformStaffResult($resend))->toBe('resend_too_soon');
    $this->travel(61)->seconds();
    $new = $resend()->token;

    expect(platformStaffResult(fn () => platformStaffAccept($old)))->toBe('invalid')
        ->and(app(AcceptPlatformInvitation::class)->find($new)->ulid)->toBe($ulid);

    app(InvitePlatformStaff::class)->revoke($this->admin, $ulid);
    expect(platformStaffResult(fn () => platformStaffAccept($new)))->toBe('revoked')
        ->and(platformStaffResult($resend))->toBe('revoked')
        ->and(User::query()->where('email', 'nhung@example.test')->exists())->toBeFalse();
});

it('stops at the seventh day exactly, and lets the address be invited again', function (): void {
    $token = platformStaffInvite($this->admin);
    $this->travel(7 * 86400 - 1)->seconds();
    expect(app(AcceptPlatformInvitation::class)->find($token)->email)->toBe('nhung@example.test');
    $this->travel(1)->seconds();
    expect(platformStaffResult(fn () => platformStaffAccept($token)))->toBe('expired');

    platformStaffInvite($this->admin, role: 'billing');
    expect(PlatformInvitation::query()->sole()->role)->toBe('billing');
});

it('limits the mails of a day, to one address and in all', function (): void {
    platformStaffInvite($this->admin);
    $ulid = PlatformInvitation::query()->sole()->ulid;
    $resend = fn (): string => platformStaffResult(fn () => app(InvitePlatformStaff::class)->resend($this->admin, $ulid));
    $answers = [];
    foreach (range(1, 3) as $_) {
        $this->travel(61)->seconds();
        $answers[] = $resend();
    }
    expect($answers)->toBe(['ok', 'ok', 'address_daily_limit']);

    foreach (range(4, InvitePlatformStaff::DAILY_LIMIT) as $n) {
        platformStaffInvite($this->admin, "p{$n}@example.test");
    }
    expect(platformStaffResult(fn () => platformStaffInvite($this->admin, 'last@example.test')))->toBe('daily_limit');
    $this->travel(1)->days();
    expect(platformStaffResult(fn () => platformStaffInvite($this->admin, 'last@example.test')))->toBe('ok');
});

it('does not honour an invitation whose sender may no longer manage staff', function (): void {
    $second = platformStaffMember('super_admin');
    $token = platformStaffInvite($second);
    app(ManagePlatformStaff::class)->changeRole($this->admin, $second, 'super_admin', 'support');

    expect(platformStaffResult(fn () => platformStaffAccept($token)))->toBe('no_longer_valid')
        ->and(User::query()->where('email', 'nhung@example.test')->exists())->toBeFalse();
});

it('changes and removes others, never oneself and never someone outside the staff', function (): void {
    $person = platformStaffMember('support');
    $manage = app(ManagePlatformStaff::class);
    app(PlatformAccess::class)->isSuperAdmin($person);   // remembered before the change
    $manage->changeRole($this->admin, $person, 'support', 'super_admin');

    expect(app(PlatformAccess::class)->isSuperAdmin($person))->toBeTrue()
        ->and(app(TeamContext::class)->isForced())->toBeFalse()
        ->and(platformStaffResult(fn () => $manage->changeRole($this->admin, $person, 'super_admin', 'super_admin')))->toBe('same_role')
        ->and(platformStaffResult(fn () => $manage->changeRole($this->admin, $person, 'support', 'billing')))->toBe('changed_meanwhile')
        ->and(platformStaffResult(fn () => $manage->changeRole($this->admin, $person, 'super_admin', 'owner')))->toBe('unknown_role')
        ->and(platformStaffResult(fn () => $manage->changeRole($this->admin, $this->admin, 'super_admin', 'support')))->toBe('self')
        ->and(platformStaffResult(fn () => $manage->remove($this->admin, $this->admin, 'super_admin')))->toBe('self')
        ->and(platformStaffResult(fn () => $manage->remove($this->admin, User::factory()->create(), 'support')))->toBe('not_staff')
        ->and(platformStaffResult(fn () => $manage->remove($this->admin, $person, 'support')))->toBe('changed_meanwhile')
        ->and(app(TeamContext::class)->isForced())->toBeFalse();
});

it('keeps the last administrator who can sign in', function (): void {
    // the actor signed in before their address lost its verification: they no longer count
    $this->admin->forceFill(['email_verified_at' => null])->save();
    $last = platformStaffMember('super_admin');
    $manage = app(ManagePlatformStaff::class);

    expect(platformStaffResult(fn () => $manage->remove($this->admin, $last, 'super_admin')))->toBe('last_admin')
        ->and(platformStaffResult(fn () => $manage->changeRole($this->admin, $last, 'super_admin', 'support')))->toBe('last_admin');

    $other = platformStaffMember('super_admin');
    DB::connection('pgsql_admin')->table('users')->where('id', $other->id)->update(['password' => '']);   // cannot sign in
    expect(platformStaffResult(fn () => $manage->remove($this->admin, $last, 'super_admin')))->toBe('last_admin');

    platformStaffMember('super_admin');
    expect(platformStaffResult(fn () => $manage->remove($this->admin, $last, 'super_admin')))->toBe('ok');
});

it('ends the sessions of a removed person at once', function (): void {
    $person = platformStaffMember('billing');
    $person->forceFill(['remember_token' => 'before'])->save();
    $devices = app(SignedInDevices::class);
    $handler = app('session.store')->getHandler();
    $keys = [];
    foreach ([Str::random(40), Str::random(40)] as $sid) {
        $handler->write($sid, 'x');
        $keys[$sid] = $devices->record($person, $sid, 'Mozilla Windows Chrome/1', null);
    }
    app(ManagePlatformStaff::class)->remove($this->admin, $person, 'billing');

    foreach ($keys as $sid => $key) {
        expect($devices->ended($person->id, $key))->toBeTrue()->and($handler->read($sid))->toBe('');
    }
    expect($person->fresh()->remember_token)->not->toBe('before')
        ->and(app(PlatformAccess::class)->isOperator($person))->toBeFalse();
});

it('writes one platform row per action, with no token and no hash', function (): void {
    $token = platformStaffInvite($this->admin);
    $hash = hash('sha256', $token);
    // even when a website is the current one
    app(Tenancy::class)->enter(1, fn () => platformStaffInvite($this->admin, 'b@example.test'));
    app(InvitePlatformStaff::class)->revoke($this->admin, PlatformInvitation::query()->where('email', 'b@example.test')->sole()->ulid);
    $user = platformStaffAccept($token);
    app(ManagePlatformStaff::class)->changeRole($this->admin, $user, 'support', 'billing');
    app(ManagePlatformStaff::class)->remove($this->admin, $user, 'billing');

    $rows = DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'like', 'platform.staff.%')->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe([
        'platform.staff.invited', 'platform.staff.invited', 'platform.staff.invitation_revoked',
        'platform.staff.joined', 'platform.staff.role_changed', 'platform.staff.removed',
    ])->and($rows->whereNotNull('site_id'))->toBeEmpty()
        ->and($rows->toJson())->not->toContain($token)->not->toContain($hash);
});

it('leaves a website its own team when a change to the staff fails there', function (): void {
    $person = platformStaffMember('support');
    $registrar = app(PermissionRegistrar::class);

    app(Tenancy::class)->enter(1, function () use ($person, $registrar): void {
        $roster = app(PlatformStaffRoster::class);
        $broken = function () use ($roster, $person): void {
            $roster->setRole($person, 'billing');
            throw new RuntimeException('after the role was written');
        };

        expect(fn () => $roster->change($this->admin, $broken))->toThrow(RuntimeException::class)
            ->and($registrar->getPermissionsTeamId())->toBe(1)
            ->and(app(TeamContext::class)->isForced())->toBeFalse()
            ->and(platformStaffResult(fn () => app(ManagePlatformStaff::class)->changeRole($this->admin, $person, 'support', 'support')))->toBe('same_role')
            ->and($registrar->getPermissionsTeamId())->toBe(1);
    });
    expect(app(PlatformStaffRoster::class)->roleOf($person))->toBe('support');   // undone with the rest
});

it('refuses a role on a website to the staff', function (): void {
    $owner = User::factory()->create();
    app(Tenancy::class)->enter(1, function () use ($owner): void {
        Role::findOrCreate('viewer', 'web')->forceFill(['level' => 1])->save();
        grantRole($owner, 'owner', ['users.manage', 'entries.view']);
        Role::findOrCreate('owner', 'web')->forceFill(['level' => 90])->save();
        $viewer = Role::query()->where('site_id', 1)->where('name', 'viewer')->sole();
        $assign = fn (User $person): string => platformStaffResult(fn () => app(AssignRole::class)->handle($owner, $person, $viewer));

        expect($assign(platformStaffMember('billing')))->toBe('forbidden')
            ->and($assign(User::factory()->create()))->toBe('ok');
    });
});

it('gives and takes no platform role through the website role actions', function (): void {
    $colleague = platformStaffMember('super_admin');
    $person = User::factory()->create();
    $role = fn (string $name): Role => Role::query()->where('site_id', 0)->where('name', $name)->sole();
    $onPlatform = fn (Closure $do): string => app(PlatformAccess::class)->onPlatform(fn (): string => platformStaffResult($do));

    expect([
        $onPlatform(fn () => app(AssignRole::class)->handle($this->admin, $person, $role('support'))),
        $onPlatform(fn () => app(AssignRole::class)->handle($this->admin, $colleague, $role('billing'))),
        $onPlatform(fn () => app(RevokeRole::class)->handle($this->admin, $colleague, $role('super_admin'))),
    ])->toBe(['forbidden', 'forbidden', 'forbidden'])
        ->and(app(PlatformStaffRoster::class)->roleOf($person))->toBeNull()
        ->and(DB::table('model_has_roles')->where('model_id', $colleague->id)->pluck('role_id')->all())->toBe([$role('super_admin')->id]);
});

it('lets whoever may manage the staff reach no role above their own', function (): void {
    platformStaffSupportMayManage();
    $actor = platformStaffMember('support');
    $colleague = platformStaffMember('support');
    $second = platformStaffMember('super_admin');
    platformStaffInvite($this->admin, 'high@example.test', 'super_admin');
    platformStaffInvite($this->admin, 'low@example.test', 'billing');
    $ulid = fn (string $email): string => PlatformInvitation::query()->where('email', $email)->sole()->ulid;
    $invite = app(InvitePlatformStaff::class);
    $manage = app(ManagePlatformStaff::class);
    $this->travel(61)->seconds();

    expect(array_map(platformStaffResult(...), [
        'invite' => fn () => $invite->handle($actor, 'x@example.test', 'super_admin'),
        'mail again' => fn () => $invite->resend($actor, $ulid('high@example.test')),
        'withdraw' => fn () => $invite->revoke($actor, $ulid('high@example.test')),
        'raise a colleague' => fn () => $manage->changeRole($actor, $colleague, 'support', 'super_admin'),
        'lower an administrator' => fn () => $manage->changeRole($actor, $second, 'super_admin', 'billing'),
        'remove an administrator' => fn () => $manage->remove($actor, $this->admin, 'super_admin'),
        'lower an administrator last seen in support' => fn () => $manage->changeRole($actor, $second, 'support', 'billing'),
        'remove an administrator last seen in support' => fn () => $manage->remove($actor, $second, 'support'),
    ]))->toBe([
        'invite' => 'forbidden', 'mail again' => 'forbidden', 'withdraw' => 'forbidden',
        'raise a colleague' => 'forbidden', 'lower an administrator' => 'forbidden', 'remove an administrator' => 'forbidden',
        'lower an administrator last seen in support' => 'forbidden', 'remove an administrator last seen in support' => 'forbidden',
    ]);

    // up to their own role they do all of it
    expect(array_map(platformStaffResult(...), [
        fn () => $invite->handle($actor, 'x@example.test', 'support'),
        fn () => $invite->resend($actor, $ulid('low@example.test')),
        fn () => $invite->revoke($actor, $ulid('low@example.test')),
        fn () => $manage->changeRole($actor, $colleague, 'support', 'billing'),
        fn () => $manage->remove($actor, $colleague, 'billing'),
    ]))->toBe(['ok', 'ok', 'ok', 'ok', 'ok']);
});

it('does not honour an invitation to a role above the one its sender has now', function (): void {
    platformStaffSupportMayManage();
    $second = platformStaffMember('super_admin');
    $high = platformStaffInvite($second, role: 'super_admin');
    $own = platformStaffInvite($second, 'own@example.test', 'support');
    app(ManagePlatformStaff::class)->changeRole($this->admin, $second, 'super_admin', 'support');

    expect(platformStaffResult(fn () => platformStaffAccept($high)))->toBe('no_longer_valid')
        ->and(User::query()->where('email', 'nhung@example.test')->exists())->toBeFalse()
        ->and(platformStaffResult(fn () => platformStaffAccept($own)))->toBe('ok');
});

it('changes nothing about the staff on someone\'s behalf', function (): void {
    $person = platformStaffMember('support');
    $invited = User::factory()->create(['email' => 'nhung@example.test']);
    $token = platformStaffInvite($this->admin);
    $new = platformStaffInvite($this->admin, 'new@example.test');
    $ulid = PlatformInvitation::query()->where('email', 'new@example.test')->sole()->ulid;
    $this->travel(61)->seconds();
    request()->setLaravelSession(app('session')->driver());
    $signedInAs = function (User $member): void {
        Auth::login($member);
        app(SupportSession::class)->start(User::factory()->create(), $member, 1, 'Kiểm tra', now()->addMinutes(30));
    };

    $signedInAs($this->admin);
    $manage = array_map(platformStaffResult(...), [
        'invite' => fn () => platformStaffInvite($this->admin, 'x@example.test'),
        'mail again' => fn () => app(InvitePlatformStaff::class)->resend($this->admin, $ulid),
        'change' => fn () => app(ManagePlatformStaff::class)->changeRole($this->admin, $person, 'support', 'billing'),
        'remove' => fn () => app(ManagePlatformStaff::class)->remove($this->admin, $person, 'support'),
        'accept, new account' => fn () => platformStaffAccept($new),
    ]);
    $signedInAs($invited);
    $accept = platformStaffResult(fn () => app(AcceptPlatformInvitation::class)->asSignedInUser($token, $invited));

    expect([...$manage, 'accept' => $accept])->toBe([
        'invite' => 'forbidden', 'mail again' => 'forbidden', 'change' => 'forbidden', 'remove' => 'forbidden',
        'accept, new account' => 'forbidden', 'accept' => 'forbidden',
    ]);
});

it('counts no platform role that is in the trash', function (): void {
    $person = platformStaffMember('billing');
    DB::connection('pgsql_admin')->table('roles')->where('site_id', 0)->where('name', 'billing')->update(['deleted_at' => now()]);

    expect(app(PlatformStaffRoster::class)->roleOf($person))->toBeNull()
        ->and(app(PlatformStaffRoster::class)->roleOf($this->admin))->toBe('super_admin');
});

it('mails no invitation again to someone who joined a website or the staff since', function (string $joined, string $refusal): void {
    platformStaffInvite($this->admin);
    $person = User::factory()->create(['email' => 'nhung@example.test']);
    $joined === 'website' ? platformStaffWebsiteRole($person) : app(PlatformStaffRoster::class)->setRole($person, 'billing');
    $this->travel(61)->seconds();

    expect(platformStaffResult(fn () => app(InvitePlatformStaff::class)->resend($this->admin, PlatformInvitation::query()->sole()->ulid)))->toBe($refusal);
})->with([['website', 'website_account'], ['staff', 'already_staff']]);

it('removes invitations 90 days after they were answered, withdrawn or ran out', function (): void {
    $invite = fn (string $email, array $at): bool => platformStaffInvite($this->admin, $email) !== ''
        && PlatformInvitation::query()->where('email', $email)->sole()->forceFill($at)->save();
    [$long, $lately] = [now()->subDays(91), now()->subDays(89)];
    $invite('accepted-old@example.test', ['accepted_at' => $long]);
    $invite('withdrawn-old@example.test', ['revoked_at' => $long]);
    $invite('expired-old@example.test', ['expires_at' => $long]);
    $invite('accepted@example.test', ['accepted_at' => $lately, 'expires_at' => $long]);
    $invite('withdrawn@example.test', ['revoked_at' => $lately, 'expires_at' => $long]);
    $invite('expired@example.test', ['expires_at' => $lately]);
    $invite('open@example.test', []);

    $this->artisan('staff:prune-invitations')->assertSuccessful()->expectsOutputToContain('Removed 3 ');

    expect(PlatformInvitation::query()->orderBy('email')->pluck('email')->all())
        ->toBe(['accepted@example.test', 'expired@example.test', 'open@example.test', 'withdrawn@example.test']);
});
