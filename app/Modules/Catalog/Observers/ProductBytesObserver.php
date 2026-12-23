<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Observers;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Support\ProductBytes;
use App\Modules\Tenancy\Services\RowBytes;
use Illuminate\Container\Container;

/**
 * Keeps what the website's products take (ProductBytes) in step with every Eloquent write of a product
 * and of one of its languages. The change is recorded now and written when the outermost transaction
 * commits (SiteCounterBatch).
 *
 * - created: what the new row holds;
 * - updating: the difference its changed columns make, before the write, so a column the model was
 *   read without can still be read as it was. A price, a status, the Trash and a restore change none;
 * - deleting: a language removed; a product only when it is deleted for good, with the languages the
 *   database deletes along.
 *
 * Keeps nothing of its own: under Octane the event dispatcher builds it from the booted application,
 * not the request's, so the request's RowBytes is taken from the current container when the event fires.
 */
final class ProductBytesObserver
{
    public function created(Product|ProductTranslation $row): void
    {
        self::rows()->created(ProductBytes::METRIC, $row, ProductBytes::PARTS[$row->getTable()][1]);
    }

    public function updating(Product|ProductTranslation $row): void
    {
        self::rows()->updating(ProductBytes::METRIC, $row, ProductBytes::PARTS[$row->getTable()][1]);
    }

    public function deleting(Product|ProductTranslation $row): void
    {
        if (! $row instanceof Product) {
            self::rows()->deleting(ProductBytes::METRIC, $row, ProductBytes::PARTS[$row->getTable()][1]);
        } elseif ($row->isForceDeleting()) {
            self::rows()->deletingOwner(ProductBytes::METRIC, $row, ProductBytes::PARTS);
        }
    }

    /** The current request's or job's RowBytes (never one built with the observer). */
    private static function rows(): RowBytes
    {
        return Container::getInstance()->make(RowBytes::class);
    }
}
