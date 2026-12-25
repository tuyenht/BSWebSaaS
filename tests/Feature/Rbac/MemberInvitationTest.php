<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Rbac\Actions\AcceptInvitation;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Actions\RevokeInvitation;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Exceptions\InvitationRejectedException;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\IssuedInvitation;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\SiteFeature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/*
 * Member invitations (design.md §15.3). An invitation is the only way into a site for an address:
 * the inviter never learns whether it holds an account, the mailed token is stored only as a hash,
 * it works once, on its own site, until it expires or is withdrawn — and joining re-checks that the
 * inviter can still grant those roles. An existing account is never touched by the link: it signs
 * in to join, and the link can never set its password.
 */

beforeEach(function (): void {
    truncateRbac();
    seedTenancy();
    DB::connection('pgsql_admin')->statement('truncate invitations, invitation_roles, audit_logs, users restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    fakePwnedVerifier();
});

/** A fresh user holding the corporate role template $name in $site. */
function invitationMember(int $site, string $name): User
{
    $tpl = PermissionRegistry::tenantRoleTemplates('corporate')[$name];
    $perms = $tpl['permissions'] === '*' ? PermissionRegistry::TENANT_PERMISSIONS : $tpl['permissions'];
    $user = User::factory()->create();

    app(Tenancy::class)->enter($site, function () use ($name, $tpl, $perms, $user): void {
        $role = Role::findOrCreate($name, PermissionRegistry::GUARD);
        $role->forceFill(['level' => $tpl['level'], 'is_system' => true])->save();
        $role->syncPermissions($perms);
        $user->assignRole($role);
    });

    return $user;
}

/** $site's role called $name, materialized with its template level + permissions. */
function invitationRole(int $site, string $name): Role
{
    invitationMember($site, $name);

    return app(Tenancy::class)->enter($site, fn (): Role => Role::findByName($name, PermissionRegistry::GUARD));
}

function invite(int $site, User $actor, string $email, string $roleName = 'viewer', ?string $message = null): IssuedInvitation
{
    $role = invitationRole($site, $roleName);

    return app(Tenancy::class)->enter($site, fn (): IssuedInvitation => app(InviteMember::class)->handle($actor->fresh(), $email, [$role], $message));
}

/** Room on $site for more people than the mail caps let anyone invite: those tests are about the mail alone. */
function roomForEveryone(int $site): void
{
    app(Tenancy::class)->enter($site, fn () => SiteFeature::query()->create(['feature_key' => 'users.max', 'value' => 1000]));
}

/** Why an invitation step was refused, or null when it went through. */
function invitationRefusal(Closure $step): ?string
{
    try {
        $step();
    } catch (InvitationRejectedException $e) {
        return $e->reason;
    }

    return null;
}

/** @return list<string> */
function invitationRoles(int $site, User $user): array
{
    return app(Tenancy::class)->enter($site, fn (): array => $user->fresh()?->roles()->pluck('name')->all() ?? []);
}

it('stores only the hash of the mailed token', function (): void {
    $issued = invite(1, invitationMember(1, 'owner'), 'Moi@Example.test', message: 'Chào anh, mời anh vào quản trị.');

    $row = DB::connection('pgsql_admin')->table('invitations')->first();

    expect($issued->token)->toHaveLength(64)
        ->and($row->token_hash)->toBe(hash('sha256', $issued->token))
        ->and(json_encode($row))->not->toContain($issued->token)
        ->and($row->email)->toBe('moi@example.test')
        ->and($row->message)->toBe('Chào anh, mời anh vào quản trị.');
});

it('grants nothing to an existing account until it accepts', function (): void {
    $existing = User::factory()->create(['email' => 'da-co@example.test']);

    invite(1, invitationMember(1, 'owner'), 'da-co@example.test');

    expect(invitationRoles(1, $existing))->toBe([]);
});

it('creates the account, verified, with the roles, when a new address accepts', function (): void {
    $issued = invite(1, invitationMember(1, 'owner'), 'moi@example.test', 'editor');

    $user = app(Tenancy::class)->enter(1, fn (): User => app(AcceptInvitation::class)
        ->withNewAccount($issued->token, 'Nguyễn Văn An', 'Mat-khau-rat-manh-2026'));

    expect($user->email)->toBe('moi@example.test')
        ->and($user->name)->toBe('Nguyễn Văn An')
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and(Hash::check('Mat-khau-rat-manh-2026', $user->password))->toBeTrue()
        ->and(invitationRoles(1, $user))->toBe(['editor']);

    $row = DB::connection('pgsql_admin')->table('invitations')->first();
    expect($row->accepted_at)->not->toBeNull()->and($row->accepted_user_id)->toBe($user->id);
});

it('joins an existing account that is signed in as the invited address', function (): void {
    $existing = User::factory()->create(['email' => 'da-co@example.test']);
    $issued = invite(1, invitationMember(1, 'owner'), 'DA-CO@example.test');

    app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)->asSignedInUser($issued->token, $existing));

    expect(invitationRoles(1, $existing))->toBe(['viewer']);
});

it('never lets the link set the password of an existing account', function (): void {
    $existing = User::factory()->create(['email' => 'da-co@example.test', 'password' => Hash::make('mat-khau-cu-cua-chu')]);
    $issued = invite(1, invitationMember(1, 'owner'), 'da-co@example.test');

    $refusal = invitationRefusal(fn () => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)
        ->withNewAccount($issued->token, 'Kẻ lạ', 'mat-khau-ke-la-2026')));

    expect($refusal)->toBe('account_exists')
        ->and(Hash::check('mat-khau-cu-cua-chu', $existing->fresh()->password))->toBeTrue()
        ->and(invitationRoles(1, $existing))->toBe([]);
});

it('refuses a signed-in account that is not the invited address', function (): void {
    $other = User::factory()->create(['email' => 'nguoi-khac@example.test']);
    $issued = invite(1, invitationMember(1, 'owner'), 'moi@example.test');

    $refusal = invitationRefusal(fn () => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)
        ->asSignedInUser($issued->token, $other)));

    expect($refusal)->toBe('wrong_account')->and(invitationRoles(1, $other))->toBe([]);
});

it('works once', function (): void {
    $issued = invite(1, invitationMember(1, 'owner'), 'moi@example.test');
    $accept = fn (string $name) => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)
        ->withNewAccount($issued->token, $name, 'Mat-khau-rat-manh-2026'));

    expect(invitationRefusal(fn () => $accept('Lần một')))->toBeNull()
        ->and(invitationRefusal(fn () => $accept('Lần hai')))->toBe('invalid');
});

it('expires after seven days', function (): void {
    $issued = invite(1, invitationMember(1, 'owner'), 'moi@example.test');

    $this->travel(InviteMember::VALID_DAYS)->days();
    $this->travel(1)->minutes();

    $refusal = invitationRefusal(fn () => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)->find($issued->token)));

    expect($refusal)->toBe('expired');
});

it('stops working once withdrawn', function (): void {
    $owner = invitationMember(1, 'owner');
    $issued = invite(1, $owner, 'moi@example.test');

    app(Tenancy::class)->enter(1, fn () => app(RevokeInvitation::class)->handle($owner->fresh(), $issued->invitation->fresh()));

    $refusal = invitationRefusal(fn () => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)->find($issued->token)));

    expect($refusal)->toBe('invalid');
});

it('withdraws nothing once the invitation was accepted after it was read', function (): void {
    $owner = invitationMember(1, 'owner');
    $issued = invite(1, $owner, 'moi@example.test');
    $read = app(Tenancy::class)->enter(1, fn (): Invitation => $issued->invitation->fresh());

    // the acceptance commits between the screen's read and the withdrawal
    $user = app(Tenancy::class)->enter(1, fn (): User => app(AcceptInvitation::class)
        ->withNewAccount($issued->token, 'Nguyễn Văn An', 'Mat-khau-rat-manh-2026'));
    $refusal = invitationRefusal(fn () => app(Tenancy::class)->enter(1, fn () => app(RevokeInvitation::class)->handle($owner->fresh(), $read)));

    $row = DB::connection('pgsql_admin')->table('invitations')->first();
    expect($refusal)->toBe('invalid')
        ->and($row->revoked_at)->toBeNull()
        ->and($row->accepted_user_id)->toBe($user->id)
        ->and(invitationRoles(1, $user))->toBe(['viewer']);
});

it('accepts nothing once the invitation was withdrawn after it was read', function (): void {
    $owner = invitationMember(1, 'owner');
    $issued = invite(1, $owner, 'moi@example.test');
    $read = app(Tenancy::class)->enter(1, fn (): Invitation => app(AcceptInvitation::class)->find($issued->token));

    app(Tenancy::class)->enter(1, fn () => app(RevokeInvitation::class)->handle($owner->fresh(), $read));
    $refusal = invitationRefusal(fn () => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)
        ->withNewAccount($issued->token, 'Nguyễn Văn An', 'Mat-khau-rat-manh-2026')));

    expect($refusal)->toBe('invalid')
        ->and(User::query()->where('email', 'moi@example.test')->exists())->toBeFalse()
        ->and(DB::connection('pgsql_admin')->table('invitations')->value('accepted_at'))->toBeNull();
});

it('only works on the site it was issued for', function (): void {
    $issued = invite(1, invitationMember(1, 'owner'), 'moi@example.test');

    $refusal = invitationRefusal(fn () => app(Tenancy::class)->enter(2, fn () => app(AcceptInvitation::class)->find($issued->token)));

    expect($refusal)->toBe('invalid')
        ->and(app(Tenancy::class)->enter(2, fn (): int => Invitation::query()->count()))->toBe(0);
});

it('refuses to join when the inviter can no longer grant the role', function (): void {
    $admin = invitationMember(1, 'admin');
    $issued = invite(1, $admin, 'moi@example.test', 'editor');

    // The inviter loses their role before the invitation is answered.
    app(Tenancy::class)->enter(1, fn () => $admin->fresh()->syncRoles([]));

    $refusal = invitationRefusal(fn () => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)
        ->withNewAccount($issued->token, 'Người mới', 'Mat-khau-rat-manh-2026')));

    expect($refusal)->toBe('no_longer_valid')
        ->and(User::query()->where('email', 'moi@example.test')->exists())->toBeFalse();   // rolled back
});

it('keeps an inviter below their own level', function (): void {
    $admin = invitationMember(1, 'admin');

    expect(fn () => invite(1, $admin, 'moi@example.test', 'owner'))->toThrow(AuthorizationException::class);
});

it('lets only members holding users.invite send invitations', function (): void {
    $editor = invitationMember(1, 'editor');

    expect(fn () => invite(1, $editor, 'moi@example.test', 'viewer'))->toThrow(AuthorizationException::class);
});

it('tells the inviter when the address is already a member here', function (): void {
    $owner = invitationMember(1, 'owner');
    $member = invitationMember(1, 'viewer');

    expect(invitationRefusal(fn () => invite(1, $owner, $member->email)))->toBe('already_member');
});

it('refreshes the open invitation instead of stacking a second one', function (): void {
    $owner = invitationMember(1, 'owner');
    $first = invite(1, $owner, 'moi@example.test');

    expect(invitationRefusal(fn () => invite(1, $owner, 'moi@example.test')))->toBe('resend_too_soon');

    $this->travel(InviteMember::RESEND_COOLDOWN_SECONDS + 1)->seconds();
    $second = invite(1, $owner, 'moi@example.test', 'author');

    expect($second->invitation->id)->toBe($first->invitation->id)
        ->and($second->token)->not->toBe($first->token)
        ->and(DB::connection('pgsql_admin')->table('invitations')->count())->toBe(1)
        ->and(invitationRefusal(fn () => app(Tenancy::class)->enter(1, fn () => app(AcceptInvitation::class)->find($first->token))))->toBe('invalid')
        ->and(app(Tenancy::class)->enter(1, fn (): array => $second->invitation->fresh()->roles()->pluck('name')->all()))->toBe(['author']);
});

it('caps invitation mail per site per 24 hours', function (): void {
    roomForEveryone(1);
    $owner = invitationMember(1, 'owner');
    $viewer = invitationRole(1, 'viewer');

    app(Tenancy::class)->enter(1, function () use ($owner, $viewer): void {
        for ($i = 0; $i < InviteMember::DAILY_LIMIT; $i++) {
            app(InviteMember::class)->handle($owner, "da-moi-{$i}@example.test", [$viewer]);
        }
    });

    expect(invitationRefusal(fn () => invite(1, $owner, 'them-mot@example.test')))->toBe('daily_limit');

    $this->travel(1)->days();
    $this->travel(1)->minutes();

    expect(invitationRefusal(fn () => invite(1, $owner, 'them-mot@example.test')))->toBeNull();
});

it('counts a re-sent invitation toward the daily cap', function (): void {
    roomForEveryone(1);
    // Every address is re-sent up to its own limit: the site's mail — not its invitations — hits the cap.
    $owner = invitationMember(1, 'owner');
    $viewer = invitationRole(1, 'viewer');

    app(Tenancy::class)->enter(1, function () use ($owner, $viewer): void {
        for ($i = 0; $i < InviteMember::DAILY_LIMIT; $i++) {
            $address = 'nguoi-'.intdiv($i, InviteMember::ADDRESS_DAILY_LIMIT).'@example.test';
            app(InviteMember::class)->handle($owner, $address, [$viewer]);
            $this->travel(InviteMember::RESEND_COOLDOWN_SECONDS + 1)->seconds();
        }
    });

    expect(DB::connection('pgsql_admin')->table('invitations')->count())
        ->toBe((int) ceil(InviteMember::DAILY_LIMIT / InviteMember::ADDRESS_DAILY_LIMIT))
        ->and(invitationRefusal(fn () => invite(1, $owner, 'nguoi-khac@example.test')))->toBe('daily_limit');
});

it('mails one address at most a few times a day from one site, so its inbox cannot be flooded', function (): void {
    // The mail goes out under the platform's shared sender: an inbox flooded from one website would
    // teach mail providers to junk every website's mail. The limit is per site — counting across sites
    // would tell one site's admin that another site had just invited that person.
    $owner = invitationMember(1, 'owner');
    $otherOwner = invitationMember(2, 'owner');
    $viewer = invitationRole(1, 'viewer');

    app(Tenancy::class)->enter(1, function () use ($owner, $viewer): void {
        for ($i = 0; $i < InviteMember::ADDRESS_DAILY_LIMIT; $i++) {
            app(InviteMember::class)->handle($owner, 'hop-thu@example.test', [$viewer]);
            $this->travel(InviteMember::RESEND_COOLDOWN_SECONDS + 1)->seconds();
        }
    });

    expect(invitationRefusal(fn () => invite(1, $owner, 'HOP-THU@example.test')))->toBe('address_daily_limit')
        ->and(invitationRefusal(fn () => invite(1, $owner, 'nguoi-khac@example.test')))->toBeNull()
        ->and(invitationRefusal(fn () => invite(2, $otherOwner, 'hop-thu@example.test')))->toBeNull();

    $this->travel(1)->days();

    expect(invitationRefusal(fn () => invite(1, $owner, 'hop-thu@example.test')))->toBeNull();
});

it('makes invitations on one site wait for each other, so parallel invites cannot overrun the cap', function (): void {
    // The cap is counted and then written: two invites for DIFFERENT addresses at the same moment
    // must not both read "49 sent" and both send. While another session holds the site's invitation
    // lock, an invite waits — here until lock_timeout gives up.
    $owner = invitationMember(1, 'owner');
    $viewer = invitationRole(1, 'viewer');
    $other = DB::connection('pgsql_admin');
    $other->beginTransaction();
    $other->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [InviteMember::lockKey(1)]);

    try {
        expect(fn () => app(Tenancy::class)->enter(1, function () use ($owner, $viewer): void {
            DB::statement("set local lock_timeout = '300ms'");
            app(InviteMember::class)->handle($owner->fresh(), 'cung-luc@example.test', [$viewer]);
        }))->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $other->rollBack();
    }
});

it('keeps each site to its own daily cap', function (): void {
    roomForEveryone(1);
    $owner = invitationMember(1, 'owner');
    $viewer = invitationRole(1, 'viewer');
    $otherOwner = invitationMember(2, 'owner');

    app(Tenancy::class)->enter(1, function () use ($owner, $viewer): void {
        for ($i = 0; $i < InviteMember::DAILY_LIMIT; $i++) {
            app(InviteMember::class)->handle($owner, "da-moi-{$i}@example.test", [$viewer]);
        }
    });

    expect(invitationRefusal(fn () => invite(2, $otherOwner, 'website-khac@example.test')))->toBeNull();
});

it('finds the open invitation of an address typed with other capitals', function (): void {
    $owner = invitationMember(1, 'owner');
    $first = invite(1, $owner, 'moi@example.test');

    expect(invitationRefusal(fn () => invite(1, $owner, 'MOI@Example.TEST')))->toBe('resend_too_soon');

    $this->travel(InviteMember::RESEND_COOLDOWN_SECONDS + 1)->seconds();

    expect(invite(1, $owner, 'Moi@Example.Test')->invitation->id)->toBe($first->invitation->id)
        ->and(DB::connection('pgsql_admin')->table('invitations')->pluck('email')->all())->toBe(['moi@example.test']);
});

it('sends no invitation once the inviter\'s password is another than the request was signed in with', function (string $email): void {
    $owner = invitationMember(1, 'owner');
    invite(1, $owner, 'cu@example.test');
    $viewer = invitationRole(1, 'viewer');
    $this->travel(InviteMember::RESEND_COOLDOWN_SECONDS + 1)->seconds();
    $signedIn = $owner->fresh();

    app(Tenancy::class)->enter(1, function () use ($signedIn, $viewer, $email): void {
        $stored = fn (): array => [
            DB::table('invitations')->orderBy('id')->get()->all(),
            DB::table('invitation_roles')->get()->all(),
            AuditLog::query()->where('action', 'rbac.invitation.sent')->count(),
        ];
        $before = $stored();
        $came = justBeforeMemberLock(fn () => DB::table('users')->where('id', $signedIn->id)->update(['password' => Hash::make('mat-khau-khac-13579')]));

        expect(fn () => app(InviteMember::class)->handle($signedIn, $email, [$viewer]))->toThrow(PasswordReplaced::class)
            ->and($came())->toBeTrue()
            ->and($before[2])->toBe(1)
            ->and($stored())->toEqual($before);
    });
})->with(['a new one' => 'moi@example.test', 'one mailed again' => 'cu@example.test']);

it('lets an account that has no password of its own invite, and mail again', function (): void {
    $owner = invitationMember(1, 'owner');
    DB::table('users')->where('id', $owner->id)->update(['password' => '']);   // signs in with Google or Facebook only

    $first = invite(1, $owner, 'moi@example.test');
    $this->travel(InviteMember::RESEND_COOLDOWN_SECONDS + 1)->seconds();

    expect($owner->fresh()->getAuthPassword())->toBe('')
        ->and(invite(1, $owner, 'moi@example.test')->invitation->id)->toBe($first->invitation->id);
});

it('locks the inviter\'s account, then the website\'s invitations, the roles and the invitation', function (string $email): void {
    $owner = invitationMember(1, 'owner');
    invite(1, $owner, 'cu@example.test');
    $viewer = invitationRole(1, 'viewer');
    $this->travel(InviteMember::RESEND_COOLDOWN_SECONDS + 1)->seconds();
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/ from "(\w+)" where .* for (update|share)$/', $query->sql, $found) === 1) {
            $locks[] = $found[1].' '.$found[2];
        } elseif (str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $locks[] = $query->bindings[0];
        }
    });

    app(Tenancy::class)->enter(1, fn () => app(InviteMember::class)->handle($owner->fresh(), $email, [$viewer]));

    expect($locks)->toBe(['users share', InviteMember::lockKey(1), 'roles share', 'invitations update']);
})->with(['a new one' => 'moi@example.test', 'one mailed again' => 'cu@example.test']);
