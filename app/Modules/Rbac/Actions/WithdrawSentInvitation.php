<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Support\SentInvitationOutcome;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Withdraw an invitation an account sent, for the person who has just taken that account back and is
 * not signed in. Its only caller is Admin\Support\SentInvitations, which knows from its own session
 * that this browser took the account back. Any other withdrawal is RevokeInvitation's: a signed-in
 * member with `users.invite`.
 *
 * Runs inside the invitation's website (Tenancy::enter) and asks nothing of `users.invite`. What it
 * may touch is open() alone, asked again by the very statement that writes.
 */
final readonly class WithdrawSentInvitation
{
    public function __construct(private CurrentSite $current) {}

    /**
     * The current website's invitations this may withdraw: sent by $sender, at $since or later, still
     * waiting for an answer, and only while $sender holds a role on the website
     * (one in the trash gives nothing).
     *
     * @return Builder<Invitation>
     */
    public function open(User $sender, CarbonInterface $since): Builder
    {
        return $this->sent($sender, $since)->pending();
    }

    /** How many of the current website's invitations $sender sent at $since or later, holding a role on it now, have been accepted. */
    public function accepted(User $sender, CarbonInterface $since): int
    {
        return $this->sent($sender, $since)->whereNotNull('accepted_at')->count();
    }

    /**
     * Withdrawn when the link of the invitation $ulid lets nobody in any more: withdrawn now, or withdrawn
     * or run out before (then nothing is written). One open() allowed until somebody accepted it is Joined
     * while that person is a member of the website; when they are not (any more), its used link lets nobody
     * in either, so it is Withdrawn like the others, and nothing says that somebody had accepted. Failed
     * otherwise: it still waits, or was accepted, and is not one open() allows.
     *
     * $senderLabel names the sender on the audit row, where nobody is signed in to be named.
     */
    public function handle(User $sender, string $senderLabel, string $ulid, CarbonInterface $since): SentInvitationOutcome
    {
        // One statement asks and writes: an acceptance that commits first leaves nothing to withdraw.
        $withdrawn = $this->open($sender, $since)->where('ulid', $ulid)->update(['revoked_at' => now()]) === 1;

        $invitation = Invitation::query()->where('ulid', $ulid)
            ->first(['id', 'site_id', 'email', 'expires_at', 'accepted_at', 'revoked_at']);
        if (! $withdrawn || $invitation === null) {
            return match (true) {
                $invitation === null => SentInvitationOutcome::Withdrawn,
                $invitation->accepted_at !== null => $this->answered($sender, $ulid, $since),
                default => $invitation->isPending() ? SentInvitationOutcome::Failed : SentInvitationOutcome::Withdrawn,
            };
        }

        Audit::recordInTransaction('rbac.invitation.revoked', [   // on record or not at all: nobody is signed in
            'actor_id' => $sender->id,
            'actor_label' => $senderLabel,
            'auditable_type' => Invitation::class,
            'auditable_id' => $invitation->getKey(),
            'meta' => ['email' => $invitation->email, 'via' => 'account_taken_back'],
        ]);

        return SentInvitationOutcome::Withdrawn;
    }

    /** What to say of the invitation $ulid, which somebody accepted. */
    private function answered(User $sender, string $ulid, CarbonInterface $since): SentInvitationOutcome
    {
        $own = $this->sent($sender, $since)->where('ulid', $ulid)->whereNotNull('accepted_at');
        // The member first: a sender who loses their role between the two reads hears Failed, never that nobody got in.
        $member = $own->clone()->whereExists(fn (QueryBuilder $held): QueryBuilder => $this->roleHeld($held, $sender->getMorphClass())
            ->whereColumn('model_has_roles.model_id', 'invitations.accepted_user_id'));

        return match (true) {
            $member->exists() => SentInvitationOutcome::Joined,
            $own->exists() => SentInvitationOutcome::Withdrawn,
            default => SentInvitationOutcome::Failed,
        };
    }

    /**
     * What open() describes, answered or not.
     *
     * @return Builder<Invitation>
     */
    private function sent(User $sender, CarbonInterface $since): Builder
    {
        return Invitation::query()
            ->where('invited_by', $sender->id)
            ->where('sent_at', '>=', $since)
            ->whereExists(fn (QueryBuilder $held): QueryBuilder => $this->roleHeld($held, $sender->getMorphClass())
                ->where('model_has_roles.model_id', $sender->id));
    }

    /** The roles accounts hold on the current website, those in the trash left out. */
    private function roleHeld(QueryBuilder $held, string $accounts): QueryBuilder
    {
        return $held->selectRaw('1')
            ->from('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereNull('roles.deleted_at')
            ->where('model_has_roles.site_id', $this->current->id())
            ->where('model_has_roles.model_type', $accounts);
    }
}
