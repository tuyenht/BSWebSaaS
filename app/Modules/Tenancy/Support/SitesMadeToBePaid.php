<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Tenancy\Models\TenantHistory;

/**
 * Which websites were made to be paid for by themselves (TenantHistory::AWAITS_PAYMENT) and were not put back
 * on their customer's paid plan since (TenantHistory::BACK_ON_CUSTOMER_PLAN), as SQL: the one form of that
 * rule, also for a reader outside Tenancy, which does not name Tenancy's models.
 */
final class SitesMadeToBePaid
{
    /**
     * A select of the ulids (text) of those websites, over the customers the select $customerIds gives.
     *
     * @param  literal-string  $customerIds
     */
    public static function ulids(string $customerIds): string
    {
        [$created, $awaits] = [TenantHistory::KIND_SITE_CREATED, TenantHistory::AWAITS_PAYMENT];
        [$changed, $back] = [TenantHistory::KIND_PLAN_CHANGED, TenantHistory::BACK_ON_CUSTOMER_PLAN];

        return "select h.meta->>'site' from tenant_history h where h.tenant_id in ({$customerIds})"
            ." and h.kind = '{$created}' and h.meta->>'{$awaits}' = 'true' and h.meta->>'site' is not null"
            .' and not exists (select 1 from tenant_history b where b.tenant_id = h.tenant_id and b.id > h.id'
            ." and b.kind = '{$changed}' and b.meta->>'{$back}' = 'true' and b.meta->>'site' = h.meta->>'site')";
    }
}
