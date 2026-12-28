<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Shared\Support\ContentBytes;
use App\Modules\Shared\Support\StoredBytes;
use App\Modules\Tenancy\Services\RowBytes;
use Illuminate\Container\Container;

/**
 * What the website's products take of the plan's storage (site_counters, `products.bytes`): the bytes
 * of what people type into them, PARTS below, in every language. The Trash counts, like the media
 * library's: a product leaves the total when it is deleted for good.
 *
 * Not counted: the search words, which the system makes, and the addresses, SKU, prices, stock,
 * statuses, dates and ids. The pictures are files of the media library, counted there.
 *
 * ProductBytesObserver counts every Eloquent write, whichever action makes it; a delete for good
 * counts the languages the foreign key takes along. A write past the model events is corrected by the
 * nightly `counters:reconcile` (ProductBytesReconciler).
 */
final class ProductBytes
{
    public const string METRIC = ContentBytes::PRODUCTS;

    /** @var array<string, array{0: string, 1: array<string, string>}> table => [the product's id in it, counted columns] */
    public const array PARTS = [
        'products' => ['id', ['meta' => StoredBytes::JSONB]],
        'product_translations' => ['product_id', [
            'name' => StoredBytes::TEXT,
            'description' => StoredBytes::TEXT,
            'summary' => StoredBytes::TEXT,
            'seo_title' => StoredBytes::TEXT,
            'seo_description' => StoredBytes::TEXT,
        ]],
    ];

    /**
     * These products are about to be deleted for good, one after the other: their bytes read in one
     * statement instead of one each.
     *
     * @param  iterable<Product>  $products
     */
    public static function purging(iterable $products): void
    {
        Container::getInstance()->make(RowBytes::class)->measure($products, self::PARTS);
    }
}
