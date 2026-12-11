<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Support\AiCosting;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\CustomPlan;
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
 *    its key or code stops the run (staff's plan is never taken over).
 *
 * Runs again without effect. --preview prints how many rows it would change and changes nothing; after
 * an apply, the preview prints 0. A change is written in one transaction with one line of the Audit log
 * (named `console`) and a raise of the catalog version, so a quote read across it reads again. Locks, in
 * this order: the AI costing's advisory lock, the features to change (id order), the setting's row, the
 * catalog version, then the custom plan's new rows.
 */
final class FillCatalogDefaults extends Command
{
    #[\Override]
    protected $signature = 'billing:fill-catalog-defaults {--preview : Print how many rows would change, and change nothing}';

    #[\Override]
    protected $description = 'Fill the catalog values custom plans need (feature roles, AI costing, the custom plan) where they are missing';

    public function handle(): int
    {
        [$roles, $costing, $custom] = self::fromFile();

        if ($this->option('preview') === true) {
            $items = $this->itemsToSet($roles)->count();
            $setting = self::settingStored() ? 0 : 1;
            $plan = CustomPlan::exists() ? 0 : 1;
            $this->line('Rows to change: '.($items + $setting + $plan)
                ." (feature roles to set: {$items}; AI costing to add: {$setting}; custom plan to add: {$plan})");

            return self::SUCCESS;
        }

        $result = DB::transaction(function () use ($roles, $costing, $custom): array {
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
            if ($set === [] && ! $added && ! $planAdded) {
                return [[], false, false];
            }

            Audit::recordOrFail('billing.catalog_defaults.filled', [
                'site_id' => null,
                'actor_label' => 'console',
                'meta' => [
                    'composition_role' => $set === [] ? null : $set, 'ai_costing_added' => $added ? $costing->toArray() : null,
                    'custom_plan_added' => $planAdded ? $custom->code : null,
                ],
            ]);
            CatalogSettings::bumpVersion();

            return [$set, $added, $planAdded];
        });

        [$set, $added, $planAdded] = $result;
        $this->line('Changed: '.(count($set) + ($added ? 1 : 0) + ($planAdded ? 1 : 0))
            .' (feature roles set: '.count($set).($set === [] ? '' : ' — '.implode(', ', array_map(
                static fn (string $code, string $role): string => "{$code} {$role}", array_keys($set), $set)))
            .'; AI costing added: '.($added ? 1 : 0).'; custom plan added: '.($planAdded ? 1 : 0).')');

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

    /** Whether a row is stored for the setting, readable or not (an unreadable one is staff's to fix). */
    private static function settingStored(): bool
    {
        return DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', AiCosting::KEY)->exists();
    }

    /** @return array{0: array<string, 'base'|'task'>, 1: AiCosting, 2: CustomPlan} */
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

        return [$roles, AiCosting::fromArray($data['ai_costing']), CustomPlan::fromArray($data['composition_plan'] ?? null)];
    }
}
