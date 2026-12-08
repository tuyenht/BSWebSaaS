<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every plan that already exists gets its sales item (billing-pricing-spec §13.6: «mặt hàng ban
 * đầu cho các gói đang có»), so the catalog never misses a plan a customer is on:
 *
 *  - code `plan.<plans.key>`, monthly, per website, «Đang bán» copied from plans.is_active (the one
 *    source for a plan, §2.2a), its place in the list from plans.sort_order;
 *  - the AI words it already grants (plan_features `ai.words_monthly`, when set as a whole number that fits an int) as its
 *    included AI; images stay unknown (NULL) until staff set them;
 *  - its name as the source text (the console writes plan names in Vietnamese, `vi`);
 *  - its counter: the websites not in the trash, of customers not removed, on the plan (tenants.plan_id is
 *    still the plan's home until sites.plan_id lands).
 *
 * No price is copied: ai_plan_economics.price_vnd was entered as a price WITH tax (decision of
 * 06/12/2026), list prices are now before tax (08/12/2026), so a copy would raise it by the tax. An
 * item without a price cannot be bought; staff set it. Running again adds nothing (every insert skips
 * rows already there). down() removes only the rows this migration could have made (plan items with
 * no price, component or sale history yet).
 */
return new class extends Migration
{
    private const string SOURCE_LOCALE = 'vi';

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            "insert into billing_items (code, kind, plan_id, recurrence, scope, is_sold, sort_order, ai_words_monthly)
            select 'plan.' || p.key, 'plan', p.id, 'monthly', 'site', p.is_active, p.sort_order,
                (select case when (pf.value #>> '{}')::numeric between 0 and 2147483647
                             and (pf.value #>> '{}')::numeric = trunc((pf.value #>> '{}')::numeric)
                        then (pf.value #>> '{}')::numeric::integer end
                 from plan_features pf
                 where pf.plan_id = p.id and pf.feature_key = 'ai.words_monthly' and jsonb_typeof(pf.value) = 'number')
            from plans p
            where not exists (select 1 from billing_items b where b.plan_id = p.id)
            on conflict do nothing",
        );

        DB::statement(
            "insert into billing_item_translations (item_id, locale, name, status)
            select b.id, ?, left(p.name, 80), 'source'
            from billing_items b join plans p on p.id = b.plan_id
            on conflict do nothing",
            [self::SOURCE_LOCALE],
        );

        DB::statement(
            "insert into billing_item_counters (item_id, active_count)
            select b.id, (select count(*) from sites s join tenants t on t.id = s.tenant_id
                          where t.plan_id = b.plan_id and t.deleted_at is null and s.deleted_at is null)
            from billing_items b where b.kind = 'plan'
            on conflict do nothing",
        );
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            "delete from billing_items b where b.kind = 'plan'
            and not exists (select 1 from billing_item_prices x where x.item_id = b.id)
            and not exists (select 1 from billing_plan_items x where x.plan_item_id = b.id)",
        );
    }
};
