<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Write again the table of every plan the catalog composed whose stored plan_features are no longer what
 * its components derive (PlanComposition::rederive): for a release that changes the derivation itself (a
 * key joins the FeatureRegistry, so a component granting it can now be derived, or the plan item's included
 * AI images now reach its table). A catalog save does the same for the plans it changes; this catches the
 * ones no save touched.
 *
 * Left alone, each named on its own line: a plan that still cannot be derived (a key the registry does not
 * know yet), and one whose new table would lower what the customers on it have (rederive refuses it: that
 * needs staff and a rule, billing-pricing-spec §12.10). A plan the catalog did not compose is never read.
 *
 * One short transaction per plan, locked as a catalog save locks it (the plan row, then its item), the
 * derivation read again under the locks. `--dry-run` writes nothing and ends with one line: the number of
 * plans a real run would write (0 after a real run). A real run ends with the number it wrote; it exits
 * non-zero when a plan counted before is refused under the locks (something changed meanwhile: run again).
 */
final class RederivePlans extends Command
{
    #[\Override]
    protected $signature = 'billing:rederive-plans {--dry-run : Count the plans that would be written and write nothing}';

    #[\Override]
    protected $description = 'Write again every composed plan whose features are not what its components derive (safe to re-run)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        /** @var list<object{id: int|string, code: string, plan_id: int|string}> $items */
        $items = DB::select(
            "select b.id, b.code::text as code, b.plan_id from billing_items b
            where b.kind = 'plan' and b.plan_id is not null
              and (exists (select 1 from billing_plan_items pi where pi.plan_item_id = b.id)
                or exists (select 1 from billing_item_grants g where g.item_id = b.id))
            order by b.id",
        );

        $due = [];
        foreach ($items as $item) {
            $itemId = Cast::int($item->id);
            $code = Cast::string($item->code);
            try {
                $table = PlanComposition::derive($itemId);
            } catch (CatalogChangeRejected $e) {
                $this->line(sprintf('%s: cannot be derived yet (%s: %s).', $code, $e->reason, self::keys($e->details)));

                continue;
            }
            $stored = PlanComposition::stored(Cast::int($item->plan_id));
            if ($table === $stored) {
                continue;
            }
            $lost = PlanComposition::lost($stored, $table);
            if ($lost !== [] && Catalog::withCustomers([$itemId]) !== []) {
                $this->line(sprintf('%s: left as it is, its customers would lose %s.', $code, implode(', ', $lost)));

                continue;
            }
            $due[] = ['id' => $itemId, 'code' => $code, 'plan' => Cast::int($item->plan_id)];
        }

        if ($dry) {
            $this->line(sprintf('Would write %d plan(s): %s.', count($due), implode(', ', array_column($due, 'code')) ?: 'none'));
            $this->line((string) count($due));

            return self::SUCCESS;
        }

        $written = 0;
        $refused = 0;
        foreach ($due as $plan) {
            try {
                $written += Cast::int(DB::transaction(static function () use ($plan): int {
                    Catalog::lockPlans([$plan['plan']]);
                    Catalog::lockItemIds([$plan['id']]);

                    return PlanComposition::rederive([$plan['id']]);
                }));
            } catch (CatalogChangeRejected $e) {
                $refused++;
                $this->error(sprintf('%s: refused (%s: %s).', $plan['code'], $e->reason, self::keys($e->details)));
            }
        }

        $this->line(sprintf('Wrote %d plan(s); refused %d.', $written, $refused));
        $this->line((string) $written);

        return $refused > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param  array<string, mixed>  $details */
    private static function keys(array $details): string
    {
        $keys = $details['keys'] ?? [];

        return is_array($keys) ? implode(', ', array_map(static fn (mixed $k): string => Cast::string($k), $keys)) : '';
    }
}
