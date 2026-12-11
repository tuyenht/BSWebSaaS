<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The part of the catalog a website's plan is priced from, as it stands at one instant: every feature
 * (on sale or not, whether it counts as a task, its price and marginal cost in force), every plan with its
 * components and the AI it includes, the summed cost of the features every plan includes, the custom
 * plan's discount steps and the AI costing. A few dozen rows, read in six queries whatever is quoted.
 *
 * @phpstan-type PriceRow array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int}
 * @phpstan-type Feature array{id: int, code: string, on_sale: bool, included: bool, task: bool, price: PriceRow|null, cost: int}
 * @phpstan-type Plan array{id: int, code: string, on_sale: bool, free: bool, price: PriceRow|null, words: int, images: int, components: array<string, int>}
 */
final readonly class SiteCatalog
{
    /** The discount group whose task_count steps price a custom plan. */
    public const string GROUP = 'custom_pack';

    /**
     * @param  array<string, Feature>  $features  lower-case code → feature
     * @param  array<string, Plan>  $plans  lower-case code → plan
     */
    public function __construct(
        public array $features,
        public array $plans,
        public int $includedCostVnd,
        public DiscountSteps $steps,
        public ?AiCosting $ai,
        public CarbonImmutable $at,
        public bool $renewal,
    ) {}

    /** The catalog in force at $at; a renewal reads only the price and discount rows for renewals. */
    public static function at(CarbonImmutable $at, bool $renewal): self
    {
        $items = DB::table('billing_items as i')
            ->leftJoin('plans as p', 'p.id', '=', 'i.plan_id')
            ->whereIn('i.kind', ['feature', 'plan'])
            ->orderBy('i.id')
            ->get(['i.id', 'i.code', 'i.kind', 'i.is_sold', 'i.is_coming_soon', 'i.is_included_everywhere', 'i.counts_as_task',
                'i.ai_words_monthly', 'i.ai_images_monthly', 'p.is_active', 'p.is_free']);

        $ids = [];
        foreach ($items as $item) {
            $ids[] = Cast::int(((array) $item)['id']);
        }
        $prices = QuoteCatalog::prices($ids, $at, $renewal);

        $featureIds = [];
        $codes = [];
        foreach ($items as $item) {
            $r = (array) $item;
            $codes[Cast::int($r['id'])] = mb_strtolower(Cast::string($r['code']));
            if ($r['kind'] === 'feature') {
                $featureIds[] = Cast::int($r['id']);
            }
        }
        $costs = QuoteCatalog::costs($featureIds, $at);

        $components = [];
        foreach (DB::table('billing_plan_items')->get(['plan_item_id', 'feature_item_id', 'qty']) as $row) {
            $r = (array) $row;
            $feature = $codes[Cast::int($r['feature_item_id'])] ?? null;
            if ($feature !== null) {
                $components[Cast::int($r['plan_item_id'])][$feature] = Cast::int($r['qty']);
            }
        }

        foreach ($components as &$held) {
            ksort($held, SORT_STRING);
        }
        unset($held);

        $features = [];
        $plans = [];
        $includedCost = 0;
        foreach ($items as $item) {
            $r = (array) $item;
            $id = Cast::int($r['id']);
            $code = Cast::string($r['code']);
            if ($r['kind'] === 'feature') {
                $included = Cast::bool($r['is_included_everywhere']);
                $features[mb_strtolower($code)] = [
                    'id' => $id, 'code' => $code,
                    'on_sale' => Cast::bool($r['is_sold']) && ! Cast::bool($r['is_coming_soon']),
                    'included' => $included, 'task' => Cast::bool($r['counts_as_task']),
                    'price' => $prices[$id] ?? null, 'cost' => $costs[$id] ?? 0,
                ];
                if ($included) {
                    $includedCost += $costs[$id] ?? 0;
                }

                continue;
            }
            $plans[mb_strtolower($code)] = [
                'id' => $id, 'code' => $code,
                // «Đang bán» of a plan has one source, plans.is_active (billing-pricing-spec §2.2 a)
                'on_sale' => Cast::bool($r['is_active']) && ! Cast::bool($r['is_coming_soon']),
                'free' => Cast::bool($r['is_free']),
                'price' => $prices[$id] ?? null,
                'words' => Cast::int($r['ai_words_monthly']), 'images' => Cast::int($r['ai_images_monthly']),
                'components' => $components[$id] ?? [],
            ];
        }

        return new self($features, $plans, $includedCost, DiscountSteps::at([self::GROUP], $at, $renewal), AiCosting::current(), $at, $renewal);
    }
}
