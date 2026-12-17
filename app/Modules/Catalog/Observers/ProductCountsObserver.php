<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Observers;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Shared\Support\Cast;

/**
 * Keeps the website's product totals (ProductCounts) in step with every Eloquent write of a product,
 * whichever action makes it. The change is recorded now and written when the outermost transaction
 * commits (SiteCounterBatch), so this observer writes nothing in the middle of the work.
 *
 * - created: what the new product adds (not on the website yet: it has no language until one is
 *   added, which ProductTranslationCountsObserver counts);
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
        $this->counts->change(Cast::int($product->getAttribute('site_id')), (int) $product->id, ProductCounts::none(), [...ProductCounts::after($product), 'public' => false]);
    }

    public function updated(Product $product): void
    {
        if ($product->wasChanged(['status', 'deleted_at'])) {
            $this->counts->change(Cast::int($product->getAttribute('site_id')), (int) $product->id, ProductCounts::before($product), ProductCounts::after($product), self::loadedLanguage($product));
        }
    }

    public function deleting(Product $product): void
    {
        $this->counts->change(Cast::int($product->getAttribute('site_id')), (int) $product->id, ProductCounts::before($product), ProductCounts::none(), self::loadedLanguage($product));
    }

    /**
     * Whether the caller already loaded a language of the product (a bulk run loads them), so the
     * count needs no statement of its own. Only a yes is trusted: a load may be narrowed to one
     * language, so a no is checked in the database.
     */
    private static function loadedLanguage(Product $product): bool
    {
        return $product->relationLoaded('translations') && $product->translations->isNotEmpty();
    }
}
