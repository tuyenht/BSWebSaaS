<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Legal;

use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One read of the public documents, newest day issued first (or, $back, oldest first): what they must be,
 * and how to find them without looking at every document of a large website.
 *
 * The rows are looked at in the order of the index (site_id, issued_on DESC, entry_id), or of the one led
 * by the issuer, a bounded number at a time; each is then checked by its own id. Written as subselects
 * with a LIMIT on purpose: PostgreSQL plans a join over all of the platform's websites, and what it
 * expects of one website (a few rows) made it read and sort every document of a large one. First the
 * newest NEAR, which fill a page as good as always. When they do not, whatever is rare enough of what is
 * asked (a word, a kind, a state: at most GATHER documents) is gathered whole; when nothing is, the newest
 * EXAMINE are looked at, and `beyond` names the document the next page goes on after. Steps without any
 * public document (a language few are translated into, a large import of drafts) are passed over, STEPS at most.
 *
 * Only a read by words or by state ever stops at EXAMINE: a kind's plain page is always complete.
 */
final readonly class LegalDocumentQuery
{
    /** Documents looked at first. */
    private const int NEAR = 1000;

    /** Most documents gathered for a kind's plain page, or by their state (EXAMINE by a word or a kind when there are words or a state to check too). */
    private const int GATHER = 50000;

    /** Most documents looked at, in order, for words or a state that are not rare. */
    private const int EXAMINE = 5000;

    /** Most steps of EXAMINE documents one read takes while none of them is public. */
    private const int STEPS = 10;

    /**
     * @param  list<int>  $within  the categories the documents are filed under
     * @param  list<int>  $section  the categories a document that `beyond` names may be filed under
     * @param  list<array{sql: literal-string, bindings: list<string>, start: bool, named: list<int>}>  $words  each word's condition on `w.word`, whether it may be the start of one, and the kinds it names
     * @param  array{0: literal-string, 1: list<string>}|null  $state  the condition on the facts `d` and its bindings
     * @param  array{0: string, 1: int}|null  $after  the day and the id the read goes on after
     */
    public function __construct(
        private int $site,
        private string $locale,
        private array $within,
        private array $section,
        private array $words = [],
        private ?array $state = null,
        private ?string $issuer = null,
        private ?int $year = null,
        private ?array $after = null,
        private bool $back = false,
        private ?int $except = null,
    ) {}

    /**
     * The first $limit documents. `beyond`: the read stopped before the last document with fewer than
     * $limit found, and this is the public id of the farthest one it looked at.
     *
     * @param  positive-int  $limit
     * @return array{rows: Collection<int, LegalDocumentDetail>, beyond: string|null}
     */
    public function first(int $limit): array
    {
        [$rows, $seen] = $this->read($this->keys(self::NEAR), $limit);
        if ($rows->count() >= $limit || $seen < self::NEAR) {
            return ['rows' => $rows, 'beyond' => null];
        }

        $cut = $this->words !== [] || $this->state !== null;
        $most = $cut ? self::EXAMINE : self::GATHER;
        $rare = $this->rare();
        [$counts, $left] = $this->sizes($rare, $most);
        $fewest = min($counts);
        if ($fewest === 0) {
            return ['rows' => new Collection, 'beyond' => null];
        }
        if ($fewest <= $most && $fewest < $left) {
            [$rows] = $this->read($this->gathered($rare[(int) array_search($fewest, $counts, true)], $most), $limit);

            return ['rows' => $rows, 'beyond' => null];
        }
        if ($this->state !== null) {
            // no index knows the state: all of the website's facts are read once, by themselves, before anything is looked up
            [$rows, $seen] = $this->read($this->gathered($this->inState($this->state), self::GATHER), $limit);
            if ($seen <= self::GATHER) {
                return ['rows' => $rows, 'beyond' => null];
            }
        }

        if (! $cut) {
            [$rows] = $this->read($this->keys(null), $limit);

            return ['rows' => $rows, 'beyond' => null];
        }

        $rows = new Collection;
        $step = $this;
        for ($steps = 1; $steps <= self::STEPS; $steps++) {
            [$found, $seen] = $step->read($step->keys(self::EXAMINE), $limit - $rows->count());
            $rows = $rows->concat($found)->values();
            if ($rows->count() >= $limit || $seen < self::EXAMINE) {
                break;
            }
            if (($beyond = $step->farthest()) !== null) {
                return ['rows' => $rows, 'beyond' => $beyond];
            }
            $step = $step->onward();
        }

        return ['rows' => $rows, 'beyond' => null];
    }

    /**
     * SQL: the documents in order, by the index alone, at most $limit (null: all of them, read as far as
     * asked), and how many those are (0 without a limit).
     *
     * @return array{with: string, withBindings: list<int|string>, seen: string, seenBindings: list<int|string>, rows: string, rowsBindings: list<int|string>}
     */
    private function keys(?int $limit): array
    {
        [$where, $bindings] = $this->placed('k');
        $rows = "select k.entry_id, k.issued_on from legal_document_details k where {$where} order by {$this->order('k')} ".($limit === null ? 'offset 0' : 'limit ?');
        $bindings = $limit === null ? $bindings : [...$bindings, $limit];

        return [
            'with' => '', 'withBindings' => [],
            'seen' => $limit === null ? '0' : "(select count(*) from ({$rows}) s)", 'seenBindings' => $limit === null ? [] : $bindings,
            'rows' => $rows, 'rowsBindings' => $bindings,
        ];
    }

    /**
     * SQL: the documents of a rare set, in order: none when it holds more than $most, which `seen` then tells.
     *
     * @param  array{0: string, 1: list<int|string>}  $rare
     * @return array{with: string, withBindings: list<int|string>, seen: string, seenBindings: list<int|string>, rows: string, rowsBindings: list<int|string>}
     */
    private function gathered(array $rare, int $most): array
    {
        [$where, $bindings] = $this->placed('k');

        return [
            'with' => "with g as materialized (select distinct r.entry_id from ({$rare[0]} limit ?) r) ", 'withBindings' => [...$rare[1], $most + 1],
            'seen' => '(select count(*) from g)', 'seenBindings' => [],
            'rows' => "select o.entry_id, o.issued_on from g
                cross join lateral (select k.entry_id, k.issued_on from legal_document_details k where k.entry_id = g.entry_id and {$where} limit 1) o
                where (select count(*) from g) <= ? order by {$this->order('o')} offset 0",
            'rowsBindings' => [...$bindings, $most],
        ];
    }

    /**
     * SQL: what the index alone decides of the document $k: the website, the issuer, the year, and the place
     * in the order the read goes on after.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private function placed(string $k): array
    {
        $where = "{$k}.site_id = ? and {$k}.issued_on is not null";
        $bindings = [$this->site];
        if ($this->issuer !== null) {
            $where .= " and {$k}.issuer_key = lower(?)";
            $bindings[] = $this->issuer;
        }
        if ($this->year !== null) {
            $where .= " and {$k}.issued_on >= ? and {$k}.issued_on < ?";
            $bindings = [...$bindings, $this->year.'-01-01', ($this->year + 1).'-01-01'];
        }
        if ($this->after !== null) {
            [$day, $id] = $this->after;
            // the first condition walks the index from that day, the second skips that day's documents on the other side
            $where .= $this->back
                ? " and {$k}.issued_on >= ? and ({$k}.issued_on > ? or {$k}.entry_id <= ?)"
                : " and {$k}.issued_on <= ? and ({$k}.issued_on < ? or {$k}.entry_id > ?)";
            $bindings = [...$bindings, $day, $day, $id];
        }
        if ($this->except !== null) {
            $where .= " and {$k}.entry_id <> ?";
            $bindings[] = $this->except;
        }

        return [$where, $bindings];
    }

    private function order(string $k, bool $reversed = false): string
    {
        return $this->back === $reversed ? "{$k}.issued_on desc, {$k}.entry_id" : "{$k}.issued_on, {$k}.entry_id desc";
    }

    /**
     * SQL: the document `k` as a visitor may see it: its facts `d`, main category `p`, post `e` and title `t`,
     * each looked up by its id.
     *
     * @param  list<int>  $within
     * @return array{0: string, 1: list<int|string>}
     */
    private function public(array $within): array
    {
        return [
            "cross join lateral (select n.doc_number, n.issued_on, n.effective_on, n.issuer, n.validity from legal_document_details n where n.entry_id = k.entry_id and n.site_id = ? limit 1) d
            cross join lateral (select f.taxonomy_id from entry_taxonomies f where f.entry_id = k.entry_id and f.site_id = ? and f.position = 0 limit 1) p
            cross join lateral (select n.ulid from entries n where n.id = k.entry_id and n.site_id = ? and n.type = 'post' and n.status = 'published'
                and n.deleted_at is null and (n.expires_at is null or n.expires_at > now()) limit 1) e
            cross join lateral (select n.title from entry_translations n where n.entry_id = k.entry_id and n.site_id = ? and n.locale = ? and n.status = 'published' limit 1) t
            where p.taxonomy_id = any (?::bigint[])",
            [$this->site, $this->site, $this->site, $this->site, $this->locale, self::ints($within)],
        ];
    }

    /**
     * The public documents among $keys that are what is asked, and how many $keys holds: one statement.
     *
     * @param  array{with: string, withBindings: list<int|string>, seen: string, seenBindings: list<int|string>, rows: string, rowsBindings: list<int|string>}  $keys
     * @return array{0: Collection<int, LegalDocumentDetail>, 1: int}
     */
    private function read(array $keys, int $limit): array
    {
        [$public, $bindings] = $this->public($this->within);
        foreach ($this->words as $word) {
            // a word that starts like this: among the document's own words, never among the website's
            $has = $word['start']
                ? "exists (select 1 from (select w.word from entry_search_words w where w.entry_id = k.entry_id and w.site_id = ? and w.locale = ? offset 0) w where {$word['sql']})"
                : "exists (select 1 from entry_search_words w where w.site_id = ? and w.locale = ? and {$word['sql']} and w.entry_id = k.entry_id offset 0)";
            $public .= " and ({$has} or p.taxonomy_id = any (?::bigint[]))";
            $bindings = [...$bindings, $this->site, $this->locale, ...$word['bindings'], self::ints($word['named'])];
        }
        if ($this->state !== null) {
            $public .= ' and '.$this->state[0];
            $bindings = [...$bindings, ...$this->state[1]];
        }

        $rows = LegalDocumentDetail::fromQuery(
            "{$keys['with']}select c.seen, r.*, (select u.path from routes u where u.site_id = ? and u.entry_id = r.entry_id and u.locale = ? order by u.id limit 1) as path
            from (select {$keys['seen']} as seen) c left join lateral (
                select k.entry_id, k.issued_on, d.doc_number, d.effective_on, d.issuer, d.validity, p.taxonomy_id as kind_id, e.ulid, t.title
                from ({$keys['rows']}) k {$public} order by {$this->order('k')} limit ?
            ) r on true order by {$this->order('r')}",
            [...$keys['withBindings'], $this->site, $this->locale, ...$keys['seenBindings'], ...$keys['rowsBindings'], ...$bindings, $limit],
        );
        $seen = Cast::int($rows->first()?->getAttribute('seen') ?? 0);

        return [$rows->filter(static fn (LegalDocumentDetail $row): bool => $row->getAttribute('entry_id') !== null)->values(), $seen];
    }

    /**
     * SQL: each set of documents that holds every one asked for: those of the kinds, and those with a word
     * (one that names no kind).
     *
     * @return non-empty-list<array{0: string, 1: list<int|string>}>
     */
    private function rare(): array
    {
        $sets = [['select x.entry_id from entry_taxonomies x where x.site_id = ? and x.taxonomy_id = any (?::bigint[]) and x.position = 0', [$this->site, self::ints($this->within)]]];
        foreach ($this->words as $word) {
            if ($word['named'] === []) {
                $sets[] = ["select w.entry_id from entry_search_words w where w.site_id = ? and w.locale = ? and {$word['sql']}", [$this->site, $this->locale, ...$word['bindings']]];
            }
        }

        return $sets;
    }

    /**
     * SQL: the documents in the state, of the issuer and the year, after the place the read goes on after.
     *
     * @param  array{0: literal-string, 1: list<string>}  $state
     * @return array{0: string, 1: list<int|string>}
     */
    private function inState(array $state): array
    {
        [$where, $bindings] = $this->placed('d');

        return ["select d.entry_id from legal_document_details d where {$where} and {$state[0]}", [...$bindings, ...$state[1]]];
    }

    /**
     * How many documents each of $sets holds and how many are left to look at in order, each counted up to
     * one past $most: one statement.
     *
     * @param  non-empty-list<array{0: string, 1: list<int|string>}>  $sets
     * @return array{0: non-empty-list<int>, 1: int}
     */
    private function sizes(array $sets, int $most): array
    {
        $left = $this->keys(null);
        $select = [];
        $bindings = [];
        foreach ([[$left['rows'], $left['rowsBindings']], ...$sets] as $i => [$sql, $values]) {
            $select[] = "(select count(*) from (select 1 from ({$sql}) s limit ?) n) as n{$i}";
            $bindings = [...$bindings, ...$values, $most + 1];
        }
        $row = (array) DB::selectOne('select '.implode(', ', $select), $bindings);

        return [array_map(static fn (int $i): int => Cast::int($row['n'.($i + 1)] ?? 0), array_keys($sets)), Cast::int($row['n0'] ?? 0)];
    }

    /**
     * The public id of the farthest public document among those looked at, or null when none of them is
     * public. Going back, the one the read starts at does not count: it would lead to the page being read.
     */
    private function farthest(): ?string
    {
        $keys = $this->keys(self::EXAMINE);
        [$public, $more] = $this->public($this->section);
        if ($this->back && $this->after !== null) {
            $public .= ' and k.entry_id <> ?';
            $more[] = $this->after[1];
        }
        $ulid = DB::scalar("select e.ulid from (select a.* from ({$keys['rows']}) a order by {$this->order('a', true)} offset 0) k {$public} order by {$this->order('k', true)} limit 1", [...$keys['rowsBindings'], ...$more]);

        return $ulid === null ? null : Cast::string($ulid);
    }

    /** The same read, going on after the last document this one looked at. */
    private function onward(): self
    {
        $keys = $this->keys(self::EXAMINE);
        $last = (array) DB::selectOne("select a.issued_on::text as day, a.entry_id from ({$keys['rows']}) a order by {$this->order('a', true)} limit 1", $keys['rowsBindings']);

        return new self($this->site, $this->locale, $this->within, $this->section, $this->words, $this->state, $this->issuer, $this->year, [Cast::string($last['day'] ?? ''), Cast::int($last['entry_id'] ?? 0)], $this->back, $this->except);
    }

    /** @param  list<int>  $ids */
    private static function ints(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
