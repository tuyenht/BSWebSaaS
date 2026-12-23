<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * The routes of the current site a visitor can actually open, read in (path, id) keyset order
 * for sitemap.xml and its numbered pages.
 *
 * A route is listed only when the storefront would render it — a URL that 404s costs the site
 * crawl budget and shows up as an error in Google Search Console:
 *  - its language is one the site has made public;
 *  - an entry that is a form's thank-you page (noindex, see ThankYouPages) is left out;
 *  - an entry route: the entry is published (soft-deletes respected) AND its translation in the
 *    route's language is published;
 *  - a category route: the category has a translation in the route's language; a tag route also needs
 *    two posts published in that language (the tag page is noindex until then);
 *  - a product route: the product is published (soft-deletes respected) and has a translation in
 *    the route's language. Cms's SiteRoute stays Catalog-agnostic (no product relation), so the
 *    Storefront matches product_id against a Catalog subquery here.
 *
 * Pages of a site over the limit are keyset slices: page n starts at the n-th cursor of a page
 * plan — the (path, id) of every max-th listed route, found by one window-function pass that
 * returns only the boundaries. The plan is cached per site for `cms.sitemap.plan_ttl` seconds,
 * so the whole-site pass runs once per TTL, never per request; nothing busts it on publish, so a
 * page can lag the content by up to the TTL (a sitemap is a crawl hint — the urls themselves
 * stay correct). The cursor ids live only server-side; page numbers are positions, not ids.
 */
final readonly class SitemapRoutes
{
    /** When a page's content last changed, for the sitemap's lastmod (see slice()). */
    private const string CONTENT_DATE = 'greatest(coalesce(t.content_changed_at, t.updated_at), o.published_at)';

    /**
     * When a page, or the row behind it, was last saved (see changed()). A page taken down and published
     * again keeps its publish date and its content mark; only the rows' own save times show it is back.
     */
    private const string SAVED = 'greatest(t.content_changed_at, t.updated_at, o.published_at, o.updated_at)';

    public function __construct(
        private SiteLocale $locales,
        private CurrentSite $site,
        private ThankYouPages $thankYou,
    ) {}

    /** URLs per file: config, clamped to the sitemaps.org ceiling of 50,000. */
    public function maxUrls(): int
    {
        return min(50000, max(1, Cast::int(config('cms.sitemap.max_urls'), 50000)));
    }

    /**
     * Up to $limit listed routes in (path, id) order, from $from (inclusive) up to $to
     * (exclusive) when given. Bounding a page by the next page's cursor keeps a URL from being
     * listed twice when routes before it were removed while the plan was cached.
     *
     * Rows are read as plain arrays rather than hydrated models: a 50,000-URL page would
     * otherwise hold 50,000 SiteRoute objects (and their Carbon dates) at once. PDO still buffers
     * the whole result set client-side, so this saves the models, not the transfer. lastmod goes
     * through the model's own datetime cast, so the output format is the model's.
     *
     * lastmod is when the page last changed (Google trusts it only while it stays accurate): the
     * later of the route's own change (its path) and the page's content date in that language —
     * the translation's content mark (its updated_at while it has none), never earlier than the
     * page went public (TracksContentChange::contentDate(), the date a post shows as "Cập nhật").
     * A category list changes whenever a post joins it, which no column records, so its route
     * carries no lastmod rather than a stale one. Each lookup is one probe of the translation's
     * unique (owner, locale) index and one of its owner's primary key; greatest() leaves out NULL.
     *
     * @param  array{0: string, 1: int}|null  $from
     * @param  array{0: string, 1: int}|null  $to
     *                                             image is the page's main picture, read in the same query: a post or page's share picture for that language, else the default language's (one for every language), else its cover (the
     *                                             value its og:image uses: a stored key, or a full link kept as it is) or a product's first
     *                                             photo (the storage key of its first gallery media, trashed ones left out); null when none.
     * @return list<array{path: string, locale: string, lastmod: string|null, image: string|null}>
     */
    public function slice(?array $from, int $limit, ?array $to = null): array
    {
        $this->withoutJit();

        $rows = $this->listed()
            ->when($from !== null, fn (Builder $query) => $query->whereRaw('(routes.path, routes.id) >= (?, ?)', $from))
            ->when($to !== null, fn (Builder $query) => $query->whereRaw('(routes.path, routes.id) < (?, ?)', $to))
            ->orderBy('routes.path')
            ->orderBy('routes.id')
            ->limit($limit)
            ->select(['routes.path', 'routes.locale'])
            ->selectRaw('case when routes.taxonomy_id is null then '.self::changedSql(self::CONTENT_DATE).' end as updated_at')
            // the share picture is every language's, set on the default language: a language naming none takes that one
            ->selectRaw('case when routes.entry_id is not null then
                coalesce(
                    (select m.storage_key from entry_translations t join media m on m.site_id = t.site_id and m.id = t.og_image_id and m.deleted_at is null
                        where t.site_id = routes.site_id and t.entry_id = routes.entry_id and t.locale = routes.locale and m.storage_key like \'%/%\'),
                    (select m.storage_key from entry_translations t join media m on m.site_id = t.site_id and m.id = t.og_image_id and m.deleted_at is null
                        where t.site_id = routes.site_id and t.entry_id = routes.entry_id and t.locale = ? and m.storage_key like \'%/%\'),
                    (select '.EntryCover::valueSql('e').' from entries e where e.site_id = routes.site_id and e.id = routes.entry_id))
                when routes.product_id is not null then
                (select m.storage_key from product_images pi join media m on m.site_id = pi.site_id and m.id = pi.media_id
                    where pi.site_id = routes.site_id and pi.product_id = routes.product_id and m.deleted_at is null
                    order by pi.position, pi.id limit 1)
            end as image', [$this->locales->default()])
            ->toBase()
            ->cursor();

        $cast = new SiteRoute;
        $slice = [];
        foreach ($rows as $row) {
            $updated = $cast->setRawAttributes(['updated_at' => $row->updated_at])->getAttribute('updated_at');
            $slice[] = [
                'path' => Cast::string($row->path),
                'locale' => Cast::string($row->locale),
                'lastmod' => $updated instanceof CarbonInterface ? $updated->toAtomString() : null,
                'image' => is_string($row->image) && str_contains($row->image, '/') ? $row->image : null,
            ];
        }

        return $slice;
    }

    /**
     * Up to $limit listed routes after the $after cursor in (path, id) order: those that changed after
     * $since (a Unix time), or every one when it is null. A page counts once it or the row behind it was
     * saved, so one put back on the website counts too, at the cost of a few whose save shows nowhere; its
     * lastmod stays slice()'s. A category counts when its address is new or moved, which is all that is
     * known of it.
     *
     * @param  array{0: string, 1: int}|null  $after
     * @return list<array{path: string, locale: string, id: int}>
     */
    public function changed(?int $since, ?array $after, int $limit): array
    {
        $this->withoutJit();

        return array_values($this->listed()
            ->when($since !== null, fn (Builder $query) => $query->whereRaw(self::changedSql(self::SAVED).' > ?', [self::moment((int) $since)]))
            ->when($after !== null, fn (Builder $query) => $query->whereRaw('(routes.path, routes.id) > (?, ?)', $after))
            ->orderBy('routes.path')
            ->orderBy('routes.id')
            ->limit($limit)
            ->toBase()
            ->get(['routes.path', 'routes.locale', 'routes.id'])
            ->map(fn (object $row): array => ['path' => Cast::string($row->path), 'locale' => Cast::string($row->locale), 'id' => Cast::int($row->id)])
            ->all());
    }

    /**
     * The website's information pages in $locale with their titles: the home page, then the shortest
     * addresses first. At most $limit; the same rules as the sitemap's, and none past its end time.
     *
     * @return list<array{path: string, title: string}>
     */
    public function pages(string $locale, int $limit): array
    {
        return $this->titled($this->visibleEntries('page', $locale)->orderByRaw('length(routes.path), routes.path')->limit($limit), 'words.title');
    }

    /**
     * The newest posts in $locale with their titles, read along the index of the news lists.
     *
     * @return list<array{path: string, title: string}>
     */
    public function newestPosts(string $locale, int $limit): array
    {
        return $this->titled($this->visibleEntries('post', $locale)->orderByRaw('entries.published_at DESC NULLS LAST, entries.id DESC')->limit($limit), 'words.title');
    }

    /**
     * The newest products in $locale with their names, read along the index of the product lists.
     *
     * @return list<array{path: string, title: string}>
     */
    public function newestProducts(string $locale, int $limit): array
    {
        $products = Product::query()
            ->where('products.status', 'published')
            ->where(fn (Builder $query) => $query->whereNull('products.expires_at')->orWhere('products.expires_at', '>', now()))
            ->join('routes', fn (JoinClause $join) => $join->on('routes.site_id', '=', 'products.site_id')->on('routes.product_id', '=', 'products.id')->where('routes.locale', $locale))
            ->join('product_translations as words', fn (JoinClause $join) => $join->on('words.site_id', '=', 'products.site_id')->on('words.product_id', '=', 'products.id')->where('words.locale', $locale))
            ->orderByRaw('products.published_at DESC NULLS FIRST, products.id DESC')
            ->limit($limit);

        return $this->titled($products, 'words.name');
    }

    /**
     * The website's categories in $locale with their names, the top ones first; tags are left out.
     *
     * @return list<array{path: string, title: string}>
     */
    public function categories(string $locale, int $limit): array
    {
        $categories = Taxonomy::query()
            ->where('taxonomies.vocabulary', '!=', Taxonomy::TAG)
            ->join('routes', fn (JoinClause $join) => $join->on('routes.site_id', '=', 'taxonomies.site_id')->on('routes.taxonomy_id', '=', 'taxonomies.id')->where('routes.locale', $locale))
            ->join('taxonomy_translations as words', fn (JoinClause $join) => $join->on('words.site_id', '=', 'taxonomies.site_id')->on('words.taxonomy_id', '=', 'taxonomies.id')->where('words.locale', $locale))
            ->orderByRaw('nlevel(taxonomies.path), taxonomies.position, taxonomies.id')
            ->limit($limit);

        return $this->titled($categories, 'words.name');
    }

    /**
     * Entries of $type a visitor can open in $locale, joined to their address and their words there.
     *
     * @return Builder<Entry>
     */
    private function visibleEntries(string $type, string $locale): Builder
    {
        return Entry::query()
            ->where('entries.type', $type)
            ->where('entries.status', 'published')
            ->whereNotIn('entries.ulid', $this->thankYou->all())
            ->where(fn (Builder $query) => $query->whereNull('entries.expires_at')->orWhere('entries.expires_at', '>', now()))
            ->join('routes', fn (JoinClause $join) => $join->on('routes.site_id', '=', 'entries.site_id')->on('routes.entry_id', '=', 'entries.id')->where('routes.locale', $locale))
            ->join('entry_translations as words', fn (JoinClause $join) => $join->on('words.site_id', '=', 'entries.site_id')->on('words.entry_id', '=', 'entries.id')->where('words.locale', $locale)->where('words.status', 'published'));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  literal-string  $title
     * @return list<array{path: string, title: string}>
     */
    private function titled(Builder $query, string $title): array
    {
        return array_values($query->toBase()->select(['routes.path', $title.' as title'])->get()
            ->map(fn (object $row): array => ['path' => Cast::string($row->path), 'title' => Cast::string($row->title)])
            ->all());
    }

    /**
     * Public addresses left after $since (a Unix time), so a search engine can drop them: the old
     * address of a listed page that moved (RouteSync's redirect) and the address of a live page or
     * product put in the trash. At most $limit of each, the latest first.
     *
     * Only addresses the sitemap could have listed: no thank-you page, no product without a text in the
     * route's language, no page taken back to a draft (not told apart from one never shown), and no
     * address left before its page was first published. Some cases no column tells, each the address of a
     * public redirect to the live page: one held only by one language's draft while the page was live in
     * another, one held only while a page published before was off the website, the draft address of a
     * scheduled page, and that of a page a content pack then published under an older date.
     *
     * @return list<array{path: string, locale: string}>
     */
    public function gone(int $since, int $limit): array
    {
        $this->withoutJit();
        $after = self::moment($since);
        $public = $this->locales->public();

        $moved = Redirect::query()
            ->where('source', Redirect::SOURCE_AUTO)
            ->where('updated_at', '>', $after)
            ->whereIn('locale', $public)
            ->whereExists($this->listed()->whereColumn('routes.path', 'redirects.to_path')->whereColumn('routes.locale', 'redirects.locale')
                // created_at: a later move of the page saves the rows of its older addresses again
                ->where(fn (Builder $query) => $query->whereNotNull('routes.taxonomy_id')
                    ->orWhereHas('entry', fn (Builder $entry) => $entry->whereColumn('entries.published_at', '<', 'redirects.created_at'))
                    ->orWhereExists(Product::query()->whereColumn('products.id', 'routes.product_id')->whereColumn('products.published_at', '<', 'redirects.created_at')->toBase()))
                ->toBase())
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->toBase()
            ->get(['from_path as path', 'locale']);

        $trashed = SiteRoute::query()
            ->whereIn('locale', $public)
            ->where(fn (Builder $query) => $query
                // EXISTS by id, one probe a route: an IN list tied to the route's language is read again for each
                ->whereExists(Entry::onlyTrashed()->whereColumn('entries.id', 'routes.entry_id')->where('status', 'published')->where('deleted_at', '>', $after)
                    ->whereNotIn('entries.ulid', $this->thankYou->all())
                    ->whereHas('translations', fn (Builder $translation) => $translation
                        ->whereColumn('entry_translations.locale', 'routes.locale')->where('entry_translations.status', 'published'))->toBase())
                ->orWhereExists(Product::onlyTrashed()->whereColumn('products.id', 'routes.product_id')->where('status', 'published')->where('deleted_at', '>', $after)
                    ->whereHas('translations', fn (Builder $translation) => $translation
                        ->whereColumn('product_translations.locale', 'routes.locale'))->toBase()))
            ->orderByDesc('id')
            ->limit($limit)
            ->toBase()
            ->get(['path', 'locale']);

        return array_values($moved->concat($trashed)
            ->map(fn (object $row): array => ['path' => Cast::string($row->path), 'locale' => Cast::string($row->locale)])
            ->all());
    }

    /**
     * When a listed route last changed: its own change (its path) or $page, the date of the page behind it
     * read from its translation `t` and its owner `o`. For a category route it is the route's own change
     * only: its list changes whenever a post joins it, which no column records.
     *
     * @param  literal-string  $page
     * @return literal-string
     */
    private static function changedSql(string $page): string
    {
        return <<<SQL
            greatest(routes.updated_at,
                (select {$page} from entry_translations t
                    join entries o on o.site_id = t.site_id and o.id = t.entry_id
                    where t.site_id = routes.site_id and t.entry_id = routes.entry_id and t.locale = routes.locale),
                (select {$page} from product_translations t
                    join products o on o.site_id = t.site_id and o.id = t.product_id
                    where t.site_id = routes.site_id and t.product_id = routes.product_id and t.locale = routes.locale))
            SQL;
    }

    private static function moment(int $at): string
    {
        return Carbon::createFromTimestampUTC($at)->toAtomString();
    }

    /**
     * The start cursor of every page, cached per site. A one-entry plan means the site fits in
     * a single file.
     *
     * @return list<array{0: string, 1: int}>
     */
    public function plan(): array
    {
        return $this->cachedPlan() ?? $this->build(fn (array $cached): bool => true);
    }

    /**
     * The plan rebuilt now, replacing a cached one-page plan the site has outgrown.
     *
     * @return list<array{0: string, 1: int}>
     */
    public function freshPlan(): array
    {
        $cached = $this->cachedPlan();

        return $cached !== null && count($cached) > 1
            ? $cached
            : $this->build(fn (array $cached): bool => count($cached) > 1);
    }

    /**
     * Builds and caches the plan under a per-site lock, so the requests that find it missing at
     * TTL expiry (a crawler fetches the index and its pages in parallel) run the whole-site pass
     * once between them: 8-10 s per million routes, measured. A request that finds the lock taken
     * waits `plan_lock_wait` seconds (default 0) and reuses what the peer cached when $usable
     * accepts it. Failing that it serves the last plan built for the site, kept TTL x 24 so an
     * expired plan still answers while it is rebuilt (pages stay correct: each is bounded by the
     * next cursor and an emptied one 404s); only with no usable plan at all does it get a 503
     * with Retry-After, which crawlers retry. Waiting is off by
     * default because it happens inside the tenant transaction: each waiter pins a PgBouncer
     * server connection from the pool every tenant shares, while a 503 frees it at once. The lock
     * expires on its own after the 30 s request ceiling should its holder die mid-pass. That
     * ceiling caps an in-request build at roughly 2.5M listed routes per site; past it the plan
     * must be built off-request (a queued per-site job) — an index does not help, the pass is the
     * per-route visibility checks (an index on (site_id, path, id) measured no faster).
     *
     * @param  Closure(list<array{0: string, 1: int}>): bool  $usable
     * @return list<array{0: string, 1: int}>
     */
    private function build(Closure $usable): array
    {
        $max = $this->maxUrls();
        $key = $this->planKey($max);
        $lock = Cache::lock($key.':lock', 30);

        try {
            $lock->block(max(0, Cast::int(config('cms.sitemap.plan_lock_wait'), 0)));
        } catch (LockTimeoutException) {
            $stale = $this->readPlan($this->staleKey($max));
            if ($stale !== null && $usable($stale)) {
                return $stale;
            }

            throw new ServiceUnavailableHttpException(30);
        }

        try {
            $cached = $this->cachedPlan(); // a peer may have built it while we waited
            if ($cached !== null && $usable($cached)) {
                return $cached;
            }

            $plan = $this->boundaries($max);
            // At least a minute: a TTL of 0 would run the whole-site pass on every page request.
            $ttl = max(60, Cast::int(config('cms.sitemap.plan_ttl'), 3600));
            Cache::put($key, $plan, $ttl);
            Cache::put($this->staleKey($max), $plan, $ttl * 24);

            return $plan;
        } finally {
            $lock->release();
        }
    }

    /**
     * The cached plan when one exists, without building it. A value of any other shape (a
     * failed write, an older format) counts as no plan, so it is rebuilt instead of reaching SQL.
     *
     * @return list<array{0: string, 1: int}>|null
     */
    public function cachedPlan(): ?array
    {
        return $this->readPlan($this->planKey($this->maxUrls()));
    }

    /** @return list<array{0: string, 1: int}>|null */
    private function readPlan(string $key): ?array
    {
        $cached = Cache::get($key);
        if (! is_array($cached) || $cached === []) {
            return null;
        }

        $plan = [];
        foreach ($cached as $cursor) {
            if (! is_array($cursor) || ! is_string($cursor[0] ?? null) || ! is_int($cursor[1] ?? null)) {
                return null;
            }
            $plan[] = [$cursor[0], $cursor[1]];
        }

        return $plan;
    }

    private function planKey(int $max): string
    {
        return 'sitemap-plan:v1:'.$this->site->id().':'.$max;
    }

    private function staleKey(int $max): string
    {
        return $this->planKey($max).':stale';
    }

    /** @return list<array{0: string, 1: int}> */
    private function boundaries(int $max): array
    {
        $this->withoutJit();

        $numbered = $this->listed()
            ->select(['routes.path', 'routes.id'])
            ->selectRaw('row_number() over (order by routes.path, routes.id) as position');

        return array_values(DB::query()
            ->fromSub($numbered->toBase(), 'listed')
            ->whereRaw('(position - 1) % ? = 0', [$max])
            ->orderBy('position')
            ->get(['path', 'id'])
            ->map(fn (object $row): array => [Cast::string($row->path), Cast::int($row->id)])
            ->all());
    }

    /**
     * The listing filter is correlated subqueries over the whole site: on a big site the planner's
     * cost estimate crosses jit_above_cost and JIT compilation alone adds ~0.4 s per query while
     * saving nothing (measured at 120k routes). SET LOCAL ends with the tenant transaction.
     */
    private function withoutJit(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('SET LOCAL jit = off');
        }
    }

    /** @return Builder<SiteRoute> */
    private function listed(): Builder
    {
        // A form's thank-you page is sent with noindex: one lookup of the cached set, never a query per row.
        $thankYou = $this->thankYou->all();

        return SiteRoute::query()
            ->whereIn('locale', $this->locales->public())
            ->where(function (Builder $query) use ($thankYou): void {
                $query->whereHas('entry', fn (Builder $entry) => $entry
                    ->where('status', 'published')
                    ->whereNotIn('entries.ulid', $thankYou)
                    ->whereHas('translations', fn (Builder $translation) => $translation
                        ->whereColumn('entry_translations.locale', 'routes.locale')
                        ->where('entry_translations.status', 'published')))
                    ->orWhereHas('taxonomy', fn (Builder $taxonomy) => $taxonomy
                        ->whereHas('translations', fn (Builder $translation) => $translation
                            ->whereColumn('taxonomy_translations.locale', 'routes.locale'))
                        // a tag page is listed once it holds two posts published in the route's language
                        // (it is noindex until then): at most two pivot rows read per tag, with no COUNT
                        ->where(fn (Builder $kind) => $kind->where('taxonomies.vocabulary', '!=', Taxonomy::TAG)
                            ->orWhereRaw('cardinality(array(select 1 from entry_taxonomies et
                                join entries e on e.site_id = et.site_id and e.id = et.entry_id
                                    and e.type = \'post\' and e.status = \'published\' and e.deleted_at is null
                                where et.site_id = taxonomies.site_id and et.taxonomy_id = taxonomies.id and et.position >= ?
                                    and exists (select 1 from entry_translations t where t.site_id = e.site_id and t.entry_id = e.id
                                        and t.locale = routes.locale and t.status = \'published\')
                                limit 2)) = 2', [Entry::FACET_POSITION_BASE])))
                    ->orWhereIn('product_id', Product::query()
                        ->select('products.id')
                        ->where('status', 'published')
                        ->whereHas('translations', fn (Builder $translation) => $translation
                            ->whereColumn('product_translations.locale', 'routes.locale')));
            });
    }
}
