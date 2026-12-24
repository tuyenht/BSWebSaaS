<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Actions;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Models\PlatformInvitation;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Withdraw every invitation to the platform's staff an account sent, as that account is taken back. Its
 * only caller is Admin\Support\EmailChangeReversals, inside the transaction that takes it back. Any
 * other withdrawal is InvitePlatformStaff::revoke(): a signed-in member of the staff who may.
 *
 * Nobody is asked and no role is checked: such an invitation gives a role on the whole platform, and one
 * that was meant is quickly sent again. It takes no staff lock, which may wait for a person: the one
 * statement asks and writes, so an invitation accepted first stays accepted, and one withdrawn first
 * can no longer be accepted.
 */
final readonly class WithdrawSentPlatformInvitations
{
    /**
     * Those $sender sent, or was the last to send again, at $since or later and nobody has answered; an
     * expired one too, as it could be sent again. Older ones stay. Returns how many; one audit row names
     * them all, with $senderLabel for the sender, as nobody is signed in to be named.
     */
    public function handle(User $sender, string $senderLabel, CarbonInterface $since): int
    {
        $now = now();
        /** @var list<object{email: string, role: string}> $withdrawn */
        $withdrawn = DB::select(
            'update platform_invitations set revoked_at = ?, updated_at = ?
             where invited_by = ? and sent_at >= ? and accepted_at is null and revoked_at is null
             returning email, role',
            [$now, $now, $sender->id, $since],
            false,
        );
        if ($withdrawn === []) {
            return 0;
        }

        $invitations = array_map(static fn (object $row): array => ['email' => $row->email, 'role' => $row->role], $withdrawn);
        Audit::recordInTransaction('platform.staff.invitation_revoked', [   // on record or not at all, as revoke()
            'site_id' => null,   // never a website's row
            'actor_id' => $sender->id,
            'actor_label' => $senderLabel,
            'auditable_type' => User::class,
            'auditable_id' => $sender->id,
            'meta' => [
                'role' => implode(', ', array_unique(array_column($invitations, 'role'))),
                'invitations' => $invitations,
                'via' => 'account_taken_back',
            ],
        ]);

        return count($withdrawn);
    }

    /** How many of those $sender sent, or was the last to send again, at $since or later have been accepted. */
    public function accepted(User $sender, CarbonInterface $since): int
    {
        return PlatformInvitation::query()
            ->where('invited_by', $sender->id)
            ->where('sent_at', '>=', $since)
            ->whereNotNull('accepted_at')
            ->count();
    }
}
