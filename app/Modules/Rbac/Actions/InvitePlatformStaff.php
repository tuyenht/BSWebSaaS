<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\IssuedPlatformInvitation;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;

/**
 * Invite someone to the platform's staff with one platform role, mail an open invitation again, give
 * it another role, or withdraw it. Nothing is granted here: the person gets the role when they accept
 * (AcceptPlatformInvitation). An invitation to a role above the actor's own is not theirs to send,
 * mail again or withdraw (PlatformStaffRoster::reaches).
 *
 * Every mail is one audit row, written in the same transaction, and those rows are what the daily
 * limits count: DAILY_LIMIT mails in 24 hours, ADDRESS_DAILY_LIMIT to one address, and
 * RESEND_COOLDOWN_SECONDS between two mails of one invitation. Mailing again makes a new token (the
 * old link is dead at once), a new expiry, and the sender the one who answers for it.
 *
 * What sends a mail (handle, resend) goes on only while the sender's account still has the password this
 * request was signed in with: an account taken back meanwhile (Admin\Support\EmailChangeReversals), whose
 * open invitations were withdrawn then, sends no more of them. Lock order: the staff list, the sender's
 * users row (shared), the invitation row. Taking an account back holds the users row and then withdraws
 * its invitations, so the users row always comes before the invitation's.
 *
 * Returns the plain token for the caller that sends the mail; only its hash is stored.
 */
final readonly class InvitePlatformStaff
{
    public const int DAILY_LIMIT = 20;

    public const int ADDRESS_DAILY_LIMIT = 3;

    public const int VALID_DAYS = 7;

    public const int RESEND_COOLDOWN_SECONDS = 60;

    public const string INVITED = 'platform.staff.invited';

    public const string RESENT = 'platform.staff.invitation_resent';

    public function __construct(private PlatformStaffRoster $roster) {}

    /**
     * @throws AuthorizationException
     * @throws PasswordReplaced
     * @throws PlatformStaffRejectedException invalid_email · unknown_role · already_staff · website_account · already_invited · address_daily_limit · daily_limit
     */
    public function handle(User $actor, string $email, string $role, ?string $name = null): IssuedPlatformInvitation
    {
        return $this->roster->change($actor, function () use ($actor, $email, $role, $name): IssuedPlatformInvitation {
            $actor->shareUnderSamePassword();
            $email = Str::lower(trim($email));
            if (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                throw new PlatformStaffRejectedException('invalid_email');
            }
            if (! in_array($role, PermissionRegistry::platformRoleNames(), true)) {
                throw new PlatformStaffRejectedException('unknown_role');
            }
            $this->roster->authorizeRole($actor, $role);
            $this->assertInvitable($email);

            $invitation = PlatformInvitation::query()->where('email', $email)
                ->whereNull('accepted_at')->whereNull('revoked_at')->lockForUpdate()->first();
            if ($invitation !== null && ! $invitation->isExpired()) {
                throw new PlatformStaffRejectedException('already_invited');
            }

            $name = Str::limit(trim((string) $name), 255, '');
            $invitation ??= new PlatformInvitation(['email' => $email]);   // an expired one is used again
            $invitation->forceFill(['role' => $role, 'name' => $name === '' ? null : $name]);

            return $this->issue($actor, $invitation, self::INVITED);
        });
    }

    /**
     * @throws AuthorizationException
     * @throws PasswordReplaced
     * @throws PlatformStaffRejectedException invalid · used · revoked · already_staff · website_account · account_unconfirmed · resend_too_soon · address_daily_limit · daily_limit
     */
    public function resend(User $actor, string $ulid): IssuedPlatformInvitation
    {
        return $this->roster->change($actor, function () use ($actor, $ulid): IssuedPlatformInvitation {
            $actor->shareUnderSamePassword();
            $invitation = $this->lockOpen($ulid);
            $this->roster->authorizeRole($actor, $invitation->role);
            $this->assertInvitable($invitation->email);
            if ($invitation->sent_at->isAfter(now()->subSeconds(self::RESEND_COOLDOWN_SECONDS))) {
                throw new PlatformStaffRejectedException('resend_too_soon');
            }

            return $this->issue($actor, $invitation, self::RESENT);
        });
    }

    /**
     * Withdraw an open invitation (expired or not): its link stops working at once. Whatever
     * role it has by now: nobody holds that role yet, and the address can be invited again.
     *
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException invalid · used · revoked
     */
    public function revoke(User $actor, string $ulid): void
    {
        $this->roster->change($actor, function () use ($actor, $ulid): void {
            $invitation = $this->lockOpen($ulid);
            $this->roster->authorizeRole($actor, $invitation->role);
            $invitation->forceFill(['revoked_at' => now()])->save();
            $this->record($actor, $invitation, 'platform.staff.invitation_revoked');
        });
    }

    /**
     * Give an open invitation another role; its link and its sender stay. The person joins with the role
     * the row has when they accept. $from as in ManagePlatformStaff::changeRole().
     *
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException unknown_role · invalid · used · revoked · changed_meanwhile · same_role
     */
    public function changeRole(User $actor, string $ulid, string $from, string $role): void
    {
        $this->roster->change($actor, function () use ($actor, $ulid, $from, $role): void {
            if (! in_array($role, PermissionRegistry::platformRoleNames(), true)) {
                throw new PlatformStaffRejectedException('unknown_role');
            }
            $invitation = $this->lockOpen($ulid);
            $this->roster->authorizeRole($actor, $invitation->role);
            if ($invitation->role !== $from) {
                throw new PlatformStaffRejectedException('changed_meanwhile');
            }
            $this->roster->authorizeRole($actor, $role);
            if ($from === $role) {
                throw new PlatformStaffRejectedException('same_role');
            }
            $invitation->forceFill(['role' => $role])->save();
            $this->record($actor, $invitation, 'platform.staff.role_changed', ['from' => $from]);
        });
    }

    /** @throws PlatformStaffRejectedException already_staff · website_account · account_unconfirmed */
    private function assertInvitable(string $email): void
    {
        $person = User::query()->where('email', $email)->first();
        if ($person === null) {
            return;
        }
        if ($this->roster->roleOf($person) !== null) {
            throw new PlatformStaffRejectedException('already_staff');
        }
        if ($this->roster->belongsToWebsite($person)) {
            throw new PlatformStaffRejectedException('website_account');
        }
        if (! $person->hasVerifiedEmail()) {
            throw new PlatformStaffRejectedException('account_unconfirmed');   // it could not accept (AcceptPlatformInvitation)
        }
    }

    /** @throws PlatformStaffRejectedException invalid · used · revoked */
    private function lockOpen(string $ulid): PlatformInvitation
    {
        $invitation = PlatformInvitation::query()->where('ulid', $ulid)->lockForUpdate()->first();

        return match (true) {
            $invitation === null => throw new PlatformStaffRejectedException('invalid'),
            $invitation->accepted_at !== null => throw new PlatformStaffRejectedException('used'),
            $invitation->revoked_at !== null => throw new PlatformStaffRejectedException('revoked'),
            default => $invitation,
        };
    }

    /** @throws PlatformStaffRejectedException address_daily_limit · daily_limit */
    private function issue(User $actor, PlatformInvitation $invitation, string $action): IssuedPlatformInvitation
    {
        if ($this->mailsToday($invitation->email) >= self::ADDRESS_DAILY_LIMIT) {
            throw new PlatformStaffRejectedException('address_daily_limit');
        }
        if ($this->mailsToday() >= self::DAILY_LIMIT) {
            throw new PlatformStaffRejectedException('daily_limit');
        }

        $token = Str::random(64);
        $invitation->forceFill([
            'token_hash' => PlatformInvitation::hashToken($token),
            'invited_by' => $actor->getKey(),
            'expires_at' => now()->addDays(self::VALID_DAYS),
            'sent_at' => now(),
        ])->save();
        $this->record($actor, $invitation, $action);

        return new IssuedPlatformInvitation($invitation, $token);
    }

    /** Invitation mails of the last 24 hours, to $email only when given. */
    private function mailsToday(?string $email = null): int
    {
        $mails = AuditLog::query()
            ->whereNull('site_id')
            ->whereIn('action', [self::INVITED, self::RESENT])
            ->where('created_at', '>', now()->subDay());

        return ($email === null ? $mails : $mails->where('meta->email', $email))->count();
    }

    /** @param  array<string, string>  $more */
    private function record(User $actor, PlatformInvitation $invitation, string $action, array $more = []): void
    {
        Audit::recordInTransaction($action, [
            'site_id' => null,   // never a website's row
            'actor_id' => $actor->getKey(),
            'actor_label' => $actor->email,
            'auditable_type' => PlatformInvitation::class,
            'auditable_id' => $invitation->getKey(),
            'meta' => ['email' => $invitation->email, ...$more, 'role' => $invitation->role],
        ]);
    }
}
