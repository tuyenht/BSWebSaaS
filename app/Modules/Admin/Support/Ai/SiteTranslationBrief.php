<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Shared\Ai\Content\TranslationRules;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Context\SiteIdentity;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * What the AI is told about the website when it translates one of its posts, pages or products, read
 * cheaply: the brand in both languages, the tagline and short description from «Thông tin chung»
 * (site() — SiteIdentity, one query per language, the two the brand already took), and the fixed
 * terms, names the website already shows in both languages as source → target pairs, so a category,
 * page or product is named the same way in every post: the item's own categories (always, one query)
 * and, among the website's other names, those the texts being translated hold (one more query, see
 * siteNames()). Nothing else of the profile (no address, phone, e-mail or representative) and nothing
 * personal.
 *
 * Reads in the current site's tenant context; every table is filtered by site_id explicitly on top of
 * RLS. Holds no state.
 */
final readonly class SiteTranslationBrief
{
    /** The most categories, and the most navigation pages of each kind, a call looks at. */
    private const int SITE_NAMES = 500;

    /** The most products a call looks at: the most recently updated published ones. */
    private const int PRODUCT_NAMES = 200;

    /** Shortest name (folded) taken from the website: a one-letter name would match everywhere. */
    private const int NAME_CHARS = 2;

    public function __construct(private SiteIdentity $identity) {}

    /**
     * The brand in the source language and, when the target language has its own name (SiteIdentity
     * falls back to the default language's), that one; the tagline and short description in the target
     * language, else as the source language shows them.
     *
     * @return array{brand: string|null, targetBrand: string|null, tagline: string|null, about: string|null}
     */
    public function site(string $from, string $to): array
    {
        $source = $this->identity->for($from) ?? [];
        $target = $this->identity->for($to) ?? [];
        $brand = self::text($source['name'] ?? null);
        $own = self::text($target['name'] ?? null);

        return [
            'brand' => $brand,
            'targetBrand' => $own !== $brand ? $own : null,
            'tagline' => self::text($target['tagline'] ?? null) ?? self::text($source['tagline'] ?? null),
            'about' => self::text($target['description'] ?? null) ?? self::text($source['description'] ?? null),
        ];
    }

    /**
     * The fixed terms of a post or page: its categories (not its tags or other facet terms) named in
     * both languages, then the website's other names its texts hold, at most TranslationRules::FIXED_TERMS.
     *
     * @param  list<string>  $texts  the texts being translated
     * @return list<array{string, string}>
     */
    public function entryTerms(int $siteId, int $entryId, string $from, string $to, array $texts): array
    {
        return self::merged(
            $this->terms('entry_taxonomies', 'entry_id', $siteId, $entryId, $from, $to),
            $this->siteNames($siteId, $from, $to, $texts, exceptEntry: $entryId),
        );
    }

    /**
     * The fixed terms of a product: its categories named in both languages, then the website's other
     * names its texts hold, at most TranslationRules::FIXED_TERMS.
     *
     * @param  list<string>  $texts  the texts being translated
     * @return list<array{string, string}>
     */
    public function productTerms(int $siteId, int $productId, string $from, string $to, array $texts): array
    {
        return self::merged(
            $this->terms('product_taxonomies', 'product_id', $siteId, $productId, $from, $to),
            $this->siteNames($siteId, $from, $to, $texts, exceptProduct: $productId),
        );
    }

    /**
     * One query: the item's categories in pivot order (the main one first), each with its name in both
     * languages, at most TranslationRules::FIXED_TERMS; a name that reads the same in both is left out.
     *
     * @return list<array{string, string}>
     */
    private function terms(string $pivot, string $owner, int $siteId, int $id, string $from, string $to): array
    {
        $rows = DB::table($pivot.' as p')
            ->join('taxonomy_translations as s', static fn (JoinClause $join) => $join->on('s.taxonomy_id', '=', 'p.taxonomy_id')
                ->on('s.site_id', '=', 'p.site_id')->where('s.locale', '=', $from))
            ->join('taxonomy_translations as t', static fn (JoinClause $join) => $join->on('t.taxonomy_id', '=', 'p.taxonomy_id')
                ->on('t.site_id', '=', 'p.site_id')->where('t.locale', '=', $to))
            ->where('p.site_id', $siteId)
            ->where('p.'.$owner, $id)
            ->where('p.position', '<', Entry::FACET_POSITION_BASE)
            ->orderBy('p.position')
            ->orderBy('p.taxonomy_id')
            ->limit(TranslationRules::FIXED_TERMS)
            ->get(['s.name as source', 't.name as target']);

        $terms = [];
        foreach ($rows as $row) {
            $source = self::text($row->source ?? null);
            $target = self::text($row->target ?? null);
            if ($source !== null && $target !== null && $source !== $target) {
                $terms[$source] = [$source, $target];
            }
        }

        return array_values($terms);
    }

    /**
     * The website's names in both languages that the texts hold as a whole word (accents and case
     * ignored, VietnameseFold, as TranslationLint matches a brand), in one query whatever their number:
     *
     *  - its categories of every kind but tags (free keywords, often common words): at most
     *    SITE_NAMES, the busiest first (items_count has no index: this part reads the website's
     *    taxonomies through the (site_id, vocabulary) index and sorts them, which stays cheap because
     *    a website has few taxonomies compared with its entries or products);
     *  - the titles of its navigation pages, published in both languages: the top-level pages (at most
     *    SITE_NAMES, in the page tree's order) and the posts or pages a live menu item links to (at most
     *    SITE_NAMES);
     *  - its product names: among the PRODUCT_NAMES published products updated last, those named in
     *    both languages.
     *
     * The pages and products parts take their rows from an index led by site_id and stop at their
     * limit before the names are joined, so a website with millions of products reads at most
     * PRODUCT_NAMES of them. Only items the storefront shows (published, publish time passed) count. The item
     * being translated is left out (its own name would hold its old translation). Categories first,
     * then pages, then products; within each, the longer name first (the more precise one).
     *
     * @param  list<string>  $texts
     * @return list<array{string, string}>
     */
    private function siteNames(int $siteId, string $from, string $to, array $texts, ?int $exceptEntry = null, ?int $exceptProduct = null): array
    {
        // the texts as a reader sees them: tags out (a word on each side of one stays a word), entities decoded
        $plain = html_entity_decode((string) preg_replace('/<[^>]*>/u', ' ', implode("\n", $texts)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $haystack = self::fold($plain);
        if (trim($haystack) === '') {
            return [];
        }

        $categories = DB::table('taxonomies')->where('site_id', $siteId)->where('vocabulary', '<>', Taxonomy::TAG)
            ->orderByDesc('items_count')->orderBy('id')->limit(self::SITE_NAMES)->select('id');
        $topPages = DB::table('entries')->where('site_id', $siteId)->whereRaw("type = 'page'")->whereNull('parent_id')->whereNull('deleted_at')
            ->where('status', 'published')->orderBy('position')->orderBy('id')->limit(self::SITE_NAMES)->select('id');
        $menuTargets = DB::table('menu_items')->where('site_id', $siteId)->where('routable_type', (new Entry)->getMorphClass())
            ->whereNull('deleted_at')->whereNotNull('routable_id')->distinct()
            ->orderBy('routable_id')->limit(self::SITE_NAMES)->select('routable_id as id');
        $products = DB::table('products')->where('site_id', $siteId)->where('status', 'published')->whereNull('deleted_at')
            ->whereRaw('(published_at IS NULL OR published_at <= now())')
            ->when($exceptProduct !== null, static fn (Builder $query) => $query->where('id', '<>', $exceptProduct))
            ->orderByRaw('updated_at DESC NULLS LAST')->orderByDesc('id')->limit(self::PRODUCT_NAMES)->select('id');

        $rows = self::named($categories, 1, 'taxonomy_translations', 'taxonomy_id', 'name', $siteId, $from, $to)
            ->unionAll(self::pageTitles($topPages, $siteId, $from, $to, $exceptEntry))
            ->unionAll(self::pageTitles($menuTargets, $siteId, $from, $to, $exceptEntry))
            ->unionAll(self::named($products, 3, 'product_translations', 'product_id', 'name', $siteId, $from, $to))
            ->get();

        $candidates = [];
        foreach ($rows as $row) {
            $source = self::text($row->source ?? null);
            $target = self::text($row->target ?? null);
            if ($source === null || $target === null || $source === $target) {
                continue;
            }
            $folded = self::fold($source);
            if (mb_strlen($folded) < self::NAME_CHARS || ! str_contains($haystack, $folded)
                || preg_match('/(?<![\p{L}\p{N}])'.preg_quote($folded, '/').'(?![\p{L}\p{N}])/u', $haystack) !== 1) {
                continue;
            }
            $candidates[] = ['kind' => Cast::int($row->kind ?? 0), 'folded' => $folded, 'pair' => [$source, $target]];
        }
        // a fixed order whatever the row order: kind, longer name first, then the names themselves
        usort($candidates, static fn (array $a, array $b): int => [$a['kind'], mb_strlen($b['pair'][0]), $a['pair'][0], $a['pair'][1]]
            <=> [$b['kind'], mb_strlen($a['pair'][0]), $b['pair'][0], $b['pair'][1]]);

        $found = [];
        foreach ($candidates as $candidate) {
            $found[$candidate['folded']] ??= $candidate['pair'];
        }

        return array_values($found);
    }

    /**
     * The rows $ids picks (a bounded subquery selecting `id`), each with its $column in both languages;
     * $kind orders the parts (1 categories, 2 pages, 3 products).
     *
     * @param  1|2|3  $kind
     */
    private static function named(Builder $ids, int $kind, string $table, string $key, string $column, int $siteId, string $from, string $to): Builder
    {
        return DB::query()->fromSub($ids, 'x')
            ->join($table.' as s', static fn (JoinClause $join) => $join->on('s.'.$key, '=', 'x.id')
                ->where('s.site_id', '=', $siteId)->where('s.locale', '=', $from))
            ->join($table.' as t', static fn (JoinClause $join) => $join->on('t.'.$key, '=', 'x.id')
                ->where('t.site_id', '=', $siteId)->where('t.locale', '=', $to))
            ->select(['s.'.$column.' as source', 't.'.$column.' as target'])
            ->selectRaw(match ($kind) {
                1 => '1 as kind', 2 => '2 as kind', 3 => '3 as kind'
            });
    }

    /**
     * The titles of the published entries $ids picks, published in both languages ($except left out).
     */
    private static function pageTitles(Builder $ids, int $siteId, string $from, string $to, ?int $except = null): Builder
    {
        return self::named($ids, 2, 'entry_translations', 'entry_id', 'title', $siteId, $from, $to)
            ->join('entries as e', static fn (JoinClause $join) => $join->on('e.id', '=', 'x.id')->where('e.site_id', '=', $siteId))
            ->whereNull('e.deleted_at')->where('e.status', 'published')
            ->where('s.status', 'published')->where('t.status', 'published')
            ->whereRaw('(e.published_at IS NULL OR e.published_at <= now())')
            ->when($except !== null, static fn (Builder $query) => $query->where('e.id', '<>', $except));
    }

    /**
     * The item's own terms first, then the website's names, each name once, at most
     * TranslationRules::FIXED_TERMS.
     *
     * @param  list<array{string, string}>  $own
     * @param  list<array{string, string}>  $site
     * @return list<array{string, string}>
     */
    private static function merged(array $own, array $site): array
    {
        $terms = [];
        foreach ([...$own, ...$site] as [$source, $target]) {
            $terms[self::fold($source)] ??= [$source, $target];
        }

        return array_slice(array_values($terms), 0, TranslationRules::FIXED_TERMS);
    }

    /** A name or text as it is matched: accents and case folded, no-break spaces and runs of spaces as one space. */
    private static function fold(string $value): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', VietnameseFold::text($value)));
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text !== '' ? $text : null;
    }
}
