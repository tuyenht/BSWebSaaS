<?php

declare(strict_types=1);

namespace App\Modules\Billing\Events;

/** A promotion was submitted and waits for a super admin's decision. Dispatched once, after the submission is committed. */
final readonly class PromotionSubmitted
{
    /**
     * @param  string  $promotion  the promotion's ulid
     * @param  string|null  $startsAt  ISO 8601
     * @param  string  $actor  the name of whoever submitted it
     * @param  list<int|null>  $mayNotDecide  the ids of whoever created or submitted it or last set its terms (PromotionPolicy)
     */
    public function __construct(public string $promotion, public string $name, public ?string $startsAt, public string $actor, public array $mayNotDecide) {}
}
