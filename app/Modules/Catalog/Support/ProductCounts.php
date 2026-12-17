<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Services\SiteCounterBatch;

/**
 * The website's product totals on "Tổng quan" (site_counters, written through SiteCounters):
 *  - `products.total`: the products not in the Trash, any status;
 *  - `products.public`: those of them on sale on the website (`published`), as the catalog list and
 *    the category totals read. An end time that passed takes a product off through
 *    UnpublishExpiredProduct (a status write), so it leaves the total then.
 *
 * Every change is the difference between a product's state before and after a write, added in the
 * write's transaction. ProductCountsObserver gives it for every Eloquent write of a product,
 * whichever action makes it (create, a status change, an end time, trash, restore, a delete for
 * good, a content pack). A bulk action holds its changes back to its end (SiteCounterBatch, opened
 * by CategoryItemCounts::batch). A write that skips the model events (a bulk query) must call
 * change() itself; the nightly `counters:reconcile` (ProductCountsReconciler) corrects any drift and
 * logs it.
 *
 * Only the current website's own products are counted: a product of another website, or a write
 * with no website entered, is left to the reconcile.
 */
final readonly class ProductCounts
{
    public const string TOTAL = 'products.total';

    public const string PUBLIC = 'products.public';

    public const string PUBLISHED = 'published';

    public function __construct(private SiteCounterBatch $batch, private CurrentSite $current) {}

    /**
     * What a product adds to the totals in this state.
     *
     * @return array{counted: bool, public: bool}
     */
    public static function state(?string $status, bool $trashed): array
    {
        return ['counted' => ! $trashed, 'public' => ! $trashed && $status === self::PUBLISHED];
    }

    /** @return array{counted: bool, public: bool} the product as stored before the write being made */
    public static function before(Product $product): array
    {
        $original = $product->getOriginal();

        return self::state(is_string($original['status'] ?? null) ? $original['status'] : null, ($original['deleted_at'] ?? null) !== null);
    }

    /** @return array{counted: bool, public: bool} the product as it is now */
    public static function after(Product $product): array
    {
        return self::state($product->status, $product->trashed());
    }

    /** @return array{counted: bool, public: bool} a product that adds nothing (gone, or about to be) */
    public static function none(): array
    {
        return ['counted' => false, 'public' => false];
    }

    /**
     * Add the difference between two states of one product of website $siteId.
     *
     * @param  array{counted: bool, public: bool}  $before
     * @param  array{counted: bool, public: bool}  $after
     */
    public function change(int $siteId, array $before, array $after): void
    {
        if (! $this->current->hasId() || $this->current->id() !== $siteId) {
            return;
        }

        $this->batch->add([
            self::TOTAL => (int) $after['counted'] - (int) $before['counted'],
            self::PUBLIC => (int) $after['public'] - (int) $before['public'],
        ]);
    }
}
