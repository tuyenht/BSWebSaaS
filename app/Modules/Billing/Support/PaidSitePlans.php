<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The websites of a customer with a plan subscription active or past due (PAID), and how many count
 * toward its limit (all but those paid up or waiting for a first payment, OUTSIDE_LIMIT; the trial guard
 * leaves out only those paid up, OUTSIDE_TRIAL_GUARD) (SitePlanHolder). held() is the one SQL form of
 * these rules, which TrialSiteGuard reads too. Read without a lock in the caller's transaction: the
 * customer's plan change holds the customer row, and the payment that starts a website's plan puts the
 * plan on the website through SetSitePlan, which waits for that row, so whichever commits last writes the
 * website's plan last.
 */
final class PaidSitePlans implements SitePlanHolder
{
    /** A plan the website pays for now. */
    public const array PAID = ['active', 'past_due'];

    /** A plan subscription that has not ended: paid for, or waiting for its first payment. */
    public const array LIVE = ['pending', 'active', 'past_due'];

    /**
     * The websites `sites.max` leaves out: one paid up, or one waiting for its first payment (which ends
     * unpaid within ExpireBilling's bound). One that stopped paying (past due, until it is
     * paid or RollPeriod ends it) counts.
     */
    public const array OUTSIDE_LIMIT = ['pending', 'active'];

    /**
     * The other websites the trial guard leaves out when it judges a website falling back or reopening:
     * only one paid up. One waiting for a payment takes the trial's place there, or an order moved from
     * one website to the other each time it runs out would keep both open without paying.
     */
    public const array OUTSIDE_TRIAL_GUARD = ['active'];

    public function paidSiteIds(int $customerId): array
    {
        return self::ids(DB::table('subscriptions')->where('tenant_id', $customerId)->whereNotNull('site_id'));
    }

    public function paidSiteIdsBetween(int $fromSiteId, int $toSiteId): array
    {
        return self::ids(DB::table('subscriptions')->whereBetween('site_id', [$fromSiteId, $toSiteId]));
    }

    public function waitingSiteIds(int $customerId): array
    {
        return self::ids(self::carryingAPlan(DB::table('subscriptions')->where('tenant_id', $customerId)), ['pending']);
    }

    public function waitingSiteIdsBetween(int $fromSiteId, int $toSiteId): array
    {
        return self::ids(self::carryingAPlan(DB::table('subscriptions')->whereBetween('site_id', [$fromSiteId, $toSiteId])), ['pending']);
    }

    /** Whether website $siteId ever had a plan of its own paid for: a first order paid, or a period begun. */
    public static function everPaid(int $siteId): bool
    {
        return (bool) DB::scalar(<<<'SQL'
            select exists (select 1 from billing_checkouts c where c.site_id = ? and c.purpose = 'new' and c.status = 'paid')
                or exists (select 1 from subscriptions x where x.site_id = ? and x.kind = 'plan'
                    and (x.status in ('active', 'past_due') or x.current_period_start is not null))
            SQL, [$siteId, $siteId]);
    }

    public function unsubscribedSiteCount(int $customerId, ?int $exceptSiteId = null, bool $openOnly = false): int
    {
        return Cast::int(DB::scalar(
            'select count(*) from "sites" s where s.tenant_id = ? and s.deleted_at is null'
            .($exceptSiteId === null ? '' : ' and s.id <> ?')
            .($openOnly ? " and s.status <> 'paused'" : '')
            .' and not '.self::held('s', $openOnly ? self::OUTSIDE_TRIAL_GUARD : self::OUTSIDE_LIMIT),
            $exceptSiteId === null ? [$customerId] : [$customerId, $exceptSiteId],
        ));
    }

    public function hasAwaitingSite(int $customerId): bool
    {
        return DB::table('subscriptions')->where('tenant_id', $customerId)->where('kind', 'plan')->where('status', 'pending')->exists();
    }

    /**
     * Whether the website of the `sites` row named $site holds a plan subscription in $statuses (one of
     * the lists above), as SQL; read through the subscriptions' website index.
     *
     * @param  list<string>  $statuses
     */
    public static function held(string $site, array $statuses): string
    {
        $in = implode(', ', array_map(static fn (string $status): string => "'".$status."'", array_intersect($statuses, self::LIVE)));

        return "exists (select 1 from subscriptions x where x.site_id = {$site}.id and x.kind = 'plan' and x.status in ({$in}))";
    }

    private static function carryingAPlan(Builder $subscriptions): Builder
    {
        return $subscriptions->whereExists(static fn (Builder $site): Builder => $site->from('sites')
            ->whereColumn('sites.id', 'subscriptions.site_id')->whereNotNull('sites.plan_id'));
    }

    /**
     * @param  list<string>  $statuses
     * @return list<int> the websites of $subscriptions' plan subscriptions in $statuses (paid for now), ascending
     */
    private static function ids(Builder $subscriptions, array $statuses = self::PAID): array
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
