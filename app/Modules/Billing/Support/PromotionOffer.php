<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

/**
 * What the code a customer typed offers (PromotionCodes::find): the promotion, and what it takes off. Its
 * terms are fixed once it is approved, so what is read here still holds when the order is written; its state,
 * dates and limits are asked again then (PromotionUses).
 *
 * $neededApproval: it waited for a super admin and got one; false when it ran on submission. Read from what the
 * submission recorded, not from who approved it: that name goes when the account is deleted, the price stays.
 * $hasLegalBasis: a legal basis is on file. Both say which numbers hold its discount (PromotionPricing::mostBp()).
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
        public bool $neededApproval,
        public bool $hasLegalBasis,
        public array $benefits,
    ) {}
}
