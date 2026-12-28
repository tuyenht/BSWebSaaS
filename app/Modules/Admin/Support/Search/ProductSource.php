<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Search;

use App\Modules\Admin\Support\LangName;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\WordRange;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Support\Facades\DB;

/**
 * Products («Sản phẩm»): a group only on a site entitled to the catalog, for a member with
 * `catalog.view` (the products list's own gate); a member limited to some product categories finds
 * only the products whose main category lies inside them, as the list shows them. Every status
 * except the Trash.
 *
 * Matching: every needle starts a word of a name (any language) or of the SKU, its endings included
 * (product_search_words, the admin products search's own table), or the product sits in a category
 * whose own words hold them all (ranked after a name). With a language filter, only products that
 * have a translation in it. Then the newest edit first. Candidates, walk and counts as EntrySource
 * (the walk examines only products inside the member's limits, so where it goes on names none outside;
 * for a member with limits it reads at most SCAN products a page to find them).
 */
final readonly class ProductSource implements SearchSource
{
    public const string KEY = 'products';

    private const int WORD_WEIGHT = 1;

    private const int CATEGORY_WEIGHT = 2;

    private const int NO_WEIGHT = 9;

    public function __construct(
        private CategoryScopes $scopes,
        private Entitlement $entitlement,
    ) {}

    public function groups(SearchContext $ctx, int $rows, bool $count): array
    {
        if (! $this->allowed($ctx)) {
            return [];
        }
        $group = $this->read($ctx, null, $rows, $count, false);

        return $group === null ? [] : [$group];
    }

    public function more(SearchContext $ctx, string $key, ?string $after, int $rows): ?SearchGroup
    {
        if ($key !== self::KEY || ! $this->allowed($ctx)) {
            return null;
        }
        $cursor = $after === null ? null : SearchCursor::parse($after);
        if ($after !== null && $cursor === null) {
            return new SearchGroup(self::KEY, self::label(), []);
        }

        return $this->read($ctx, $cursor, $rows, true, true) ?? new SearchGroup(self::KEY, self::label(), []);
    }

    private function allowed(SearchContext $ctx): bool
    {
        return in_array('catalog', $this->entitlement->entitledModuleKeys(), true) && $ctx->user->can('catalog.view');
    }

    private static function label(): string
    {
        return Cast::string(__('admin.catalog'));
    }

    /**
     * @param  positive-int  $rows
     */
    private function read(SearchContext $ctx, ?SearchCursor $after, int $rows, bool $count, bool $continued): ?SearchGroup
    {
        $site = $ctx->siteId;
        $q = $ctx->q;
        $plan = $ctx->plan();
        $counts = $plan['products'];
        $cats = $plan['categories'];
        $byWords = $counts !== [] && min($counts) > 0;
        if (! $byWords && $cats === []) {
            return null;
        }
        $walk = $byWords && SearchContext::walks($counts);
        $allowed = $this->scopes->allowedTaxonomyIds($ctx->user, CategoryScopes::PRODUCTS);

        // the main category (position 0) is one the member may see products in
        $within = 'exists (select 1 from product_taxonomies m where m.site_id = ? and m.product_id = p.id and m.position = 0 and m.taxonomy_id = any (?::bigint[]))';
        $withinBindings = $allowed === null ? [] : [$site, SearchContext::pgInts($allowed)];

        $b = [];
        $scan = SearchContext::EXAMINE;
        if ($walk) {
            // the newest products the member may see: where the walk ends is one of them, never one outside their limits
            [$past, $pastBindings] = $after === null ? ['', []] : $after->walkedPast('p', 'products', $site);
            // the window `win` reads the newest products in the index order; the member's limits (a row
            // lookup per product) then keep those they may see, over at most SCAN products
            $scan = $allowed === null ? $scan : SearchContext::SCAN;
            $sql = 'with win as (select p.id, p.updated_at from products p where p.site_id = ? and p.deleted_at is null'
                .($past === '' ? '' : " and {$past}").' order by p.updated_at desc nulls last, p.id desc limit ?)'
                .', c as (select p.id, p.updated_at from win p'.($allowed === null ? '' : " where {$within}")
                .' order by p.updated_at desc nulls last, p.id desc limit ?)';
            $b = [$site, ...$pastBindings, $scan, ...$withinBindings, SearchContext::EXAMINE];
        } else {
            $parts = [];
            if ($byWords) {
                [$range, $values] = WordRange::of('w.word', $q->needles[SearchContext::rarest($counts)]);
                $parts[] = "(select w.product_id as id from product_search_words w where w.site_id = ? and {$range})";
                $b = [...$b, $site, ...$values];
            }
            if ($cats !== []) {
                $parts[] = '(select pc.product_id as id from product_taxonomies pc where pc.site_id = ? and pc.taxonomy_id = any (?::bigint[]) order by pc.product_id desc limit ?)';
                $b = [...$b, $site, SearchContext::pgInts($cats), SearchContext::GATHER];
            }
            $sql = 'with c as ('.implode(' union ', $parts).')';
        }

        $sql .= ', v as materialized (select p.id, p.ulid, p.sku, p.status, coalesce((extract(epoch from p.updated_at) * 1000000)::bigint, 0) as us';
        foreach ($q->needles as $i => $needle) {
            if ($byWords) {
                [$range, $values] = WordRange::of('x.word', $needle);
                $sql .= ", exists (select 1 from product_search_words x where x.site_id = ? and x.product_id = p.id and {$range}) as w{$i}";
                $b = [...$b, $site, ...$values];
            } else {
                $sql .= ", false as w{$i}";
            }
        }
        if ($cats !== []) {
            $sql .= ', exists (select 1 from product_taxonomies pc where pc.site_id = ? and pc.product_id = p.id and pc.taxonomy_id = any (?::bigint[])) as in_cat';
            $b = [...$b, $site, SearchContext::pgInts($cats)];
        } else {
            $sql .= ', false as in_cat';
        }
        $sql .= ' from products p where p.site_id = ? and p.id = any (array(select id from c)) and p.deleted_at is null';
        $b[] = $site;
        if ($allowed !== null) {
            $sql .= " and {$within}";
            $b = [...$b, ...$withinBindings];
        }
        if ($q->locale !== null) {
            $sql .= ' and exists (select 1 from product_translations t where t.site_id = ? and t.product_id = p.id and t.locale = ?)';
            $b = [...$b, $site, $q->locale];
        }
        $sql .= ')';

        $all = implode(' and ', array_map(static fn (int $i): string => "v.w{$i}", array_keys($q->needles)));
        $sql .= ", r as (select v.id, v.ulid, v.sku, v.status, v.us, case when {$all} then ".self::WORD_WEIGHT
            .' when v.in_cat then '.self::CATEGORY_WEIGHT.' else '.self::NO_WEIGHT." end as weight from v where ({$all} or v.in_cat))";
        $sql .= ', f as (select r.* from r';
        if ($after !== null) {
            [$later, $laterBindings] = $after->after('r', 'products', $site, $walk);
            $sql .= " where {$later}";
            $b = [...$b, ...$laterBindings];
        }
        $order = $walk ? 'f.us desc, f.id desc' : 'f.weight, f.us desc, f.id desc';
        $sql .= "), ranked as (select f.*, row_number() over (order by {$order}) as rn, count(*) over () as n from f)";

        $shown = 'select k.id, k.ulid, k.sku, k.status, k.weight, k.us, k.rn, k.n, tr.name,'
            .' array(select l.locale from product_translations l where l.site_id = ? and l.product_id = k.id order by l.locale) as langs'
            .' from ranked k left join lateral (select t.name from product_translations t where t.site_id = ? and t.product_id = k.id'
            .' order by t.locale = ? desc, t.locale) as tr on true where k.rn <= ?';
        $shownBindings = [$site, $site, $ctx->shownLocale, $rows + 1];
        if ($walk) {
            // whether older products may follow (EXAMINE examined, or SCAN read to find them), and the oldest examined
            $sql .= ', edge as (select ((select count(*) from c) >= ? or (select count(*) from win) >= ?) as goes_on,'
                .' oldest.updated_at as last_at, oldest.ulid as last_ulid'
                .' from (select 1) as one left join lateral (select l.updated_at, l.ulid from products l where l.site_id = ?'
                .' and l.id = (select o.id from c o order by o.updated_at nulls first, o.id limit 1)) as oldest on true)';
            $b = [...$b, SearchContext::EXAMINE, $scan, $site];
            $sql .= ' select x.*, edge.goes_on, coalesce((extract(epoch from edge.last_at) * 1000000)::bigint, 0) as last_us, edge.last_ulid'
                ." from edge left join ({$shown}) as x on true order by x.rn";
        } else {
            $sql .= " {$shown} order by k.rn";
        }
        $b = [...$b, ...$shownBindings];

        $n = 0;
        $edge = null;
        $items = [];
        foreach (DB::select($sql, $b) as $row) {
            $row = (array) $row;
            if ($walk && ($row['goes_on'] ?? false) === true && is_string($row['last_ulid'] ?? null)) {
                $edge = (new SearchCursor(0, Cast::int($row['last_us'] ?? 0), $row['last_ulid']))->encode();
            }
            if (($row['ulid'] ?? null) === null) {
                continue;   // the walk's window alone: nothing in it matched
            }
            $n = Cast::int($row['n'] ?? 0);
            $ulid = Cast::string($row['ulid']);
            $sku = Cast::string($row['sku'] ?? '');
            $langs = SearchContext::codes($row['langs'] ?? null);
            $items[] = [
                'hit' => new SearchHit(
                    Cast::string($row['name'] ?? '') !== '' ? Cast::string($row['name']) : $sku,
                    route('admin.catalog.edit', ['ulid' => $ulid]),
                    implode(' · ', array_values(array_filter([
                        self::label(),
                        $sku === '' ? '' : Cast::string(__('admin.search_sku', ['sku' => $sku])),
                        implode(', ', array_map(LangName::short(...), $langs)),
                    ], static fn (string $part): bool => $part !== ''))),
                    Cast::string($row['status'] ?? ''),
                    $langs,
                ),
                'cursor' => (new SearchCursor($walk ? 0 : Cast::int($row['weight'] ?? 0), Cast::int($row['us'] ?? 0), $ulid))->encode(),
            ];
        }
        if ($items === [] && ! ($continued && $edge !== null)) {
            return null;
        }
        $held = count($items) > $rows;
        $items = array_slice($items, 0, $rows);
        $last = $items === [] ? null : $items[array_key_last($items)]['cursor'];

        return new SearchGroup(
            self::KEY,
            self::label(),
            array_map(static fn (array $item): SearchHit => $item['hit'], $items),
            $count ? min($n, AdminSearch::CAP) : null,
            $count && $n > AdminSearch::CAP,
            $walk,
            $held ? $last : $edge,
        );
    }
}
