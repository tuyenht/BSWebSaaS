<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Catalog\Support\NextPriceChange;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The end time («Gỡ khỏi website lúc») of the item this response shows, so the edge never keeps the
 * page past it: EdgeCacheHeaders cuts the page's s-maxage to the seconds left and gives it no stale
 * window. The sweep that takes the item down purges the edge anyway; this holds even when that purge
 * fails, or for a host our purge cannot name. Set by the detail page (post, page, product); scoped
 * per request (Octane), so a page without one keeps the usual lifetime. A page printing a price
 * that a sale changes at a set time is kept no longer than that either (NextPriceChange).
 */
final class PageEndTime
{
    private ?CarbonImmutable $at = null;

    public function until(?DateTimeInterface $at): void
    {
        $this->at = $at !== null ? CarbonImmutable::instance($at) : null;
    }

    /** Seconds until the end time or the next price change, the sooner (at least 1), or null when the page has neither. */
    public function secondsLeft(): ?int
    {
        $price = app(NextPriceChange::class)->at();
        $at = $this->at === null || ($price !== null && $price < $this->at) ? $price : $this->at;
        if ($at === null) {
            return null;
        }

        return max(1, $at->getTimestamp() - CarbonImmutable::now()->getTimestamp());
    }
}
