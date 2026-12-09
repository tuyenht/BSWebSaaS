<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\Catalog;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\AddPlanFeatures;
use App\Modules\Tenancy\Actions\OverrideSiteFeature;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Give the customers from before the sales catalog what they used freely before its feature keys existed
 * (billing-pricing-spec §12.3; #1312 recommendations 4 and 5): a switch on, the pages limit at its widest.
 * The keys default to off (or one page) for everyone else, so without this a customer would lose them the
 * day code starts checking one. Run once by the release that adds the keys, before any code reads them.
 *
 *  - every plan the catalog did not compose (its sales item has no component and no grant of its own, or
 *    it has no item: the plans from before the catalog), customers on it or not, gets each key it does not
 *    hold yet (AddPlanFeatures). One short transaction per plan, the plan row locked first (the catalog's
 *    order), its «not composed» checked again under that lock. A plan the catalog composed is never
 *    touched: its table is what its components derive.
 *  - every website with no plan (neither its own nor its customer's), trashed ones too so a restore keeps
 *    them, gets each key it holds no value of yet as its own value (OverrideSiteFeature, which writes the
 *    customer's history row, here with REASON). One short transaction per website in its own tenant
 *    context, websites read in batches of 1,000 ids: the customer is share-locked first (a plan change
 *    holds it first too), then «no plan» is read again, then the website's keys are locked in key order.
 *
 * A value already stored, on a plan or a website, is kept whatever it is (staff may have set it), so a
 * second run writes nothing. `--dry-run` writes nothing and ends with one line: the number of values a real
 * run would add, plans and websites together (what the release step compares; 0 after a real run). A real
 * run ends with the number it added. `--key` limits the run to some of the keys.
 *
 * The AI images (`ai.images_monthly`) are not written: nothing uses them yet, and a plan from before the
 * catalog keeps its 0.
 */
final class KeepExistingFeatures extends Command
{
    private const int BATCH = 1000;

    /** The customer's history row says why the website got its own value. */
    public const string REASON = 'Giữ quyền đang dùng khi thêm khóa tính năng mới';

    /** Each key and what a customer from before it had: no limit on it. */
    public const array KEPT = [
        'contact.floating' => true,
        'module.catalog' => true,
        'module.contacts' => true,
        'sections.documents' => true,
        'sections.jobs' => true,
        'sections.news' => true,
        'sections.projects' => true,
        'sections.services' => true,
        'site.pages_max' => FeatureRegistry::LIMIT_MAX,
        'tracking.integrations' => true,
    ];

    /** A plan the catalog did not compose (no item, or an item with no component and no grant of its own); binds nothing. */
    private const string NOT_COMPOSED = 'not exists (
            select 1 from billing_items b
            where b.plan_id = p.id and b.kind = \'plan\'
              and (exists (select 1 from billing_plan_items pi where pi.plan_item_id = b.id)
                or exists (select 1 from billing_item_grants g where g.item_id = b.id)))';

    #[\Override]
    protected $signature = 'billing:keep-existing-features
        {--dry-run : Count what would be written and write nothing}
        {--key=* : Only these keys (default: every kept key)}';

    #[\Override]
    protected $description = 'Give plans from before the catalog and websites with no plan the new feature keys they used freely (safe to re-run)';

    public function handle(Tenancy $tenancy): int
    {
        $kept = $this->kept();
        if ($kept === null) {
            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');

        [$planValues, $plans] = $dry ? $this->planGaps($kept) : $this->fillPlans($kept);
        [$siteValues, $sites] = $this->websites($tenancy, $kept, $dry);

        $this->line(sprintf(
            '%s %d value(s) to %d plan(s) from before the catalog and %d value(s) to %d website(s) with no plan.',
            $dry ? 'Would add' : 'Added',
            $planValues,
            $plans,
            $siteValues,
            $sites,
        ));
        $this->line((string) ($planValues + $siteValues));

        return self::SUCCESS;
    }

    /**
     * The keys of this run and their values, or null (after an error line) when --key names one not kept.
     *
     * @return array<string, bool|int>|null
     */
    private function kept(): ?array
    {
        $only = array_values(array_map(static fn (mixed $key): string => Cast::string($key), (array) $this->option('key')));
        if ($only === []) {
            return self::KEPT;
        }
        $unknown = array_diff($only, array_keys(self::KEPT));
        if ($unknown !== []) {
            $this->error('Not a kept key: '.implode(', ', $unknown).'. Kept keys: '.implode(', ', array_keys(self::KEPT)).'.');

            return null;
        }

        return array_intersect_key(self::KEPT, array_flip($only));
    }

    /**
     * How many values the plans the catalog did not compose lack, and how many such plans lack any.
     *
     * @param  array<string, bool|int>  $kept
     * @return array{int, int}
     */
    private function planGaps(array $kept): array
    {
        $row = DB::selectOne(
            'select count(*) as n, count(distinct p.id) as plans
            from plans p cross join unnest(?::text[]) as k(key)
            where '.self::NOT_COMPOSED.'
              and not exists (select 1 from plan_features pf where pf.plan_id = p.id and pf.feature_key = k.key)',
            [self::pgArray(array_keys($kept))],
        );

        $fields = is_object($row) ? get_object_vars($row) : [];

        return [Cast::int($fields['n'] ?? 0), Cast::int($fields['plans'] ?? 0)];
    }

    /**
     * Add the missing values to each plan the catalog did not compose, one plan at a time.
     *
     * @param  array<string, bool|int>  $kept
     * @return array{int, int} values added, plans given any
     */
    private function fillPlans(array $kept): array
    {
        $ids = array_map(static fn (mixed $id): int => Cast::int($id), DB::table('plans as p')->whereRaw(self::NOT_COMPOSED)->orderBy('p.id')->pluck('p.id')->all());

        $values = 0;
        $plans = 0;
        foreach ($ids as $planId) {
            $added = DB::transaction(static function () use ($planId, $kept): int {
                Catalog::lockPlans([$planId]);
                // composed meanwhile (the plan row was not locked when the list was read): its table is the catalog's
                if (! DB::table('plans as p')->where('p.id', $planId)->whereRaw(self::NOT_COMPOSED)->exists()) {
                    return 0;
                }

                return count(app(AddPlanFeatures::class)->handle($planId, $kept));
            });
            $values += $added;
            $plans += $added > 0 ? 1 : 0;
        }

        return [$values, $plans];
    }

    /**
     * Count (dry) or add the missing values of every website with no plan, batch by batch.
     *
     * @param  array<string, bool|int>  $kept
     * @return array{int, int} values, websites with any
     */
    private function websites(Tenancy $tenancy, array $kept, bool $dry): array
    {
        $values = 0;
        $sites = 0;
        $after = 0;
        do {
            $ids = array_map(static fn (mixed $id): int => Cast::int($id), DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
                ->whereNull('s.plan_id')->whereNull('t.plan_id')->where('s.id', '>', $after)
                ->orderBy('s.id')->limit(self::BATCH)->pluck('s.id')->all());

            foreach ($ids as $siteId) {
                $n = Cast::int($tenancy->enter($siteId, fn (): int => $this->website($siteId, $kept, $dry)));
                $values += $n;
                $sites += $n > 0 ? 1 : 0;
                $after = $siteId;
            }
        } while (count($ids) === self::BATCH);

        return [$values, $sites];
    }

    /**
     * Inside website $siteId's tenant context: how many of the kept values it lacks, written unless $dry.
     *
     * @param  array<string, bool|int>  $kept
     */
    private function website(int $siteId, array $kept, bool $dry): int
    {
        if (! $dry) {
            // the customer first, as a plan change takes it; the next statement then reads the plan it committed
            DB::select('select id from tenants where id = (select tenant_id from sites where id = ?) for share', [$siteId]);
            $planless = DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
                ->where('s.id', $siteId)->whereNull('s.plan_id')->whereNull('t.plan_id')->exists();
            if (! $planless) {
                return 0;
            }
            // in key order, so two writers of one website's keys never wait on each other in a circle
            $keys = array_keys($kept);
            sort($keys);
            foreach ($keys as $key) {
                OverrideSiteFeature::lock($key);
            }
        }

        // the website's own values (row security agrees: this runs in its tenant context)
        $held = DB::table('site_features')->where('site_id', $siteId)->whereIn('feature_key', array_keys($kept))->pluck('feature_key')->all();
        $missing = array_diff_key($kept, array_flip(array_map(static fn (mixed $key): string => Cast::string($key), $held)));
        if ($dry) {
            return count($missing);
        }

        foreach ($missing as $key => $value) {
            app(OverrideSiteFeature::class)->handle($key, $value, null, self::REASON);
        }

        return count($missing);
    }

    /**
     * A PostgreSQL text[] literal of $values, each quoted.
     *
     * @param  list<string>  $values
     */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $v): string => '"'.addcslashes($v, '"\\').'"', $values)).'}';
    }
}
