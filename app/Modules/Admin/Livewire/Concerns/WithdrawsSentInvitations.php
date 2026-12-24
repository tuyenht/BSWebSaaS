<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Support\SentInvitations;
use App\Modules\Rbac\Support\SentInvitationOutcome;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;

/**
 * The box of invitations the account sent, on the pages a person sees right after taking it back
 * (NotMe, ResetPassword; view partials/sent-invitations). The rows are for showing only: what may be
 * withdrawn, and by whom, is SentInvitations' to say, from the session.
 */
trait WithdrawsSentInvitations
{
    use FocusesAuthField;

    private const string INVITATION_LIMITER = 'admin-not-me-invitation-ip-minute:';

    /**
     * As SentInvitations::list() gave them; a row stays in its place once withdrawn or found accepted.
     * state: waiting · withdrawn · joined · failed · too_fast
     *
     * @var list<array{ulid: string, email: string, site: string, groups: list<array{name: string, system: bool}>, at: string, state: string}>
     */
    #[Locked]
    public array $invitations = [];

    /** The account sent more than the page lists. */
    #[Locked]
    public bool $moreInvitations = false;

    /** The account is on more websites than were read, so there may be invitations the page cannot list. */
    #[Locked]
    public bool $moreSites = false;

    private function listInvitations(?string $email = null): void
    {
        $sent = app(SentInvitations::class)->list($email);
        $this->invitations = $sent['rows'];
        $this->moreInvitations = $sent['more'];
        $this->moreSites = $sent['moreSites'];
    }

    private function dropInvitations(): void
    {
        $this->invitations = [];
        $this->moreInvitations = false;
        $this->moreSites = false;
    }

    /** «Hủy lời mời» and «Thử lại» of one row. */
    public function withdrawInvitation(string $ulid): void
    {
        foreach ($this->invitations as $i => $row) {
            if ($row['ulid'] !== $ulid || in_array($row['state'], ['withdrawn', 'joined'], true)) {
                continue;
            }
            if (ForgotPassword::tooFast(self::INVITATION_LIMITER)) {
                $this->invitations[$i]['state'] = 'too_fast';

                return;
            }
            $outcome = app(SentInvitations::class)->withdraw($ulid);
            $this->invitations[$i]['state'] = $outcome->value;
            if ($outcome !== SentInvitationOutcome::Failed) {
                // the pressed button is gone: the focus goes to the line that took its place
                $this->focusField('inv-'.$ulid);
            }
        }
    }

    /** Seconds before another press is taken, for a row that was pressed too fast. */
    public function invitationWait(): int
    {
        return max(1, RateLimiter::availableIn(ForgotPassword::fastKey(self::INVITATION_LIMITER)));
    }
}
