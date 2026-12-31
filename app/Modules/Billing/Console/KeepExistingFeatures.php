<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Billing\Support\Catalog;
use App\Modules\Forms\Support\FormAttachments;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\AddPlanFeatures;
use App\Modules\Tenancy\Actions\KeepSiteFeatures;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Give the customers from before the sales catalog what they used freely before its feature keys existed
 * (billing-pricing-spec §12.3; #1312 recommendations 4 and 5): a switch on, the pages limit at its widest.
 * The keys default to off (or one page) for everyone else, so without this a customer would lose them the
 * day code starts checking one. Run by the release that adds the keys (`--in-use` with `forms.attachments`),
 * before any code checks one (exception: that release already gates adding a new drawing or picture field,
 * so until its run after the reload finishes a new such field may be refused; existing fields keep
 * working), and again by the release that first checks one, before its code serves. For
 * `forms.attachments` that is the release turning config('forms.attachments_by_plan') on: it runs
 * `--in-use --key=forms.attachments` twice, before the reload (ONEOFFS_PRE) and again after it, because a
 * website with no plan may have added drawing or picture fields meanwhile under the website pass's value,
 * which a plan bought later takes away until `--in-use` makes it the website's own.
 *
 *  - every plan the catalog did not compose (its sales item has no component and no grant of its own, or
 *    it has no item: the plans from before the catalog; never the custom plan, whose table stays empty:
 *    a custom website's features are its own), customers on it or not, gets each key it does not
 *    hold yet (AddPlanFeatures). One short transaction per plan, the plan row locked first (the catalog's
 *    order), its «not composed» checked again under that lock. A plan the catalog composed is never
 *    touched: its table is what its components derive.
 *  - every website with no plan (neither its own nor its customer's), trashed ones too so a restore keeps
 *    them, gets each key it holds no value of yet as its own value (Tenancy's KeepSiteFeatures::fill,
 *    which marks it in the customer's history; a plan change later takes such values away again, so the
 *    plan bought decides). One short transaction per website in its own tenant context, websites read in
 *    batches of 1,000 ids.
 *  - with `--in-use` only, before both, for `forms.attachments`: every website with no plan (neither its own
 *    nor its customer's), trashed ones too, whose forms have a file field of the kinds it gates (drawings,
 *    pictures; FormAttachments::inUse) gets the key on as its own value (KeepSiteFeatures::keepInUse, which
 *    reads «no plan» again under the customer's lock; a value the website pass gave it earlier included), a
 *    value no plan change takes away: what a website with no plan uses keeps working once its customer buys
 *    one. A website on a plan gets nothing from it, whatever its plan grants: a field it added through its
 *    plan stays the plan's to decide, so a move to a plan without the key hides the field (never deleted)
 *    and no downgrade keeps drawings for free. The release adding the key (whose own run, before the plans
 *    decided, gave every website then using the kinds such a value, whatever its plan) and the one turning
 *    the switch on name the flag; a run without it never gives one. One short transaction per website in
 *    its own tenant context, batches of 1,000 ids. The website pass then leaves the key out for those
 *    websites, so none is counted twice.
 *
 * A value already stored, on a plan or a website, is kept whatever it is (staff may have set it), so a
 * second run writes nothing. `--dry-run` writes nothing and ends with one line: the number of values a real
 * run would add, plans and websites together (what the release step compares; 0 after a real run). A real
 * run ends with the number it added. `--key` limits the run to some of the keys; `--in-use` needs
 * `forms.attachments` among them.
 *
 * The AI images (`ai.images_monthly`) are not written: nothing uses them yet, and a plan from before the
 * catalog keeps its 0.
 */
final class KeepExistingFeatures extends Command
{
    private const int BATCH = 1000;

    /**
     * Each key and what a customer from before it had: no limit on it.
     *
     * A `sections.*` key turned on may do more than let posts be written: a section Cms opens by itself with its
     * feature (FeatureRegistry says which way) is then created where a website has none, an entry in the admin
     * menu and a public category. `sections.legal_documents` is such a key and is not kept here: nobody had it.
     */
    public const array KEPT = [
        'contact.floating' => true,
        'forms.attachments' => true,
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
              and (b.is_composition
                or exists (select 1 from billing_plan_items pi where pi.plan_item_id = b.id)
                or exists (select 1 from billing_item_grants g where g.item_id = b.id)))';

    #[\Override]
    protected $signature = 'billing:keep-existing-features
        {--dry-run : Count what would be written and write nothing}
        {--key=* : Only these keys (default: every kept key)}
        {--in-use : Also give the websites with no plan whose forms take drawings or pictures a value of their own no plan takes away}';

    #[\Override]
    protected $description = 'Give plans from before the catalog and websites with no plan the new feature keys they used freely (safe to re-run)';

    public function handle(Tenancy $tenancy): int
    {
        $kept = $this->kept();
        if ($kept === null) {
            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');

        $inUse = (bool) $this->option('in-use');
        if ($inUse && ! array_key_exists(FormAttachments::FEATURE, $kept)) {
            $this->error('--in-use keeps '.FormAttachments::FEATURE.': name it with --key, or name no key.');

            return self::FAILURE;
        }

        $using = $inUse ? $this->usingAttachments($tenancy, $dry) : [];
        [$planValues, $plans] = $dry ? $this->planGaps($kept) : $this->fillPlans($kept);
        [$siteValues, $sites] = $this->websites($tenancy, $kept, $dry, $using);

        $this->line(sprintf(
            '%s %d value(s) to %d plan(s) from before the catalog and %d value(s) to %d website(s) with no plan; %d website(s) keep the file kinds their forms use.',
            $dry ? 'Would add' : 'Added',
            $planValues,
            $plans,
            $siteValues,
            $sites,
            count($using),
        ));
        $this->line((string) ($planValues + $siteValues + count($using)));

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
     * Count (dry) or give `forms.attachments` to every website with no plan (trashed ones too) whose forms
     * use a kind it gates and that holds no value of it yet, or holds only the one the website pass gave it,
     * batch by batch. The ids of those websites, as keys.
     *
     * @return array<int, true>
     */
    private function usingAttachments(Tenancy $tenancy, bool $dry): array
    {
        $given = [];
        $after = 0;
        do {
            $ids = $this->planlessAfter($after);

            foreach ($ids as $siteId) {
                $n = Cast::int($tenancy->enter($siteId, static fn (): int => FormAttachments::inUse()
                    ? app(KeepSiteFeatures::class)->keepInUse([FormAttachments::FEATURE => true], $dry)
                    : 0));
                if ($n > 0) {
                    $given[$siteId] = true;
                }
                $after = $siteId;
            }
        } while (count($ids) === self::BATCH);

        return $given;
    }

    /**
     * Count (dry) or add the missing values of every website with no plan, batch by batch. A website in
     * $using was given `forms.attachments` already (or would be, in a dry run): left out of it here.
     *
     * @param  array<string, bool|int>  $kept
     * @param  array<int, true>  $using
     * @return array{int, int} values, websites with any
     */
    private function websites(Tenancy $tenancy, array $kept, bool $dry, array $using): array
    {
        $values = 0;
        $sites = 0;
        $after = 0;
        do {
            $ids = $this->planlessAfter($after);

            foreach ($ids as $siteId) {
                $keys = isset($using[$siteId]) ? array_diff_key($kept, [FormAttachments::FEATURE => true]) : $kept;
                $n = $keys === [] ? 0 : Cast::int($tenancy->enter($siteId, static fn (): int => app(KeepSiteFeatures::class)->fill($keys, $dry)));
                $values += $n;
                $sites += $n > 0 ? 1 : 0;
                $after = $siteId;
            }
        } while (count($ids) === self::BATCH);

        return [$values, $sites];
    }

    /**
     * The next batch of ids of the websites with no plan (neither their own nor their customer's), trashed
     * ones too, after website $after.
     *
     * @return list<int>
     */
    private function planlessAfter(int $after): array
    {
        return array_values(array_map(static fn (mixed $id): int => Cast::int($id), DB::table('sites as s')->join('tenants as t', 't.id', '=', 's.tenant_id')
            ->whereNull('s.plan_id')->whereNull('t.plan_id')->where('s.id', '>', $after)
            ->orderBy('s.id')->limit(self::BATCH)->pluck('s.id')->all()));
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
