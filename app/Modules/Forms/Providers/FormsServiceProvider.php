<?php

namespace App\Modules\Forms\Providers;

use App\Modules\Forms\Components\FormComponent;
use App\Modules\Forms\Console\CheckLeadFileStorage;
use App\Modules\Forms\Console\PurgeOldLeads;
use App\Modules\Forms\Console\PurgeTrashedLeads;
use App\Modules\Forms\Console\RebuildLeadSearchTermsCommand;
use App\Modules\Forms\Console\ReconcileLeadFiles;
use App\Modules\Forms\Console\ResumeFormDeletesCommand;
use App\Modules\Forms\Console\SweepLeadFiles;
use App\Modules\Forms\Console\SyncContactFieldsCommand;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Models\FormSubmissionFile;
use App\Modules\Forms\Observers\LeadBytesObserver;
use App\Modules\Forms\Policies\FormPolicy;
use App\Modules\Forms\Policies\LeadPolicy;
use App\Modules\Forms\Support\FormAttachments;
use App\Modules\Forms\Support\LeadBytesReconciler;
use App\Modules\Forms\Support\LeadCountsReconciler;
use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Registers the Forms module's data-bound page component ('form') into the shared Section Library,
 * so a Page-JSON page can embed a lead-capture form alongside the theme's static blocks (e.g. the
 * contact form + NAP block on /lien-he), the policy every form write on the «Biểu mẫu» screen asks,
 * and the one erasing a lead asks.
 */
final class FormsServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // remembers the website's answer for one request or job; scoped so it never outlives either
        $this->app->scoped(FormAttachments::class);
        // The leads-per-day totals of "Tổng quan", recounted nightly by counters:reconcile.
        $this->app->tag([LeadCountsReconciler::class], CounterReconciler::TAG);
        // What the leads and their files take of the plan's storage, recounted nightly too.
        $this->app->tag([LeadBytesReconciler::class], CounterReconciler::TAG);
    }

    public function boot(): void
    {
        $this->app->make(ComponentRegistry::class)->register('form', new FormComponent);
        Gate::policy(Form::class, FormPolicy::class);
        Gate::policy(FormSubmission::class, LeadPolicy::class);
        // What the website's leads and their files take of its storage (LeadBytes), counted as they are stored.
        FormSubmission::observe(LeadBytesObserver::class);
        FormSubmissionFile::observe(LeadBytesObserver::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SyncContactFieldsCommand::class, ResumeFormDeletesCommand::class, RebuildLeadSearchTermsCommand::class, PurgeTrashedLeads::class, PurgeOldLeads::class, SweepLeadFiles::class]);
            $this->commands([ReconcileLeadFiles::class, CheckLeadFileStorage::class]);
        }
    }
}
