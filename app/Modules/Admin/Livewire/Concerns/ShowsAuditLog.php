<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Audit\AuditService;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Context\SiteTime;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as TableQuery;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Url;

/**
 * The audit log as a screen, shared by the console's «Nhật ký hệ thống» (Platform\Audit\Index) and a
 * website's own «Nhật ký hoạt động» (Activity\Index): the search, the filters, the pages, the details
 * of one row and what the download's button says. Which rows it holds is the class's filter():
 * nothing here reads the log except through that filter's rows(). Who may see it is the class's to
 * ask, on every request.
 *
 * Built for a table of many millions of rows:
 * - Pages move by the last row seen (keyset on created_at, id), never by counting or skipping rows.
 *   The URL carries that row's ulid, never its id (the cursor Laravel builds would encode the id).
 * - Every read runs under a 3-second limit (BoundedRead): a free-text search no index can serve
 *   gives up with a plain message instead of holding the worker.
 * - The "Người làm" choices come from the newest rows that match the other filters, not from a
 *   scan of the whole table.
 */
trait ShowsAuditLog
{
    /** @var list<int> */
    public const array PER_PAGE = [10, 20, 50];

    /** The "Thời gian" choices; RANGE means the two dates below them are in use. */
    public const array WHEN = AuditLogFilter::WHEN;

    public const string RANGE = AuditLogFilter::RANGE;

    /** The order of the list: newest first (default) or oldest first. */
    public const string SORT_NEW = AuditLogFilter::SORT_NEW;

    public const string SORT_OLD = AuditLogFilter::SORT_OLD;

    /** The "Người làm" choices are the people on this many newest matching rows. */
    public const int PEOPLE_SAMPLE = 500;

    #[Url]
    public string $q = '';

    /** @var list<string> group keys of AuditCatalog::GROUPS */
    #[Url]
    public array $groups = [];

    /** @var list<string> user ulids */
    #[Url]
    public array $people = [];

    #[Url]
    public string $when = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public bool $support = false;

    #[Url]
    public string $session = '';

    #[Url(except: self::SORT_NEW)]
    public string $sort = self::SORT_NEW;

    /** The ulid of the row the page starts after (older rows) … */
    #[Url]
    public string $after = '';

    /** … or before (newer rows). */
    #[Url]
    public string $before = '';

    #[Url]
    public int $per = 20;

    /** The ulid of the row whose details are open: in the URL, so a link can point at one entry. */
    #[Url]
    public string $open = '';

    /** An action of this request read past the time limit: the screen says so instead of its rows. */
    private bool $timedOut = false;

    public function updated(string $property): void
    {
        $name = Str::before($property, '.');
        if ($name === 'when' && $this->when !== self::RANGE) {
            $this->from = $this->to = '';
        }
        if ($name === 'from' || $name === 'to') {
            // no preset radio stays checked while the dates decide
            $this->when = AuditLogFilter::dateOr($this->from) !== '' || AuditLogFilter::dateOr($this->to) !== '' ? self::RANGE : '';
        }
        if (in_array($name, ['q', 'groups', 'sites', 'people', 'when', 'from', 'to', 'support', 'session', 'per'], true)) {
            $this->firstPage();
        }
    }

    public function setSort(string $key): void
    {
        $this->sort = $key === self::SORT_OLD ? self::SORT_OLD : self::SORT_NEW;
        $this->firstPage();
    }

    public function older(string $ulid): void
    {
        $this->after = AuditLogFilter::ulidOr($ulid);
        $this->before = '';
    }

    public function newer(string $ulid): void
    {
        $this->before = AuditLogFilter::ulidOr($ulid);
        $this->after = '';
    }

    public function clearFilters(): void
    {
        $this->q = $this->when = $this->from = $this->to = $this->session = '';
        $this->groups = $this->people = [];
        $this->support = false;
        $this->clearSites();
        $this->firstPage();
    }

    public function clearSearch(): void
    {
        $this->q = '';
        $this->firstPage();
    }

    public function clearWhen(): void
    {
        $this->when = $this->from = $this->to = '';
        $this->firstPage();
    }

    public function removeGroup(string $group): void
    {
        $this->groups = array_values(array_filter($this->groups, fn (mixed $chosen): bool => $chosen !== $group));
        $this->firstPage();
    }

    public function removePerson(string $person): void
    {
        $this->people = array_values(array_filter($this->people, fn (mixed $chosen): bool => $chosen !== $person));
        $this->firstPage();
    }

    public function clearSupport(): void
    {
        $this->support = false;
        $this->firstPage();
    }

    public function clearSession(): void
    {
        $this->session = '';
        $this->firstPage();
    }

    public function openDetail(string $ulid): void
    {
        $this->open = AuditLogFilter::ulidOr($ulid);
    }

    public function closeDetail(): void
    {
        $this->open = '';
    }

    /** "Mọi thao tác của phiên này": the session of the row whose details are open. */
    public function showSession(): void
    {
        if ($this->open === '') {
            return;
        }
        try {
            $row = $this->bounded(fn (): ?AuditLog => $this->filter()->rows()->where('ulid', $this->open)->first(['support_session_ulid']));
        } catch (QueryException $e) {
            if (! BoundedRead::timedOut($e)) {
                throw $e;
            }
            $this->timedOut = true;

            return;
        }
        $session = Cast::string($row?->getAttribute('support_session_ulid'));
        if ($session !== '') {
            $this->session = $session;
            $this->open = '';
            $this->firstPage();
        }
    }

    /** The screen drawn for whoever its class let through. */
    protected function screen(): View
    {
        $this->clean();
        $catalog = app(AuditCatalog::class);
        $failed = null;
        $nothing = ['rows' => new Collection, 'older' => null, 'newer' => null, 'names' => [], 'siteNames' => [], 'peopleChoices' => [], 'siteChoices' => [], 'openRow' => null, 'reason' => null];

        try {
            $data = $this->timedOut ? $nothing : $this->bounded(fn (): array => $this->read($catalog));
            $failed = $this->timedOut ? 'timeout' : null;
        } catch (QueryException $e) {
            if (! BoundedRead::timedOut($e)) {
                report($e);
            }
            $failed = BoundedRead::timedOut($e) ? 'timeout' : 'error';
            $data = $nothing;
        }

        $view = view('admin::livewire.platform.audit.index', $data + [
            'failed' => $failed,
            'catalog' => $catalog,
            'entries' => new AuditEntryView($data['names'], app(PlatformBrand::class)->name()),
            'siteTime' => app(SiteTime::class),
            'filtering' => $this->filtering(),
            'canPurge' => $this->canPurge(),
            'onSite' => $this->onSite(),
            'title' => $this->screenTitle(),
            'exportLock' => $this->exportLock($data['rows']->isEmpty()),
            'exportUrl' => $this->exportUrl(),
        ]);
        $view->title($this->screenTitle());

        return $view;
    }

    /**
     * @return array{rows: Collection<int, AuditLog>, older: string|null, newer: string|null, names: array<int, string>,
     *               siteNames: array<int, string>, peopleChoices: list<array{value: string, label: string}>,
     *               siteChoices: list<array{value: string, label: string}>, openRow: AuditLog|null, reason: string|null}
     */
    private function read(AuditCatalog $catalog): array
    {
        ['rows' => $rows, 'older' => $older, 'newer' => $newer] = $this->page($this->filtered($catalog));

        // the people on the newest rows matching every other filter, plus everyone already chosen
        $sample = $this->filtered($catalog, skipPeople: true)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::PEOPLE_SAMPLE)
            ->get(['actor_id', 'actor_label', 'impersonator_id', 'impersonator_label']);
        $open = $this->open === '' ? null : $this->filter()->rows()->where('ulid', $this->open)->first();
        if ($open === null) {
            $this->open = '';
        }

        // each person on them, and what the rows call an account that has no name (first as a helper, then as the one who did it)
        $called = [];
        foreach (['impersonator' => 'impersonator_id', 'actor' => 'actor_id'] as $as => $column) {
            foreach ([$rows, $sample, $open === null ? [] : [$open]] as $set) {
                foreach ($set as $row) {
                    if ($row->getAttribute($column) !== null) {
                        $id = Cast::int($row->getAttribute($column));
                        $called[$id] = ($called[$id] ?? '') ?: Cast::string($row->getAttribute($as.'_label'));
                    }
                }
            }
        }
        $users = $this->peopleNamed(array_keys($called));
        $names = [];
        foreach ($users as $user) {
            $names[Cast::int($user->getKey())] = Cast::string($user->getAttribute('name'));
        }
        $sampled = [];
        foreach ($sample as $row) {
            foreach (['actor_id', 'impersonator_id'] as $column) {
                if ($row->getAttribute($column) !== null) {
                    $sampled[Cast::int($row->getAttribute($column))] = true;
                }
            }
        }
        $people = [];
        foreach ($users as $user) {
            $ulid = Cast::string($user->getAttribute('ulid'));
            if (isset($sampled[Cast::int($user->getKey())]) || in_array($ulid, $this->people, true)) {
                $people[] = ['value' => $ulid, 'label' => trim(Cast::string($user->getAttribute('name'))) ?: ($called[Cast::int($user->getKey())] ?? '')];
            }
        }
        usort($people, fn (array $a, array $b): int => strcmp(VietnameseFold::text($a['label']), VietnameseFold::text($b['label'])));

        $reason = null;
        $session = Cast::string($open?->getAttribute('support_session_ulid'));
        if ($open !== null && $session !== '') {
            $issued = $open->action === AuditService::SUPPORT_SESSION_ISSUED ? $open : $this->filter()->rows(fn (TableQuery $stored) => $stored->where('support_session_ulid', $session))
                ->where('support_session_ulid', $session)->where('action', AuditService::SUPPORT_SESSION_ISSUED)
                ->first(['action', 'meta']);
            $reason = Cast::string($issued?->meta['reason'] ?? null) ?: null;
        }

        return [
            'rows' => $rows, 'older' => $older, 'newer' => $newer, 'names' => $names, 'siteNames' => $this->siteNames($rows, $open),
            'peopleChoices' => $people, 'siteChoices' => $this->siteChoices(), 'openRow' => $open, 'reason' => $reason,
        ];
    }

    /**
     * One page and where the next ones start: the ulid of the oldest row shown when older rows
     * exist, of the newest when newer ones do.
     *
     * @param  Builder<AuditLog>  $query
     * @return array{rows: Collection<int, AuditLog>, older: string|null, newer: string|null}
     */
    private function page(Builder $query): array
    {
        $anchorUlid = $this->before !== '' ? $this->before : $this->after;
        $newer = $this->before !== '';
        $anchor = $anchorUlid === '' ? null : $this->filter()->rows()->where('ulid', $anchorUlid)->first(['id', 'created_at']);
        if ($anchor === null) {
            $this->after = $this->before = '';
            $newer = false;
        }

        // `older` and `newer` are the next and the previous page of the order in force: in the
        // oldest-first order the next page lies on the greater side of the anchor.
        $ascending = $this->filter()->ascending() !== $newer;
        $direction = $ascending ? 'asc' : 'desc';
        $rows = (clone $query)
            ->when($anchor !== null, fn (Builder $w) => AuditLogFilter::past($w, Cast::string($anchor?->getRawOriginal('created_at')), Cast::int($anchor?->getKey()), $ascending))
            ->orderBy('created_at', $direction)->orderBy('id', $direction)->limit($this->per + 1)
            ->get(['id', 'ulid', 'created_at', 'action', 'actor_id', 'actor_label', 'impersonator_id', 'impersonator_label',
                'site_id', 'ip_address', 'user_agent', 'meta', 'support_session_ulid']);
        if ($anchor !== null && $rows->isEmpty()) {
            // a page link gone stale (nothing older or newer any more): show the first page
            $this->after = $this->before = '';

            return $this->page($query);
        }
        $more = $rows->count() > $this->per;
        $rows = $rows->take($this->per);
        if ($newer) {
            $rows = $rows->reverse();
        }
        $rows = $rows->values();

        $hasOlder = $newer ? $rows->isNotEmpty() : $more;
        $hasNewer = $newer ? $more : $anchor !== null;

        return [
            'rows' => $rows,
            'older' => $hasOlder && $rows->isNotEmpty() ? $rows->last()->ulid : null,
            'newer' => $hasNewer && $rows->isNotEmpty() ? $rows->first()->ulid : null,
        ];
    }

    /**
     * Every chosen filter as one query (the same one the download reads).
     *
     * @return Builder<AuditLog>
     */
    private function filtered(AuditCatalog $catalog, bool $skipPeople = false): Builder
    {
        return $this->filter()->query($catalog, $skipPeople);
    }

    /** The search, filters and order in force, as the list and its download read them; its rows() is where every read starts. */
    abstract protected function filter(): AuditLogFilter;

    /**
     * Runs the screen's reads under their time limit.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    abstract protected function bounded(Closure $read): mixed;

    /** Whether this is a website's own log: no Website column, filter or detail, and its own words. */
    abstract protected function onSite(): bool;

    abstract protected function screenTitle(): string;

    /** The address of the file of the rows the search and filters select. */
    abstract protected function exportUrl(): string;

    /**
     * The accounts to name: those with these ids, and the chosen people this log may name.
     *
     * @param  list<int>  $ids
     * @return Collection<int, User>
     */
    abstract protected function peopleNamed(array $ids): Collection;

    /** Whether the log's months can be removed from here. */
    protected function canPurge(): bool
    {
        return false;
    }

    /** Whether a website is chosen in the Website filter, which only the console has. */
    protected function sitesChosen(): bool
    {
        return false;
    }

    protected function clearSites(): void {}

    protected function cleanSites(AuditLogFilter $filter): void {}

    /**
     * The names of the websites on these rows, by id.
     *
     * @param  Collection<int, AuditLog>  $rows
     * @return array<int, string>
     */
    protected function siteNames(Collection $rows, ?AuditLog $open): array
    {
        return [];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function siteChoices(): array
    {
        return [];
    }

    /**
     * Why the download is off, or null: never during a support session (the server refuses it too),
     * and not while the search and filters select no row (an empty list or one that failed to load).
     */
    private function exportLock(bool $empty): ?string
    {
        if (app(SupportSession::class)->active()) {
            return 'support';
        }

        return $empty ? 'empty' : null;
    }

    private function filtering(): bool
    {
        return trim($this->q) !== '' || $this->groups !== [] || $this->sitesChosen() || $this->people !== []
            || $this->when !== '' || $this->from !== '' || $this->to !== '' || $this->support || $this->session !== '';
    }

    /** Public properties come from the browser: keep only values the screen knows. */
    private function clean(): void
    {
        $filter = $this->filter();
        $this->q = $filter->q;
        $this->groups = $filter->groups;
        $this->people = $filter->people;
        $this->when = $filter->when;
        $this->from = $filter->from;
        $this->to = $filter->to;
        $this->session = $filter->session;
        $this->sort = $filter->sort;
        $this->after = AuditLogFilter::ulidOr($this->after);
        $this->before = AuditLogFilter::ulidOr($this->before);
        $this->per = in_array($this->per, self::PER_PAGE, true) ? $this->per : 20;
        $this->open = AuditLogFilter::ulidOr($this->open);
        $this->cleanSites($filter);
    }

    private function firstPage(): void
    {
        $this->after = $this->before = '';
    }
}
