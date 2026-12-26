<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The part of the catalog a website's plan is priced from, as it stands at one instant: every feature
 * (on sale or not, its part in a custom plan, its price and marginal cost in force), every plan with its
 * components and the AI it includes, the summed cost of the features every plan includes, the custom
 * plan's discount steps and the AI costing. A few dozen rows, read in seven queries whatever is quoted.
 * For a new sale or a plan change only: a renewal prices from what the subscription holds.
 *
 * @phpstan-type PriceRow array{id: int, vnd: int, yearly_months: int|null, tax_code: string, vat_rate_bp: int, tiers: list<array{from: int, vnd: int|null}>}
 * @phpstan-type Feature array{id: int, code: string, on_sale: bool, included: bool, role: 'base'|'task'|'other', price: PriceRow|null, cost: int}
 * @phpstan-type Plan array{id: int, code: string, on_sale: bool, quote_only: bool, free: bool, price: PriceRow|null, words: int, images: int, components: array<string, int>}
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
    ) {}

    /** The catalog in force at $at. */
    public static function at(CarbonImmutable $at): self
    {
        $items = DB::table('billing_items as i')
            ->leftJoin('plans as p', 'p.id', '=', 'i.plan_id')
            ->whereIn('i.kind', ['feature', 'plan'])
            ->where('i.is_composition', false)
            ->orderBy('i.id')
            ->get(['i.id', 'i.code', 'i.kind', 'i.is_sold', 'i.is_coming_soon', 'i.is_quote_only', 'i.is_included_everywhere', 'i.composition_role',
                'i.ai_words_monthly', 'i.ai_images_monthly', 'p.is_active', 'p.is_free']);

        $ids = [];
        foreach ($items as $item) {
            $ids[] = Cast::int(((array) $item)['id']);
        }
        $prices = QuoteCatalog::prices($ids, $at);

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
                    'included' => $included, 'role' => self::role($r['composition_role']),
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
                'quote_only' => Cast::bool($r['is_quote_only']),
                'free' => Cast::bool($r['is_free']),
                'price' => $prices[$id] ?? null,
                'words' => Cast::int($r['ai_words_monthly']), 'images' => Cast::int($r['ai_images_monthly']),
                'components' => $components[$id] ?? [],
            ];
        }

        return new self($features, $plans, $includedCost, DiscountSteps::at([self::GROUP], $at), AiCosting::current(), $at);
    }

    /** @return 'base'|'task'|'other' */
    private static function role(mixed $stored): string
    {
        return match ($stored) {
            'base' => 'base',
            'task' => 'task',
            default => 'other',
        };
    }
}
