<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductTranslation;
use App\Modules\Catalog\Support\CatalogMode;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\Redirect;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\EntryShareImage;
use App\Modules\Cms\Support\HiddenSections;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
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
 *  - a category route: the category has a translation in the route's language, and something to read in it
 *    (CategoryContent; its page is noindex until then); a tag route also needs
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

    /** The most rows of one table a list of overview() starts from. */
    private const int EXAMINE = 1000;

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
     * A document of the library counts the day its file was put on or replaced too, as its page does (fileDay()).
     * A category list changes whenever a post joins it, which no column records, so its route
     * carries no lastmod rather than a stale one. Each lookup is one probe of the translation's
     * unique (owner, locale) index and one of its owner's primary key; greatest() leaves out NULL.
     *
     * @param  array{0: string, 1: int}|null  $from
     * @param  array{0: string, 1: int}|null  $to
     *                                             image is the page's main picture, read in the same query: a post or page's share picture as every reader takes it (EntryShareImage), else its cover (the
     *                                             value its og:image uses: a stored key, or a full link kept as it is) or a product's first
     *                                             photo (the storage key of its first gallery media, trashed ones left out); null when none.
     * @return list<array{path: string, locale: string, lastmod: string|null, image: string|null}>
     */
    public function slice(?array $from, int $limit, ?array $to = null): array
    {
        $this->withoutJit();

        [$fileDay, $fileBindings] = $this->fileDay();
        $rows = $this->listed()
            ->when($from !== null, fn (Builder $query) => $query->whereRaw('(routes.path, routes.id) >= (?, ?)', $from))
            ->when($to !== null, fn (Builder $query) => $query->whereRaw('(routes.path, routes.id) < (?, ?)', $to))
            ->orderBy('routes.path')
            ->orderBy('routes.id')
            ->limit($limit)
            ->select(['routes.path', 'routes.locale'])
            ->selectRaw('case when routes.taxonomy_id is null then greatest('.self::changedSql(self::CONTENT_DATE).", {$fileDay}) end as updated_at", $fileBindings)
            // the share picture is every language's, read in the versions' one order (EntryShareImage)
            ->selectRaw('case when routes.entry_id is not null then
                coalesce(
                    (select m.storage_key from entry_translations versions join media m on m.site_id = versions.site_id and m.id = versions.og_image_id and m.deleted_at is null
                        where versions.site_id = routes.site_id and versions.entry_id = routes.entry_id and m.storage_key like \'%/%\'
                        order by '.EntryShareImage::order('routes.locale').' limit 1),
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
     * What /llms.txt lists of $locale, each entry an address a visitor can open (the sitemap's rules, and
     * nothing past its end time) with its title and the end time set for it (`ends`): at most $group information
     * pages (the home page, then the shortest addresses) and categories (the top ones first, no tag), at most
     * $newest posts and products.
     *
     * Pages, posts and products first take their candidates from bounded reads, and only then look up their
     * addresses and words: at most EXAMINE of the table in the list's order, and at most EXAMINE items that have
     * words in $locale. So a website of a million posts with five old ones in English still lists those five, for
     * a few thousand rows (more only where the planner rates one scan cheaper than a thousand lookups). The second read has no order of its own (no index of the words has one by date), so a
     * language with more than EXAMINE items, too few of them among the first EXAMINE of the website, gets the
     * newest of those read, not the newest it has. Categories take one read, the first EXAMINE after sorting all of
     * the website's: one of them deeper down than that is not listed, whatever its language.
     *
     * @return array{pages: list<array{path: string, title: string, ends: string|null}>, categories: list<array{path: string, title: string, ends: string|null}>, posts: list<array{path: string, title: string, ends: string|null}>, products: list<array{path: string, title: string, ends: string|null}>}
     */
    public function overview(string $locale, int $group, int $newest): array
    {
        $this->withoutJit();

        return [
            'pages' => $this->pages($locale, $group),
            'categories' => $this->categories($locale, $group),
            'posts' => $this->newestPosts($locale, $newest),
            'products' => $this->newestProducts($locale, $newest),
        ];
    }

    /**
     * The candidates are the top pages in the website's own order and the pages under another one, each along
     * its index (type and parent are literals, as the partial index names them).
     *
     * @return list<array{path: string, title: string, ends: string|null}>
     */
    private function pages(string $locale, int $limit): array
    {
        $candidates = $this->openEntries()->whereRaw("entries.type = 'page'")->whereNull('entries.parent_id')
            ->orderBy('entries.position')->orderBy('entries.id')->limit(self::EXAMINE)->select(['entries.id', 'entries.expires_at'])->toBase()
            ->unionAll($this->openEntries()->whereRaw("entries.type = 'page'")->whereNotNull('entries.parent_id')
                ->orderBy('entries.parent_id')->limit(self::EXAMINE)->select(['entries.id', 'entries.expires_at'])->toBase())
            ->union($this->openEntries()->whereRaw("entries.type = 'page'")->whereIn('entries.id', $this->writtenIn(EntryTranslation::query(), 'entry_id', $locale))
                ->select(['entries.id', 'entries.expires_at'])->toBase());

        return $this->titled($candidates, $this->entryIn($locale), 'length(named.path), named.path', $limit);
    }

    /** @return list<array{path: string, title: string, ends: string|null}> read along the index of the news lists */
    private function newestPosts(string $locale, int $limit): array
    {
        // without the posts the website's plan hides and the documents of a section that is off, before each
        // limit: they never take the place of an open one
        $documents = app(LegalDocumentSection::class);
        $open = fn (): Builder => $this->openEntries()->whereRaw("entries.type = 'post'")->whereRaw(...$documents->openEntry('entries.id'))
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptPosts($query));
        $written = $this->writtenIn(EntryTranslation::query(), 'entry_id', $locale)
            ->whereRaw(...$documents->openEntry('entry_translations.entry_id'))
            ->when(app(HiddenSections::class)->postsSql()[0] !== '', fn (Builder $words) => $words
                ->whereExists(Entry::query()->whereColumn('entries.id', 'entry_translations.entry_id')->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptPosts($query))->toBase()));
        $candidates = $open()
            ->orderByRaw('entries.published_at DESC NULLS LAST, entries.id DESC')->limit(self::EXAMINE)->select(['entries.id', 'entries.published_at', 'entries.expires_at'])->toBase()
            ->union($open()->whereIn('entries.id', $written)
                ->select(['entries.id', 'entries.published_at', 'entries.expires_at'])->toBase());

        return $this->titled($candidates, $this->entryIn($locale), 'candidates.published_at DESC NULLS LAST, candidates.id DESC', $limit);
    }

    /** @return list<array{path: string, title: string, ends: string|null}> read along the index of the product lists */
    private function newestProducts(string $locale, int $limit): array
    {
        if (! app(PlanWrites::class)->productsShown()) {
            return [];
        }
        $open = app(CatalogMode::class)->listed(Product::query())
            ->where('products.status', 'published')
            ->where(fn (Builder $query) => $query->whereNull('products.expires_at')->orWhere('products.expires_at', '>', now()))
            ->select(['products.id', 'products.published_at', 'products.expires_at']);
        $candidates = $open->clone()->orderByRaw('products.published_at DESC NULLS FIRST, products.id DESC')->limit(self::EXAMINE)->toBase()
            ->union($open->whereIn('products.id', $this->writtenIn(ProductTranslation::query(), 'product_id', $locale))->toBase());

        $named = $this->named($locale)->whereColumn('routes.product_id', 'candidates.id')
            ->join('product_translations as words', fn (JoinClause $join) => $join->on('words.site_id', '=', 'routes.site_id')->on('words.product_id', '=', 'routes.product_id')->where('words.locale', $locale))
            ->selectRaw('words.name as title');

        return $this->titled($candidates, $named, 'candidates.published_at DESC NULLS FIRST, candidates.id DESC', $limit);
    }

    /** @return list<array{path: string, title: string, ends: string|null}> */
    private function categories(string $locale, int $limit): array
    {
        // the two kinds of category by name, so the index leaves the tags (there may be very many) unread
        $candidates = Taxonomy::query()->whereIn('taxonomies.vocabulary', CategoryScopes::AXES)
            ->whereRaw(...app(LegalDocumentSection::class)->openCategory('taxonomies.id'))
            ->tap(static fn (Builder $query) => app(HiddenSections::class)->exceptCategories($query))
            ->orderByRaw('nlevel(taxonomies.path), taxonomies.position, taxonomies.id')->limit(self::EXAMINE)
            ->select(['taxonomies.id', 'taxonomies.position'])->selectRaw('nlevel(taxonomies.path) as level, null::timestamptz as expires_at')->toBase();

        $named = $this->named($locale)->whereColumn('routes.taxonomy_id', 'candidates.id')
            // one with nothing to read is noindex, as in the sitemap
            ->join('taxonomies', fn (JoinClause $join) => $join->on('taxonomies.site_id', '=', 'routes.site_id')->on('taxonomies.id', '=', 'routes.taxonomy_id'))
            ->whereRaw(...app(CategoryContent::class)->sql('words', $this->locales->default()))
            ->join('taxonomy_translations as words', fn (JoinClause $join) => $join->on('words.site_id', '=', 'routes.site_id')->on('words.taxonomy_id', '=', 'routes.taxonomy_id')->where('words.locale', $locale))
            ->selectRaw('words.name as title');

        return $this->titled($candidates, $named, 'candidates.level, candidates.position, candidates.id', $limit);
    }

    /**
     * At most EXAMINE items with words in $locale (drafts too, and every type of entry), whichever the index
     * gives first: in the order of the words, not of the dates.
     *
     * @template TWords of EntryTranslation|ProductTranslation
     *
     * @param  Builder<TWords>  $words
     * @return Builder<TWords>
     */
    private function writtenIn(Builder $words, string $item, string $locale): Builder
    {
        return $words->where('locale', $locale)->limit(self::EXAMINE)->select($item);
    }

    /** @return Builder<Entry> entries a visitor can open, whatever the language */
    private function openEntries(): Builder
    {
        return Entry::query()
            ->where('entries.status', 'published')
            ->whereNotIn('entries.ulid', $this->thankYou->all())
            ->where(fn (Builder $query) => $query->whereNull('entries.expires_at')->orWhere('entries.expires_at', '>', now()));
    }

    /** @return Builder<SiteRoute> the address and title in $locale of one candidate entry, written and published in it */
    private function entryIn(string $locale): Builder
    {
        return $this->named($locale)->whereColumn('routes.entry_id', 'candidates.id')
            ->join('entry_translations as words', fn (JoinClause $join) => $join->on('words.site_id', '=', 'routes.site_id')->on('words.entry_id', '=', 'routes.entry_id')->where('words.locale', $locale)->where('words.status', 'published'))
            ->selectRaw('words.title as title');
    }

    /** @return Builder<SiteRoute> one address in $locale */
    private function named(string $locale): Builder
    {
        return SiteRoute::query()->where('routes.locale', $locale)->select('routes.path')->orderBy('routes.id')->limit(1);
    }

    /**
     * The first $limit of $candidates that have an address and a title, $named, looked up one candidate at a
     * time (lateral): as a plain join the planner may read the address index of every website from end to end
     * to meet a thousand rows.
     *
     * @param  Builder<SiteRoute>  $named
     * @param  literal-string  $order
     * @return list<array{path: string, title: string, ends: string|null}>
     */
    private function titled(QueryBuilder $candidates, Builder $named, string $order, int $limit): array
    {
        return array_values(DB::query()->fromSub($candidates, 'candidates')->joinLateral($named->toBase(), 'named')
            ->orderByRaw($order)->limit($limit)->get(['named.path', 'named.title', 'candidates.expires_at'])
            ->map(fn (object $row): array => ['path' => Cast::string($row->path), 'title' => Cast::string($row->title), 'ends' => is_string($row->expires_at) ? $row->expires_at : null])
            ->all());
    }

    /**
     * Public addresses left after $since (a Unix time), so a search engine can drop them: the old
     * address of a listed page that moved (RouteSync's redirect) and the address of a live page or
     * product put in the trash. At most $limit of each, the latest first.
     *
     * Only addresses the sitemap could have listed: no thank-you page, nothing the website's plan hides, no product
     * without a text in the route's language, no page taken back to a draft (not told apart from one never shown), and no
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
                    ->whereRaw(...app(LegalDocumentSection::class)->openEntry('entries.id'))
                    ->tap(static fn (Builder $visible) => app(HiddenSections::class)->exceptPosts($visible))
                    ->whereHas('translations', fn (Builder $translation) => $translation
                        ->whereColumn('entry_translations.locale', 'routes.locale')->where('entry_translations.status', 'published'))->toBase())
                ->when(app(PlanWrites::class)->productsShown(), fn (Builder $query) => $query->orWhereExists(Product::onlyTrashed()->whereColumn('products.id', 'routes.product_id')->where('status', 'published')->where('deleted_at', '>', $after)
                    ->whereHas('translations', fn (Builder $translation) => $translation
                        ->whereColumn('product_translations.locale', 'routes.locale'))->toBase())))
            ->orderByDesc('id')
            ->limit($limit)
            ->toBase()
            ->get(['path', 'locale']);

        return array_values($moved->concat($trashed)
            ->map(fn (object $row): array => ['path' => Cast::string($row->path), 'locale' => Cast::string($row->locale)])
            ->all());
    }

    /**
     * SQL: when the file of a route's library document was put on it or last replaced (LegalDocumentFiles),
     * NULL for any other route. A website without the section reads no file at all; elsewhere it is one
     * probe of the post's own attachments a row.
     *
     * @return array{0: literal-string, 1: list<int|string>}
     */
    private function fileDay(): array
    {
        [$held, $bindings] = LegalDocumentSection::held(DocumentLibrary::KEY);

        return [
            "case when routes.entry_id is not null and cardinality({$held}) > 0 then
                (select to_timestamp(".LegalDocumentFiles::changedSql().") from mediables
                    join media on media.site_id = mediables.site_id and media.id = mediables.media_id and media.deleted_at is null
                    where mediables.site_id = routes.site_id and mediables.mediable_type = 'entry' and mediables.mediable_id = routes.entry_id
                        and mediables.collection = '".LegalDocumentFiles::COLLECTION."'
                        and exists (select 1 from entry_taxonomies shelf where shelf.site_id = routes.site_id and shelf.entry_id = routes.entry_id
                            and shelf.position = 0 and shelf.taxonomy_id = any ({$held}))
                    order by mediables.sort_order, mediables.id limit 1) end",
            [...$bindings, ...$bindings],
        ];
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
        // what the website's plan hides is part of the key: a plan change shows at once
        return 'sitemap-plan:v1:'.$this->site->id().':'.$max.app(HiddenSections::class)->cacheKey();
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
        // Nor is anything the website's plan hides.
        $hidden = app(HiddenSections::class);
        [$shown, $shownBindings] = $hidden->postsSql();
        $products = app(PlanWrites::class)->productsShown();
        // A website whose plan leaves the «Văn bản» section out answers 404 on its pages: none is listed.
        $section = app(LegalDocumentSection::class);
        [$openPost, $openBindings] = $section->openEntry('e.id');
        [$filled, $filledBindings] = app(CategoryContent::class)->sql('taxonomy_translations', $this->locales->default());

        return SiteRoute::query()
            ->whereIn('locale', $this->locales->public())
            ->where(function (Builder $query) use ($thankYou, $hidden, $shown, $shownBindings, $products, $section, $openPost, $openBindings, $filled, $filledBindings): void {
                $query->whereHas('entry', fn (Builder $entry) => $entry
                    ->where('status', 'published')
                    ->whereNotIn('entries.ulid', $thankYou)
                    ->tap(static fn (Builder $visible) => $hidden->exceptPosts($visible))
                    ->whereRaw(...$section->openEntry('entries.id'))
                    ->whereHas('translations', fn (Builder $translation) => $translation
                        ->whereColumn('entry_translations.locale', 'routes.locale')
                        ->where('entry_translations.status', 'published')))
                    ->orWhereHas('taxonomy', fn (Builder $taxonomy) => $taxonomy
                        ->tap(static fn (Builder $visible) => $hidden->exceptCategories($visible))
                        ->whereRaw(...$section->openCategory('taxonomies.id'))
                        ->whereHas('translations', fn (Builder $translation) => $translation
                            ->whereColumn('taxonomy_translations.locale', 'routes.locale')
                            ->where(fn (Builder $kind) => $kind->whereRaw('taxonomies.vocabulary = ?', [Taxonomy::TAG])->orWhereRaw($filled, $filledBindings)))
                        // a tag page is listed once it holds two posts published in the route's language
                        // (it is noindex until then): at most two pivot rows read per tag, with no COUNT
                        ->where(fn (Builder $kind) => $kind->where('taxonomies.vocabulary', '!=', Taxonomy::TAG)
                            ->orWhereRaw('cardinality(array(select 1 from entry_taxonomies et
                                join entries e on e.site_id = et.site_id and e.id = et.entry_id
                                    and e.type = \'post\' and e.status = \'published\' and e.deleted_at is null
                                where et.site_id = taxonomies.site_id and et.taxonomy_id = taxonomies.id and et.position >= ? and '.$openPost.'
                                    and exists (select 1 from entry_translations t where t.site_id = e.site_id and t.entry_id = e.id
                                        and t.locale = routes.locale and t.status = \'published\')'.$shown.'
                                limit 2)) = 2', [Entry::FACET_POSITION_BASE, ...$openBindings, ...$shownBindings])))
                    ->when($products, fn (Builder $query) => $query->orWhereIn('product_id', app(CatalogMode::class)->listed(Product::query())
                        ->select('products.id')
                        ->where('status', 'published')
                        ->whereHas('translations', fn (Builder $translation) => $translation
                            ->whereColumn('product_translations.locale', 'routes.locale'))));
            });
    }
}
