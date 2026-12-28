<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Events\PlatformStaffJoined;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * Answer an invitation to the platform's staff from its mailed link. Someone signed in must BE the
 * invited address; an address without an account creates it here, verified, since the token proves
 * the mailbox. An account that is not on the staff cannot sign in on the console, so it accepts from
 * the link signed out: that gives it the role and nothing else. Nobody is signed in, and its own
 * password and second step are asked for as always.
 *
 * Under the staff lock with the row locked, so two clicks at once make one person with one role. The
 * role is the row's. The inviter must still be allowed to manage staff, and that role must not be
 * above their own now: an administrator who was removed or demoted leaves no working way in behind
 * them (someone else mails the invitation again, and it is theirs from then on). The account is
 * checked again for a website: it may have joined one since the invitation was sent.
 */
final readonly class AcceptPlatformInvitation
{
    public function __construct(
        private PlatformStaffRoster $roster,
        private SupportSession $support,
    ) {}

    /** @throws PlatformStaffRejectedException invalid · used · revoked · expired */
    public function find(#[SensitiveParameter] string $token): PlatformInvitation
    {
        return $this->open(PlatformInvitation::query()->where('token_hash', PlatformInvitation::hashToken($token))->first());
    }

    /** May the person who sent it still give that role? Asked again when it is accepted. */
    public function inviterMayStill(PlatformInvitation $invitation): bool
    {
        $inviter = $invitation->inviter()->first();

        return $inviter instanceof User && $this->roster->mayManage($inviter) && $this->roster->reaches($inviter, $invitation->role);
    }

    /**
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException invalid · used · revoked · expired · wrong_account · no_longer_valid · already_staff · website_account
     */
    public function asSignedInUser(#[SensitiveParameter] string $token, User $user): PlatformInvitation
    {
        $this->support->forbid();

        return $this->roster->alone(function () use ($token, $user): PlatformInvitation {
            $invitation = $this->lockOpen($token);
            if (Str::lower($user->email) !== Str::lower($invitation->email)) {
                throw new PlatformStaffRejectedException('wrong_account');
            }
            $this->join($invitation, $user);

            return $invitation;
        });
    }

    /**
     * The invited address has an account and nobody is signed in: the account gets the role, and signs
     * in afterwards. Only an account whose address was confirmed: the password of any other may have
     * been chosen by someone who never had the mailbox.
     *
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException invalid · used · revoked · expired · unconfirmed · no_longer_valid · already_staff · website_account
     */
    public function forExistingAccount(#[SensitiveParameter] string $token): User
    {
        $this->support->forbid();

        return $this->roster->alone(function () use ($token): User {
            $invitation = $this->lockOpen($token);
            $user = User::query()->where('email', $invitation->email)->first();
            if ($user === null || ! $user->hasVerifiedEmail()) {
                throw new PlatformStaffRejectedException('unconfirmed');
            }
            $this->join($invitation, $user, signedIn: false);

            return $user;
        });
    }

    /**
     * The caller's form has checked the name and the password's strength.
     *
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException invalid · used · revoked · expired · account_exists · no_longer_valid
     */
    public function withNewAccount(#[SensitiveParameter] string $token, string $name, #[SensitiveParameter] string $password): User
    {
        $this->support->forbid();

        return $this->roster->alone(function () use ($token, $name, $password): User {
            $invitation = $this->lockOpen($token);
            if (User::query()->where('email', $invitation->email)->exists()) {
                throw new PlatformStaffRejectedException('account_exists');
            }

            try {
                $user = User::query()->create([
                    'name' => trim($name),
                    'email' => $invitation->email,
                    'password' => Hash::make($password),
                    'email_verified_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                throw new PlatformStaffRejectedException('account_exists');   // signed up a moment ago
            }
            $this->join($invitation, $user);

            return $user;
        });
    }

    private function lockOpen(#[SensitiveParameter] string $token): PlatformInvitation
    {
        return $this->open(PlatformInvitation::query()->where('token_hash', PlatformInvitation::hashToken($token))->lockForUpdate()->first());
    }

    private function open(?PlatformInvitation $invitation): PlatformInvitation
    {
        return match (true) {
            $invitation === null => throw new PlatformStaffRejectedException('invalid'),
            $invitation->accepted_at !== null => throw new PlatformStaffRejectedException('used'),
            $invitation->revoked_at !== null => throw new PlatformStaffRejectedException('revoked'),
            $invitation->isExpired() => throw new PlatformStaffRejectedException('expired'),
            default => $invitation,
        };
    }

    private function join(PlatformInvitation $invitation, User $user, bool $signedIn = true): void
    {
        if (! $this->inviterMayStill($invitation)) {
            throw new PlatformStaffRejectedException('no_longer_valid');
        }
        $this->roster->lockPerson($user);
        if ($this->roster->roleOf($user) !== null) {
            throw new PlatformStaffRejectedException('already_staff');
        }
        if ($this->roster->belongsToWebsite($user)) {
            throw new PlatformStaffRejectedException('website_account');
        }

        $this->roster->setRole($user, $invitation->role);
        $invitation->forceFill(['accepted_at' => now(), 'accepted_user_id' => $user->getKey()])->save();

        Audit::recordInTransaction('platform.staff.joined', [
            'site_id' => null,
            'actor_id' => $user->getKey(),
            'actor_label' => $user->email,
            'auditable_type' => User::class,
            'auditable_id' => $user->getKey(),
            'meta' => ['email' => $user->email, 'role' => $invitation->role, 'invited_by' => $invitation->invited_by, ...($signedIn ? [] : ['via' => 'link'])],
        ]);
        event(new PlatformStaffJoined($user));   // delivered after the commit
    }
}
