<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Exceptions;

use App\Modules\Catalog\Models\Product;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * A product write refused because the website's plan has no products (PlanWrites): what is there is
 * kept, read, moved to the Trash (and back, within PlanWrites::UNDO_MINUTES) and deleted, nothing is
 * added or changed. A refusal of the request
 * like any other (403 when nothing catches it), carrying the sentence a member reads.
 */
final class ProductsReadOnlyException extends AuthorizationException
{
    /** @throws self the website's plan does not let it write products */
    public static function guard(): void
    {
        if (! app(PlanWrites::class)->productsWritable()) {
            throw new self(Cast::string(__('catalog.err_plan_read_only')));
        }
    }

    /**
     * guard() for bringing $product back from the Trash: one moved there a moment ago still comes back.
     *
     * @throws self
     */
    public static function guardRestore(Product $product): void
    {
        if (! PlanWrites::justTrashed($product->deleted_at)) {
            self::guard();
        }
    }
}
