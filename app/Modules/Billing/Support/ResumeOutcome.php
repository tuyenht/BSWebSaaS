<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use LogicException;

/**
 * How an attempt to open a paused website again ended (ResumeIdleSite::attempt()). Opening a suspended one, which
 * is paused then, is refused by the same three answers, and Opened says that it opened by the trial's rules (SuspendSite::open()).
 */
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

    /**
     * What a judgement of TrialSiteGuard refuses a website for; null when it may open, or there was no trial to judge.
     *
     * @param  array{trial: string, claim: string|null}|null  $trial
     */
    public static function refusedBy(?array $trial): ?self
    {
        return $trial === null ? null : match ($trial['trial']) {
            TrialSiteGuard::OPEN => null,
            TrialSiteGuard::OVER_LIMIT => self::OverLimit,
            TrialSiteGuard::CLAIMED => self::TrialUsed,
            TrialSiteGuard::UNCHECKED => self::Unchecked,
            default => throw new LogicException("Unknown trial verdict {$trial['trial']}."),
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Opened || $this === self::AlreadyOpen;
    }
}
