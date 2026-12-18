<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Services\SiteCounterBatch;
use Illuminate\Support\Facades\DB;

/**
 * The website's product totals on "Tổng quan" (site_counters, written through SiteCounters):
 *  - `products.total`: the products not in the Trash, any status;
 *  - `products.public`: those of them on sale on the website, as the storefront shows them
 *    (ProductDetail, ProductPage): `published`, not in the Trash, and with a language (the storefront
 *    reads the language of the page; the website as a whole has the product while it has any). An
 *    end time that passed takes a product off through UnpublishExpiredProduct (a status write), so it
 *    leaves the total then.
 *
 * Every change is the difference between a product's state before and after a write. Two observers
 * give it for every Eloquent write, whichever action makes it (create, a status change, an end time,
 * trash, restore, a delete for good, a content pack): ProductCountsObserver for the product and
 * ProductTranslationCountsObserver for a language added or removed. The change is recorded in
 * SiteCounterBatch and written when the outermost transaction commits, as its last write. A write
 * that skips the model events (a bulk query) must call change() itself; the nightly
 * `counters:reconcile` (ProductCountsReconciler) corrects any drift and logs it.
 *
 * Only the current website's own products are counted: a product of another website, or a write
 * with no website entered, is left to the reconcile.
 *
 * It holds the request's website and SiteCounterBatch (both scoped): take it from the current
 * container where it is used (`app(...)`), never keep one in an object that outlives the request
 * or that Laravel builds from the booted application (an observer or listener under Octane).
 */
final readonly class ProductCounts
{
    public const string TOTAL = 'products.total';

    public const string PUBLIC = 'products.public';

    public const string PUBLISHED = 'published';

    public function __construct(private SiteCounterBatch $batch, private CurrentSite $current) {}

    /**
     * What a product adds to the totals in this state, its languages aside: `public` here is
     * published and not in the Trash; change() asks whether it has a language.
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
     * Add the difference between two states of product $productId of website $siteId, written by the
     * same write of the product (its languages unchanged). When it goes on or off the website, one
     * statement asks whether it has a language (with none it was not on the website before and is not
     * after), unless the caller already knows it has one ($hasLanguage: a language it loaded).
     *
     * @param  array{counted: bool, public: bool}  $before
     * @param  array{counted: bool, public: bool}  $after
     */
    public function change(int $siteId, int $productId, array $before, array $after, bool $hasLanguage = false): void
    {
        if (! $this->current->hasId() || $this->current->id() !== $siteId) {
            return;
        }

        $public = (int) $after['public'] - (int) $before['public'];
        if ($public !== 0 && ! $hasLanguage && Cast::int(DB::scalar(
            'SELECT EXISTS (SELECT 1 FROM product_translations WHERE site_id = ? AND product_id = ?)::int',
            [$siteId, $productId],
        )) !== 1) {
            $public = 0;
        }
        $this->batch->add($siteId, [
            self::TOTAL => (int) $after['counted'] - (int) $before['counted'],
            self::PUBLIC => $public,
        ]);
    }

    /**
     * A language of product $productId of website $siteId was added ($added) or removed, by
     * ProductTranslation $translationId: the product moves on or off the website when it is
     * published, not in the Trash, and has no other language. One statement.
     */
    public function languageChanged(int $siteId, int $productId, int $translationId, bool $added): void
    {
        if (! $this->current->hasId() || $this->current->id() !== $siteId) {
            return;
        }

        $row = (array) DB::selectOne(
            'SELECT (p.status = ? AND p.deleted_at IS NULL)::int AS shown,
                EXISTS (SELECT 1 FROM product_translations t WHERE t.site_id = p.site_id AND t.product_id = p.id AND t.id <> ?)::int AS others
            FROM products p WHERE p.site_id = ? AND p.id = ?',
            [self::PUBLISHED, $translationId, $siteId, $productId],
        );
        if (Cast::int($row['shown'] ?? 0) === 1 && Cast::int($row['others'] ?? 1) === 0) {
            $this->batch->add($siteId, [self::PUBLIC => $added ? 1 : -1]);
        }
    }
}
