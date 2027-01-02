<?php

declare(strict_types=1);

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\SuspendSite;
use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Support\SitesMadeToBePaid;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The websites that stand apart from their customer's plan (sitesApart(): paying for their own, PAID, or
 * left on the free plan), and how many count toward its limit (all but those paid up or waiting for a first
 * payment, OUTSIDE_LIMIT; the trial guard leaves out only those paid up, OUTSIDE_TRIAL_GUARD)
 * (SitePlanHolder). held() is the one SQL form of holding a plan subscription, which TrialSiteGuard reads
 * too. Read without a lock in the caller's transaction: the customer's plan change holds the customer row,
 * and what puts a website on or off a plan of its own goes through SetSitePlan, which waits for that row, so
 * whichever commits last writes the website's plan last.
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

    public function sitesApart(int $customerId): array
    {
        return self::apart('s.tenant_id = ?', [$customerId]);
    }

    public function sitesApartBetween(int $fromSiteId, int $toSiteId): array
    {
        return self::apart('s.id between ? and ?', [$fromSiteId, $toSiteId]);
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
            .($openOnly ? " and s.status <> 'paused' and not ".self::judgedOnOpening() : '')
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

    /**
     * Whether staff opening the website of the `sites` row named s ask the trial's rules first
     * (TrialSiteGuard::judgeSuspended()), as SQL: it is suspended, on the free plan with no plan of its own paid
     * for, and a plan of its own ended while it was suspended, or the suspension is not on record. Until it opens
     * it takes no place among the customer's open trials, as a paused one takes none: two such websites would
     * otherwise each keep the other closed.
     *
     * A plan counts as ended meanwhile from a minute before the suspension: what ended it and what suspended it
     * are two transactions, each writing the moment it began, and one may have waited for the other.
     */
    public static function judgedOnOpening(): string
    {
        return "(s.status = 'suspended' and ".TrialRules::ON_FREE_PLAN.' and not '.self::held('s', self::PAID)
            ." and exists (select 1 from subscriptions x where x.site_id = s.id and x.kind = 'plan' and x.status in ('cancelled', 'expired')"
            ." and x.updated_at >= coalesce((select max(a.created_at) from audit_logs a where a.site_id = s.id and a.action = '".SuspendSite::SUSPENDED."') - interval '1 minute', '-infinity')))";
    }

    /**
     * The rule of sitesApart() over the `sites` rows (named s) that $which takes. How a website was made is
     * read once, and only for the customers it can matter for: those on a free plan with a website on it.
     *
     * @param  literal-string  $which
     * @param  list<int>  $bindings
     * @return array{paid: list<int>, free: list<int>}
     */
    private static function apart(string $which, array $bindings): array
    {
        $paid = self::held('s', self::PAID);
        $madeToBePaid = SitesMadeToBePaid::ulids('select f.tenant_id from w f where f.customer_on_free and not f.paid');
        $apart = ['paid' => [], 'free' => []];
        foreach (DB::select(<<<SQL
            with w as materialized (
                select s.id, s.tenant_id, s.ulid::text as ulid, {$paid} as paid,
                    exists (select 1 from plans p where p.id = t.plan_id and p.is_free) as customer_on_free
                from sites s join tenants t on t.id = s.tenant_id
                where {$which} and ({$paid} or exists (select 1 from plans p where p.id = s.plan_id and p.is_free))
            )
            select w.id, w.paid from w
            where w.paid or not w.customer_on_free or w.ulid in ({$madeToBePaid})
            order by w.id
            SQL, $bindings) as $row) {
            if ($row instanceof stdClass) {
                $apart[Cast::bool($row->paid) ? 'paid' : 'free'][] = Cast::int($row->id);
            }
        }

        return $apart;
    }
}
