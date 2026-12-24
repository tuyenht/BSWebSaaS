<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Models\Invitation;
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
        $siteId = $this->current->id();

        return Invitation::query()
            ->pending()
            ->where('invited_by', $sender->id)
            ->where('sent_at', '>=', $since)
            ->whereExists(static fn (QueryBuilder $held): QueryBuilder => $held->selectRaw('1')
                ->from('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->whereNull('roles.deleted_at')
                ->where('model_has_roles.site_id', $siteId)
                ->where('model_has_roles.model_type', $sender->getMorphClass())
                ->where('model_has_roles.model_id', $sender->id));
    }

    /**
     * True when the link of the invitation $ulid lets nobody in any more: withdrawn now, or withdrawn or
     * run out before (then nothing is written). False when it still waits and is not one open() allows, and
     * when somebody accepted it: that person is a member, which no withdrawal undoes.
     *
     * $senderLabel names the sender on the audit row, where nobody is signed in to be named.
     */
    public function handle(User $sender, string $senderLabel, string $ulid, CarbonInterface $since): bool
    {
        // One statement asks and writes: an acceptance that commits first leaves nothing to withdraw.
        $withdrawn = $this->open($sender, $since)->where('ulid', $ulid)->update(['revoked_at' => now()]) === 1;

        $invitation = Invitation::query()->where('ulid', $ulid)
            ->first(['id', 'site_id', 'email', 'expires_at', 'accepted_at', 'revoked_at']);
        if (! $withdrawn || $invitation === null) {
            return $invitation === null || ($invitation->accepted_at === null && ! $invitation->isPending());
        }

        Audit::recordInTransaction('rbac.invitation.revoked', [   // on record or not at all: nobody is signed in
            'actor_id' => $sender->id,
            'actor_label' => $senderLabel,
            'auditable_type' => Invitation::class,
            'auditable_id' => $invitation->getKey(),
            'meta' => ['email' => $invitation->email, 'via' => 'account_taken_back'],
        ]);

        return true;
    }
}
