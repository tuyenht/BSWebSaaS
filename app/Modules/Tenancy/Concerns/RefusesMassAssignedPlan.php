<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Concerns;

use Illuminate\Database\Eloquent\MassAssignmentException;

/**
 * A customer's plan (tenants.plan_id) and its websites' copy of it (sites.plan_id) must never
 * disagree, except for a website paying for a plan of its own or left on the free plan until it is paid
 * for (SitePlanHolder::sitesApart()), so only ChangeCustomerPlan, SetSitePlan, ProvisionSite and `tenancy:backfill-site-plans` write them,
 * with forceFill/forceCreate or a query-builder update (tests/Arch/SitePlanWriterTest.php holds that
 * list). Mass assignment (create, fill, update, firstOrCreate… with `plan_id` in the array) is refused
 * outright rather than dropped in silence, so validated input can never carry a plan in, and a writer
 * that forgets the rule fails at once.
 */
trait RefusesMassAssignedPlan
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return $this
     *
     * @throws MassAssignmentException
     */
    #[\Override]
    public function fill(array $attributes)
    {
        if (! static::isUnguarded()) {
            foreach (array_keys($attributes) as $key) {
                if (strcasecmp((string) $key, 'plan_id') === 0) {
                    throw new MassAssignmentException(sprintf(
                        '[plan_id] on [%s] is written only by ChangeCustomerPlan, SetSitePlan, ProvisionSite and tenancy:backfill-site-plans (forceFill or a query-builder update), never by mass assignment.',
                        static::class,
                    ));
                }
            }
        }

        return parent::fill($attributes);
    }
}
