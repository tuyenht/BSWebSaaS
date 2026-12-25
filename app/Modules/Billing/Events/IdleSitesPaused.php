<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

use Carbon\CarbonImmutable;

/**
 * Free-trial websites the idle pass has just paused (PauseIdleTrialSites), dispatched once per batch after
 * its commit. Never for a pause made for another reason.
 */
final readonly class IdleSitesPaused
{
    /**
     * @param  non-empty-list<int>  $siteIds  the websites this batch paused
     * @param  CarbonImmutable  $at  when, so one pause is told apart from a later one of the same website
     * @param  int  $days  how long they had been left idle, at least
     * @param  int  $before  how many websites the same run had paused before these, for whoever paces its work
     */
    public function __construct(public array $siteIds, public CarbonImmutable $at, public int $days, public int $before = 0) {}
}
