<?php

namespace App\Modules\Admin\Livewire\Platform\Audit;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\AuditCatalog;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Audit\AuditService;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Operator Audit log (platform plane, read-only). `audit_logs` is GLOBAL (D6 — no RLS; nullable
 * site_id for context) so operators get cross-site visibility directly. Gated by platform.audit.view,
 * re-checked in boot() on every request, actions included.
 *
 * Built for a table of many millions of rows:
 * - Pages move by the last row seen (keyset on created_at, id), never by counting or skipping rows.
 *   The URL carries that row's ulid, never its id (the cursor Laravel builds would encode the id).
 * - Every read runs under a 3-second limit (BoundedRead): a free-text search no index can serve
 *   gives up with a plain message instead of holding the worker.
 * - The "Người làm" choices come from the newest rows that match the other filters, not from a
 *   scan of the whole table; the Website choices are searched by name.
 *
 * The search, the filters and the order are an AuditLogFilter, shared with the download.
 *
 * The head's main button «Tải về bảng tính (CSV)» downloads the rows the search and filters select,
 * in the order shown (AuditExportController); it stays, locked with why, when there is no row or
 * during a support session. The platform super-admin also gets "Dọn nhật ký" in the head's ⋮
 * (CleanupDialog, which checks that again on every request); a month deleted there brings the list
 * back to its first page, where its own row is.
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;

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

    public const int SITE_CHOICES = 20;

    /** The value of the "Nền tảng" choice under Website: rows with no website. */
    public const string NO_SITE = AuditLogFilter::NO_SITE;

    #[Url]
    public string $q = '';

    /** @var list<string> group keys of AuditCatalog::GROUPS */
    #[Url]
    public array $groups = [];

    /** @var list<string> site ulids, or NO_SITE */
    #[Url]
    public array $sites = [];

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

    /** What the Website filter section is searching for. */
    public string $siteQuery = '';

    /** The ulid of the row whose details are open: in the URL, so a link can point at one entry. */
    #[Url]
    public string $open = '';

    public function boot(): void
    {
        abort_unless(AuditLogFilter::mayRead(auth()->user()), 403);
    }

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
        $this->q = $this->when = $this->from = $this->to = $this->session = $this->siteQuery = '';
        $this->groups = $this->sites = $this->people = [];
        $this->support = false;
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
        $this->groups = array_values(array_diff($this->groups, [$group]));
        $this->firstPage();
    }

    public function removeSite(string $site): void
    {
        $this->sites = array_values(array_diff($this->sites, [$site]));
        $this->firstPage();
    }

    public function removePerson(string $person): void
    {
        $this->people = array_values(array_diff($this->people, [$person]));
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

    #[On('audit-month-deleted')]
    public function monthDeleted(): void
    {
        $this->open = '';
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
        $row = $this->open === '' ? null : AuditLog::query()->where('ulid', $this->open)->first(['support_session_ulid']);
        $session = Cast::string($row?->getAttribute('support_session_ulid'));
        if ($session !== '') {
            $this->session = $session;
            $this->open = '';
            $this->firstPage();
        }
    }

    public function render(): View
    {
        $this->clean();
        $catalog = app(AuditCatalog::class);
        $failed = null;

        try {
            $data = app(BoundedRead::class)->run(fn (): array => $this->read($catalog));
        } catch (QueryException $e) {
            if (! BoundedRead::timedOut($e)) {
                report($e);
            }
            $failed = BoundedRead::timedOut($e) ? 'timeout' : 'error';
            $data = ['rows' => new Collection, 'older' => null, 'newer' => null, 'names' => [], 'siteNames' => [], 'peopleChoices' => [], 'siteChoices' => [], 'openRow' => null, 'reason' => null];
        }

        $view = view('admin::livewire.platform.audit.index', $data + [
            'failed' => $failed,
            'catalog' => $catalog,
            'entries' => new AuditEntryView($data['names'], Cast::string(config('admin.brand.name'))),
            'siteTime' => app(SiteTime::class),
            'filtering' => $this->filtering(),
            'canPurge' => $this->canPurge(),
            'exportLock' => $this->exportLock($data['rows']->isEmpty()),
            'exportUrl' => route('platform.audit.export', $this->filter()->toQuery()),
        ]);
        $view->title(__('admin.platform_audit'));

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
            ->get(['actor_id', 'impersonator_id']);
        $open = $this->open === '' ? null : AuditLog::query()->where('ulid', $this->open)->first();
        if ($open === null) {
            $this->open = '';
        }

        $ids = [];
        foreach ([$rows, $sample, $open === null ? [] : [$open]] as $set) {
            foreach ($set as $row) {
                foreach (['actor_id', 'impersonator_id'] as $column) {
                    if ($row->getAttribute($column) !== null) {
                        $ids[Cast::int($row->getAttribute($column))] = true;
                    }
                }
            }
        }
        $users = User::query()
            ->where(fn (Builder $w) => $w->whereIn('id', array_keys($ids))->orWhereIn('ulid', $this->people))
            ->get(['id', 'ulid', 'name']);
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
                $people[] = ['value' => $ulid, 'label' => Cast::string($user->getAttribute('name'))];
            }
        }
        usort($people, fn (array $a, array $b): int => strcmp(VietnameseFold::text($a['label']), VietnameseFold::text($b['label'])));

        $siteIds = [];
        foreach ([...$rows, ...($open === null ? [] : [$open])] as $row) {
            if ($row->site_id !== null) {
                $siteIds[$row->site_id] = true;
            }
        }
        $siteNames = [];
        foreach (Site::query()->whereIn('id', array_keys($siteIds))->get(['id', 'name']) as $site) {
            $siteNames[Cast::int($site->getKey())] = Cast::string($site->getAttribute('name'));
        }

        $reason = null;
        $session = Cast::string($open?->getAttribute('support_session_ulid'));
        if ($open !== null && $session !== '') {
            $issued = $open->action === AuditService::SUPPORT_SESSION_ISSUED ? $open : AuditLog::query()
                ->where('support_session_ulid', $session)->where('action', AuditService::SUPPORT_SESSION_ISSUED)
                ->first(['meta']);
            $reason = Cast::string($issued?->meta['reason'] ?? null) ?: null;
        }

        return [
            'rows' => $rows, 'older' => $older, 'newer' => $newer, 'names' => $names, 'siteNames' => $siteNames,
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
        $anchor = $anchorUlid === '' ? null : AuditLog::query()->where('ulid', $anchorUlid)->first(['id', 'created_at']);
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

    /** The search, filters and order in force, as the list and its download read them. */
    private function filter(): AuditLogFilter
    {
        return AuditLogFilter::of($this->q, $this->groups, $this->sites, $this->people, $this->when, $this->from, $this->to, $this->support, $this->session, $this->sort);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function siteChoices(): array
    {
        $needle = VietnameseFold::text(trim($this->siteQuery));
        $sites = Site::query()
            ->when($needle !== '', fn (Builder $w) => $w->whereRaw(VietnameseFold::sql('name').' LIKE ?', [VietnameseFold::like($needle)]))
            ->orderBy('name')->orderBy('id')->limit(self::SITE_CHOICES)
            ->get(['ulid', 'name']);
        $chosen = array_values(array_diff($this->sites, [self::NO_SITE]));
        $missing = array_diff($chosen, Cast::strings($sites->pluck('ulid')->all()));
        if ($missing !== []) {
            $sites = $sites->concat(Site::query()->whereIn('ulid', $missing)->get(['ulid', 'name']));
        }

        $choices = [['value' => self::NO_SITE, 'label' => __('admin.audit.no_site')]];
        foreach ($sites as $site) {
            $choices[] = ['value' => Cast::string($site->getAttribute('ulid')), 'label' => Cast::string($site->getAttribute('name'))];
        }

        return $choices;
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

    private function canPurge(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(PlatformAccess::class)->isSuperAdmin($user);
    }

    private function filtering(): bool
    {
        return trim($this->q) !== '' || $this->groups !== [] || $this->sites !== [] || $this->people !== []
            || $this->when !== '' || $this->from !== '' || $this->to !== '' || $this->support || $this->session !== '';
    }

    /** Public properties come from the browser: keep only values the screen knows. */
    private function clean(): void
    {
        $filter = $this->filter();
        $this->q = $filter->q;
        $this->groups = $filter->groups;
        $this->sites = $filter->sites;
        $this->people = $filter->people;
        $this->when = $filter->when;
        $this->from = $filter->from;
        $this->to = $filter->to;
        $this->session = $filter->session;
        $this->sort = $filter->sort;
        $this->after = AuditLogFilter::ulidOr($this->after);
        $this->before = AuditLogFilter::ulidOr($this->before);
        $this->per = in_array($this->per, self::PER_PAGE, true) ? $this->per : 20;
        $this->siteQuery = mb_substr($this->siteQuery, 0, AuditLogFilter::SEARCH_MAX);
        $this->open = AuditLogFilter::ulidOr($this->open);
    }

    private function firstPage(): void
    {
        $this->after = $this->before = '';
    }
}
