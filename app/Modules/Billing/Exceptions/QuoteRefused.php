<?php

declare(strict_types=1);

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * A price that cannot be quoted, for a reason the customer or staff should read in plain words: what
 * they asked for is not on sale, not priced, below an order's minimum, or would sell below the
 * platform's floor; or the running system is missing a setting. A RuntimeException, never a
 * LogicException (kept for programming errors). The message IS the reason key; text() is the reason in
 * the current language; $details holds the item codes or numbers the reason names.
 */
final class QuoteRefused extends RuntimeException
{
    /** No AI costing is set (`billing:ai-costing`, or `billing:fill-catalog-defaults` on an install). */
    public const string AI_COSTING_MISSING = 'ai_costing_missing';

    /** Nothing to quote. */
    public const string EMPTY = 'empty';

    /** A custom plan without exactly one website base (one of one-page or multi-page). */
    public const string ONE_BASE = 'one_base';

    /** A one-page website with features that need several pages (named in `items`). */
    public const string NEEDS_PAGES = 'needs_pages';

    /** What is chosen is exactly a ready plan sold by quote only (named in `items`). */
    public const string QUOTE_ONLY = 'quote_only';

    /** No custom plan can be sold for now, whatever is put together. */
    public const string CUSTOM_NOT_SOLD = 'custom_not_sold';

    /** A code that is not an item of the kind asked for. */
    public const string UNKNOWN_ITEM = 'unknown_item';

    /** An item not on sale (stopped, coming soon, quote only, or a plan not open). */
    public const string NOT_ON_SALE = 'not_on_sale';

    /** A feature every plan already includes: it is never bought on its own. */
    public const string INCLUDED_EVERYWHERE = 'included_everywhere';

    /** An item with no price in force at the quoted time. */
    public const string NOT_PRICED = 'not_priced';

    /** A quantity, cycle or commitment the item does not take (a commitment the catalog offers no step for). */
    public const string INVALID = 'invalid';

    /** A yearly payment for what is only sold monthly. */
    public const string YEARLY_NOT_OFFERED = 'yearly_not_offered';

    /** The free plan: it is never bought. */
    public const string FREE_PLAN = 'free_plan';

    /** Fewer items of a discount group than its minimum order. */
    public const string BELOW_MINIMUM = 'below_minimum';

    /** A custom plan whose price would be under the price floor or the 60 % gross margin. */
    public const string BELOW_FLOOR = 'below_floor';

    /** The price list kept changing while it was read. */
    public const string CATALOG_CHANGING = 'catalog_changing';

    /** An order too large to record. */
    public const string TOO_LARGE = 'too_large';

    /** @param  array<string, int|string|list<string>>  $details */
    public function __construct(public readonly string $reason, public readonly array $details = [])
    {
        parent::__construct($reason);
    }

    public function text(): string
    {
        return __('billing.quote.refusal.'.$this->reason, array_map(
            static fn (int|string|array $value): string => is_array($value) ? implode(', ', $value) : (string) $value,
            $this->details,
        ));
    }
}
