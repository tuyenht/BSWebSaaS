<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Providers;

use App\Modules\Catalog\Components\ProductGridComponent;
use App\Modules\Catalog\Console\NormalizeProductSkus;
use App\Modules\Catalog\Console\PurgeTrashedProducts;
use App\Modules\Catalog\Console\RebuildProductSearchWords;
use App\Modules\Catalog\Console\ReconcileDescriptionUsage;
use App\Modules\Catalog\Console\UnpublishDueProducts;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Observers\ProductBytesObserver;
use App\Modules\Catalog\Observers\ProductCountsObserver;
use App\Modules\Catalog\Observers\ProductTranslationCountsObserver;
use App\Modules\Catalog\Policies\CatalogPolicy;
use App\Modules\Catalog\Support\AppRoutePaths;
use App\Modules\Catalog\Support\NextPriceChange;
use App\Modules\Catalog\Support\ProductBytesReconciler;
use App\Modules\Catalog\Support\ProductCountsReconciler;
use App\Modules\Catalog\Support\ProductGallery;
use App\Modules\Catalog\Support\ProductIndexLink;
use App\Modules\Catalog\Support\ProductRoutes;
use App\Modules\Catalog\Support\ProductsInLanguage;
use App\Modules\Cms\Navigation\MenuTargets;
use App\Modules\Cms\Routing\CategoryDependents;
use App\Modules\Cms\Routing\PermalinkKinds;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Contracts\CounterReconciler;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Theme\Components\ComponentRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Binds the catalog authorization policy (defense layer #2). Every catalog write surface (admin
 * CRUD, later commerce, the ETL) authorizes through the policy and passes editor HTML through the
 * rich-text sanitizer (bound by SharedServiceProvider).
 */
final class CatalogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Remembers the product list's address for one request or job (flushed under Octane).
        $this->app->scoped(ProductIndexLink::class);
        // The first path segments the application answers on itself, read from the router once per request.
        $this->app->scoped(AppRoutePaths::class);
        // When a price printed in this response next changes by itself, for the edge's lifetime.
        $this->app->scoped(NextPriceChange::class);
        // The product totals of "Tổng quan", recounted nightly by counters:reconcile.
        $this->app->tag([ProductCountsReconciler::class], CounterReconciler::TAG);
        // What the products take of the plan's storage, recounted nightly too.
        $this->app->tag([ProductBytesReconciler::class], CounterReconciler::TAG);
    }

    public function boot(): void
    {
        Gate::policy(Product::class, CatalogPolicy::class);
        // The website's product totals (ProductCounts), in the transaction of every product write.
        Product::observe(ProductCountsObserver::class);
        // ... and its first language added or last removed, which moves a product on or off the website.
        ProductTranslation::observe(ProductTranslationCountsObserver::class);
        // What the website's products take of its storage (ProductBytes), in the same transaction.
        Product::observe(ProductBytesObserver::class);
        ProductTranslation::observe(ProductBytesObserver::class);

        if ($this->app->runningInConsole()) {
            $this->commands([NormalizeProductSkus::class, PurgeTrashedProducts::class, RebuildProductSearchWords::class, ReconcileDescriptionUsage::class, UnpublishDueProducts::class]);
        }

        // Which way a list of products finds a language's products, asked once a request.
        $this->app->scoped(ProductsInLanguage::class);

        // Register the catalog's data-bound grid into the shared Section Library, so a page (e.g. the
        // An Vinh home) can compose a `product_grid` block alongside Cms's `entry_grid`.
        $this->app->make(ComponentRegistry::class)->register('product_grid', $this->app->make(ProductGridComponent::class), headed: true);

        // Menus can link to a product (design.md §13). The morph alias keeps menu_items storing
        // 'product' instead of a class name; MenuTargets tells Cms's menu which product routes a
        // visitor can open (published, not trashed) and what an unlabelled item is called — so
        // the dependency stays Catalog → Cms, never the other way round.
        Relation::morphMap(['product' => Product::class]);

        $this->app->make(MenuTargets::class)->register(
            'product',
            'product_id',
            static fn (Builder $routes): Builder => app(PlanWrites::class)->productsShown()
                ? $routes->whereIn('product_id', Product::query()->select('products.id')->where('status', 'published'))
                : $routes->whereRaw('false'),   // the website's plan has no products
            static function (array $ids, string $locale): array {
                $titles = [];
                foreach (ProductTranslation::query()->whereIn('product_id', $ids)->where('locale', $locale)->get(['product_id', 'name']) as $row) {
                    $titles[$row->product_id] = $row->name;
                }

                return $titles;
            },
        );

        // A product's address can carry its primary category (the `products` permalink preset), so a
        // category renamed, moved or deleted in Cms must re-file and re-route products too. Cms calls
        // this in the same transaction; the closure resolves ProductRoutes per call (Octane-safe).
        $this->app->make(CategoryDependents::class)->register(
            'product',
            'product_taxonomies',
            'product_id',
            'products',
            /** @param list<int> $ids */
            static fn (array $ids): int => app(ProductRoutes::class)->resync($ids),
            items: 'products',
            /** @param list<int> $ids */
            changed: static fn (array $ids) => Product::markContentChanged($ids),
            translations: 'product_translations',
        );

        // A change of the products' address format («Đường dẫn») moves their routes with pages and
        // posts: Cms's permalink run loads them through here, published ones only.
        $this->app->make(PermalinkKinds::class)->register(
            'product',
            'product_id',
            'products',
            /** @param list<int> $ids */
            static fn (array $ids): array => app(ProductRoutes::class)->permalinkItems($ids),
            module: 'catalog',
        );

        // A gallery picture whose file goes into the media trash leaves the product page at once (the
        // Media scope hides it) and comes back on restore: the page's content changed both times. A
        // file deleted for good while still live goes too (one already in the trash went with it).
        // Media never depends on Catalog: Catalog listens.
        Media::softDeleted(static fn (Media $media) => app(ProductGallery::class)->mediaChanged($media));
        Media::restored(static fn (Media $media) => app(ProductGallery::class)->mediaChanged($media));
        Media::forceDeleting(static function (Media $media): void {
            if (! $media->trashed()) {
                app(ProductGallery::class)->mediaChanged($media);
            }
        });
    }
}
