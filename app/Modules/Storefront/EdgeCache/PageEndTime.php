<?php

declare(strict_types=1);

namespace App\Modules\Storefront\EdgeCache;

use App\Modules\Catalog\Support\NextPriceChange;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The first moment this response stops being right, so the edge never keeps the page past it:
 * EdgeCacheHeaders cuts the page's s-maxage to the seconds left and gives it no stale window. Such a
 * moment is the end time («Gỡ khỏi website lúc») of the item the page shows (the sweep that takes the item
 * down purges the edge anyway; this holds even when that purge fails, or for a host our purge cannot
 * name), the day the trial's ad block starts showing, or the time a sale changes a price the page prints
 * (NextPriceChange): nothing purges at those two. Of several the earliest wins. Scoped per request
 * (Octane), so a page without one keeps the usual lifetime.
 */
final class PageEndTime
{
    private ?CarbonImmutable $at = null;

    /** The page is not right past $at (null adds nothing). */
    public function until(?DateTimeInterface $at): void
    {
        if ($at === null) {
            return;
        }
        $at = CarbonImmutable::instance($at);
        if ($this->at === null || $at->lessThan($this->at)) {
            $this->at = $at;
        }
    }

    /** Seconds until that moment (at least 1), or null when the page has none. */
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
