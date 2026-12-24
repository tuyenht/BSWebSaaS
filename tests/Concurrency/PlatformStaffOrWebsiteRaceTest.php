<?php

use App\Modules\Identity\Models\User;
use App\Modules\Provisioning\Actions\ProvisionSite;
use App\Modules\Provisioning\Data\ProvisionSiteData;
use App\Modules\Provisioning\Exceptions\OwnerIsPlatformStaffException;
use App\Modules\Rbac\Actions\AcceptInvitation;
use App\Modules\Rbac\Actions\AcceptPlatformInvitation;
use App\Modules\Rbac\Actions\AssignRole;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Actions\RecoverSiteOwner;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Exceptions\InvitationRejectedException;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Exceptions\RoleChangeRejectedException;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * A person is on the platform's staff or on websites, never both. Each road that gives a role takes
 * the person's lock and then reads the other side again. The first grant runs on pgsql_admin and
 * stays uncommitted while the second runs on the app connection with a short lock_timeout: without
 * the lock the second would not see the first, and the person would hold both roles.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate platform_invitations, invitations, invitation_roles, audit_logs, users restart identity cascade');
    deleteAllPlans();
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();

    $this->admin = User::factory()->create();
    app(PlatformStaffRoster::class)->setRole($this->admin, 'super_admin');
    $this->owner = User::factory()->create();
    $this->person = User::factory()->create(['email' => 'nhung@example.test']);
    $this->viewer = app(Tenancy::class)->enter(1, function (): Role {
        foreach (['owner', 'viewer'] as $name) {
            $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
            $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
            $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
            $role->syncPermissions($tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions']);
            if ($name === 'owner') {
                $this->owner->assignRole($role);
            }
        }
        $invitation = Invitation::query()->forceCreate([
            'email' => 'nhung@example.test', 'token_hash' => Invitation::hashToken('website-link'),
            'invited_by' => $this->owner->id, 'expires_at' => now()->addDays(5), 'sent_at' => now(),
        ]);
        $invitation->roles()->syncWithPivotValues([$role->id], ['site_id' => 1]);

        return $role;
    });
    app(TeamContext::class)->forget();
    $this->token = app(InvitePlatformStaff::class)->handle($this->admin, 'nhung@example.test', 'support')->token;

    $fresh = fn (User $user): User => User::query()->findOrFail($user->id);
    $this->joinStaff = fn () => app(AcceptPlatformInvitation::class)->asSignedInUser($this->token, $fresh($this->person));
    $this->joinWebsite = fn () => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)->asSignedInUser('website-link', $fresh($this->person)));
    $this->grantWebsite = fn () => app(Tenancy::class)->enter(1, fn () => app(AssignRole::class)
        ->handle($fresh($this->owner), $fresh($this->person), Role::query()->findOrFail($this->viewer->id)));
    $this->recoverWebsite = fn () => app(Tenancy::class)->enter(1, fn () => app(RecoverSiteOwner::class)
        ->handle($fresh($this->admin), $fresh($this->person), 'Chủ cũ mất hộp thư'));
    $this->ownNewWebsite = fn () => app(ProvisionSite::class)->handle(new ProvisionSiteData(
        tenantName: 'C', siteName: 'C', hostname: 'c.platform.test', ownerEmail: 'nhung@example.test', ownerName: 'Nhung', newTenantName: 'C',
    ));
});

/** What $write got on the app connection: a refusal's reason, a SQLSTATE (55P03 = gave up waiting), or 'ok'. */
function staffOrWebsiteResult(Closure $write): string
{
    try {
        DB::transaction(function () use ($write): void {
            DB::statement("set local lock_timeout = '300ms'");
            $write();
        });
    } catch (InvitationRejectedException|PlatformStaffRejectedException|RoleChangeRejectedException $e) {
        return $e->reason;
    } catch (OwnerIsPlatformStaffException) {
        return 'owner_is_staff';
    } catch (AuthorizationException) {
        return 'forbidden';
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return 'ok';
}

/** Run $first on pgsql_admin and, before it commits, $second on the app connection; what the second got. */
function staffOrWebsiteWhileOpen(Closure $first, Closure $second): string
{
    $app = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');
    try {
        return DB::transaction(function () use ($first, $second, $app): string {
            $first();
            DB::setDefaultConnection($app);
            try {
                return staffOrWebsiteResult($second);
            } finally {
                DB::setDefaultConnection('pgsql_admin');
            }
        });
    } finally {
        DB::setDefaultConnection($app);
    }
}

/** @return list<int> the teams the person holds a role in: 0 is the platform */
function staffOrWebsiteTeams(User $person): array
{
    return DB::connection('pgsql_admin')->table('model_has_roles')->where('model_id', $person->id)->orderBy('site_id')->pluck('site_id')->all();
}

it('keeps a person who is joining the staff off a website', function (string $road, string $refusal): void {
    expect(staffOrWebsiteWhileOpen($this->joinStaff, $this->{$road}))->toBe('55P03')
        ->and(staffOrWebsiteResult($this->{$road}))->toBe($refusal)
        ->and(staffOrWebsiteTeams($this->person))->toBe([0]);
})->with([
    'its invitation' => ['joinWebsite', 'platform_staff'],
    'a role given directly' => ['grantWebsite', 'forbidden'],
    'an owner given back from the console' => ['recoverWebsite', 'operator'],
    'a new website of their own' => ['ownNewWebsite', 'owner_is_staff'],
]);

it('keeps a person who is joining a website off the staff', function (string $road): void {
    expect(staffOrWebsiteWhileOpen($this->{$road}, $this->joinStaff))->toBe('55P03')
        ->and(staffOrWebsiteResult($this->joinStaff))->toBe('website_account')
        ->and(staffOrWebsiteTeams($this->person))->toBe([1]);
})->with(['joinWebsite', 'grantWebsite', 'recoverWebsite']);

it('gives one role when an invitation to the staff is accepted twice at once', function (): void {
    expect(staffOrWebsiteWhileOpen($this->joinStaff, $this->joinStaff))->toBe('55P03')
        ->and(staffOrWebsiteResult($this->joinStaff))->toBe('used')
        ->and(staffOrWebsiteTeams($this->person))->toBe([0])
        ->and(PlatformInvitation::query()->sole()->accepted_user_id)->toBe($this->person->id);
});

it('makes one account when two new people open the same invitation at once', function (): void {
    $this->person->delete();
    $accept = fn () => app(AcceptPlatformInvitation::class)->withNewAccount($this->token, 'Nhung', 'mat-khau-rat-dai-1');

    expect(staffOrWebsiteWhileOpen($accept, $accept))->toBe('55P03')
        ->and(staffOrWebsiteResult($accept))->toBe('used')
        ->and(User::query()->where('email', 'nhung@example.test')->count())->toBe(1);
});
