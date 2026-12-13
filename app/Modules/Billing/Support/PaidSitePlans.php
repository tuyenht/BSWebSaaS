<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The websites of a customer with a plan subscription active or past due, or (subscribedSiteIds) pending,
 * active or past due (SitePlanHolder). Read without a
 * lock in the caller's transaction: the customer's plan change holds the customer row, and the payment
 * that starts a website's plan puts the plan on the website through SetSitePlan, which waits for that
 * row, so whichever commits last writes the website's plan last.
 */
final class PaidSitePlans implements SitePlanHolder
{
    public function paidSiteIds(int $customerId): array
    {
        return self::ids(DB::table('subscriptions')->where('tenant_id', $customerId)->whereNotNull('site_id'));
    }

    public function paidSiteIdsBetween(int $fromSiteId, int $toSiteId): array
    {
        return self::ids(DB::table('subscriptions')->whereBetween('site_id', [$fromSiteId, $toSiteId]));
    }

    public function subscribedSiteIds(int $customerId): array
    {
        return self::ids(DB::table('subscriptions')->where('tenant_id', $customerId)->whereNotNull('site_id'), ['pending', 'active', 'past_due']);
    }

    /**
     * @param  list<string>  $statuses
     * @return list<int> the websites of $subscriptions' plan subscriptions in $statuses, ascending
     */
    private static function ids(Builder $subscriptions, array $statuses = ['active', 'past_due']): array
    {
        return array_values(array_map(static fn (mixed $id): int => Cast::int($id), $subscriptions
            ->where('kind', 'plan')
            ->whereIn('status', $statuses)
            ->orderBy('site_id')
            ->distinct()
            ->pluck('site_id')
            ->all()));
    }
}
