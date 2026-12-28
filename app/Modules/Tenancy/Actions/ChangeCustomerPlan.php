<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Contracts\PausedSiteReopener;
use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use App\Modules\Tenancy\Support\CustomerPlanChange;
use Illuminate\Support\Facades\DB;

/**
 * Put a customer on a plan, or on none (design.md §15.2). The plan belongs to the customer, so
 * every website of theirs follows; a website's own feature values (`site_features`) stay as they
 * are and keep winning over the plan. One exception: a customer with no plan put on one loses the
 * values its websites were given only to keep what they used before a feature key existed
 * (KeepSiteFeatures::clear, same transaction, one history row each), so the plan bought decides.
 *
 * A plan that is no longer sold cannot be given to a customer who is not already on it. What the
 * customer's websites already have above the new plan's limits stays; only adding more is blocked.
 *
 * Each website of the customer (trashed ones too) keeps a copy of the plan in `sites.plan_id`,
 * written here in the same transaction as the customer's; Entitlement reads a website's features from it.
 * A website that stands apart from the plan the customer leaves (SitePlanHolder::sitesApart()) keeps its own,
 * and the result names it with the reason: one that pays for a plan of its own keeps the plan it pays for;
 * one on the free plan that was made to be paid for by itself, or that the end of its own paid plan left
 * there, stays on it (and paused, when it is), or it would get the customer's paid plan, and be opened,
 * without paying. Its plan is SetSitePlan's to write. Every other website follows at once, one with an
 * order still to be paid included.
 *
 * The free trial's idle pause follows the plan in the same transaction: moving the customer onto the free
 * plan starts the idle days of each website that comes onto it (sites.last_admin_seen_at = now), and
 * moving it off opens again its websites paused as idle trials (PausedSiteReopener, audited).
 *
 * A real change leaves a `plan_changed` row in the customer's history (tenant_history) in the same
 * transaction, so the plan and its history never disagree; staying on the same plan changes
 * nothing and records nothing. The customer row is locked before its plan is read, so two changes
 * at once each record the plan the other left.
 *
 * Who may change a customer's plan, and checking the reason (at most 500 characters), are the
 * caller's; so is the audit entry, which the caller skips when the plan it was on is the one
 * asked for (nothing changed, nothing to record).
 */
final readonly class ChangeCustomerPlan
{
    /**
     * @param  string  $reason  why, as staff gave it; the history row keeps it
     * @param  int|null  $actorUserId  who made the change; null from the console
     * @return CustomerPlanChange the plan the customer was on, and the websites left on their own
     *
     * @throws PlanChangeRejectedException plan_not_sold
     */
    public function handle(Tenant $customer, ?Plan $plan, string $reason, ?int $actorUserId = null): CustomerPlanChange
    {
        $to = $plan?->id;

        $change = DB::transaction(function () use ($customer, $plan, $to, $reason, $actorUserId): CustomerPlanChange {
            $locked = Tenant::query()->withTrashed()->whereKey($customer->id)->lockForUpdate()->firstOrFail(['id', 'plan_id']);
            $was = $locked->plan_id;

            if ($plan !== null && ! $plan->is_active && $to !== $was) {
                throw new PlanChangeRejectedException('plan_not_sold');
            }

            if ($to === $was) {
                return new CustomerPlanChange($was);
            }

            // the customer's websites locked in id order before any of them is written, the order the
            // nightly idle pause locks its batch in, so the two wait on each other instead of deadlocking;
            // no key update, as the UPDATEs below take: FOR UPDATE would also hold back every insert keyed on a website
            Site::query()->withTrashed()->where('tenant_id', $customer->id)->orderBy('id')->lock('for no key update')->pluck('id');

            // read under the customer's lock: a payment putting a plan on a website waits for it (SetSitePlan)
            // and before the customer's plan is written: which websites stand apart is told from the plan it leaves
            ['paid' => $paid, 'free' => $onFree] = app()->bound(SitePlanHolder::class)
                ? app(SitePlanHolder::class)->sitesApart($customer->id)
                : ['paid' => [], 'free' => []];
            $apart = [...$paid, ...$onFree];

            // a website coming onto the free trial starts its idle days now (read before its plan is
            // written: the plan it carried, else the customer's old one, was not the free one)
            $toTrial = $to !== null && (bool) Plan::query()->whereKey($to)->value('is_free');
            if ($toTrial) {
                Site::query()->withTrashed()->where('tenant_id', $customer->id)->whereNotIn('id', $apart)
                    ->whereRaw('not coalesce((select p.is_free from plans p where p.id = coalesce(sites.plan_id, ?)), false)', [$was])
                    ->toBase()->update(['last_admin_seen_at' => now()]);
            }

            Tenant::query()->withTrashed()->whereKey($customer->id)->update(['plan_id' => $to]);
            // every website of the customer, trashed ones too, carries its plan: same transaction, so
            // the two never disagree (the websites' own updated_at is left as it was); a website standing
            // apart keeps its own
            Site::query()->withTrashed()->where('tenant_id', $customer->id)->whereNotIn('id', $apart)->toBase()->update(['plan_id' => $to]);

            TenantHistory::query()->create([
                'tenant_id' => $customer->id,
                'kind' => TenantHistory::KIND_PLAN_CHANGED,
                'from_plan_id' => $was,
                'to_plan_id' => $to,
                'reason' => $reason,
                'actor_user_id' => $actorUserId,
            ]);

            // only a free trial is ever paused: a paused website of the customer now off it opens again (audited);
            // one that stands apart on the free plan is still on it, so it stays paused
            if (! $toTrial && app()->bound(PausedSiteReopener::class)) {
                app(PausedSiteReopener::class)->reopenCustomerSites($customer->id);
            }

            // the values kept while the customer had no plan give way to the plan now bought
            if ($was === null) {
                app(KeepSiteFeatures::class)->clear($customer->id, $actorUserId);
            }

            // what the customer's websites may show follows the plan; a website that kept its own shows the same
            foreach (Site::query()->where('tenant_id', $customer->id)->whereNotIn('id', $apart)->orderBy('id')->pluck('id') as $siteId) {
                event(new PublicSiteChanged(Cast::int($siteId)));
            }

            return new CustomerPlanChange($was, self::ulids($paid), self::ulids($onFree));
        });

        $customer->forceFill(['plan_id' => $to])->syncOriginalAttribute('plan_id');

        return $change;
    }

    /**
     * @param  list<int>  $siteIds
     * @return list<string> their references, ascending by website; no query for none
     */
    private static function ulids(array $siteIds): array
    {
        return $siteIds === [] ? [] : array_values(array_map(static fn (mixed $ulid): string => Cast::string($ulid),
            Site::query()->withTrashed()->whereIn('id', $siteIds)->orderBy('id')->pluck('ulid')->all()));
    }
}
