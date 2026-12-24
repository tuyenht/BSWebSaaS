<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Plans\PlanCatalog;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Billing\Support\Promotions;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Actions\ChangeCustomerPlan;
use App\Modules\Tenancy\Actions\ReorderPlans;
use App\Modules\Tenancy\Actions\SavePlan;
use App\Modules\Tenancy\Actions\SetPlanFeatures;
use App\Modules\Tenancy\Exceptions\FeatureChangeRejectedException;
use App\Modules\Tenancy\Exceptions\PlanChangeRejectedException;
use App\Modules\Tenancy\Models\Plan;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Models\TenantHistory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Who may edit the plan catalog and move a customer between plans, and the trail each change
 * leaves (design.md §15.2) — the one entry point for the platform console. Platform staff holding
 * `platform.billing.manage` only: the catalog is global, so nothing in the database stops a write
 * from the wrong hands — this gate does.
 *
 * The rules of each change live in the Tenancy actions this calls; a refused change throws their
 * exception and leaves no trail.
 */
final readonly class PlatformPlans
{
    public function __construct(private PlatformAccess $platform) {}

    /**
     * @throws AuthorizationException
     * @throws PlanChangeRejectedException name_required
     */
    public function create(User $actor, string $name, bool $isActive = true): Plan
    {
        $this->authorize($actor);

        $plan = app(SavePlan::class)->handle(null, $name, $isActive);
        $this->audit($actor, 'tenancy.plan.created', ['plan' => $plan->key, 'name' => $plan->name, 'sold' => $plan->is_active]);

        return $plan;
    }

    /**
     * @throws AuthorizationException
     * @throws PlanChangeRejectedException name_required
     */
    public function update(User $actor, Plan $plan, string $name, bool $isActive): Plan
    {
        $this->authorize($actor);

        $plan = app(SavePlan::class)->handle($plan, $name, $isActive);
        $this->audit($actor, 'tenancy.plan.updated', ['plan' => $plan->key, 'name' => $plan->name, 'sold' => $plan->is_active]);

        return $plan;
    }

    /**
     * @param  array<string, bool|int>  $features  the whole table: a feature left out is no longer granted
     *
     * @throws AuthorizationException
     * @throws FeatureChangeRejectedException unknown_feature · wrong_kind
     */
    public function setFeatures(User $actor, Plan $plan, array $features): void
    {
        $this->authorize($actor);

        app(SetPlanFeatures::class)->handle($plan, $features);
        $this->audit($actor, 'tenancy.plan.features_changed', ['plan' => $plan->key, 'features' => $features]);
    }

    /**
     * @param  list<int>  $planIds  every plan id, first to last
     *
     * @throws AuthorizationException
     * @throws PlanChangeRejectedException not_all_plans
     */
    public function reorder(User $actor, array $planIds): void
    {
        $this->authorize($actor);

        app(ReorderPlans::class)->handle($planIds);
        $this->audit($actor, 'tenancy.plan.reordered', ['order' => $planIds]);
    }

    /**
     * A new plan granting what $plan grants. It is not on sale until someone decides so.
     *
     * @throws AuthorizationException
     * @throws PlanChangeRejectedException name_required
     */
    public function duplicate(User $actor, Plan $plan, string $name): Plan
    {
        $this->authorize($actor);

        $copy = DB::transaction(function () use ($plan, $name): Plan {
            $copy = app(SavePlan::class)->handle(null, $name, false);

            // what staff set: an internal value is the catalog's, never copied (the copy is set by hand)
            /** @var array<string, bool|int> $grants */
            $grants = PlanCatalog::grantsOf($plan);
            app(SetPlanFeatures::class)->handle($copy, $grants);

            return $copy;
        });

        $this->audit($actor, 'tenancy.plan.duplicated', ['plan' => $copy->key, 'from' => $plan->key]);

        return $copy;
    }

    /**
     * Take back a plan nobody has had: the "Hoàn tác" right after "Thêm gói" or "Nhân bản". Plans
     * are never deleted otherwise (a plan no longer wanted stops being sold), so this refuses a plan
     * that is or was on sale, one a customer or a website is on (removed ones included), and one the
     * customers' plan history names. It also refuses a plan whose name or feature table is no longer
     * as the add or copy left it ($asLeft: name, features), so an edit made meanwhile is never
     * thrown away. The plan row stays locked from the check to the delete, so nobody can be put on
     * it meanwhile.
     *
     * @param  array<array-key, mixed>  $asLeft
     *
     * @throws AuthorizationException
     * @throws PlanChangeRejectedException plan_in_use · plan_changed
     */
    public function discardCopy(User $actor, Plan $plan, array $asLeft): void
    {
        $this->authorize($actor);

        $gone = DB::transaction(function () use ($plan, $asLeft): ?string {
            $locked = Plan::query()->whereKey($plan->id)->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }

            // wider than the customers counted on the plan (PlanCatalog): a removed customer or website can come
            // back, and its row still names the plan
            $used = $locked->is_active
                || (Cast::arr($locked->meta)['sold_once'] ?? false) === true
                || Tenant::withTrashed()->where('plan_id', $locked->id)->exists()
                || Site::withTrashed()->where('plan_id', $locked->id)->exists()
                || TenantHistory::query()->where('from_plan_id', $locked->id)->exists()
                || TenantHistory::query()->where('to_plan_id', $locked->id)->exists();
            if ($used) {
                throw new PlanChangeRejectedException('plan_in_use');
            }
            if (! array_key_exists('name', $asLeft) || ! array_key_exists('features', $asLeft) || $locked->name !== $asLeft['name']
                || ! PlanCatalog::sameGrants(PlanCatalog::grantsOf($locked), Cast::arr($asLeft['features'] ?? null))) {
                throw new PlanChangeRejectedException('plan_changed');
            }
            $name = $locked->name;
            // the bare sales item the catalog made for the copy goes with it; one with a price or cost, or named
            // by a promotion, is in use, and so is the custom plan's (the catalog's own row, never a copy)
            $item = DB::table('billing_items')->where('plan_id', $locked->id)->lockForUpdate()->first(['id', 'is_composition']);
            if ($item !== null && ((bool) $item->is_composition || DB::table('billing_item_prices')->where('item_id', $item->id)->exists()
                || DB::table('billing_item_costs')->where('item_id', $item->id)->exists() || Promotions::namesItem(Cast::int($item->id)))) {
                throw new PlanChangeRejectedException('plan_in_use');
            }
            DB::table('billing_items')->where('plan_id', $locked->id)->delete();

            return $locked->delete() ? $name : null;
        });

        if ($gone === null) {
            return;
        }

        $this->audit($actor, 'tenancy.plan.discarded', ['plan' => $plan->key, 'name' => $gone]);
    }

    /**
     * Put a customer on a plan, or on none. The reason (at most 500 characters) goes on record, in
     * the customer's history and the audit trail: it is the only trace of why a customer's websites
     * gained or lost what they may do.
     *
     * @throws AuthorizationException
     * @throws PlanChangeRejectedException reason_required · plan_not_sold
     */
    public function changeCustomerPlan(User $actor, Tenant $customer, ?Plan $plan, string $reason): void
    {
        $this->authorize($actor);

        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new PlanChangeRejectedException('reason_required');
        }

        $change = app(ChangeCustomerPlan::class)->handle($customer, $plan, $reason, Cast::int($actor->getKey()));
        $was = $change->was;
        if ($was === $plan?->id) {
            return;
        }

        // the websites paying for a plan of their own kept it, those nobody pays for stayed on the free one:
        // the trail names both
        $this->audit($actor, 'tenancy.customer.plan_changed', array_filter([
            'customer' => $customer->ulid,
            'from' => $was === null ? null : Plan::query()->whereKey($was)->value('key'),
            'to' => $plan?->key,
            'reason' => $reason,
            'kept_sites' => $change->keptSites === [] ? null : $change->keptSites,
            'free_sites' => $change->freeSites === [] ? null : $change->freeSites,
        ], fn (mixed $v): bool => $v !== null));
    }

    /**
     * Switch the upgrade invitation on or off for the whole platform (see UpgradeInvitation).
     *
     * @throws AuthorizationException
     */
    public function setUpgradeInvitation(User $actor, bool $on): void
    {
        $this->authorize($actor);

        $switch = app(UpgradeInvitation::class);
        if ($switch->isOn() === $on) {
            return;
        }

        $switch->set($on);
        $this->audit($actor, 'tenancy.plan.upgrade_invitation_changed', ['on' => $on]);
    }

    /** @throws AuthorizationException */
    private function authorize(User $actor): void
    {
        if (! $this->platform->isSuperAdmin($actor) && ! $this->platform->can($actor, 'platform.billing.manage')) {
            throw new AuthorizationException;
        }
    }

    /** @param  array<string, mixed>  $meta */
    private function audit(User $actor, string $action, array $meta): void
    {
        Audit::record($action, [
            'actor_id' => Cast::int($actor->getKey()),
            'actor_label' => $actor->email,
            'meta' => $meta,
        ]);
    }
}
