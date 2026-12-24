<?php

declare(strict_types=1);

namespace App\Modules\Rbac\Support;

/** What a press on «Hủy lời mời» left of an invitation an account sent (WithdrawSentInvitation). */
enum SentInvitationOutcome: string
{
    /** Its link lets nobody in any more. */
    case Withdrawn = 'withdrawn';

    /** Somebody accepted it first and is a member of the website now, which no withdrawal undoes. */
    case Joined = 'joined';

    /** Neither: it may still wait, or it is not one this person may be told about. */
    case Failed = 'failed';
}
