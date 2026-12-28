<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

/** A super admin approved or rejected a promotion. Dispatched once, after the decision is committed. */
final readonly class PromotionDecided
{
    /**
     * @param  string  $promotion  the promotion's ulid
     * @param  string|null  $startsAt  ISO 8601
     * @param  string  $actor  the name of whoever decided
     * @param  string|null  $reason  why it was rejected; null when it was approved
     * @param  int|null  $creator  whoever created it, by id; null once the account is gone
     * @param  int|null  $submitter  whoever submitted it, by id; null once the account is gone
     */
    public function __construct(
        public string $promotion,
        public string $name,
        public ?string $startsAt,
        public string $actor,
        public bool $approved,
        public ?string $reason,
        public ?int $creator,
        public ?int $submitter,
    ) {}
}
