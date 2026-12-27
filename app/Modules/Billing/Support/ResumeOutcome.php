<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/** How an attempt to open a paused website again ended (ResumeIdleSite::attempt()). */
enum ResumeOutcome
{
    /** This attempt opened it. */
    case Opened;

    /** It was open already: another request opened it first. */
    case AlreadyOpen;

    /** Refused: the customer's other unpaid websites take every place of its limit (TrialSiteGuard::OVER_LIMIT). */
    case OverLimit;

    /** Refused: the owner's trial went to another website, or this one is the trial and another is open (TrialSiteGuard::CLAIMED). */
    case TrialUsed;

    /** Refused: whether the trial was used cannot be told now (TrialSiteGuard::UNCHECKED). */
    case Unchecked;

    /** Neither paused nor open any more: suspended by staff meanwhile, or in the trash. */
    case NotPaused;

    public function isOpen(): bool
    {
        return $this === self::Opened || $this === self::AlreadyOpen;
    }
}
