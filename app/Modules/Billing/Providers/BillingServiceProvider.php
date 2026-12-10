<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Console\KeepExistingFeatures;
use App\Modules\Billing\Console\ReconcileItemCounters;
use App\Modules\Billing\Console\RederivePlans;
use App\Modules\Billing\Listeners\KeepPlanItemInStep;
use App\Modules\Tenancy\Events\PlanGrantsSaved;
use App\Modules\Tenancy\Events\PlanSaved;
use App\Modules\Tenancy\Events\PlansReordered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The sales catalog (billing-pricing-spec): keeps each plan's sales item in step with the plan, inside
 * the plan's own transaction, and registers the nightly recount of the catalog's customer counters and the
 * release commands that keep existing customers' features and re-derive the composed plans.
 */
final class BillingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(PlanSaved::class, [KeepPlanItemInStep::class, 'saved']);
        Event::listen(PlansReordered::class, [KeepPlanItemInStep::class, 'reordered']);
        Event::listen(PlanGrantsSaved::class, [KeepPlanItemInStep::class, 'grantsSaved']);

        if ($this->app->runningInConsole()) {
            $this->commands([ReconcileItemCounters::class, KeepExistingFeatures::class, RederivePlans::class]);
        }
    }
}
