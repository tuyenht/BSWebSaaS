<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Livewire\ForgotPassword;
use App\Modules\Admin\Support\SentInvitations;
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
     * As SentInvitations::list() gave them; a row stays in its place once withdrawn.
     * state: waiting · withdrawn · failed · too_fast
     *
     * @var list<array{ulid: string, email: string, site: string, groups: list<array{name: string, system: bool}>, at: string, state: string}>
     */
    #[Locked]
    public array $invitations = [];

    /** «Hủy lời mời» and «Thử lại» of one row. */
    public function withdrawInvitation(string $ulid): void
    {
        foreach ($this->invitations as $i => $row) {
            if ($row['ulid'] !== $ulid || $row['state'] === 'withdrawn') {
                continue;
            }
            if (ForgotPassword::tooFast(self::INVITATION_LIMITER)) {
                $this->invitations[$i]['state'] = 'too_fast';

                return;
            }
            $withdrawn = app(SentInvitations::class)->withdraw($ulid);
            $this->invitations[$i]['state'] = $withdrawn ? 'withdrawn' : 'failed';
            if ($withdrawn) {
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
