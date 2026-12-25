<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use Carbon\CarbonImmutable;

/**
 * The next moment a price printed in this response changes by itself: the start or the end of a
 * sale, with no write to purge the edge. The edge keeps the page no longer than that
 * (Storefront's PageEndTime). Scoped per request (Octane).
 */
final class NextPriceChange
{
    private ?CarbonImmutable $at = null;

    /** Count a product whose price is being shown as it is at $now. */
    public function note(Product $product, CarbonImmutable $now): void
    {
        if ($product->price === null || $product->sale_price === null || $product->sale_price >= $product->price) {
            return;
        }
        // a sale already over changes nothing any more, and neither does its start
        if ($product->sale_ends_at !== null && $product->sale_ends_at < $now) {
            return;
        }
        foreach ([$product->sale_starts_at, $product->sale_ends_at] as $moment) {
            if ($moment !== null && $moment > $now && ($this->at === null || $moment < $this->at)) {
                $this->at = CarbonImmutable::instance($moment);
            }
        }
    }

    /**
     * Count the next moment a sale starts or ends among products a list chooses from by price, shown or not. It may
     * have passed since the list was read: the page is then out of date already, and kept for no longer than it must.
     */
    public function noteMoment(?string $moment): void
    {
        $at = $moment === null ? null : CarbonImmutable::parse($moment);
        if ($at !== null && ($this->at === null || $at < $this->at)) {
            $this->at = $at;
        }
    }

    public function at(): ?CarbonImmutable
    {
        return $this->at;
    }
}
