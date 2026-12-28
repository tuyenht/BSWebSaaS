<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Entries\PublicVersions;
use App\Modules\Admin\Support\Search\SearchContext;
use App\Modules\Admin\Support\Search\SearchQuery;
use App\Modules\Cms\Models\Entry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\SiteSearchWords;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Shared\Support\WordRange;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The published pages of the current website that match what a member typed in the «Trang cảm ơn» search
 * of the form editor, the most recently changed first: every word typed starts a word of a title in some
 * language (`entry_search_words`, accents and case aside), or an address starts with the text (the slug,
 * in any language).
 *
 * The word and address indexes hold the posts too, so neither is ever read whole. As in the admin search
 * (SearchContext), each word typed, and the address, is first counted up to GATHER:
 * - the rarest word is under it: only the items that word names are tested (every match is found);
 * - even the rarest word is more common: the newest WALK published pages are tested one by one, until
 *   enough match. Every match is found on a website of up to WALK published pages. On a larger one a page
 *   older than those may be missed; the result then says it is `partial`.
 * The address goes either way on its own count, apart from the words.
 */
final readonly class ThanksPageSearch
{
    /** Most published pages tested one by one when what is typed is too common to start from. */
    public const int WALK = 1500;

    /** The pages of one website visitors can open in some language, the ones a search may return (as PublicVersions::open()). */
    private const string PAGES = "e.site_id = ? and e.type = 'page' and e.status = 'published' and e.deleted_at is null"
        ." and exists (select 1 from entry_translations o where o.site_id = e.site_id and o.entry_id = e.id and o.status = 'published' and o.locale = any (?::text[]))";

    /** As the list shows them: the newest change first. */
    private const string NEWEST = 'order by e.updated_at desc, e.id desc limit ?';

    public function __construct(
        private CurrentSite $site,
        private SiteLocale $locales,
        private PublicVersions $versions,
    ) {}

    /**
     * At most $limit pages (id, ulid, status) with their titles, whether more match, and whether older
     * pages were left untested; null when $query holds nothing to search for.
     *
     * @param  positive-int  $limit
     * @return array{pages: Collection<int, Entry>, more: bool, partial: bool}|null
     */
    public function find(SearchQuery $query, int $limit): ?array
    {
        if (! $query->searchable()) {
            return null;
        }
        $address = self::address($query->text);
        [$words, $slugs] = $this->counts($query->needles, $address);
        $byWords = min($words) > 0;
        $walkWords = $byWords && SearchContext::walks($words);
        $walkSlugs = $slugs > SearchContext::GATHER;

        $site = $this->site->id();
        $locales = '{'.implode(',', $this->locales->enabled()).'}';
        $open = '{'.implode(',', $this->locales->public()).'}';
        [$named, $namedBindings] = $this->named($query->needles, $locales);
        [$range, $values] = self::slugRange($address);
        $parts = [];
        $b = [];
        if ($byWords && ! $walkWords) {
            [$rarest, $rarestValues] = WordRange::of('w.word', $query->needles[SearchContext::rarest($words)]);
            $parts[] = '(select e.id, false as walked from entries e where '.self::PAGES.' and e.id = any (array('
                ."select w.entry_id from entry_search_words w where w.site_id = ? and w.locale = any (?::text[]) and {$rarest} and w.weight = ?"
                .")) and {$named} ".self::NEWEST.')';
            $b = [...$b, $site, $open, $site, $locales, ...$rarestValues, SiteSearchWords::TITLE, ...$namedBindings, $limit + 1];
        }
        if ($slugs > 0 && ! $walkSlugs) {
            $parts[] = '(select e.id, false as walked from entries e where '.self::PAGES.' and e.id = any (array('
                ."select t.entry_id from entry_translations t where t.site_id = ? and t.locale = any (?::text[]) and {$range}"
                .')) '.self::NEWEST.')';
            $b = [...$b, $site, $open, $site, $locales, ...$values, $limit + 1];
        }
        if ($walkWords || $walkSlugs) {
            $tests = [];
            $b = [...$b, $site, $open, self::WALK];
            if ($walkWords) {
                $tests[] = $named;
                $b = [...$b, ...$namedBindings];
            }
            if ($walkSlugs) {
                $tests[] = "(select bool_or({$range}) from entry_translations t where t.site_id = ? and t.entry_id = e.id and t.locale = any (?::text[]))";
                $b = [...$b, ...$values, $site, $locales];
            }
            $parts[] = '(select e.id, true as walked from (select e.id, e.updated_at from entries e where '.self::PAGES.' '.self::NEWEST.') e'
                .' where '.implode(' or ', $tests).' '.self::NEWEST.')';
            $b[] = $limit + 1;
        }

        $ids = [];
        $walked = 0;
        foreach ($parts === [] ? [] : DB::select(implode(' union all ', $parts), $b) as $row) {
            $row = (array) $row;
            $ids[] = Cast::int($row['id'] ?? 0);
            $walked += ($row['walked'] ?? false) === true ? 1 : 0;
        }
        $pages = $this->pages()->whereIn('id', array_unique($ids))
            ->with(['translations' => fn ($q) => $q->select(['id', 'entry_id', 'locale', 'title'])])
            ->orderByDesc('updated_at')->orderByDesc('id')->limit($limit + 1)->get(['id', 'ulid', 'status']);

        return [
            'pages' => $pages->take($limit),
            'more' => $pages->count() > $limit,
            // the walk stopped at its last page, not because enough matched, and the website has older ones
            'partial' => ($walkWords || $walkSlugs) && $walked <= $limit
                && $this->pages()->offset(self::WALK)->limit(1)->exists(),
        ];
    }

    /** @return Builder<Entry> */
    private function pages(): Builder
    {
        return $this->versions->open(Entry::query()->where('type', 'page'));
    }

    /**
     * How many word rows start with each needle, and how many addresses start with $address, each counted
     * up to GATHER + 1 in each language, in one statement. The addresses are counted in the slug index's own
     * order: with a bare LIMIT the planner may read the whole table instead, other websites' rows first.
     *
     * @param  list<string>  $needles
     * @return array{0: non-empty-list<int>, 1: int}
     */
    private function counts(array $needles, string $address): array
    {
        $site = $this->site->id();
        $locales = $this->locales->enabled();
        $select = [];
        $b = [];
        foreach ($needles as $i => $needle) {
            [$count, $values] = SearchContext::entryWordCount($needle, $site, $locales);
            $select[] = "{$count} as w{$i}";
            $b = [...$b, ...$values];
        }
        $slugs = ['0'];
        [$range, $values] = self::slugRange($address);
        foreach ($address === '' ? [] : $locales as $locale) {
            $slugs[] = "(select count(*) from (select 1 from entry_translations t where t.site_id = ? and t.locale = ? and {$range} order by t.slug::text using ~<~ limit ?) as bounded)";
            $b = [...$b, $site, $locale, ...$values, SearchContext::GATHER + 1];
        }
        $select[] = implode(' + ', $slugs).' as slugs';
        $row = (array) DB::selectOne('select '.implode(', ', $select), $b);
        $words = array_map(static fn (int $i): int => Cast::int($row["w{$i}"] ?? 0), array_keys($needles));

        return [$words === [] ? [0] : $words, Cast::int($row['slugs'] ?? 0)];
    }

    /**
     * Whether every needle starts a word of a title of the page `e`: its own words are read once, by its
     * id, whatever the number of needles (an EXISTS per needle would let the planner read every word of
     * the website that starts with it).
     *
     * @param  list<string>  $needles
     * @return array{0: string, 1: list<int|string>}
     */
    private function named(array $needles, string $locales): array
    {
        $all = [];
        $b = [];
        foreach ($needles as $needle) {
            [$range, $values] = WordRange::of('w.word', $needle);
            $all[] = "bool_or({$range})";
            $b = [...$b, ...$values];
        }

        return [
            '(select '.implode(' and ', $all).' from entry_search_words w where w.site_id = ? and w.entry_id = e.id and w.locale = any (?::text[]) and w.weight = ?)',
            [...$b, $this->site->id(), $locales, SiteSearchWords::TITLE],
        ];
    }

    /**
     * The addresses that start with $address: the byte-wise operators are leakproof, so the
     * (site_id, locale, slug) index serves them under RLS.
     *
     * @return array{0: literal-string, 1: list<string>}
     */
    private static function slugRange(string $address): array
    {
        return ['t.slug::text ~>=~ ? and t.slug::text ~<~ ?', [$address, (string) WordRange::upperBound($address)]];
    }

    /** The text as a slug starts: the last part of an address typed, folded, words joined by «-». */
    private static function address(string $text): string
    {
        $parts = explode('/', trim($text, '/ '));

        return trim((string) preg_replace('/[^a-z0-9]+/', '-', VietnameseFold::text((string) end($parts))), '-');
    }
}
