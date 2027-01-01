<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Providers;

use App\Modules\Shared\Contracts\EdgeCache;
use App\Modules\Shared\Contracts\SideLists;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Storefront\Console\AiToolReadsReport;
use App\Modules\Storefront\Console\FlushContactClicks;
use App\Modules\Storefront\Console\FlushPageViews;
use App\Modules\Storefront\Console\PruneConsentRecords;
use App\Modules\Storefront\Console\PruneContactClicks;
use App\Modules\Storefront\Console\PrunePageViews;
use App\Modules\Storefront\Console\PurgeEdgeCache;
use App\Modules\Storefront\Console\PurgeEdgeWaiting;
use App\Modules\Storefront\Console\RebuildSiteSearchWords;
use App\Modules\Storefront\Console\ReconcileConsentChoices;
use App\Modules\Storefront\EdgeCache\CloudflareEdgeCache;
use App\Modules\Storefront\EdgeCache\EdgeCachePurges;
use App\Modules\Storefront\EdgeCache\NullEdgeCache;
use App\Modules\Storefront\EdgeCache\PageEndTime;
use App\Modules\Storefront\EdgeCache\PurgeOnPublicChange;
use App\Modules\Storefront\IndexNow\IndexNowNotices;
use App\Modules\Storefront\Legal\LegalDocumentFrame;
use App\Modules\Storefront\Legal\LegalDocumentPages;
use App\Modules\Storefront\Search\SiteSearch;
use App\Modules\Storefront\Support\CategoryContent;
use App\Modules\Storefront\Support\DrawerProducts;
use App\Modules\Storefront\Support\PrivacyPolicyLink;
use App\Modules\Storefront\Support\SiteEmbedCode;
use App\Modules\Storefront\Support\SliderSideLists;
use App\Modules\Storefront\Tracking\AdPixels;
use App\Modules\Storefront\Tracking\ChatWidget;
use App\Modules\Storefront\Tracking\Consent\ConsentBanner;
use App\Modules\Storefront\Tracking\GoogleTag;
use App\Modules\Storefront\Tracking\Webhook\HostResolver;
use App\Modules\Storefront\Tracking\Webhook\SystemHostResolver;
use App\Modules\Tenancy\Events\DomainNeedsAttention;
use App\Modules\Tenancy\Events\PlanGrantsChanged;
use App\Modules\Tenancy\Events\PublicSiteChanged;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * The edge cache in front of the public pages: which driver purges it, and the hook that purges a
 * site after a committed change to what it shows. The same hook queues the announcement of the
 * change to search engines (IndexNow).
 */
final class StorefrontServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // Config only, never in code; without both values nothing is purged (pages age out).
        $this->app->singleton(EdgeCache::class, static function (): EdgeCache {
            $zone = Cast::string(config('services.cloudflare.zone_id'));
            $token = Cast::string(config('services.cloudflare.purge_token'));

            return $zone !== '' && $token !== '' ? new CloudflareEdgeCache($zone, $token) : new NullEdgeCache;
        });

        // Per request or job (Octane-safe): what this operation has marked for a purge.
        $this->app->scoped(EdgeCachePurges::class);
        // Per request or job: what this operation has marked to announce to search engines.
        $this->app->scoped(IndexNowNotices::class);
        // Per request or job too: work running inside EdgeCachePause::during() purges nothing.
        $this->app->scoped(EdgeCachePause::class);
        // Holds the scoped product-list lookup, so it lives per request too.
        $this->app->scoped(DrawerProducts::class);
        // What the Theme draws beside the home slider. Not a singleton: it holds the scoped lookup above.
        $this->app->bind(SideLists::class, SliderSideLists::class);
        // The document sections' categories, read once per request.
        $this->app->scoped(CategoryContent::class);
        // Per request: whether this response printed the site's embed code (its CSP follows it).
        $this->app->scoped(SiteEmbedCode::class);
        // Per request: whether this response printed the website's Google tags (its CSP follows them).
        $this->app->scoped(GoogleTag::class);
        // Per request: whether this response carries the ids of Meta Pixel or TikTok Pixel (likewise).
        $this->app->scoped(AdPixels::class);
        // whether this response printed the «Chat» button: its policy and caching follow it
        $this->app->scoped(ChatWidget::class);
        $this->app->scoped(LegalDocumentFrame::class);
        // Per request: the consent banner this page shows, decided once for the bar and the footer link.
        $this->app->scoped(ConsentBanner::class);
        // Per request: the privacy page each language links, looked up once for the bar and the forms.
        $this->app->scoped(PrivacyPolicyLink::class);
        // Per request: the end time of the item the page shows, which caps how long the edge keeps it.
        $this->app->scoped(PageEndTime::class);
        // The word counts of one request's search, asked by the suggestions and by their total.
        $this->app->scoped(SiteSearch::class);
        // Per request: which categories belong to the «Văn bản» section, asked by the gate and the page.
        $this->app->scoped(LegalDocumentPages::class);
        // The webhook sender's lookup: stateless, the system resolver (tests swap in a fixed answer).
        $this->app->bind(HostResolver::class, SystemHostResolver::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([AiToolReadsReport::class, FlushContactClicks::class, FlushPageViews::class, PruneConsentRecords::class, PruneContactClicks::class, PrunePageViews::class, PurgeEdgeCache::class, PurgeEdgeWaiting::class, RebuildSiteSearchWords::class, ReconcileConsentChoices::class]);
        }

        // app(), not $this->app: under Octane each request runs in a clone of the booted app.
        DB::listen(static function (QueryExecuted $query): void {
            if (EdgeCachePurges::writesPublicTable($query->sql)) {
                app(EdgeCachePurges::class)->written();
                app(IndexNowNotices::class)->written();
            }
        });
        Event::listen(TransactionRolledBack::class, static function (): void {
            if (app()->resolved(EdgeCachePurges::class)) {
                app(EdgeCachePurges::class)->rolledBack();
            }
            if (app()->resolved(IndexNowNotices::class)) {
                app(IndexNowNotices::class)->rolledBack();
            }
        });

        // Changes outside the website's own content that still change its public pages (domains, plans,
        // status), and the owner's press of «Làm mới website ngay».
        Event::listen(PublicSiteChanged::class, [PurgeOnPublicChange::class, 'site']);
        Event::listen(PlanGrantsChanged::class, [PurgeOnPublicChange::class, 'plan']);
        Event::listen(DomainNeedsAttention::class, [PurgeOnPublicChange::class, 'domain']);
        // Per-request service: taken from the request's own application when the event fires.
        Event::listen(static fn (PublicSiteChanged $event) => app(IndexNowNotices::class)->site($event));
        Event::listen(static fn (DomainNeedsAttention $event) => app(IndexNowNotices::class)->domain($event));
    }
}
