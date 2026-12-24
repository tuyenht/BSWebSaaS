<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Tenancy\Models\TenantHistory;

/**
 * Which websites were made to be paid for by themselves (TenantHistory::AWAITS_PAYMENT), as SQL for a
 * reader outside Tenancy, which does not name Tenancy's models.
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

        return "select h.meta->>'site' from tenant_history h where h.tenant_id in ({$customerIds})"
            ." and h.kind = '{$created}' and h.meta->>'{$awaits}' = 'true' and h.meta->>'site' is not null";
    }
}
