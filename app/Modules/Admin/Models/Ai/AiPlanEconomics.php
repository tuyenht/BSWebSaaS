<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A plan's economics from `effective_from` on (plan_id null = the platform default): price and non-AI
 * cost in integer VND (D5), margin floor in basis points (3000 = 30%). Append-only (the app holds no
 * UPDATE or DELETE right). The one margin rule: net revenue − other cost − AI cost × (1 + surcharge)
 * ≥ net revenue × floor, net revenue = price ÷ (1 + VAT)
 * (Admin\Support\Ai\AiSpendCeiling).
 *
 * @property int $id
 * @property int|null $plan_id
 * @property Carbon $effective_from
 * @property int|null $price_vnd
 * @property int $other_cost_vnd
 * @property int $margin_floor_bp
 * @property int $expected_usage_pct 10–100: display-only expected margin, never the guard
 * @property int $sale_vat_bp 0–2000: VAT included in the sale price
 * @property int $ai_cost_surcharge_bp 0–5000: added on top of provider list prices
 * @property int|null $created_by
 * @property Carbon $created_at
 */
final class AiPlanEconomics extends Model
{
    public const UPDATED_AT = null;

    /** The floor when no row names one: 30% (owner 06/12/2026). */
    public const int DEFAULT_FLOOR_BP = 3000;

    /** «Mức dùng dự kiến» when no row names one: 50% (display only, never the margin guard). */
    public const int DEFAULT_EXPECTED_USAGE_PCT = 50;

    /** VAT inside the sale price when no row names one: 10% (AI plans are taxed like hosting, owner 06/12/2026). */
    public const int DEFAULT_SALE_VAT_BP = 1000;

    /** On top of provider list prices when no row names one: 10% (contractor tax, card fees, FX spread). */
    public const int DEFAULT_AI_COST_SURCHARGE_BP = 1000;

    #[\Override]
    protected $table = 'ai_plan_economics';

    #[\Override]
    protected $guarded = ['id'];

    /**
     * The row in force at $at for $planId: the plan's own newest one at or before $at, else the platform
     * default's (plan_id null). Two small lookups on UNIQUE (plan_id, effective_from).
     */
    public static function inForce(?int $planId, Carbon $at): ?self
    {
        $own = $planId === null ? null : self::query()->where('plan_id', $planId)
            ->where('effective_from', '<=', $at)->orderByDesc('effective_from')->first();

        return $own ?? self::query()->whereNull('plan_id')
            ->where('effective_from', '<=', $at)->orderByDesc('effective_from')->first();
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'price_vnd' => 'integer',
            'other_cost_vnd' => 'integer',
            'margin_floor_bp' => 'integer',
            'expected_usage_pct' => 'integer',
            'sale_vat_bp' => 'integer',
            'ai_cost_surcharge_bp' => 'integer',
        ];
    }
}
