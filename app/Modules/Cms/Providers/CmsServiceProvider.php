<?php

namespace App\Modules\Cms\Providers;

use App\Modules\Cms\Components\EntryGridComponent;
use App\Modules\Cms\Components\LatestPostsComponent;
use App\Modules\Cms\Console\BlockCategoryKeys;
use App\Modules\Cms\Console\CountPublishBlocked;
use App\Modules\Cms\Console\CountWrongTemplates;
use App\Modules\Cms\Console\FillMissingUlids;
use App\Modules\Cms\Console\FlushEntryViews;
use App\Modules\Cms\Console\OpenDocumentLibraries;
use App\Modules\Cms\Console\OpenLegalDocumentSections;
use App\Modules\Cms\Console\PruneEntryRevisions;
use App\Modules\Cms\Console\PublishDueEntries;
use App\Modules\Cms\Console\PurgeEditSessions;
use App\Modules\Cms\Console\PurgeTrashedEntries;
use App\Modules\Cms\Console\PurgeTrashedMenuItems;
use App\Modules\Cms\Console\PurgeTrashedRedirects;
use App\Modules\Cms\Console\RebuildTaxonomyPaths;
use App\Modules\Cms\Console\ReconcileCategoryCounts;
use App\Modules\Cms\Console\ReconcileCategoryPublicCounts;
use App\Modules\Cms\Console\ReconcileFormPlacements;
use App\Modules\Cms\Console\ResanitizePageBodies;
use App\Modules\Cms\Console\RetirePrivateEntryStatus;
use App\Modules\Cms\Console\SnapshotPublishedEntries;
use App\Modules\Cms\Console\UnpublishDueEntries;
use App\Modules\Cms\Events\EntryPublished;
use App\Modules\Cms\Jobs\PlaceNewForm;
use App\Modules\Cms\Listeners\AddPublishedPageToMenu;
use App\Modules\Cms\Listeners\CopyInvitationCategoryScopes;
use App\Modules\Cms\Listeners\ForgetMemberCategoryScopes;
use App\Modules\Cms\Listeners\KeepCustomRolesWithinCategoryScope;
use App\Modules\Cms\Listeners\OpenSectionsOnFeatureOn;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Models\Menu;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Navigation\MenuTargets;
use App\Modules\Cms\Navigation\SpecialLinks;
use App\Modules\Cms\Observers\ContentBlockObserver;
use App\Modules\Cms\Observers\EntryBytesObserver;
use App\Modules\Cms\Observers\EntryCountsObserver;
use App\Modules\Cms\Observers\EntryObserver;
use App\Modules\Cms\Observers\EntryTranslationCountsObserver;
use App\Modules\Cms\Observers\TaxonomyObserver;
use App\Modules\Cms\Policies\ContentBlockPolicy;
use App\Modules\Cms\Policies\EntryPolicy;
use App\Modules\Cms\Policies\MenuPolicy;
use App\Modules\Cms\Policies\RedirectPolicy;
use App\Modules\Cms\Policies\TaxonomyPolicy;
use App\Modules\Cms\Routing\CategoryDependents;
use App\Modules\Cms\Routing\EntryPageLinks;
use App\Modules\Cms\Routing\PermalinkKinds;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\ActorCapacities;
use App\Modules\Cms\Support\CategoryItemCounts;
use App\Modules\Cms\Support\CategoryPublicCounts;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EditPresence;
use App\Modules\Cms\Support\EntryBytesReconciler;
use App\Modules\Cms\Support\EntryCountsReconciler;
use App\Modules\Cms\Support\EntryCoverUsage;
use App\Modules\Cms\Support\EntryReviewReach;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LayoutSlotBlocks;
use App\Modules\Cms\Support\PostsInLanguage;
use App\Modules\Cms\Support\PublishedLibraryFiles;
use App\Modules\Cms\Support\ReusableBlockExpander;
use App\Modules\Forms\Models\Form;
use App\Modules\Media\Models\Media;
use App\Modules\Rbac\Events\CustomRolePermissionsAdding;
use App\Modules\Rbac\Events\InvitationAccepted;
use App\Modules\Rbac\Events\SiteMembershipChanged;
use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Shared\Contracts\PageLinks;
use App\Modules\Shared\Contracts\PublishedFiles;
use App\Modules\Tenancy\Events\SiteFeatureOverridden;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Registers Cms's data-bound page components into the shared Section Library, so a
 * page can compose them alongside the theme's static components, and binds the
 * content policies (defense layer #2 — every entry action routes through EntryPolicy).
 */
final class CmsServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // SectionResolver memoizes per-site the section a post belongs to (derived from its primary
        // category); scoped so the memo is flushed between Octane operations and never leaks across
        // requests, yet is shared within a request so bulk route-sync doesn't re-resolve per entry.
        $this->app->scoped(SectionResolver::class);

        // What the plan takes off the website, read once per request and per website; scoped so one
        // website's hidden categories never answer for another.
        $this->app->scoped(HiddenSections::class);

        // Whether a language of the website has only a few versions, told to every list of posts of the request.
        $this->app->scoped(PostsInLanguage::class);

        // CategoryScopes memoizes per request which categories a member may write in; scoped for the
        // same reason — a limit read in one request must never answer for another.
        $this->app->scoped(CategoryScopes::class);

        // EntryReviewReach memoizes per request which stages each member acts on; scoped with the
        // section and limit memos it reads, so a queue read in one request never answers for another.
        $this->app->scoped(EntryReviewReach::class);

        // Who has what open in an editor: holds the request's website, so it is scoped with it.
        $this->app->scoped(EditPresence::class);

        // Whether the person acting is a member of the website or the platform's staff, read once per
        // request; scoped so an answer never outlives the request it was read in.
        $this->app->scoped(ActorCapacities::class);

        // The category totals' open bulk batches belong to one request or job; scoped so a batch
        // can never be carried into the next Octane operation.
        $this->app->scoped(CategoryItemCounts::class);
        // The page and post totals of "Tổng quan", recounted nightly by counters:reconcile.
        $this->app->tag([EntryCountsReconciler::class], CounterReconciler::TAG);
        // What the pages and posts take of the plan's storage, recounted nightly too.
        $this->app->tag([EntryBytesReconciler::class], CounterReconciler::TAG);
        $this->app->scoped(CategoryPublicCounts::class);

        // The blocks of the slots around posts, lists and products: reads the request's settings memo
        // and the request's locales, so it is scoped with them and never outlives a request.
        $this->app->scoped(LayoutSlotBlocks::class);

        // The shared blocks a page places, read once per request (its memo of what it read must never
        // reach the next Octane request): scoped.
        $this->app->scoped(ReusableBlockExpander::class);

        // Menu link kinds other modules register at boot (Catalog → `product`). Boot-time closures
        // only, no request state — shared across Octane requests like the ComponentRegistry.
        $this->app->singleton(MenuTargets::class);

        // Pages other modules provide for the menu's special links (search, cart, account…).
        // Boot-time closures only, no request state — same as MenuTargets.
        $this->app->singleton(SpecialLinks::class);

        // Item kinds other modules file under categories (Catalog → `product`), re-routed when a
        // category changes. Boot-time closures only, no request state — same as MenuTargets.
        $this->app->singleton(CategoryDependents::class);
        // Item kinds of other modules a permalink run moves (Catalog's products); boot-time closures only.
        $this->app->singleton(PermalinkKinds::class);

        // The current address of a page a block button opens (the Theme renders it through the contract).
        // Built per resolve: PathBuilder holds the request-scoped SectionResolver, so it is never kept across requests.
        $this->app->bind(PageLinks::class, EntryPageLinks::class);
        // Holds the request's website: built per resolve, as above.
        $this->app->bind(PublishedFiles::class, PublishedLibraryFiles::class);
    }

    public function boot(): void
    {
        // Stable morph aliases for the menu_items.routable target (D3) → 'entry'/'taxonomy'
        // in storage instead of a FQCN. Non-enforcing: other polymorphic users (audit,
        // spatie) keep their default class-name behaviour rather than being forced into a map.
        Relation::morphMap([
            'entry' => Entry::class,
            'taxonomy' => Taxonomy::class,
            // a shared block owns the library's "in use" rows of its body (mediables, D3)
            'content_block' => ContentBlock::class,
        ]);

        $registry = $this->app->make(ComponentRegistry::class);
        $registry->register('latest_posts', new LatestPostsComponent);
        $registry->register('entry_grid', $this->app->make(EntryGridComponent::class), headed: true);

        // pages that already name a new form's key get their form_placements rows, off the form's save
        // (Forms never names Cms)
        Form::created(static function (Form $form): void {
            PlaceNewForm::dispatch($form->site_id, $form->id);
        });

        Gate::policy(Entry::class, EntryPolicy::class);
        Gate::policy(Menu::class, MenuPolicy::class);
        Gate::policy(Taxonomy::class, TaxonomyPolicy::class);
        Gate::policy(ContentBlock::class, ContentBlockPolicy::class);
        Gate::policy(Redirect::class, RedirectPolicy::class);

        // Purging an entry drops its block image usage rows (polymorphic, no FK cascade).
        Entry::observe(EntryObserver::class);
        // The website's page and post totals (EntryCounts), after EntryObserver: its Home-page guard refuses a trash first.
        Entry::observe(EntryCountsObserver::class);
        // ... and a language going live or off, which moves an entry on or off the website.
        EntryTranslation::observe(EntryTranslationCountsObserver::class);
        // What the website's pages and posts take of its storage (EntryBytes), in the same transaction.
        Entry::observe(EntryBytesObserver::class);
        EntryTranslation::observe(EntryBytesObserver::class);
        LegalDocumentDetail::observe(EntryBytesObserver::class);
        // A file deleted for good is no entry's cover any more (its id, and a value left beside it in meta). Registered
        // here, before MediaServiceProvider's observer drops the usage rows that find those entries.
        // Media never depends on Cms: Cms listens.
        Media::forceDeleting(static fn (Media $media) => EntryCoverUsage::purging($media));
        // Deleting a category drops its block slots' usage rows (polymorphic, no FK cascade).
        Taxonomy::observe(TaxonomyObserver::class);
        // Deleting a shared block drops its body's usage rows (polymorphic, no FK cascade).
        ContentBlock::observe(ContentBlockObserver::class);

        // These three read the current website, so each is built by the request's own application when the
        // event fires: named by class, the dispatcher would build it from the application Octane booted,
        // which knows no website.
        // A member's category limits on a site follow their roles there (left the site, or never limited).
        Event::listen(static fn (SiteMembershipChanged $event) => app(ForgetMemberCategoryScopes::class)->handle($event));
        // An accepted invitation's category limits become the new member's, in the accepting transaction.
        Event::listen(static fn (InvitationAccepted $event) => app(CopyInvitationCategoryScopes::class)->handle($event));
        // A limited actor never makes a custom role work on their axis when it did not before.
        Event::listen(static fn (CustomRolePermissionsAdding $event) => app(KeepCustomRolesWithinCategoryScope::class)->handle($event));

        // A website that turns «Văn bản» or «Thư viện tài liệu» on gets the section once that has committed.
        Event::listen(static fn (SiteFeatureOverridden $event) => app(OpenSectionsOnFeatureOn::class)->handle($event));

        // "Tự thêm trang mới": a published page joins the menus that asked for new pages.
        Event::listen(EntryPublished::class, AddPublishedPageToMenu::class);

        // Module commands aren't auto-discovered like app/Console/Commands.
        if ($this->app->runningInConsole()) {
            $this->commands([
                PublishDueEntries::class,
                UnpublishDueEntries::class,
                FlushEntryViews::class,
                RebuildTaxonomyPaths::class,
                SnapshotPublishedEntries::class,
                PruneEntryRevisions::class,
                ResanitizePageBodies::class,
                FillMissingUlids::class,
                BlockCategoryKeys::class,
                PurgeTrashedMenuItems::class,
                PurgeTrashedEntries::class,
                PurgeTrashedRedirects::class,
                CountPublishBlocked::class,
                PurgeEditSessions::class,
                CountWrongTemplates::class,
                ReconcileCategoryCounts::class,
                ReconcileCategoryPublicCounts::class,
                RetirePrivateEntryStatus::class,
                ReconcileFormPlacements::class,
                OpenLegalDocumentSections::class,
                OpenDocumentLibraries::class,
            ]);
        }
    }
}
