<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Actions;

use App\Modules\Shared\Contracts\PausedSiteReopener;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use App\Modules\Tenancy\Support\SitesMadeToBePaid;
use Illuminate\Support\Facades\DB;

/**
 * Put one website on a plan of its own: the plan it pays for (design.md §15.2), written into the website's
 * copy, `sites.plan_id`, which Entitlement reads its features from. The caller is the sales side (Billing,
 * when a website's paid plan starts or changes); a staff change of the customer's plan leaves such a
 * website where it is (ChangeCustomerPlan, through SitePlanHolder). backToCustomer() puts the website back
 * on its customer's plan when the plan it paid for ends, or when staff put back one left on the free plan;
 * toFreePlan() puts it on the free plan when the plan it paid for ends and its customer holds more websites
 * than its limit.
 *
 * The customer row is share-locked first, then the website row for update: a change of the customer's plan
 * holds the customer for update, so the two run one after the other and whichever commits last writes the
 * website's plan last. A real change leaves one `plan_changed` row in the customer's history, naming the
 * website as it is now (ulid and name), in the same transaction, and tells the storefront the website's
 * public pages may show something else (PublicSiteChanged, after the commit; never for a website in the
 * trash). Staying on the same plan changes nothing and records nothing. The row of a website put back on its
 * customer's plan, unless that is a free one, says so (TenantHistory::BACK_ON_CUSTOMER_PLAN): made to be paid for
 * by itself or not, it follows that plan from then on. One made to be paid for by itself whose own plan was the
 * customer's too gets that row as well, from the plan to the same plan: from then on it is the customer's.
 *
 * The free trial's idle pause follows the plan in the same write: a website that comes onto the free plan
 * starts its idle days then (sites.last_admin_seen_at = now), and a website paused as an idle trial that
 * leaves it opens again (PausedSiteReopener, audited). A payment that waited for the website row while the
 * nightly pause held it therefore never leaves a paid website paused.
 *
 * Who may do it, and the reason (at most 500 characters: tenant_history.reason), are the caller's. Runs
 * in the caller's transaction when there is one (its own otherwise); it reads no Billing table.
 */
final readonly class SetSitePlan
{
    /**
     * @param  string  $reason  why, for the customer's history row
     * @param  int|null  $actorUserId  who; null when the platform does it (a payment applied)
     * @return int|null the plan the website carried before
     */
    public function handle(int $siteId, int $planId, string $reason, ?int $actorUserId = null): ?int
    {
        return DB::transaction(fn (): ?int => $this->write($siteId, static fn (Tenant $customer): int => $planId, $reason, $actorUserId));
    }

    /**
     * Put the website back on its customer's plan (read under the customer's lock), as every website of a
     * customer that pays for no plan of its own is.
     *
     * @return int|null the plan the website carried before
     */
    public function backToCustomer(int $siteId, string $reason, ?int $actorUserId = null): ?int
    {
        return DB::transaction(fn (): ?int => $this->write($siteId, static fn (Tenant $customer): ?int => $customer->plan_id, $reason, $actorUserId, toCustomer: true));
    }

    /**
     * Put the website on the free plan, whatever plan its customer has: one its customer has no room for, once
     * nobody pays for it. The customer's plan when that is a free one, else the free plan on sale first; back
     * on the customer's plan while the platform has no free plan at all.
     *
     * @return int|null the plan the website carried before
     */
    public function toFreePlan(int $siteId, string $reason, ?int $actorUserId = null): ?int
    {
        return DB::transaction(fn (): ?int => $this->write($siteId, static function (Tenant $customer): ?int {
            $free = Plan::query()->where('is_free', true)
                ->orderByRaw('id is not distinct from ? desc', [$customer->plan_id])
                ->orderByDesc('is_active')->orderBy('sort_order')->orderBy('id')->value('id');

            return $free === null ? $customer->plan_id : Cast::int($free);
        }, $reason, $actorUserId));
    }

    /**
     * @param  \Closure(Tenant): ?int  $plan  the plan to put the website on, given its customer as locked
     * @param  bool  $toCustomer  whether that is the customer's plan because the website goes back to it
     */
    private function write(int $siteId, \Closure $plan, string $reason, ?int $actorUserId, bool $toCustomer = false): ?int
    {
        $tenantId = Cast::int(Site::query()->withTrashed()->whereKey($siteId)->value('tenant_id'));
        // the customer before the website, as a change of the customer's plan takes them
        $customer = Tenant::query()->withTrashed()->whereKey($tenantId)->sharedLock()->firstOrFail(['id', 'plan_id']);
        $site = Site::query()->withTrashed()->whereKey($siteId)->where('tenant_id', $tenantId)->lockForUpdate()
            ->firstOrFail(['id', 'ulid', 'name', 'tenant_id', 'plan_id', 'status', 'deleted_at']);

        $was = $site->plan_id;
        $to = $plan($customer);
        if ($to === $was && ! ($toCustomer && $to !== null && $this->madeToBePaid($tenantId, $site->ulid))) {
            return $was;
        }

        // the free trial, before and after (the website's plan, else its customer's): a website that has
        // just come onto it starts its idle days now, so one that stopped paying is not paused the next night
        $free = Plan::query()->whereIn('id', array_filter([$was ?? $customer->plan_id, $to ?? $customer->plan_id]))->pluck('is_free', 'id');
        // a customer without a plan gives no id: never a null array key (deprecated on PHP 8.5)
        $isFree = static fn (?int $id): bool => $id !== null && (bool) $free->get($id, false);
        $onTrial = $isFree($to ?? $customer->plan_id);
        $wasOnTrial = $isFree($was ?? $customer->plan_id);
        $back = $toCustomer && ! $onTrial;
        if ($to === $was) {
            if ($back) {
                $this->record($tenantId, $site, $was, $to, $reason, $actorUserId, $back);
            }

            return $was;
        }

        Site::query()->withTrashed()->whereKey($siteId)->toBase()
            ->update(['plan_id' => $to] + ($onTrial && ! $wasOnTrial ? ['last_admin_seen_at' => now()] : []));

        // only a free trial is ever paused: a paused website now off it opens again, audited, same transaction
        if (! $onTrial && $site->status === 'paused' && app()->bound(PausedSiteReopener::class)) {
            app(PausedSiteReopener::class)->reopenSite($siteId);
        }
        $this->record($tenantId, $site, $was, $to, $reason, $actorUserId, $back);

        if ($site->deleted_at === null) {
            event(new PublicSiteChanged($siteId));
        }

        return $was;
    }

    /** Whether the website is still one to be paid for by itself, by the one rule its readers use. */
    private function madeToBePaid(int $tenantId, string $ulid): bool
    {
        return DB::selectOne('select 1 as made where ? in ('.SitesMadeToBePaid::ulids('?').')', [$ulid, $tenantId]) !== null;
    }

    /** The website's row in its customer's history. */
    private function record(int $tenantId, Site $site, ?int $was, ?int $to, string $reason, ?int $actorUserId, bool $back): void
    {
        TenantHistory::query()->create([
            'tenant_id' => $tenantId,
            'kind' => TenantHistory::KIND_PLAN_CHANGED,
            'from_plan_id' => $was,
            'to_plan_id' => $to,
            'reason' => $reason,
            'actor_user_id' => $actorUserId,
            'meta' => ['site' => $site->ulid, 'site_name' => $site->name, ...($back ? [TenantHistory::BACK_ON_CUSTOMER_PLAN => true] : [])],
        ]);
    }
}
