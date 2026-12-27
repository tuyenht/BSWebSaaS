<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Tenancy\Models\TenantHistory;
use Illuminate\Support\Facades\DB;

/**
 * Which websites were made to be paid for by themselves (TenantHistory::AWAITS_PAYMENT) and whose latest
 * `plan_changed` row does not say they are back on their customer's plan (TenantHistory::BACK_ON_CUSTOMER_PLAN),
 * as SQL: the one form of that rule, also for a reader outside Tenancy, which does not name Tenancy's models. So
 * a website put back follows its customer until it gets a plan of its own again. A change of the customer's plan
 * names no website: it is no row of one.
 */
final class SitesMadeToBePaid
{
    /** The states of a website that a payment still opens or keeps open; staff stopped any other. */
    public const array PAYABLE = ['provisioning', 'active', 'paused'];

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
            ." and coalesce((select b.meta->>'{$back}' from tenant_history b where b.tenant_id = h.tenant_id and b.id > h.id"
            ." and b.kind = '{$changed}' and b.meta->>'site' = h.meta->>'site' order by b.id desc limit 1), 'false') <> 'true'";
    }

    /** Whether website $siteId is one of those and was asked for as the free trial (TenantHistory::ASKED_AS_TRIAL). */
    public static function askedAsTrial(int $siteId): bool
    {
        return (bool) DB::scalar("select exists (select 1 from sites s join tenant_history t on t.tenant_id = s.tenant_id and t.meta->>'site' = s.ulid::text"
            ." where s.id = ? and t.kind = ? and t.meta->>'".TenantHistory::ASKED_AS_TRIAL."' = 'true' and s.ulid::text in (".self::ulids('s.tenant_id').'))', [$siteId, TenantHistory::KIND_SITE_CREATED]);
    }
}
