<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Support\AiCosting;
use App\Modules\Billing\Support\CatalogSettings;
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
 *  - counts_as_task: turned on for each feature the file marks as a task and that is still off; never
 *    turned off, and an item the file does not name is left alone;
 *  - the AI costing setting: added with the file's values only when none is set.
 *
 * Runs again without effect. --preview prints how many rows it would change and changes nothing; after
 * an apply, the preview prints 0. A change is written in one transaction with one line of the Audit log
 * (named `console`) and a raise of the catalog version, so a quote read across it reads again.
 */
final class FillCatalogDefaults extends Command
{
    #[\Override]
    protected $signature = 'billing:fill-catalog-defaults {--preview : Print how many rows would change, and change nothing}';

    #[\Override]
    protected $description = 'Fill the catalog values custom-plan quotes need (task flags, AI costing) where they are missing';

    public function handle(): int
    {
        [$taskCodes, $costing] = self::fromFile();

        if ($this->option('preview') === true) {
            $items = $this->itemsToTurnOn($taskCodes)->count();
            $setting = self::settingStored() ? 0 : 1;
            $this->line('Rows to change: '.($items + $setting)." (features to count as a task: {$items}; AI costing to add: {$setting})");

            return self::SUCCESS;
        }

        $result = DB::transaction(function () use ($taskCodes, $costing): array {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [AiCosting::LOCK]);
            $codes = $this->itemsToTurnOn($taskCodes)->orderBy('id')->lockForUpdate()->pluck('code')->map(fn (mixed $c): string => Cast::string($c))->all();
            if ($codes !== []) {
                DB::table('billing_items')->whereIn('code', $codes)->where('counts_as_task', false)
                    ->update(['counts_as_task' => true, 'updated_at' => now()]);
            }
            $added = $costing->addIfMissing();
            if ($codes === [] && ! $added) {
                return [[], false];
            }

            Audit::recordOrFail('billing.catalog_defaults.filled', [
                'site_id' => null,
                'actor_label' => 'console',
                'meta' => ['counts_as_task' => $codes, 'ai_costing_added' => $added ? $costing->toArray() : null],
            ]);
            CatalogSettings::bumpVersion();

            return [$codes, $added];
        });

        [$codes, $added] = $result;
        $this->line('Changed: '.(count($codes) + ($added ? 1 : 0))
            .' (features to count as a task: '.count($codes).($codes === [] ? '' : ' — '.implode(', ', $codes))
            .'; AI costing added: '.($added ? 1 : 0).')');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $taskCodes
     * @return Builder
     */
    private function itemsToTurnOn(array $taskCodes)
    {
        return DB::table('billing_items')->where('kind', 'feature')->whereIn('code', $taskCodes === [] ? [''] : $taskCodes)->where('counts_as_task', false);
    }

    /** Whether a row is stored for the setting, readable or not (an unreadable one is staff's to fix). */
    private static function settingStored(): bool
    {
        return DB::table('platform_settings')->where('group_name', CatalogSettings::GROUP)->where('key', AiCosting::KEY)->exists();
    }

    /** @return array{0: list<string>, 1: AiCosting} */
    private static function fromFile(): array
    {
        $raw = file_get_contents(database_path('seeders/data/billing-catalog.json'));
        $data = $raw === false ? null : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['features'] ?? null) || ! is_array($data['ai_costing'] ?? null)) {
            throw new RuntimeException('billing-catalog.json is missing or malformed');
        }

        $codes = [];
        foreach ($data['features'] as $feature) {
            $f = Cast::arr($feature);
            if (($f['counts_as_task'] ?? false) === true) {
                $codes[] = Cast::string($f['code']);
            }
        }

        return [$codes, AiCosting::fromArray($data['ai_costing'])];
    }
}
