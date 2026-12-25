<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Exceptions\QuoteRefused;
use App\Modules\Shared\Support\Cast;

/**
 * The one rule of what an order takes (QuoteOrder), read by the public price list too (PublicPriceList), so
 * an item carries a price there exactly while an order of it would be quoted: of a kind orders sell, on sale,
 * neither coming nor quoted by hand, with a price in force that has no tiers.
 *
 * @phpstan-import-type PriceRow from SiteCatalog
 */
final class OrderableItem
{
    /** The kinds of item an order sells today; the AI packs join once an order can be made of them. */
    public const array KINDS = ['service'];

    /** The most a unit price may be for its line to be worked out within 64 bits. */
    public const int MAX_UNIT_VND = 10_000_000_000;

    /**
     * Why an order does not take $item, or null when it does.
     *
     * @param  array<array-key, mixed>  $item  its billing_items row: kind, is_sold, is_coming_soon, is_quote_only
     * @param  PriceRow|null  $price  its price in force (QuoteCatalog::prices)
     * @return QuoteRefused::UNKNOWN_ITEM|QuoteRefused::NOT_ON_SALE|QuoteRefused::NOT_PRICED|QuoteRefused::TOO_LARGE|null
     */
    public static function refusal(array $item, ?array $price): ?string
    {
        return match (true) {
            ! in_array($item['kind'], self::KINDS, true) => QuoteRefused::UNKNOWN_ITEM,
            ! Cast::bool($item['is_sold']) || Cast::bool($item['is_coming_soon']) || Cast::bool($item['is_quote_only']) => QuoteRefused::NOT_ON_SALE,
            $price === null => QuoteRefused::NOT_PRICED,
            $price['vnd'] > self::MAX_UNIT_VND => QuoteRefused::TOO_LARGE,
            // an item priced by tier is not ordered here yet: how its bands are billed (one line per band)
            // comes with the first one that has them
            $price['tiers'] !== [] => QuoteRefused::NOT_ON_SALE,
            default => null,
        };
    }
}
