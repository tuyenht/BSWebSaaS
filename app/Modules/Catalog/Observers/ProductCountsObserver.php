<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Observers;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Shared\Support\Cast;

/**
 * Keeps the website's product totals (ProductCounts) in step with every Eloquent write of a product,
 * in that write's transaction, whichever action makes it:
 *
 * - created: what the new product adds;
 * - updated: the difference between the stored row before the write (getOriginal(), still the old
 *   values at `updated`) and after it, when its status or Trash time changed (a restore included);
 * - deleting: what the product added before it goes to the Trash or is deleted for good (a purge of a
 *   product already in the Trash adds nothing).
 */
final class ProductCountsObserver
{
    public function __construct(private readonly ProductCounts $counts) {}

    public function created(Product $product): void
    {
        $this->counts->change(Cast::int($product->getAttribute('site_id')), ProductCounts::none(), ProductCounts::after($product));
    }

    public function updated(Product $product): void
    {
        if ($product->wasChanged(['status', 'deleted_at'])) {
            $this->counts->change(Cast::int($product->getAttribute('site_id')), ProductCounts::before($product), ProductCounts::after($product));
        }
    }

    public function deleting(Product $product): void
    {
        $this->counts->change(Cast::int($product->getAttribute('site_id')), ProductCounts::before($product), ProductCounts::none());
    }
}
