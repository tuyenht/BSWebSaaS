<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Rbac\Exceptions\InvitationRejectedException;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\IssuedInvitation;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Rbac\Support\RoleHierarchyGuard;
use App\Modules\Rbac\Support\SiteHeadcount;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Invite an email address to the current site with one or more roles — or refresh the open
 * invitation it already has (new link, new expiry, the roles given now). design.md §15.3.
 *
 * What the inviter learns must not depend on whether the address holds an account anywhere on
 * the platform: the only refusals are about THIS site (already a member here — visible in the
 * member list anyway) or the inviter's own limits. Who the address belongs to is settled by its
 * holder when they open the link.
 *
 *  - `users.invite` + the no-escalation rule: every role strictly below the inviter's level and
 *    within the permissions they hold (RoleHierarchyGuard) — checked again when it is accepted.
 *  - Invitation MAIL per site is capped at DAILY_LIMIT per rolling 24 hours — every mail counts, a
 *    re-sent invitation included (one `rbac.invitation.sent` audit row per mail). One address gets
 *    at most ADDRESS_DAILY_LIMIT of them from this site in that window, and one invitation is not
 *    re-mailed within RESEND_COOLDOWN_SECONDS (a double click must not spend that allowance), so the
 *    form cannot be used to flood an inbox under the platform's shared sender. The address limit is
 *    per site on purpose: counting across sites would tell this site that another one had invited
 *    the same person.
 *  - The website's `users.max` (SiteHeadcount): its members plus the invitations still waiting fill
 *    it, and an invitation that would go past it is refused. Re-sending one that is still waiting
 *    takes no new place.
 *  - Invites on one site are serialized by a transaction-scoped advisory lock (lockKey): the daily
 *    cap and the people limit are counted and then written, so two invites for different addresses
 *    at the same moment cannot both pass them — and the pending-invitation unique index is never hit
 *    by a race. Accepting an invitation takes the same lock (AcceptInvitation).
 *  - An invitation is made only while the inviter's account still has the password this request was
 *    signed in with: from an account taken back meanwhile (Admin\Support\EmailChangeReversals) none is
 *    made any more. One made just before is waited for, and is then among those its owner may withdraw;
 *    its mail, queued by then, may still leave, and its link opens nothing once it is withdrawn.
 *
 * Lock order: the category tree (InviteMemberWithCategories only), the inviter's users row (shared), the
 * website's invitation lock, the roles given, the invitation row. Whoever changes an account (taking it
 * back, a new password) holds its users row and waits for none of the others; an accept holds the
 * invitation lock and waits for no users row an inviter shares.
 * One request that also saves the member list's own choices writes that users row before the call
 * (Users\Index::updated): beside another invitation of the same account PostgreSQL may end one of the two,
 * which is then rolled back whole and mails nothing.
 *
 * Returns the plain token for the caller that owns mail delivery; only its hash is stored.
 */
final readonly class InviteMember
{
    /** Invitation mails a site may send per rolling 24 hours (owner decision 24/09). */
    public const int DAILY_LIMIT = 50;

    /** Invitation mails one address may get from one site per rolling 24 hours (owner decision 24/09). */
    public const int ADDRESS_DAILY_LIMIT = 3;

    /** How long an invitation stays open (owner decision 24/09). */
    public const int VALID_DAYS = 7;

    /** Minimum gap before the same invitation is mailed again. */
    public const int RESEND_COOLDOWN_SECONDS = 60;

    public function __construct(
        private RoleHierarchyGuard $guard,
        private CurrentSite $current,
        private SiteHeadcount $headcount,
    ) {}

    /**
     * @param  list<Role>  $roles
     *
     * @throws AuthorizationException the actor may not invite, or a role is not theirs to grant
     * @throws PasswordReplaced the actor's account has another password than this request was signed in with; nothing is written
     * @throws InvitationRejectedException no_roles · already_member · resend_too_soon · address_daily_limit · daily_limit · user_limit
     */
    public function handle(User $actor, string $email, array $roles, ?string $message = null): IssuedInvitation
    {
        app(MembershipLock::class)->authorize($actor, $this->current->id(), 'users.invite');   // never on someone's behalf, from outside the site, or without users.invite there

        if ($roles === []) {
            throw new InvitationRejectedException('no_roles');
        }

        foreach ($roles as $role) {
            $this->guard->assertCanGrant($actor, $role);
        }

        $email = Str::lower(trim($email));
        $siteId = $this->current->id();
        $message = $message !== null && trim($message) !== '' ? Str::limit(trim($message), 500, '') : null;

        $token = Str::random(64);

        return DB::transaction(function () use ($actor, $email, $roles, $message, $siteId, $token): IssuedInvitation {
            $actor->shareUnderSamePassword();
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::lockKey($siteId)]);
            $this->guard->lockLive($roles);   // none moved to the trash since it was read

            $invitation = Invitation::query()
                ->whereNull('accepted_at')
                ->whereNull('revoked_at')
                // $email is lower case; as text the column compares with a leakproof operator, which
                // RLS lets the partial (site_id, (email::text)) index serve (a citext `=` it does not).
                ->whereRaw('email::text = ?', [$email])
                // Locked: an accept of this invitation running now finishes first, and the refresh then
                // finds it accepted (no longer open) instead of rewriting an accepted invitation.
                ->lockForUpdate()
                ->first();

            // After the lock: someone whose invitation was accepted a moment ago is a member now.
            if ($this->isMember($email)) {
                throw new InvitationRejectedException('already_member');
            }

            if ($invitation !== null && $invitation->sent_at->isAfter(now()->subSeconds(self::RESEND_COOLDOWN_SECONDS))) {
                throw new InvitationRejectedException('resend_too_soon');
            }

            if ($this->mailsSentToday($siteId, $email) >= self::ADDRESS_DAILY_LIMIT) {
                throw new InvitationRejectedException('address_daily_limit');
            }

            if ($this->mailsSentToday($siteId) >= self::DAILY_LIMIT) {
                throw new InvitationRejectedException('daily_limit');
            }

            $this->headcount->assertRoomToInvite($invitation);

            $refreshed = $invitation !== null;
            $invitation ??= new Invitation(['email' => $email]);
            $invitation->forceFill([
                'token_hash' => Invitation::hashToken($token),
                'message' => $message,
                'invited_by' => $actor->getKey(),
                'expires_at' => now()->addDays(self::VALID_DAYS),
                'sent_at' => now(),
            ])->save();

            $invitation->roles()->syncWithPivotValues(
                array_map(static fn (Role $role): mixed => $role->getKey(), $roles),
                ['site_id' => $siteId],
            );

            Audit::record('rbac.invitation.sent', [
                'auditable_type' => Invitation::class,
                'auditable_id' => $invitation->getKey(),
                'meta' => [
                    'email' => $email,
                    'roles' => array_map(static fn (Role $role): string => $role->name, $roles),
                    'refreshed' => $refreshed,
                ],
            ]);

            return new IssuedInvitation($invitation, $token);
        });
    }

    /** How many invitation mails $siteId sent in the last 24 hours: what DAILY_LIMIT counts. */
    public function sentToday(int $siteId): int
    {
        return $this->mailsSentToday($siteId);
    }

    /**
     * When $siteId may mail invitations again after reaching DAILY_LIMIT: the moment enough of the
     * window's mails are 24 hours old. Null while the site is under the limit. $sent: the count
     * sentToday() just returned, so the screen does not count the window twice.
     */
    public function reopensAt(int $siteId, ?int $sent = null): ?CarbonImmutable
    {
        $sent ??= $this->mailsSentToday($siteId);
        if ($sent < self::DAILY_LIMIT) {
            return null;
        }
        // the oldest (sent - limit + 1) mails must leave the window; the last of them sets the time
        $at = AuditLog::query()
            ->where('site_id', $siteId)
            ->where('action', 'rbac.invitation.sent')
            ->where('created_at', '>=', now()->subDay())
            ->orderBy('created_at')
            ->offset($sent - self::DAILY_LIMIT)
            ->value('created_at');

        if ($at === null) {
            return null;
        }

        return ($at instanceof \DateTimeInterface ? CarbonImmutable::instance($at) : CarbonImmutable::parse(Cast::string($at)))->addDay();
    }

    /** The advisory-lock key every invitation write, and every accept, on $siteId waits on. */
    public static function lockKey(int $siteId): string
    {
        return "invitation:{$siteId}";
    }

    /**
     * Invitation mails this site sent in the last 24 hours — to $email only, when given — new and
     * re-sent alike: counting open invitations instead would let one address be re-mailed every
     * cooldown, all day. The audit trail holds one row per mail (not RLS-scoped, hence the explicit
     * site filter), read through its (site_id, created_at) index.
     */
    private function mailsSentToday(int $siteId, ?string $email = null): int
    {
        return AuditLog::query()
            ->where('site_id', $siteId)
            ->where('action', 'rbac.invitation.sent')
            ->where('created_at', '>=', now()->subDay())
            ->when($email !== null, fn (Builder $mails): Builder => $mails->where('meta->email', $email))
            ->count();
    }

    /** Whether the address already holds a role on the current site (team-scoped). */
    private function isMember(string $email): bool
    {
        $user = User::query()->where('email', $email)->first();

        return $user instanceof User && $user->roles()->exists();
    }
}
