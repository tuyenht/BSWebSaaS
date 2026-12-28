<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Actions\ReopenPaidSites;
use App\Modules\Billing\Console\CheckTrialClaimKeys;
use App\Modules\Billing\Console\ExpireBillingCommand;
use App\Modules\Billing\Console\FillCatalogDefaults;
use App\Modules\Billing\Console\FillPriceTiers;
use App\Modules\Billing\Console\IssueRequestedInvoices;
use App\Modules\Billing\Console\KeepExistingFeatures;
use App\Modules\Billing\Console\MoveGiftLanguages;
use App\Modules\Billing\Console\PauseIdleTrials;
use App\Modules\Billing\Console\ReconcileItemCounters;
use App\Modules\Billing\Console\ReconcilePromotions;
use App\Modules\Billing\Console\RederivePlans;
use App\Modules\Billing\Console\RenewSubscriptions;
use App\Modules\Billing\Console\RollPeriods;
use App\Modules\Billing\Console\SetAiCosting;
use App\Modules\Billing\Console\SetSeller;
use App\Modules\Billing\Console\SetTransferAccount;
use App\Modules\Billing\Events\CheckoutPaid;
use App\Modules\Billing\Gateways\SelfGateway;
use App\Modules\Billing\Issuers\ManualBkavIssuer;
use App\Modules\Billing\Listeners\IssueOriginalInvoice;
use App\Modules\Billing\Listeners\KeepPlanItemInStep;
use App\Modules\Billing\Models\Promotion;
use App\Modules\Billing\Policies\CustomerBillingPolicy;
use App\Modules\Billing\Policies\PromotionPolicy;
use App\Modules\Billing\Support\CustomerBilling;
use App\Modules\Billing\Support\PaidSitePlans;
use App\Modules\Shared\Contracts\BillingGateway;
use App\Modules\Shared\Contracts\EInvoiceIssuer;
use App\Modules\Shared\Contracts\PausedSiteReopener;
use App\Modules\Shared\Contracts\SitePlanHolder;
use App\Modules\Tenancy\Events\PlanGrantsSaved;
use App\Modules\Tenancy\Events\PlanSaved;
use App\Modules\Tenancy\Events\PlansReordered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * The sales catalog (billing-pricing-spec): keeps each plan's sales item in step with the plan, inside
 * the plan's own transaction, and registers the nightly recount of the catalog's customer counters and the
 * release commands that keep existing customers' features and re-derive the composed plans. Binds phase 1's
 * payment gateway (bank transfer / VietQR, confirmed by staff) and e-invoice issuer (Bkav, by hand), and
 * answers Tenancy which websites stand apart from their customer's plan (SitePlanHolder) and opens again a paused website that left the free plan
 * (PausedSiteReopener); all hold no state. Registers the staff commands that set the account receiving the transfers and the AI
 * costing of custom plans, and the release one-off that fills the catalog values custom-plan quotes need.
 * A website's own read of what it pays (CustomerBilling) goes through CustomerBillingPolicy; the platform's promotions go
 * through PromotionPolicy. Once a payment is applied
 * (CheckoutPaid) the issuer is asked for its original invoice; the `billing:issue-invoices` sweep asks again for every
 * original still requested.
 */
final class BillingServiceProvider extends ServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        BillingGateway::class => SelfGateway::class,
        EInvoiceIssuer::class => ManualBkavIssuer::class,
        SitePlanHolder::class => PaidSitePlans::class,
        PausedSiteReopener::class => ReopenPaidSites::class,
    ];

    public function boot(): void
    {
        Event::listen(PlanSaved::class, [KeepPlanItemInStep::class, 'saved']);
        Event::listen(PlansReordered::class, [KeepPlanItemInStep::class, 'reordered']);
        Event::listen(PlanGrantsSaved::class, [KeepPlanItemInStep::class, 'grantsSaved']);
        Event::listen(CheckoutPaid::class, IssueOriginalInvoice::class);
        Gate::policy(CustomerBilling::class, CustomerBillingPolicy::class);
        Gate::policy(Promotion::class, PromotionPolicy::class);

        if ($this->app->runningInConsole()) {
            $this->commands([PauseIdleTrials::class]);
            $this->commands([ReconcileItemCounters::class, KeepExistingFeatures::class, RederivePlans::class, SetTransferAccount::class, SetSeller::class,
                SetAiCosting::class, FillCatalogDefaults::class, FillPriceTiers::class, MoveGiftLanguages::class, IssueRequestedInvoices::class]);
            $this->commands([RenewSubscriptions::class, RollPeriods::class, ExpireBillingCommand::class, CheckTrialClaimKeys::class, ReconcilePromotions::class]);
        }
    }
}
