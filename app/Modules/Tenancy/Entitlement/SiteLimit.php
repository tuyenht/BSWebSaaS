<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Entitlement;

use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Eloquent\Builder;

/**
 * The customer-wide website limit (`sites.max`, the customer's plan) and what counts toward it: every
 * website not in the trash, whatever its status, except one paid up or waiting for its first payment
 * (SitePlanHolder::unsubscribedSiteCount()). Such a website is not one of the trial websites the limit is
 * about; one past due counts (it stopped paying), and once a plan ends unpaid or stops the website counts
 * again (and Billing decides whether it may stay open as a trial). The one rule for ProvisionSite (which holds it under the customer's row
 * lock) and for every screen that shows the usage.
 *
 * Without Billing (SitePlanHolder unbound) every website not in the trash counts.
 */
final readonly class SiteLimit
{
    public const string KEY = 'sites.max';

    public function __construct(private Entitlement $entitlement) {}

    /**
     * How many of the customer's websites count toward its limit; one query. $exceptSiteId: that website
     * left out; $openOnly: the customer's trial websites open now, as Billing's trial guard counts them:
     * the paused ones left out too, and the suspended ones that open only by the trial's rules.
     */
    public function counted(int $customerId, ?int $exceptSiteId = null, bool $openOnly = false): int
    {
        if (app()->bound(SitePlanHolder::class)) {
            return app(SitePlanHolder::class)->unsubscribedSiteCount($customerId, $exceptSiteId, $openOnly);
        }

        return Site::query()->where('tenant_id', $customerId)
            ->when($exceptSiteId !== null, static fn (Builder $q): Builder => $q->whereKeyNot($exceptSiteId))
            ->when($openOnly, static fn (Builder $q): Builder => $q->where('status', '<>', 'paused'))
            ->count();
    }

    /** Whether a website of the customer waits for its first payment: a customer has one at a time. */
    public function hasAwaiting(int $customerId): bool
    {
        return app()->bound(SitePlanHolder::class) && app(SitePlanHolder::class)->hasAwaitingSite($customerId);
    }

    /**
     * Whether the customer may be given a website that waits for its first payment. Once its order is open
     * such a website is not counted (counted()); from when it is made until then it takes the one place past
     * the limit. That place stays taken while a website whose order was never opened, or ran out unpaid, is
     * kept: a customer never holds more than one website past its limit without paying. Asked with
     * hasAwaiting() under the customer's row lock (ProvisionSite); without Billing nothing waits for a
     * payment, and the limit holds as it is.
     */
    public function roomForAwaiting(int $customerId): bool
    {
        $place = app()->bound(SitePlanHolder::class) ? 1 : 0;

        return $this->counted($customerId) < $this->max($customerId) + $place;
    }

    /** The customer's limit, as its plan grants it. */
    public function max(int $customerId): int
    {
        return (int) $this->entitlement->tenantFeatureValue($customerId, self::KEY);
    }
}
