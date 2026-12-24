<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * What the code a customer typed offers (PromotionCodes::find): the promotion, and what it takes off. Its
 * terms are fixed once it is approved, so what is read here still holds when the order is written; its state,
 * dates and limits are asked again then (PromotionUses).
 *
 * $decided: a person approved it. One approved on submission was judged by the numbers of that day, and
 * PromotionPricing holds its amounts to them.
 */
final readonly class PromotionOffer
{
    /**
     * @param  list<array{item: int|null, percent_bp: int|null, amount_vnd: int|null}>  $benefits  one per
     *                                                                                             item (its id), null for every plan
     */
    public function __construct(
        public int $promotionId,
        public int $codeId,
        public string $name,
        public string $code,
        public ?string $startsAt,
        public ?string $endsAt,
        public bool $decided,
        public array $benefits,
    ) {}
}
