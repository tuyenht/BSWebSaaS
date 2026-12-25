<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Console;

use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Give every website that has no plan of its own yet its customer's plan (`sites.plan_id` from
 * `tenants.plan_id`). Run once by the release that adds the column; from then on ChangeCustomerPlan
 * and ProvisionSite keep the two in step.
 *
 * Websites in batches of 1,000 ids, each batch its own short transaction (a plan change running
 * meanwhile waits for at most one batch, or the batch for it). Trashed websites and those of removed
 * customers are filled too. Only an empty value is written, so a value already set is kept and a
 * second run fills 0. Each batch first takes a share lock on the batch's customers, in id order, so a
 * plan change running meanwhile either committed before (the batch reads its plan) or waits for the
 * batch (and then writes its own); without it the batch could write the plan the customer had before
 * a change to «no plan» it waited for. The order, customer then website, is the plan change's.
 *
 * Prints how many websites were filled, how many already had a plan, how many have none (their
 * customer has none), and the drift: websites whose plan is not their customer's after the run and that do
 * not stand apart from it; on a line of their own, how many do. A real run that leaves drift exits
 * non-zero. `--dry-run` writes nothing and ends with one line, the number of websites a real run would fill
 * (what the release step compares).
 *
 * `--resync` repairs drift instead: every website whose plan is not its customer's (a stale plan, a
 * plan its customer no longer has, or none) is put on its customer's, trashed ones included, in the
 * same batches. For a website left behind while plan changes did not write websites (a rollback to
 * code from before the column, then a redeploy); one left behind on a free plan while its customer's is
 * not reads as standing apart (below), so it is not repaired. Each batch takes the same share lock as a
 * fill. A second run changes 0. With `--dry-run` it only counts, ending with that number.
 *
 * A website that stands apart from its customer's plan (Shared\Contracts\SitePlanHolder: it pays for its
 * own, or is on the free plan with nobody paying for it) is never drift, and --resync never moves it. A
 * payment putting the plan on a website (SetSitePlan) only share-locks the customer, so the customers' lock
 * alone does not order the two: a resync batch also locks its websites, in id order after the customers
 * (the order SetSitePlan takes them in), and only then reads which of them stand apart. A payment already
 * holding a website commits first (the batch then reads it as paying and leaves it); one that comes later
 * waits for the batch, then writes its plan last. FOR NO KEY UPDATE still waits for SetSitePlan's FOR UPDATE, but not for content
 * being added under a website (a foreign key check's FOR KEY SHARE).
 */
final class BackfillSitePlans extends Command
{
    private const int BATCH = 1000;

    #[\Override]
    protected $signature = 'tenancy:backfill-site-plans
        {--dry-run : Count what would be written and write nothing}
        {--resync : Put every website whose plan is not its customer\'s on its customer\'s, not only empty ones}';

    #[\Override]
    protected $description = "Give every website without a plan its customer's plan (safe to re-run)";

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if ((bool) $this->option('resync')) {
            return $this->resync($dry);
        }

        $filled = $dry ? $this->fillable() : $this->fill();
        $counts = $this->counts();
        // before a real run, the websites it would fill are drift too; the report counts what remains after it
        $drift = $dry ? $counts['drift'] - $filled : $counts['drift'];
        $already = $dry ? $counts['set'] : $counts['set'] - $filled;

        $this->line(sprintf(
            '%s %d website(s); already set %d; no plan %d; drift %d.',
            $dry ? 'Would fill' : 'Filled',
            $filled,
            $already,
            $counts['none'],
            $drift,
        ));
        $this->tellApart($counts);

        if ($dry) {
            $this->line((string) $filled);

            return self::SUCCESS;
        }

        if ($drift > 0) {
            $this->error("{$drift} website(s) are on a plan that is not their customer's.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Fill the empty values batch by batch; how many were written. A website without a plan of its own is on
     * its customer's already (Entitlement), so nothing it shows changes and its storefront is not told.
     */
    private function fill(): int
    {
        $filled = 0;
        foreach ($this->batches() as [$from, $to]) {
            $filled += DB::transaction(static function () use ($from, $to): int {
                self::lockCustomers($from, $to);

                return DB::affectingStatement(
                    'update sites s set plan_id = t.plan_id from tenants t
                     where t.id = s.tenant_id and s.plan_id is null and t.plan_id is not null and s.id between ? and ?',
                    [$from, $to],
                );
            });
        }

        return $filled;
    }

    /**
     * Tell the storefront of every website a resync batch changed, after its commit, as SetSitePlan does: the
     * plan decides what the website shows, so its page cache is emptied. One in the trash shows nothing, and one
     * that had no plan of its own was on its customer's already.
     *
     * @param  array<array-key, mixed>  $changed  the rows written (id, deleted_at, had_plan)
     * @return int how many were written
     */
    private static function announced(array $changed): int
    {
        foreach ($changed as $row) {
            $row = (array) $row;
            if (($row['deleted_at'] ?? null) === null && ($row['had_plan'] ?? null) !== null) {
                event(new PublicSiteChanged(Cast::int($row['id'] ?? null)));
            }
        }

        return count($changed);
    }

    /** Put every website whose plan is not its customer's on its customer's, batch by batch. */
    private function resync(bool $dry): int
    {
        if ($dry) {
            $counts = $this->counts();
            $drift = $counts['drift'];
            $this->line(sprintf("Would resync %d website(s) to their customer's plan.", $drift));
            $this->tellApart($counts);
            $this->line((string) $drift);

            return self::SUCCESS;
        }

        $resynced = 0;
        foreach ($this->batches() as [$from, $to]) {
            $resynced += DB::transaction(static function () use ($from, $to): int {
                self::lockCustomers($from, $to);
                // the websites too, before reading which stand apart: a payment holding one (SetSitePlan) commits first.
                // Only these are written: one that appears after this read has the plan it was made with
                $held = array_map(
                    static fn (mixed $row): int => Cast::int(((array) $row)['id'] ?? null),
                    array_values(DB::select('select id from sites where id between ? and ? order by id for no key update', [$from, $to])),
                );
                $apart = self::apartBetween($from, $to);

                return self::announced(DB::select(
                    'update sites s set plan_id = t.plan_id from tenants t, sites was
                     where t.id = s.tenant_id and was.id = s.id and s.plan_id is distinct from t.plan_id and s.id = any(?::bigint[])
                       and s.id <> all(?::bigint[])
                     returning s.id, s.deleted_at, was.plan_id as had_plan',
                    [self::pgArray($held), self::pgArray([...$apart['paid'], ...$apart['free']])],
                ));
            });
        }

        $counts = $this->counts();
        $drift = $counts['drift'];
        $this->line(sprintf("Resynced %d website(s) to their customer's plan; drift %d.", $resynced, $drift));
        $this->tellApart($counts);
        if ($drift > 0) {
            $this->error("{$drift} website(s) are on a plan that is not their customer's.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Share-lock the customers of one batch's websites, in id order, before the batch writes: a plan
     * change holds the customer first too, so the two queue in the same order and never deadlock, and
     * the batch's write (a new statement, so a new snapshot) reads the plan the change committed.
     */
    private static function lockCustomers(int $from, int $to): void
    {
        DB::select(
            'select id from tenants where id in (select tenant_id from sites where id between ? and ?) order by id for share',
            [$from, $to],
        );
    }

    /**
     * Every website id range of one batch, from the lowest id to the highest.
     *
     * @return list<array{int, int}>
     */
    private function batches(): array
    {
        $low = Cast::int(DB::scalar('select coalesce(min(id), 0) from sites'));
        $high = Cast::int(DB::scalar('select coalesce(max(id), 0) from sites'));
        if ($high === 0) {
            return [];
        }

        $batches = [];
        for ($from = $low; $from <= $high; $from += self::BATCH) {
            $batches[] = [$from, $from + self::BATCH - 1];
        }

        return $batches;
    }

    /** How many websites a real run would fill now. */
    private function fillable(): int
    {
        return Cast::int(DB::scalar(
            'select count(*) from sites s join tenants t on t.id = s.tenant_id where s.plan_id is null and t.plan_id is not null',
        ));
    }

    /**
     * Every website (trashed ones too): with a plan of its own, with none (and neither has its
     * customer), whose plan is not its customer's (drift), and standing apart from that plan, which is no
     * drift (paid, free: SitePlanHolder::sitesApart()), counted batch by batch.
     *
     * @return array{set: int, none: int, drift: int, paid: int, free: int}
     */
    private function counts(): array
    {
        $counts = ['set' => 0, 'none' => 0, 'drift' => 0, 'paid' => 0, 'free' => 0];
        foreach ($this->batches() as [$from, $to]) {
            $apart = self::apartBetween($from, $to);
            $row = DB::selectOne(
                'select count(*) filter (where s.plan_id is not null) as with_plan,
                        count(*) filter (where s.plan_id is null and t.plan_id is null) as without_plan,
                        count(*) filter (where s.plan_id is distinct from t.plan_id and s.id <> all(?::bigint[])) as drift
                 from sites s join tenants t on t.id = s.tenant_id
                 where s.id between ? and ?',
                [self::pgArray([...$apart['paid'], ...$apart['free']]), $from, $to],
            );
            $fields = is_object($row) ? get_object_vars($row) : [];
            $counts['set'] += Cast::int($fields['with_plan'] ?? 0);
            $counts['none'] += Cast::int($fields['without_plan'] ?? 0);
            $counts['drift'] += Cast::int($fields['drift'] ?? 0);
            $counts['paid'] += count($apart['paid']);
            $counts['free'] += count($apart['free']);
        }

        return $counts;
    }

    /** @param  array{set: int, none: int, drift: int, paid: int, free: int}  $counts */
    private function tellApart(array $counts): void
    {
        $this->line(sprintf(
            "%d website(s) stand apart from their customer's plan: %d pay for their own, %d on the free plan until paid for.",
            $counts['paid'] + $counts['free'],
            $counts['paid'],
            $counts['free'],
        ));
    }

    /**
     * The websites with an id from $from to $to that stand apart from their customer's plan (none while no
     * module tells).
     *
     * @return array{paid: list<int>, free: list<int>}
     */
    private static function apartBetween(int $from, int $to): array
    {
        if (! app()->bound(SitePlanHolder::class)) {
            return ['paid' => [], 'free' => []];
        }

        return app(SitePlanHolder::class)->sitesApartBetween($from, $to);
    }

    /** @param list<int> $ids a Postgres array literal of them, bound as one parameter */
    private static function pgArray(array $ids): string
    {
        return '{'.implode(',', array_map(static fn (int $id): string => (string) $id, $ids)).'}';
    }
}
