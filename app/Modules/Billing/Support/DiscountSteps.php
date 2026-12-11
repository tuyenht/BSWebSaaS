<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * The discount steps of some discount groups at one instant (billing_discount_rules; billing-pricing-spec
 * §13.4 item 4). A step is (group, basis, min_value); of its rows the newest not cancelled with
 * effective_from ≤ the instant is the one in force (ScheduleDiscountRule). A renewal reads only the rows
 * that reach customers already on the item (apply_to `renewal`), as a renewal price does.
 *
 * How the steps add up, fixed here for every quote: within a basis the highest step reached applies;
 * the bases add; the group's `cap` row bounds the sum. The whole never passes 100 %.
 */
final readonly class DiscountSteps
{
    /** @param  array<string, array<string, list<array{0: int, 1: int}>>>  $steps  lower-case group → basis → [min_value, discount_bp] */
    private function __construct(private array $steps) {}

    /** @param  list<string>  $groups */
    public static function at(array $groups, DateTimeInterface $at, bool $renewal): self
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
              and cancelled_at is null and effective_from <= ?::timestamptz'.($renewal ? " and apply_to = 'renewal'" : '').'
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
     * The discount of $group, in basis points, for the values reached on each basis.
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
            $value = $reached[$basis] ?? 0;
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
}
