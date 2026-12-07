<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Admin\Models\Ai\AiPlanEconomics;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The AI platform's configuration rows that every install needs (issue #1260): the platform-default
 * plan economics — the 30% margin floor the owner set on 06/12/2026, a 50% expected usage (display only), 10% VAT inside
 * the price, a 10% surcharge on provider list prices, no price, no non-AI cost —
 * effective from the start of time, so every plan without its own row falls back to it. Idempotent:
 * nothing is added when a platform-default row exists. No brand, provider, key, model or price is
 * seeded: those are each install's own data, entered in the platform console.
 */
final class AiPlatformDefaultsSeeder extends Seeder
{
    public const string SINCE = '2000-01-01 00:00:00+00';

    public function run(): void
    {
        if (DB::table('ai_plan_economics')->whereNull('plan_id')->exists()) {
            return;
        }

        DB::table('ai_plan_economics')->insert([
            'plan_id' => null,
            'effective_from' => self::SINCE,
            'price_vnd' => null,
            'other_cost_vnd' => 0,
            'margin_floor_bp' => AiPlanEconomics::DEFAULT_FLOOR_BP,
            'expected_usage_pct' => AiPlanEconomics::DEFAULT_EXPECTED_USAGE_PCT,
            'sale_vat_bp' => AiPlanEconomics::DEFAULT_SALE_VAT_BP,
            'ai_cost_surcharge_bp' => AiPlanEconomics::DEFAULT_AI_COST_SURCHARGE_BP,
        ]);
    }
}
