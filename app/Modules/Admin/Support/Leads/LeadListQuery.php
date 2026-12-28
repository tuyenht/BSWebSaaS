<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Leads;

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormField;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\LeadSearchTerms;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The lead list of "Khách liên hệ" as statements: the search (each typed word starts a word of the
 * name or the email, without diacritics, or a piece of the phone's digits: LeadSearchTerms), the forms ticked, the time window (in the site's own day), the status
 * group, and the counts beside each of them. Every count stops at CAP + 1, so a site with millions
 * of leads never walks them all to print one number. Rows come newest first with the code (ulid) as the
 * tie-break, read up to a cursor (the last row loaded), never by OFFSET. Leads of a form being
 * deleted are never listed or counted (leads()), and leads in the Trash only in its own group
 * (TRASH), last trashed first, by (deleted_at, ulid).
 */
final class LeadListQuery
{
    public const int CAP = 10000;

    /** Word rows of the rarest typed word up to which a search gathers its leads first (searchIn). */
    public const int GATHER = 100000;

    /** The status groups: "all" is every lead but spam (spam has its own group). */
    public const array TABS = ['all', 'new', 'read', 'archived', 'spam'];

    public const array STATUSES = ['new', 'read', 'archived', 'spam'];

    /** The Trash: the leads moved there, in no other group (and never in the CSV file). */
    public const string TRASH = 'trash';

    /** «Sắp xếp»: newest first (the default), oldest first, or the leads to act on first (SORT_TODO). */
    public const string SORT_NEW = 'new';

    public const string SORT_OLD = 'old';

    /** `new` leads first, then `read`, then the rest; newest first inside each group (the «all» group only). */
    public const string SORT_TODO = 'todo';

    public const array SORTS = [self::SORT_NEW, self::SORT_OLD, self::SORT_TODO];

    /** The groups of SORT_TODO, first to last: the position is the rank. Spam is no part of the «all» group. */
    public const array TODO_GROUPS = ['new', 'read', 'archived'];

    /** "Thời gian": a preset, or RANGE while the two dates decide. */
    public const array WHEN = ['', 'today', '7', '30'];

    public const string RANGE = 'range';

    /** What a row needs, and nothing more. */
    public const array ROW_COLUMNS = ['id', 'ulid', 'form_id', 'name', 'email', 'phone', 'source_url', 'ip_address', 'user_agent', 'status', 'is_spam', 'is_held', 'data', 'created_at', 'updated_at', 'deleted_at'];

    /**
     * @param  list<int>  $formIds  the forms ticked (ids of this site's forms, already checked)
     * @param  bool  $noForms  forms were ticked but none is a form of this site: nothing matches
     * @param  list<int>|null  $hiddenFormIds  the site's forms being deleted, when the caller has read them (see leads())
     */
    public function __construct(
        private readonly string $search,
        private readonly array $formIds,
        private readonly string $when,
        private readonly string $from,
        private readonly string $to,
        private readonly SiteTime $time,
        private readonly bool $noForms = false,
        private readonly ?array $hiddenFormIds = null,
        private readonly int $gather = self::GATHER,
        private readonly string $sort = self::SORT_NEW,
    ) {}

    /** @var array<string, array<string, int>> the word counts of each search read so far (termCounts()) */
    private array $termCounts = [];

    /** "Now" for the time window, when a long read must not see it move (pinNow()). */
    private ?CarbonImmutable $now = null;

    /** The last search read gathered its leads first (searchIn()): their ids are a bounded list. */
    private bool $gathers = false;

    /**
     * Fix "now" for the presets (today, 7 and 30 days), so a read in many statements — the CSV
     * file, chunk after chunk — keeps one window from its first statement to its last.
     */
    public function pinNow(): self
    {
        $this->now = $this->time->now();

        return $this;
    }

    /**
     * The ids of a tab's leads, newest first (undated ones first), when the search gathers its
     * leads (at most the gather limit of them, see searchIn()); null when there is no search or the
     * search walks the list instead. A read in many statements takes them once and then reads the
     * leads by id, so the gathering runs once and not once per statement.
     *
     * @return list<int>|null
     */
    public function gatheredIds(string $tab): ?array
    {
        if (trim($this->search) === '') {
            return null;
        }
        $query = self::inTab($this->base(), $tab)->toBase();
        if (! $this->gathers) {
            return null;
        }

        return array_values(array_map(fn (mixed $id): int => Cast::int($id), $query->orderByRaw('created_at desc nulls first')->orderByDesc('ulid')->pluck('id')->all()));
    }

    /**
     * The list a screen's filter asks for: the search, the forms ticked (by ulid, kept only when
     * they are among $forms), the time window. Forms ticked but none of them this site's (gone,
     * another website's, past the forms read) match no rows, never the whole list.
     *
     * @param  list<string>  $formUlids
     * @param  Collection<int, Form>  $forms  the site's forms (knownForms())
     * @param  list<int>  $hidden  the site's forms being deleted (knownForms())
     */
    public static function of(string $search, array $formUlids, string $when, string $from, string $to, Collection $forms, array $hidden, SiteTime $time, string $sort = self::SORT_NEW): self
    {
        $ids = array_values($forms->whereIn('ulid', $formUlids)->pluck('id')->map(fn (mixed $id): int => Cast::int($id))->all());

        return new self(trim($search), $ids, $when, $from, $to, $time, $formUlids !== [] && $ids === [], $hidden, sort: $sort);
    }

    /**
     * The site's forms (disabled ones too: their leads stay), each with its fields for the answers,
     * and the ids of those being deleted, whose leads no list shows, read in the same statement
     * (first, so the 200 never crowd them out).
     *
     * @return array{0: Collection<int, Form>, 1: list<int>}
     */
    public static function knownForms(): array
    {
        $read = Form::query()->withoutGlobalScope(Form::NOT_DELETING)->select(['id', 'ulid', 'key', 'name', 'status'])
            ->orderByRaw('status = ? desc', [Form::DELETING])->orderBy('id')->limit(200)->get();
        $forms = $read->filter(fn (Form $form): bool => $form->status !== Form::DELETING)->values();
        $hidden = array_values($read->filter(fn (Form $form): bool => $form->status === Form::DELETING)->map(fn (Form $form): int => $form->id)->all());
        $fields = FormField::query()->whereIn('form_id', $forms->pluck('id')->all())
            ->select(['id', 'form_id', 'key', 'type', 'label', 'options', 'validation', 'sort_order'])->orderBy('sort_order')->orderBy('id')->get()->groupBy('form_id');
        foreach ($forms as $form) {
            $form->setRelation('fields', $fields->get($form->id) ?? new Collection);
        }

        return [$forms, $hidden];
    }

    /**
     * The site's leads a screen may show: none of a form being deleted, which reads as gone
     * everywhere while DeleteLargeForm deletes its leads in batches; and either the leads kept
     * (the default: every group, count, search, the bell's links, the CSV file), those in the Trash
     * ($trashed true), or both ($trashed null: «Xóa theo yêu cầu của khách» reaches a lead in either).
     *
     * Given the ids of those forms (read with the site's forms, almost always none), the filter is
     * that constant list, or nothing at all, so a count stays an index-only walk of a list index,
     * which holds no form_id. Without them, one uncorrelated subquery on the site's forms (a few
     * dozen rows), hashed once per statement: for reads that fetch the lead rows anyway (one lead,
     * the dashboard's newest ones). No query per row either way.
     *
     * @param  list<int>|null  $hiddenFormIds
     * @return Builder<FormSubmission>
     */
    public static function leads(?array $hiddenFormIds = null, ?bool $trashed = false): Builder
    {
        $query = FormSubmission::query();
        if ($trashed === true) {
            $query->whereNotNull('form_submissions.deleted_at');
        } elseif ($trashed === false) {
            $query->whereNull('form_submissions.deleted_at');
        }
        if ($hiddenFormIds === null) {
            return $query->whereNotIn('form_submissions.form_id', Form::query()
                ->withoutGlobalScope(Form::NOT_DELETING)->where('forms.status', Form::DELETING)->select('forms.id'));
        }

        return $hiddenFormIds === [] ? $query : $query->whereNotIn('form_submissions.form_id', $hiddenFormIds);
    }

    /**
     * The leads that match the search and the conditions, before the status group: those kept, or
     * with $trash those in the Trash.
     *
     * @return Builder<FormSubmission>
     */
    public function base(bool $forms = true, bool $dates = true, bool $trash = false): Builder
    {
        $query = self::leads($this->hiddenFormIds, $trash);
        $this->searchIn($query);
        if ($forms && $this->noForms) {
            $query->whereRaw('false');
        } elseif ($forms && $this->formIds !== []) {
            $query->whereIn('form_id', $this->formIds);
        }
        if ($dates) {
            $this->window($query, $this->when);
        }

        return $query;
    }

    /**
     * @param  Builder<FormSubmission>  $query
     * @return Builder<FormSubmission>
     */
    public static function inTab(Builder $query, string $tab): Builder
    {
        return $tab === 'all' ? $query->where('status', '<>', 'spam') : $query->where('status', $tab);
    }

    /**
     * A group's leads under the search and the conditions: a status group (inTab) of the leads kept,
     * or the Trash.
     *
     * @return Builder<FormSubmission>
     */
    public function group(string $tab, bool $forms = true, bool $dates = true): Builder
    {
        return $tab === self::TRASH ? $this->base($forms, $dates, trash: true) : self::inTab($this->base($forms, $dates), $tab);
    }

    /**
     * Each group's count (the status groups, then the Trash) under the search and the conditions,
     * in one statement, with any figure of $also read in that same statement under its own key (the
     * spam not yet looked at, shown on the «Thư rác» group).
     *
     * @param  array<string, array{0: string, 1: list<int|string>}>  $also  key => a scalar SQL expression and its bindings
     * @return array<string, int>
     */
    public function tabCounts(array $also = []): array
    {
        [$counts, $values] = $this->tabCountsAnd($also);
        foreach ($values as $key => $value) {
            $counts[(string) $key] = Cast::int($value ?? 0);
        }

        return $counts;
    }

    /**
     * The group counts as tabCounts() gives them, and the raw value of each scalar SQL expression of $also
     * (its SQL and bindings) under its own key, read in the same statement, so a screen adds no round trip
     * for a value that may be null or not a number (the trial's lead-email strip on «Khách liên hệ»).
     *
     * @param  array<array-key, array{0: string, 1: list<int|string>}>  $also
     * @return array{0: array<string, int>, 1: array<array-key, mixed>}
     */
    public function tabCountsAnd(array $also): array
    {
        $parts = [];
        foreach ([...self::TABS, self::TRASH] as $tab) {
            $parts[$tab] = $this->group($tab);
        }

        return $this->boundedAnd($parts, $also);
    }

    /** The group's count with no search and no condition ("Tìm thấy N trong M liên hệ"). */
    public function total(string $tab): int
    {
        $all = $tab === self::TRASH ? self::leads($this->hiddenFormIds, true) : self::inTab(self::leads($this->hiddenFormIds), $tab);

        return $this->bounded(['total' => $all])['total'];
    }

    /**
     * How many leads each form holds under the search, the time and the group (null past the cap:
     * a site that large shows its forms without numbers).
     *
     * @param  list<int>  $formIds  every form of the site
     * @return array<int, int>|null
     */
    public function formCounts(string $tab, array $formIds, int $groupTotal): ?array
    {
        if ($formIds === [] || $groupTotal > self::CAP) {
            return null;
        }
        // the group's total above already holds the forms ticked; the grouped scan does not, so it
        // is gated on the count without them
        if ($this->formIds !== [] || $this->noForms) {
            $all = $this->bounded(['all' => $this->group($tab, forms: false)])['all'];
            if ($all > self::CAP) {
                return null;
            }
        }
        $rows = $this->group($tab, forms: false)->toBase()
            ->select('form_id', DB::raw('count(*) as n'))->groupBy('form_id')->limit(count($formIds))->get();
        $out = [];
        foreach ($rows as $row) {
            $out[Cast::int($row->form_id)] = Cast::int($row->n);
        }

        return $out;
    }

    /**
     * How many leads each preset of "Thời gian" holds under the search, the forms and the group.
     *
     * @return array<int|string, int>
     */
    public function whenCounts(string $tab): array
    {
        $parts = [];
        foreach (self::WHEN as $when) {
            $query = $this->group($tab, dates: false);
            $this->window($query, $when);
            $parts['w'.$when] = $query;
        }
        $counts = $this->bounded($parts);
        $out = [];
        foreach (self::WHEN as $when) {
            $out[$when] = $counts['w'.$when] ?? 0;
        }

        return $out;
    }

    /**
     * The rows of a group in the order asked (the Trash: by when each lead went there): the first
     * $limit, or every row down to the cursor (the last row loaded) when one is given, at most $max.
     *
     * @return Collection<int, FormSubmission>
     */
    public function rows(string $tab, ?string $until, int $limit, int $max): Collection
    {
        $sort = $this->sortFor($tab);
        if ($sort === self::SORT_TODO) {
            $cursor = self::todoCursor($until);

            return $this->todo($cursor, false, $cursor !== null ? $max : $limit, self::ROW_COLUMNS)->withCount('files')->get();
        }
        $order = self::orderColumn($tab);
        $old = $sort === self::SORT_OLD;
        $query = $this->group($tab)->select(self::ROW_COLUMNS);
        $cursor = self::cursor($until);
        if ($cursor !== null) {
            $query->whereRaw("({$order}, ulid) ".($old ? '<=' : '>=').' (?::timestamptz, ?)', $cursor);
            $limit = $max;
        }

        // each row says how many files came with it («N tệp đính kèm»): one count per row on the
        // files' lead index, inside the one statement
        return $query->withCount('files')->orderBy($order, $old ? 'asc' : 'desc')->orderBy('ulid', $old ? 'asc' : 'desc')->limit($limit)->get();
    }

    /**
     * The cursor $more rows further down than $until (or than the first $first rows), or null when
     * nothing follows.
     */
    public function nextCursor(string $tab, ?string $until, int $first, int $more): ?string
    {
        $sort = $this->sortFor($tab);
        if ($sort === self::SORT_TODO) {
            $cursor = self::todoCursor($until);
            $found = $this->todo($cursor, true, $cursor !== null ? $more : $first + $more, ['created_at', 'ulid'])->toBase()->get();
            $last = $found->last();

            return $last === null ? $until : Cast::int($last->lead_rank).'|'.self::stamp($last->created_at).'|'.Cast::string($last->ulid);
        }
        $order = self::orderColumn($tab);
        $old = $sort === self::SORT_OLD;
        $query = $this->group($tab)->toBase()->select($order, 'ulid');
        $cursor = self::cursor($until);
        if ($cursor !== null) {
            $query->whereRaw("({$order}, ulid) ".($old ? '>' : '<').' (?::timestamptz, ?)', $cursor)->limit($more);
        } else {
            $query->limit($first + $more);
        }
        $found = $query->orderBy($order, $old ? 'asc' : 'desc')->orderBy('ulid', $old ? 'asc' : 'desc')->get();
        $last = $found->last();

        return $last === null ? $until : self::stamp($last->{$order}).'|'.Cast::string($last->ulid);
    }

    /**
     * The order a group is read in: the one asked, an unknown one as newest first; SORT_TODO only
     * differs from newest first in the «all» group (one status, or the Trash, is one group).
     */
    private function sortFor(string $tab): string
    {
        $sort = in_array($this->sort, self::SORTS, true) ? $this->sort : self::SORT_NEW;

        return $sort === self::SORT_TODO && $tab !== 'all' ? self::SORT_NEW : $sort;
    }

    /**
     * The «all» group's leads, `new` first, then `read`, then the rest, newest first inside each:
     * the leads after the cursor ($after) or down to it, at most $limit. The cursor is the rank, the
     * time and the code of the last row loaded.
     *
     * - A search that gathers its leads (searchIn) sorts that bounded set (at most the gather limit).
     * - Otherwise one branch per status group, each with its own LIMIT, walks the status index
     *   (site_id, status, created_at DESC, ulid DESC) from the cursor, and the few rows they bring are
     *   put in order: no CASE in the ORDER BY, which no index could serve, and no OFFSET.
     *
     * @param  array{0: int, 1: string, 2: string}|null  $cursor
     * @param  list<string>  $columns
     * @return Builder<FormSubmission> with `lead_rank` (0, 1, 2) among its columns
     */
    private function todo(?array $cursor, bool $after, int $limit, array $columns): Builder
    {
        $kept = $this->group('all');
        if ($this->gathers) {
            $rank = "case status when '".self::TODO_GROUPS[0]."' then 0 when '".self::TODO_GROUPS[1]."' then 1 else 2 end";
            $query = $kept->select($columns)->selectRaw("{$rank} as lead_rank");
            if ($cursor !== null) {
                $query->whereRaw(
                    "({$rank} ".($after ? '>' : '<').' ? or ('.$rank.' = ? and (created_at, ulid) '.($after ? '<' : '>=').' (?::timestamptz, ?)))',
                    [$cursor[0], $cursor[0], $cursor[1], $cursor[2]],
                );
            }

            return $query->orderByRaw("{$rank} asc")->orderByDesc('created_at')->orderByDesc('ulid')->limit($limit);
        }

        $union = null;
        foreach (self::TODO_GROUPS as $rank => $status) {
            if ($cursor !== null && ($after ? $rank < $cursor[0] : $rank > $cursor[0])) {
                continue;
            }
            $part = self::inTab($this->base(), $status);
            if ($cursor !== null && $rank === $cursor[0]) {
                $part->whereRaw('(created_at, ulid) '.($after ? '<' : '>=').' (?::timestamptz, ?)', [$cursor[1], $cursor[2]]);
            }
            $part = $part->select([...$columns, 'site_id'])->selectRaw("{$rank} as lead_rank")
                ->orderByDesc('created_at')->orderByDesc('ulid')->limit($limit)->toBase();
            $union = $union === null ? $part : $union->unionAll($part);
        }
        assert($union !== null);

        return FormSubmission::query()->fromSub($union, 'form_submissions')->select([...$columns, 'lead_rank'])
            ->orderBy('lead_rank')->orderByDesc('created_at')->orderByDesc('ulid')->limit($limit);
    }

    /** A time as a cursor holds it: UTC, to the microsecond, with its offset. */
    private static function stamp(mixed $time): string
    {
        return CarbonImmutable::parse(Cast::string($time))->utc()->format('Y-m-d H:i:s.uP');
    }

    /**
     * The time a group is read by: the Trash by when each lead went there, the rest by when it was sent.
     *
     * @return 'deleted_at'|'created_at'
     */
    private static function orderColumn(string $tab): string
    {
        return $tab === self::TRASH ? 'deleted_at' : 'created_at';
    }

    /** @return array{0: string, 1: string}|null */
    private static function cursor(?string $until): ?array
    {
        if ($until === null || preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?[+-]\d{2}:\d{2})\|([0-9A-Za-z]{26})$/', $until, $m) !== 1) {
            return null;
        }

        return [$m[1], $m[2]];
    }

    /** @return array{0: int, 1: string, 2: string}|null `rank|time|ulid` */
    private static function todoCursor(?string $until): ?array
    {
        if ($until === null || preg_match('/^([0-9])\|(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?[+-]\d{2}:\d{2})\|([0-9A-Za-z]{26})$/', $until, $m) !== 1 || (int) $m[1] >= count(self::TODO_GROUPS)) {
            return null;
        }

        return [(int) $m[1], $m[2], $m[3]];
    }

    /**
     * Each typed word starts one of the lead's words (LeadSearchTerms), in any order: accents and case
     * are ignored, `%` and `_` are letters like any other. Every condition is a range of the word
     * table's key (leakproof, so an index condition under RLS; LeadSearchTermsIndexesTest), as the
     * products search does (ProductListQuery::whereWords).
     *
     * The rarest word decides the shape, by its word rows counted up to the gather limit + 1 (one
     * statement for every word, read once per list):
     * - none: nothing is found;
     * - at most the gather limit: its leads are gathered first, each checked for the other words, and
     *   the list reads them by id (`id = any(array(…))`), newest first;
     * - more (every word is very common): the list walks newest first through its own indexes and
     *   checks each row's words until the page or the bounded count is full (`offset 0` keeps each a
     *   probe per row), fast because matches that common are dense.
     *
     * @param  Builder<FormSubmission>  $query
     */
    private function searchIn(Builder $query): void
    {
        $this->gathers = false;
        $words = trim($this->search);
        if ($words === '') {
            return;
        }
        $needles = LeadSearchTerms::needles($words);
        if ($needles === []) {
            // nothing that can start a word ("%", only signs): nothing is found, never the whole list
            $query->whereRaw('false');

            return;
        }
        $siteId = app(CurrentSite::class)->id();
        $counts = $this->termCounts($siteId, $needles);
        asort($counts);
        $rarest = (string) array_key_first($counts);
        if (($counts[$rarest] ?? 0) === 0) {
            $query->whereRaw('false');

            return;
        }

        $others = array_slice(array_map(strval(...), array_keys($counts)), 1);
        if ($counts[$rarest] <= $this->gather) {
            [$range, $bindings] = LeadSearchTerms::range('t.term', $rarest);
            $sql = 'select t.lead_id from lead_search_terms t where t.site_id = ? and '.$range;
            $bindings = [$siteId, ...$bindings];
            foreach ($others as $needle) {
                [$also, $values] = LeadSearchTerms::range('o.term', $needle);
                $sql .= ' and exists (select 1 from lead_search_terms o where o.site_id = ? and o.lead_id = t.lead_id and '.$also.')';
                $bindings = [...$bindings, $siteId, ...$values];
            }
            $query->whereRaw("form_submissions.id = any (array({$sql}))", $bindings);
            $this->gathers = true;

            return;
        }

        foreach ([$rarest, ...$others] as $needle) {
            [$range, $bindings] = LeadSearchTerms::range('w.term', $needle);
            $query->whereExists(fn (QueryBuilder $has) => $has->selectRaw('1')->from('lead_search_terms as w')
                ->where('w.site_id', $siteId)
                ->whereColumn('w.lead_id', 'form_submissions.id')
                ->whereRaw($range, $bindings)
                ->offset(0));
        }
    }

    /**
     * How many word rows of the site start with each needle, each counted up to the gather limit + 1, in one statement.
     *
     * @param  list<string>  $needles
     * @return array<string, int>
     */
    private function termCounts(int $siteId, array $needles): array
    {
        $key = implode("\0", $needles);
        if (isset($this->termCounts[$key])) {
            return $this->termCounts[$key];
        }

        $select = [];
        $bindings = [];
        foreach ($needles as $i => $needle) {
            [$range, $values] = LeadSearchTerms::range('term', $needle);
            // in the order of the primary key (site_id, term, lead_id): a bare limit lets the planner read the whole
            // table when a website has far more matches than the limit; a whole word leaves only lead_id to order by
            $order = $range === 'term = ?' ? 'lead_id' : 'term';
            $select[] = "(select count(*) from (select 1 from lead_search_terms where site_id = ? and {$range} order by {$order} limit ?) as bounded) as c{$i}";
            $bindings = [...$bindings, $siteId, ...$values, $this->gather + 1];
        }
        $row = (array) DB::selectOne('select '.implode(', ', $select), $bindings);
        $counts = [];
        foreach ($needles as $i => $needle) {
            $counts[$needle] = Cast::int($row["c{$i}"] ?? 0);
        }

        return $this->termCounts[$key] = $counts;
    }

    /**
     * A time window by the site's own calendar: today from its midnight, the last 7 or 30 days back
     * from now, a range from the start of its first day to the end of its last.
     *
     * @param  Builder<FormSubmission>  $query
     */
    private function window(Builder $query, string $when): void
    {
        $now = $this->now ?? $this->time->now();
        match ($when) {
            'today' => $query->where('created_at', '>=', $now->startOfDay()->utc()),
            '7' => $query->where('created_at', '>=', $now->subDays(7)->utc()),
            '30' => $query->where('created_at', '>=', $now->subDays(30)->utc()),
            self::RANGE => $this->range($query),
            default => null,
        };
    }

    /** @param  Builder<FormSubmission>  $query */
    private function range(Builder $query): void
    {
        if ($this->from !== '') {
            $query->where('created_at', '>=', $this->time->toStorage($this->from.' 00:00:00'));
        }
        if ($this->to !== '') {
            $query->where('created_at', '<', CarbonImmutable::parse($this->to.' 00:00:00', $this->time->zone())->addDay()->utc());
        }
    }

    /**
     * One statement: each query counted up to CAP + 1, and each scalar of $also beside them as a whole number.
     *
     * @param  array<string, Builder<FormSubmission>>  $parts
     * @param  array<string, array{0: string, 1: list<int|string>}>  $also
     * @return array<string, int>
     */
    private function bounded(array $parts, array $also = []): array
    {
        [$out, $values] = $this->boundedAnd($parts, $also);
        foreach ($values as $key => $value) {
            $out[(string) $key] = Cast::int($value ?? 0);
        }

        return $out;
    }

    /**
     * bounded()'s counts, and each scalar of $also as the database returned it, under its own key.
     *
     * @param  array<string, Builder<FormSubmission>>  $parts
     * @param  array<array-key, array{0: string, 1: list<int|string>}>  $also
     * @return array{0: array<string, int>, 1: array<array-key, mixed>}
     */
    private function boundedAnd(array $parts, array $also): array
    {
        $select = [];
        $bindings = [];
        $keys = array_keys($parts);
        foreach ($keys as $i => $key) {
            $rows = $parts[$key]->toBase()->select(DB::raw('1'))->limit(self::CAP + 1);
            $select[] = '(select count(*) from ('.$rows->toSql().") as bounded) as c{$i}";
            $bindings = [...$bindings, ...$rows->getBindings()];
        }
        $alsoKeys = array_keys($also);
        foreach ($alsoKeys as $i => $key) {
            $select[] = "({$also[$key][0]}) as a{$i}";
            $bindings = [...$bindings, ...$also[$key][1]];
        }
        $row = (array) DB::selectOne('select '.implode(', ', $select), $bindings);
        $out = [];
        foreach ($keys as $i => $key) {
            $out[$key] = Cast::int($row["c{$i}"] ?? 0);
        }
        $values = [];
        foreach ($alsoKeys as $i => $key) {
            $values[$key] = $row["a{$i}"] ?? null;
        }

        return [$out, $values];
    }
}
