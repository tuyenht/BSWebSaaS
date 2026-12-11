<?php

declare(strict_types=1);

namespace App\Modules\Billing\Console;

use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Billing\Support\CatalogSettings;
use App\Modules\Billing\Support\PriceTiers;
use App\Modules\Shared\Contracts\PriceFloor;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use stdClass;

/**
 * Release one-off for an install seeded before prices could fall from a later unit: brings the features this
 * release changes (FEATURES: the extra language) up to the catalog data file
 * (database/seeders/data/billing-catalog.json), never changing what staff set, so the catalog matches a
 * fresh install. Every other feature of the file is left as it stands, whatever its rows.
 *
 *  - price tiers: a feature whose price in force is still the seeded one (no author, `renewal`, the file's
 *    price, no tiers) and has nothing scheduled gets a new price row from now with the same price, tax and
 *    rate, `renewal`, and the file's tiers. Every unit costs the same or less than before, so it is a cut:
 *    no notice, and customers renew at it. Its floor is read as SchedulePrice reads it, after the cost below;
 *    a tier under the floor stops the run;
 *  - cost: a feature whose cost in force is still the seeded one (no author) and lower than the file's gets
 *    the file's cost from now (the floor follows it);
 *  - grants: a key of GRANTS the file grants and the feature has no row for gets the file's value (a key
 *    with a row, whatever its value, is staff's). PlanComposition leaves these keys out, so no plan changes.
 *
 * Runs again without effect. --preview prints how many rows it would add (price rows, tier rows, cost rows
 * and grant rows), then each row, and changes nothing; after an apply, the preview prints 0. A change is written in one transaction,
 * with the items locked in id order first, one line of the Audit log (named `console`) and a raise of the
 * catalog version, so a quote read across it reads again.
 */
final class FillPriceTiers extends Command
{
    /** The features this release changes (billing-pricing-spec §13.11–13.12). */
    public const array FEATURES = ['feature.lang'];

    /** The grant keys this release adds where they are missing: declared by this release, read by nothing yet. */
    public const array GRANTS = ['ai.translation_first_words'];

    #[\Override]
    protected $signature = 'billing:fill-price-tiers {--preview : Print how many rows would be added, and change nothing}';

    #[\Override]
    protected $description = 'Give the catalog features the file prices by tier (and the file\'s higher costs) where they still have the seeded values';

    public function handle(PriceFloor $floor): int
    {
        $features = self::fromFile();

        if ($this->option('preview') === true) {
            [$prices, $costs, $grants] = self::toChange($features);
            $tiers = array_sum(array_map(static fn (string $code): int => count($features[$code]['tiers']), $prices));
            $grantRows = array_sum(array_map(count(...), $grants));
            $this->line('Rows to change: '.(count($prices) + $tiers + count($costs) + $grantRows)
                .' (price rows to add: '.count($prices)."; tier rows to add: {$tiers}; cost rows to add: ".count($costs)
                ."; grant rows to add: {$grantRows})");
            foreach ($prices as $code) {
                $this->line("  price {$code}: ".$features[$code]['price'].' with tiers '.implode(', ', array_map(
                    static fn (array $tier): string => 'from '.$tier[0].': '.($tier[1] ?? 'quoted'), $features[$code]['tiers'])));
            }
            foreach ($costs as $code) {
                $this->line("  cost {$code}: ".$features[$code]['cost']);
            }
            foreach ($grants as $code => $keys) {
                foreach ($keys as $key) {
                    $this->line("  grant {$code}: {$key} = ".json_encode($features[$code]['grants'][$key]));
                }
            }

            return self::SUCCESS;
        }

        $result = DB::transaction(function () use ($features, $floor): array {
            $ids = DB::table('billing_items')->where('kind', 'feature')->whereIn('code', self::codes($features))->pluck('id')->all();
            Catalog::lockItemIds(array_values(array_map(static fn (mixed $id): int => Cast::int($id), $ids)));
            [$prices, $costs, $grants] = self::toChange($features);
            if ($prices === [] && $costs === [] && $grants === []) {
                return [[], [], [], 0];
            }

            $now = Catalog::now();
            $codes = DB::table('billing_items')->whereIn('code', [...$prices, ...$costs, ...array_keys($grants)])->pluck('id', 'code');
            foreach ($grants as $code => $keys) {
                foreach ($keys as $key) {
                    DB::table('billing_item_grants')->insert([
                        'item_id' => Cast::int($codes[$code]), 'feature_key' => $key, 'value' => json_encode($features[$code]['grants'][$key]),
                    ]);
                }
            }
            foreach ($costs as $code) {
                DB::table('billing_item_costs')->insert([
                    'item_id' => Cast::int($codes[$code]), 'effective_from' => Catalog::at($now), 'cost_vnd' => $features[$code]['cost'],
                ]);
            }
            $tierRows = 0;
            foreach ($prices as $code) {
                $itemId = Cast::int($codes[$code]);
                $inForce = Catalog::priceInForce($itemId) ?? throw new RuntimeException("billing:fill-price-tiers: {$code} lost its price");
                $tiers = $features[$code]['tiers'];
                $at = $floor->floorFor($code, $now);
                $lowest = min([Cast::int($inForce->price_vnd), ...array_filter(array_column($tiers, 1), static fn (?int $v): bool => $v !== null)]);
                if ($at !== null && $lowest < $at) {
                    throw new RuntimeException("billing:fill-price-tiers: a tier of {$code} ({$lowest}) is below its floor ({$at})");
                }
                $priceId = DB::table('billing_item_prices')->insertGetId([
                    'item_id' => $itemId, 'effective_from' => Catalog::at($now), 'price_vnd' => Cast::int($inForce->price_vnd),
                    'yearly_months' => null, 'tax_code' => $inForce->tax_code, 'vat_rate_bp' => Cast::int($inForce->vat_rate_bp),
                    'apply_to' => 'renewal', 'floor_vnd' => $at, 'notice_days' => null, 'reason' => 'manual',
                ]);
                DB::table('billing_item_price_tiers')->insert(array_map(static fn (array $tier): array => [
                    'price_id' => $priceId, 'from_unit' => $tier[0], 'unit_price_vnd' => $tier[1],
                ], $tiers));
                $tierRows += count($tiers);
            }

            Audit::recordOrFail('billing.price_tiers.filled', [
                'site_id' => null,
                'actor_label' => 'console',
                'meta' => [
                    'prices' => array_map(static fn (string $code): array => [
                        'item' => $code, 'price_vnd' => $features[$code]['price'], 'tiers' => $features[$code]['tiers'],
                    ], $prices),
                    'costs' => array_map(static fn (string $code): array => [
                        'item' => $code, 'cost_vnd' => $features[$code]['cost'],
                    ], $costs),
                    'grants' => array_map(static fn (string $code, array $keys): array => [
                        'item' => $code, 'grants' => array_intersect_key($features[$code]['grants'], array_flip($keys)),
                    ], array_keys($grants), array_values($grants)),
                    'effective_from' => Catalog::at($now),
                ],
            ]);
            CatalogSettings::bumpVersion();

            return [$prices, $costs, $grants, $tierRows];
        });

        [$prices, $costs, $grants, $tierRows] = $result;
        $grantRows = array_sum(array_map(count(...), $grants));
        $this->line('Changed: '.(count($prices) + $tierRows + count($costs) + $grantRows)
            .' (price rows added: '.count($prices).($prices === [] ? '' : ' — '.implode(', ', $prices))
            ."; tier rows added: {$tierRows}; cost rows added: ".count($costs).($costs === [] ? '' : ' — '.implode(', ', $costs))
            ."; grant rows added: {$grantRows}".($grants === [] ? '' : ' — '.implode(', ', array_keys($grants))).')');

        return self::SUCCESS;
    }

    /**
     * The features of FEATURES whose price row and whose cost row are still the seeded ones and differ from
     * the file, and the keys of GRANTS the file grants them that they have no row for.
     *
     * @param  array<string, array{price: int, cost: int, tiers: list<array{0: int, 1: int|null}>, grants: array<string, mixed>}>  $features
     * @return array{0: list<string>, 1: list<string>, 2: array<string, list<string>>} codes to give tiers, codes to give the file's cost, code → grant keys to add
     */
    private static function toChange(array $features): array
    {
        $items = DB::table('billing_items')->where('kind', 'feature')->whereIn('code', self::codes($features))
            ->orderBy('id')->get(['id', 'code']);
        $prices = [];
        $costs = [];
        $grants = [];
        foreach ($items as $item) {
            $code = Cast::string($item->code);
            $id = Cast::int($item->id);
            $file = $features[$code];

            if ($file['tiers'] !== [] && Catalog::pendingPrice($id) === null) {
                $row = Catalog::priceInForce($id);
                if (self::seededPrice($row, $file['price'])) {
                    $prices[] = $code;
                }
            }

            $cost = DB::table('billing_item_costs')->where('item_id', $id)->whereRaw('effective_from <= clock_timestamp()')
                ->orderByDesc('effective_from')->orderByDesc('id')->first(['cost_vnd', 'created_by']);
            if ($cost !== null && $cost->created_by === null && Cast::int($cost->cost_vnd) < $file['cost']) {
                $costs[] = $code;
            }

            $held = Cast::strings(DB::table('billing_item_grants')->where('item_id', $id)->pluck('feature_key')->all());
            $missing = array_values(array_diff(array_intersect(self::GRANTS, array_keys($file['grants'])), $held));
            if ($missing !== []) {
                $grants[$code] = $missing;
            }
        }

        return [$prices, $costs, $grants];
    }

    /**
     * The codes of FEATURES the file has (never an empty list: whereIn of none matches nothing anyway).
     *
     * @param  array<string, mixed>  $features
     * @return list<string>
     */
    private static function codes(array $features): array
    {
        $codes = array_values(array_intersect(self::FEATURES, array_keys($features)));

        return $codes === [] ? [''] : $codes;
    }

    /** Whether the price in force is the seeded one at the file's price, with no tiers yet. */
    private static function seededPrice(?stdClass $row, int $price): bool
    {
        if ($row === null || $row->created_by !== null || $row->apply_to !== 'renewal' || Cast::int($row->price_vnd) !== $price) {
            return false;
        }
        $id = Cast::int($row->id);

        return (PriceTiers::of([$id])[$id] ?? []) === [];
    }

    /** @return array<string, array{price: int, cost: int, tiers: list<array{0: int, 1: int|null}>, grants: array<string, mixed>}> feature code → what the file gives it */
    private static function fromFile(): array
    {
        $raw = file_get_contents(database_path('seeders/data/billing-catalog.json'));
        $data = $raw === false ? null : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! is_array($data['features'] ?? null)) {
            throw new RuntimeException('billing-catalog.json is missing or malformed');
        }

        $features = [];
        foreach ($data['features'] as $feature) {
            $f = Cast::arr($feature);
            $tiers = [];
            foreach (Cast::arr($f['price_tiers'] ?? []) as $tier) {
                $t = is_array($tier) ? array_values($tier) : [];
                $tiers[] = [Cast::int($t[0] ?? null), ($t[1] ?? null) === null ? null : Cast::int($t[1])];
            }
            $features[Cast::string($f['code'])] = [
                'price' => Cast::int($f['price'] ?? null), 'cost' => Cast::int($f['cost'] ?? null), 'tiers' => $tiers,
                'grants' => Cast::arr($f['grants'] ?? []),
            ];
        }

        return $features;
    }
}
