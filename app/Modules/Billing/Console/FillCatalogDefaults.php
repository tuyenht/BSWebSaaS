<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Support\AiCosting;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CustomPlan;
use App\Modules\Billing\Support\PlanComposition;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Release one-off for an install whose catalog was seeded before custom plans could be quoted: fills
 * what the quote needs from the catalog data file (database/seeders/data/billing-catalog.json), never
 * changing what staff set.
 *
 *  - composition_role: set to the file's value (`base` or `task`) on each feature the file names that
 *    is still `other`, the column's default; a feature with another role is left as it is (staff's), and
 *    an item the file does not name is left alone;
 *  - the AI costing setting: added with the file's values only when none is set;
 *  - the custom plan (CustomPlan: the item that stands for every custom plan, and its plans row, both off
 *    sale): added from the file's `composition_plan` only when the catalog has none; a plan already using
 *    its key or code stops the run (staff's plan is never taken over);
 *  - the free trial's own grants (the file's `trial_overrides`, on the item of each plan the file marks
 *    `free`): a key of TRIAL_GRANTS the item holds no grant of is added with the file's value; a key it
 *    holds, whatever its value, is left as it is, and every other key of the file is never added here.
 *    Only an item the catalog composed (a component or a grant of its own) is touched, as
 *    BillingCatalogSeeder writes the overrides only with the item it makes. The plan's table is not written
 *    here: `billing:rederive-plans` derives it (with `--lower` for a key whose lowering keeps what the
 *    customers stored, billing-pricing-spec §12.10).
 *
 * Runs again without effect. --preview prints how many rows it would change and changes nothing; after
 * an apply, the preview prints 0. A change is written in one transaction with one line of the Audit log
 * (named `console`) and a raise of the catalog version, so a quote read across it reads again. Locks, in
 * this order: the trial plans' rows then their items (a catalog save's order: Catalog::lockPlans), the AI
 * costing's advisory lock, the features to change (id order), the setting's row, the catalog version, then
 * the custom plan's new rows.
 */
final class FillCatalogDefaults extends Command
{
    /**
     * The trial overrides the file gained after installs were seeded, added where missing:
     * `tracking.integrations` false (the trial's tracking tools and extra embed code, #1758).
     */
    public const array TRIAL_GRANTS = ['tracking.integrations'];

    #[\Override]
    protected $signature = 'billing:fill-catalog-defaults {--preview : Print how many rows would change, and change nothing}';

    #[\Override]
    protected $description = 'Fill the catalog values from the data file that an older install lacks (feature roles, AI costing, the custom plan, the trial\'s own grants)';

    public function handle(): int
    {
        [$roles, $costing, $custom, $trial] = self::fromFile();

        if ($this->option('preview') === true) {
            $items = $this->itemsToSet($roles)->count();
            $setting = self::settingStored() ? 0 : 1;
            $plan = CustomPlan::exists() ? 0 : 1;
            $grants = count(self::trialGrantsToAdd($trial));
            $this->line('Rows to change: '.($items + $setting + $plan + $grants)
                ." (feature roles to set: {$items}; AI costing to add: {$setting}; custom plan to add: {$plan}; trial grants to add: {$grants})");

            return self::SUCCESS;
        }

        $result = DB::transaction(function () use ($roles, $costing, $custom, $trial): array {
            // a catalog save's order: the plan rows, then their items, before anything else is locked
            $due = self::trialGrantsToAdd($trial);
            if ($due !== []) {
                Catalog::lockPlans(array_values(array_unique(array_column($due, 'plan_id'))));
                Catalog::lockItemIds(array_values(array_unique(array_column($due, 'item_id'))));
            }
            $granted = [];
            foreach (self::trialGrantsToAdd($trial) as $grant) {
                $added = DB::table('billing_item_grants')->insertOrIgnore([
                    'item_id' => $grant['item_id'], 'feature_key' => $grant['key'], 'value' => json_encode($grant['value'], JSON_THROW_ON_ERROR),
                ]);
                if ($added > 0) {
                    $granted[$grant['code']][] = $grant['key'];
                }
            }
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [AiCosting::LOCK]);
            $set = [];
            foreach ($this->itemsToSet($roles)->orderBy('id')->lockForUpdate()->get(['id', 'code']) as $row) {
                $code = Cast::string($row->code);
                $role = $roles[mb_strtolower($code)];
                DB::table('billing_items')->where('id', $row->id)->where('composition_role', 'other')
                    ->update(['composition_role' => $role, 'updated_at' => now()]);
                $set[$code] = $role;
            }
            $added = $costing->addIfMissing();
            $planAdded = $custom->addIfMissing();
            if ($set === [] && ! $added && ! $planAdded && $granted === []) {
                return [[], false, false, []];
            }

            Audit::recordOrFail('billing.catalog_defaults.filled', [
                'site_id' => null,
                'actor_label' => 'console',
                'meta' => [
                    'composition_role' => $set === [] ? null : $set, 'ai_costing_added' => $added ? $costing->toArray() : null,
                    'custom_plan_added' => $planAdded ? $custom->code : null,
                    'trial_grants_added' => $granted === [] ? null : $granted,
                ],
            ]);
            CatalogSettings::bumpVersion();

            return [$set, $added, $planAdded, $granted];
        });

        [$set, $added, $planAdded, $granted] = $result;
        $grants = array_sum(array_map(count(...), $granted));
        $this->line('Changed: '.(count($set) + ($added ? 1 : 0) + ($planAdded ? 1 : 0) + $grants)
            .' (feature roles set: '.count($set).($set === [] ? '' : ' — '.implode(', ', array_map(
                static fn (string $code, string $role): string => "{$code} {$role}", array_keys($set), $set)))
            .'; AI costing added: '.($added ? 1 : 0).'; custom plan added: '.($planAdded ? 1 : 0)
            .'; trial grants added: '.$grants.($granted === [] ? '' : ' — '.implode(', ', array_map(
                static fn (string $code, array $keys): string => $code.' '.implode(' ', $keys), array_keys($granted), $granted))).')');

        return self::SUCCESS;
    }

    /**
     * The features the file gives a role other than `other` that still have the default.
     *
     * @param  array<string, 'base'|'task'>  $roles  lower-case code → role
     * @return Builder
     */
    private function itemsToSet(array $roles)
    {
        return DB::table('billing_items')->where('kind', 'feature')->whereIn('code', $roles === [] ? [''] : array_keys($roles))
            ->where('composition_role', 'other');
    }

    /**
     * The trial's own grants the file has and the install lacks: for each plan code the file marks free
     * whose item exists and was composed by the catalog, each key of the file's overrides the item holds
     * no grant of. Two queries per plan.
     *
     * @param  array<string, array<string, bool|int>>  $trial  plan item code → its overrides
     * @return list<array{item_id: int, plan_id: int, code: string, key: string, value: bool|int}>
     */
    private static function trialGrantsToAdd(array $trial): array
    {
        $due = [];
        foreach ($trial as $code => $overrides) {
            $item = DB::table('billing_items')->where('code', $code)->where('kind', 'plan')->whereNotNull('plan_id')->first(['id', 'plan_id']);
            if ($item === null || ! PlanComposition::isComposed(Cast::int($item->id))) {
                continue;
            }
            $held = DB::table('billing_item_grants')->where('item_id', $item->id)->pluck('feature_key')->all();
            foreach (array_diff_key($overrides, array_flip(array_map(static fn (mixed $k): string => Cast::string($k), $held))) as $key => $value) {
                $due[] = ['item_id' => Cast::int($item->id), 'plan_id' => Cast::int($item->plan_id), 'code' => $code, 'key' => $key, 'value' => $value];
            }
        }

        return $due;
    }

    /** Whether a row is stored for the setting, readable or not (an unreadable one is staff's to fix). */
    private static function settingStored(): bool
    {
        return DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', AiCosting::KEY)->exists();
    }

    /** @return array{0: array<string, 'base'|'task'>, 1: AiCosting, 2: CustomPlan, 3: array<string, array<string, bool|int>>} */
    private static function fromFile(): array
    {
        $raw = file_get_contents(database_path('seeders/data/billing-catalog.json'));
        $data = $raw === false ? null : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['features'] ?? null) || ! is_array($data['ai_costing'] ?? null)) {
            throw new RuntimeException('billing-catalog.json is missing or malformed');
        }

        $roles = [];
        foreach ($data['features'] as $feature) {
            $f = Cast::arr($feature);
            $role = $f['composition_role'] ?? null;
            if ($role === 'base' || $role === 'task') {
                $roles[mb_strtolower(Cast::string($f['code']))] = $role;
            } elseif ($role !== 'other') {
                throw new RuntimeException('billing-catalog.json gives '.Cast::string($f['code']).' no composition_role of base, task or other');
            }
        }

        $overrides = [];
        foreach (array_intersect_key(Cast::arr($data['trial_overrides'] ?? []), array_flip(self::TRIAL_GRANTS)) as $key => $value) {
            if (! is_bool($value) && ! is_int($value)) {
                throw new RuntimeException('billing-catalog.json gives the trial override '.Cast::string($key).' a value that is neither a switch nor a whole number');
            }
            $overrides[Cast::string($key)] = $value;
        }
        $trial = [];
        foreach (Cast::arr($data['plans'] ?? []) as $plan) {
            $p = Cast::arr($plan);
            if (($p['free'] ?? false) === true) {
                $trial[Cast::string($p['code'])] = $overrides;
            }
        }

        return [$roles, AiCosting::fromArray($data['ai_costing']), CustomPlan::fromArray($data['composition_plan'] ?? null), $trial];
    }
}
