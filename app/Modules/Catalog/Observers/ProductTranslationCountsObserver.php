<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Observers;

use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Support\ProductCounts;
use App\Modules\Shared\Support\Cast;

/**
 * The other half of the website's public product total (ProductCounts): a product is on the website
 * while it has a language, so its first language added, or its last removed, can move it on or off.
 * The change is written when the outermost transaction commits, like every counter change. A delete
 * of the product for good removes its languages in the database, without events: ProductCountsObserver
 * counts that one.
 */
final class ProductTranslationCountsObserver
{
    public function __construct(private readonly ProductCounts $counts) {}

    public function created(ProductTranslation $translation): void
    {
        $this->changed($translation, true);
    }

    public function deleted(ProductTranslation $translation): void
    {
        $this->changed($translation, false);
    }

    private function changed(ProductTranslation $translation, bool $added): void
    {
        $this->counts->languageChanged(
            Cast::int($translation->getAttribute('site_id')),
            Cast::int($translation->getAttribute('product_id')),
            Cast::int($translation->getKey()),
            $added,
        );
    }
}
