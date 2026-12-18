<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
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
 * `--lower=KEY` (repeatable) is the release's way through for a key whose lowering already follows the rule
 * of §12.10 (what the customers stored is kept, hidden from the website, and may still be switched off,
 * never deleted): a plan whose customers would lose only such keys is written as well. Only the keys of
 * LOWERABLE are taken; any other stops the run before anything is read.
 *
 * One short transaction per plan, locked as a catalog save locks it (the plan row, then its item), the
 * derivation read again under the locks. `--dry-run` writes nothing and ends with one line: the number of
 * plans a real run would write (0 after a real run). A real run ends with the number it wrote. A plan
 * counted before but refused when written (a customer moved onto it meanwhile, or the plan writer
 * refused the table) is left as it is and named on its own line; the run goes on and succeeds. Nothing
 * is hidden: a plan that still needs writing is still counted by the next `--dry-run`, which the release
 * compares with 0. Any other error stops the run.
 */
final class RederivePlans extends Command
{
    #[\Override]
    protected $signature = 'billing:rederive-plans
        {--dry-run : Count the plans that would be written and write nothing}
        {--lower=* : Also write a plan whose customers would lose only these keys (LOWERABLE)}';

    /**
     * The keys whose lowering keeps what the customers stored (billing-pricing-spec §12.10):
     * `tracking.integrations` — without it the tools and the extra embed code are kept, never printed, and
     * may only be switched off (SiteIntegrations, SiteEmbedCode).
     */
    public const array LOWERABLE = ['tracking.integrations'];

    #[\Override]
    protected $description = 'Write again every composed plan whose features are not what its components derive (safe to re-run)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $lower = array_values(array_map(static fn (mixed $key): string => Cast::string($key), (array) $this->option('lower')));
        $notLowerable = array_diff($lower, self::LOWERABLE);
        if ($notLowerable !== []) {
            $this->error('Not a key that may be lowered: '.implode(', ', $notLowerable).'. Keys that may: '.implode(', ', self::LOWERABLE).'.');

            return self::FAILURE;
        }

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
            $lost = array_values(array_diff(PlanComposition::lost($stored, $table), $lower));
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
                $written += Cast::int(DB::transaction(static function () use ($plan, $lower): int {
                    Catalog::lockPlans([$plan['plan']]);
                    Catalog::lockItemIds([$plan['id']]);

                    return PlanComposition::rederive([$plan['id']], $lower);
                }));
            } catch (CatalogChangeRejected $e) {
                $refused++;
                $this->line(sprintf('%s: left as it is, refused when written (%s).', $plan['code'], self::why($e->reason, self::keys($e->details))));
            } catch (FeatureChangeRejectedException $e) {
                $refused++;
                $this->line(sprintf('%s: left as it is, refused when written (%s).', $plan['code'], $e->reason));
            }
        }

        $this->line(sprintf('Wrote %d plan(s); refused %d.', $written, $refused));
        $this->line((string) $written);

        return self::SUCCESS;
    }

    private static function why(string $reason, string $keys): string
    {
        return $keys === '' ? $reason : "{$reason}: {$keys}";
    }

    /** @param  array<string, mixed>  $details */
    private static function keys(array $details): string
    {
        $keys = $details['keys'] ?? [];

        return is_array($keys) ? implode(', ', array_map(static fn (mixed $k): string => Cast::string($k), $keys)) : '';
    }
}
