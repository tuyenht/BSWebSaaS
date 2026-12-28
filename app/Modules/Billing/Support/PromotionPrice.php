<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * A quote with a promotion taken off (PromotionPricing): the bill to pay, how much the promotion took off it
 * (the sum of its lines' promotion discounts, above 0) and on which items, by which benefit.
 */
final readonly class PromotionPrice
{
    /** What the snapshot of an offer holds at most, as PostgreSQL writes its JSON (2140's CHECK). */
    public const int OFFER_MAX_BYTES = 8_192;

    /**
     * @param  non-empty-list<array{item: string, percent_bp?: int, amount_vnd?: int, discount_vnd: int}>  $items
     */
    public function __construct(
        public PromotionOffer $offer,
        public Quote $quote,
        public int $discountVnd,
        public array $items,
    ) {}

    /**
     * The offer as it was used, kept with the use for good: the promotion's name, code and dates, and each
     * item discounted, its benefit and its discount. No cost or floor figure. Items that would pass the size
     * the record may have are left out from the last, and counted (`items_left_out`): the lines of the order
     * hold every discount.
     */
    public function snapshot(): string
    {
        $items = $this->items;
        do {
            $left = count($this->items) - count($items);
            $json = json_encode([
                'name' => $this->offer->name, 'code' => $this->offer->code, 'starts_at' => $this->offer->startsAt, 'ends_at' => $this->offer->endsAt,
                'items' => $items, ...($left > 0 ? ['items_left_out' => $left] : []),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            // jsonb writes one space after each separator: counted for every one, those inside a text too
            $bytes = strlen($json) + substr_count($json, ',') + substr_count($json, ':');
        } while ($bytes > self::OFFER_MAX_BYTES && array_pop($items) !== null);

        return $json;
    }
}
