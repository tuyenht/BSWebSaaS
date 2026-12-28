<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Context;

use RuntimeException;

/**
 * A sweep went over every website and the work failed on some (Tenancy::eachSite). Each fault is
 * already in the log; the first is the previous exception. A command that catches this prints what was
 * done and still ends with a failure code.
 */
final class SitesFailed extends RuntimeException
{
    /** How many websites the message names. */
    private const int NAMED = 50;

    /**
     * @param  non-empty-list<int>  $siteIds  the websites whose work failed, in the order visited
     * @param  int  $done  how many websites did not fail, those left for a later run included. Work that was kept can belong to
     *                     a failed one too (a step after its commit faulted): count it in eachSite's $kept
     */
    public function __construct(public readonly array $siteIds, public readonly int $done, SiteWorkFailed $first)
    {
        $failed = count($siteIds);
        $more = $failed > self::NAMED ? ' and '.($failed - self::NAMED).' more' : '';

        parent::__construct(
            "The work failed on {$failed} of ".($done + $failed).' website(s): '
                .implode(', ', array_slice($siteIds, 0, self::NAMED)).$more.' (see the log).',
            previous: $first,
        );
    }
}
