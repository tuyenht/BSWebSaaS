<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The discount steps of some discount groups at one instant (billing_discount_rules; billing-pricing-spec
 * §13.4 item 4). A step is (group, basis, min_value); of its rows the newest not cancelled with
 * effective_from ≤ the instant is the one in force (ScheduleDiscountRule), whichever customers it reaches:
 * the steps a new buyer gets.
 *
 * How the steps add up, fixed here for every quote: within a basis the highest step reached applies; a
 * basis the quote does not give never applies, even a step from 0; the bases add; the group's `cap` row
 * bounds the sum. The whole never passes 100 %.
 */
final readonly class DiscountSteps
{
    /** @param  array<string, array<string, list<array{0: int, 1: int}>>>  $steps  lower-case group → basis → [min_value, discount_bp] */
    private function __construct(private array $steps) {}

    /** @param  list<string>  $groups */
    public static function at(array $groups, DateTimeInterface $at): self
    {
        $groups = array_values(array_unique(array_map(mb_strtolower(...), $groups)));
        if ($groups === []) {
            return new self([]);
        }

        $rows = DB::select(
            // group_key is citext: compared without case, on billing_discount_rules_group_index
            'select distinct on (group_key, basis, min_value) group_key, basis, min_value, discount_bp
            from billing_discount_rules
            where group_key in ('.implode(',', array_fill(0, count($groups), '?::citext')).')
              and cancelled_at is null and effective_from <= ?::timestamptz
            order by group_key, basis, min_value, effective_from desc, id desc',
            [...$groups, Catalog::at($at)],
        );

        $steps = [];
        foreach ($rows as $row) {
            $r = (array) $row;
            $steps[mb_strtolower(Cast::string($r['group_key']))][Cast::string($r['basis'])][] = [Cast::int($r['min_value']), Cast::int($r['discount_bp'])];
        }

        return new self($steps);
    }

    /**
     * The discount of $group, in basis points, for the values reached on the bases given; a basis not in
     * $reached gives nothing.
     *
     * @param  array<string, int>  $reached  basis → value (task_count, quantity, commitment_months)
     */
    public function discountBp(string $group, array $reached): int
    {
        $total = 0;
        $cap = null;
        foreach ($this->steps[mb_strtolower($group)] ?? [] as $basis => $steps) {
            if ($basis === 'cap') {
                foreach ($steps as [, $bp]) {
                    $cap = $cap === null ? $bp : min($cap, $bp);
                }

                continue;
            }
            if (! array_key_exists($basis, $reached)) {
                continue;
            }
            $value = $reached[$basis];
            $best = 0;
            foreach ($steps as [$min, $bp]) {
                if ($value >= $min && $bp > $best) {
                    $best = $bp;
                }
            }
            $total += $best;
        }

        return min($cap ?? 10_000, $total, 10_000);
    }

    /**
     * The steps of one basis of $group that give a discount, lowest first: what a price list tells a buyer.
     * None is told above the group's cap, which bounds what a quote gives.
     *
     * @return list<array{0: int, 1: int}> [min_value, discount_bp]
     */
    public function steps(string $group, string $basis): array
    {
        $own = $this->steps[mb_strtolower($group)] ?? [];
        $cap = min([10_000, ...array_column($own['cap'] ?? [], 1)]);
        $steps = array_values(array_filter(
            array_map(static fn (array $step): array => [$step[0], min($step[1], $cap)], $own[$basis] ?? []),
            static fn (array $step): bool => $step[1] > 0,
        ));
        usort($steps, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return $steps;
    }

    /**
     * The commitments, in months, $groups offer a step for (their `commitment_months` steps from 1 month
     * on that give a discount), in order: what a quote may be asked to commit to. A step whose row in force
     * gives 0 % offers nothing, so a commitment to it is no commitment the customer could be held to.
     *
     * @param  list<string>  $groups
     * @return list<int>
     */
    public function commitments(array $groups): array
    {
        $months = [];
        foreach ($groups as $group) {
            foreach ($this->steps[mb_strtolower($group)]['commitment_months'] ?? [] as [$min, $bp]) {
                if ($min >= 1 && $bp > 0) {
                    $months[$min] = $min;
                }
            }
        }
        ksort($months);

        return array_values($months);
    }
}
