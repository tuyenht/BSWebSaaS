<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;

/**
 * Why a promotion would wait for a super admin's decision if it were submitted now, for a screen to say before
 * it is sent. The rule itself is SubmitPromotion's, which works it out again from the stored terms under the
 * promotion's lock; this reads the same `billing.promotions` numbers and decides nothing.
 */
final readonly class PromotionNeed
{
    private function __construct(
        /** Whether it would wait at all. */
        public bool $approval,
        /** The largest percent of its benefits, in basis points, when that percent makes it wait. */
        public ?int $overPercentBp,
        /** Whether its budget is above the limit. */
        public bool $overBudget,
        public bool $noBudget,
        /** Whether a percent is above the legal ceiling, so an approval must write its legal basis down. */
        public bool $legalBasis,
    ) {}

    /** @param array<array{percent_bp: int|null, amount_vnd: int|null}> $benefits */
    public static function of(array $benefits, ?int $budgetVnd): self
    {
        $ceiling = self::ceilingBp();
        $percent = max([0, ...array_values(array_map(static fn (array $b): int => $b['percent_bp'] ?? 0, $benefits))]);
        // an amount counts as the ceiling: the most it can take off
        $amount = array_filter($benefits, static fn (array $b): bool => $b['amount_vnd'] !== null) !== [];
        $overPercent = $percent > self::approvalOverBp() || $percent > $ceiling;
        $overBudget = $budgetVnd !== null && $budgetVnd > self::approvalOverBudgetVnd();

        return new self(
            $overPercent || ($amount && $ceiling > self::approvalOverBp()) || $ceiling < 1 || $overBudget || $budgetVnd === null,
            $overPercent ? $percent : null, $overBudget, $budgetVnd === null, $percent > $ceiling,
        );
    }

    public static function approvalOverBp(): int
    {
        return Cast::int(config('billing.promotions.approval_over_bp'));
    }

    public static function approvalOverBudgetVnd(): int
    {
        return Cast::int(config('billing.promotions.approval_over_budget_vnd'));
    }

    public static function ceilingBp(): int
    {
        return Cast::int(config('billing.promotions.ceiling_bp'));
    }
}
