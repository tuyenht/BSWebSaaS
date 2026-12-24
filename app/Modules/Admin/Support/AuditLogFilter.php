<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Audit\AuditService;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Models\SiteActivity;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as TableQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * What the operator audit log («Nhật ký hệ thống») is showing: the search, the filters and the order,
 * cleaned of anything the screen does not know. The list (Livewire\Platform\Audit\Index) and its
 * download (AuditExportController) both build their rows from here, so the file always holds the
 * rows the screen selects, in the order it shows them.
 *
 * Search ignores diacritics and case, and looks at the action's sentence, the people's names and
 * emails, the website's name, the IP address and the row's details.
 *
 * forSite() turns it into the filter of one website's own log («Nhật ký hoạt động»): the website is set by
 * the server and no value from the browser can change or widen it, the rows come from the
 * `site_activity` view, only the codes and details of AuditCatalog::SITE_VISIBLE are in them, and the
 * search looks at nothing that screen does not show (so never at a member's or staff's email).
 */
final readonly class AuditLogFilter
{
    /** The "Thời gian" choices; RANGE means the two dates below them are in use. */
    public const array WHEN = ['', 'today', '7', '30', '90'];

    public const string RANGE = 'range';

    /** The order of the list: newest first (default) or oldest first. */
    public const string SORT_NEW = 'new';

    public const string SORT_OLD = 'old';

    /** The value of the "Nền tảng" choice under Website: rows with no website. */
    public const string NO_SITE = 'platform';

    public const int SEARCH_MAX = 100;

    /** At most this many people or websites can be chosen at once. */
    public const int CHOSEN_MAX = 50;

    /** Written exactly as the partial index for "Chỉ thao tác hỗ trợ" is, so it can serve it. */
    private const string SUPPORT_ROWS = "(impersonator_id IS NOT NULL OR action LIKE 'support.%')";

    /** The details searched: those the screen shows as written text (AuditEntryView). */
    private const string SEARCHED_DETAILS = "concat_ws(' ', meta->>'reason', meta->>'hostname', translate(meta->>'hostnames', '[]\"', ''), meta->>'runs', meta->>'role', meta->>'name', meta->>'member', meta->>'was', meta->>'value')";

    /** The details searched on a website's own log, each only on the rows that show it. */
    private const array SITE_SEARCHED = ['reason', 'hostname', 'hostnames', 'runs', 'role', 'name', 'was'];

    /**
     * @param  list<string>  $groups  group keys of AuditCatalog::GROUPS
     * @param  list<string>  $sites  site ulids, or NO_SITE
     * @param  list<string>  $people  user ulids
     */
    private function __construct(
        public string $q,
        public array $groups,
        public array $sites,
        public array $people,
        public string $when,
        public string $from,
        public string $to,
        public bool $support,
        public string $session,
        public string $sort,
        public ?int $siteId = null,
    ) {}

    /**
     * The values as they come from the browser, kept only where the screen knows them.
     *
     * @param  array<mixed>  $groups
     * @param  array<mixed>  $sites
     * @param  array<mixed>  $people
     */
    public static function of(string $q, array $groups, array $sites, array $people, string $when, string $from, string $to, bool $support, string $session, string $sort): self
    {
        $from = self::dateOr($from);
        $to = self::dateOr($to);
        if ($from !== '' && $to !== '' && $from > $to) {
            // dates picked the wrong way round mean the same span
            [$from, $to] = [$to, $from];
        }
        $ranged = $from !== '' || $to !== '';

        return new self(
            q: mb_substr($q, 0, self::SEARCH_MAX),
            groups: array_values(array_intersect(array_keys(AuditCatalog::GROUPS), self::strings($groups))),
            sites: array_slice(array_values(array_filter(self::strings($sites), fn (string $v): bool => $v === self::NO_SITE || Str::isUlid($v))), 0, self::CHOSEN_MAX),
            people: array_slice(array_values(array_filter(self::strings($people), fn (string $v): bool => Str::isUlid($v))), 0, self::CHOSEN_MAX),
            when: $ranged ? self::RANGE : (in_array($when, self::WHEN, true) ? $when : ''),
            from: $from,
            to: $to,
            support: $support,
            session: self::ulidOr($session),
            sort: $sort === self::SORT_OLD ? self::SORT_OLD : self::SORT_NEW,
        );
    }

    /** The same filter on one website's own log: any website or platform-only group chosen is dropped. */
    public function forSite(int $siteId): self
    {
        return new self($this->q, array_values(array_intersect($this->groups, AuditCatalog::siteGroups())), [], $this->people,
            $this->when, $this->from, $this->to, $this->support, $this->session, $this->sort, $siteId);
    }

    /** The filter of a download link (toQuery()); a value of the wrong type counts as not given. */
    public static function fromRequest(Request $request): self
    {
        $text = fn (string $key): string => is_string($request->query($key)) ? Cast::string($request->query($key)) : '';
        $list = fn (string $key): array => is_array($request->query($key)) ? $request->query($key) : [];

        return self::of($text('q'), $list('groups'), $list('sites'), $list('people'), $text('when'), $text('from'), $text('to'),
            $text('support') === '1', $text('session'), $text('sort'));
    }

    /**
     * The query string of the download link: the values in use, under the screen's own names.
     *
     * @return array<string, string|list<string>>
     */
    public function toQuery(): array
    {
        return array_filter([
            'q' => trim($this->q), 'groups' => $this->groups, 'sites' => $this->sites, 'people' => $this->people,
            'when' => $this->when === self::RANGE ? '' : $this->when, 'from' => $this->from, 'to' => $this->to,
            'support' => $this->support ? '1' : '', 'session' => $this->session, 'sort' => $this->sort === self::SORT_OLD ? self::SORT_OLD : '',
        ], fn (string|array $value): bool => $value !== '' && $value !== []);
    }

    /** Who may read the log (and so take its file): the platform super-admin, or staff given platform.audit.view. */
    public static function mayRead(mixed $user): bool
    {
        $platform = app(PlatformAccess::class);

        return $user instanceof User && ($platform->isSuperAdmin($user) || $platform->can($user, 'platform.audit.view'));
    }

    /** Who may read a website's own log, and take its file: a member with activity.view on it. */
    public static function mayReadSite(mixed $user): bool
    {
        return $user instanceof User && Gate::forUser($user)->allows('activity.view');
    }

    /** Oldest first, the order the list and the file follow (each with created_at, then id). */
    public function ascending(): bool
    {
        return $this->sort === self::SORT_OLD;
    }

    /**
     * Every row this log holds for its reader, before any filter: the whole log on the console; for a
     * website, its own rows with a code it sees, their details cut to the ones it sees. Whatever
     * reads a row (the list, one row opened, a page's anchor, a support session, the file) starts here.
     *
     * Who did it is settled here too, in SQL, so no filter, search or list can tell more than the screen says:
     *   - what someone did on another website (AuditCatalog::SITE_DONE_ELSEWHERE), and what the platform
     *     wrote as its own work: no person, address, device or support session at all;
     *   - what the platform's staff did outside a support session (said on the row when it was written,
     *     never read off who is on the staff now: they may have been a member here before): the platform's
     *     name, no address and no device. A support session's own rows name the staff member, as the
     *     website was told it would.
     *
     * $narrow may add a condition on the person or the support session as stored, for the indexes on
     * them: it only spares reading, so the caller asks for the same thing again on the rows it gets.
     *
     * @param  (Closure(TableQuery): mixed)|null  $narrow
     * @return Builder<AuditLog>
     */
    public function rows(?Closure $narrow = null): Builder
    {
        if ($this->siteId === null) {
            return AuditLog::query();
        }

        /** @var Builder<AuditLog> $rows */
        $rows = SiteActivity::query();
        $siteId = $this->siteId;
        $marks = fn (array $values): string => $values === [] ? 'NULL' : implode(', ', array_fill(0, count($values), '?'));
        $members = DB::table('model_has_roles')->select('model_id')->where('site_id', $siteId)->where('model_type', (new User)->getMorphClass());

        $nobody = 'action IN ('.$marks(AuditCatalog::SITE_DONE_ELSEWHERE).') OR actor_label IN ('.$marks(AuditEntryView::SYSTEM_LABELS).')';
        $byStaff = "impersonator_id IS NULL AND action NOT LIKE 'support.%' AND meta->>'".AuditService::BY_PLATFORM."' = 'true'";
        $ofNobody = [...AuditCatalog::SITE_DONE_ELSEWHERE, ...AuditEntryView::SYSTEM_LABELS];
        // an actor's stored label is an email: the website reads a support staff member's name, and these words
        // while the account has none. A support row without a member behind it was written by staff, whatever its
        // reason, except the two ends that come from the member's own side.
        $staffWords = Cast::string(__('admin.support.staff'));
        $byHelper = "impersonator_id IS NULL AND (action = '".AuditService::SUPPORT_SESSION_ISSUED."' OR (action = '".AuditService::SUPPORT_SESSION_ENDED."' AND coalesce(meta->>'why', '') NOT IN ('member_ended', 'another_host')))";

        // a plain subquery, which PostgreSQL folds into the query around it: the order, the website and the
        // time are still read from the indexes
        $settled = DB::table('site_activity')->select(['id', 'ulid', 'created_at', 'action', 'site_id', 'meta'])
            ->selectRaw("CASE WHEN {$nobody} OR ({$byStaff}) THEN NULL ELSE actor_id END AS actor_id", $ofNobody)
            ->selectRaw("CASE WHEN {$nobody} THEN NULL WHEN {$byStaff} THEN ? WHEN {$byHelper} THEN ? ELSE actor_label END AS actor_label", [...$ofNobody, app(PlatformBrand::class)->name(), $staffWords])
            ->selectRaw("CASE WHEN {$nobody} OR impersonator_id IS NULL THEN NULL ELSE ? END AS impersonator_label", [...$ofNobody, $staffWords]);
        foreach (['impersonator_id', 'support_session_ulid'] as $column) {
            $settled->selectRaw("CASE WHEN {$nobody} THEN NULL ELSE {$column} END AS {$column}", $ofNobody);
        }
        foreach (['ip_address', 'user_agent'] as $column) {
            $settled->selectRaw("CASE WHEN {$nobody} OR ({$byStaff}) OR (user_agent = ? AND ip_address = ?) THEN NULL ELSE {$column} END AS {$column}", [...$ofNobody, AuditEntryView::COMMAND_AGENT, AuditEntryView::COMMAND_ADDRESS]);
        }
        $settled->where('site_id', $siteId)
            ->where(fn (TableQuery $w) => $w
                ->whereIn('action', array_values(array_diff(array_keys(AuditCatalog::SITE_VISIBLE), AuditCatalog::SITE_MEMBERS_ONLY)))
                ->orWhere(fn (TableQuery $o) => $o->whereIn('action', AuditCatalog::SITE_MEMBERS_ONLY)->whereIn('actor_id', $members)))
            ->when($narrow !== null, fn (TableQuery $w) => $w->where(fn (TableQuery $n) => $narrow === null ? null : $narrow($n)));

        return $rows->fromSub($settled, 'site_activity')->where('site_id', $siteId)
            ->afterQuery(function (mixed $found): void {
                foreach ($found instanceof Collection ? $found : [] as $row) {
                    if ($row instanceof SiteActivity && array_key_exists('meta', $row->getAttributes())) {
                        $row->meta = array_intersect_key($row->meta, array_flip(AuditCatalog::SITE_VISIBLE[Cast::string($row->getAttribute('action'))] ?? []));
                    }
                }
            });
    }

    /**
     * Every chosen filter as one query.
     *
     * @return Builder<AuditLog>
     */
    public function query(AuditCatalog $catalog, bool $skipPeople = false): Builder
    {
        $people = $skipPeople || $this->people === [] ? null : User::query()->whereIn('ulid', $this->people)->pluck('id')->all();
        $query = $this->rows(fn (TableQuery $stored) => $stored
            ->when($people !== null, fn (TableQuery $w) => $w->where(fn (TableQuery $p) => $p->whereIn('actor_id', $people ?? [])->orWhereIn('impersonator_id', $people ?? [])))
            ->when($this->support, fn (TableQuery $w) => $w->whereRaw(self::SUPPORT_ROWS))
            ->when($this->session !== '', fn (TableQuery $w) => $w->where('support_session_ulid', $this->session)));

        if ($this->groups !== []) {
            $query->whereIn('action', $catalog->codesIn($this->groups));
        }

        if ($this->sites !== []) {
            $ids = Site::query()->whereIn('ulid', $this->sites)->pluck('id')->all();
            $platform = in_array(self::NO_SITE, $this->sites, true);
            $query->where(fn (Builder $w) => $w->whereIn('site_id', $ids)->when($platform, fn (Builder $o) => $o->orWhereNull('site_id')));
        }

        if ($people !== null) {
            $query->where(fn (Builder $w) => $w->whereIn('actor_id', $people)->orWhereIn('impersonator_id', $people));
        }

        [$start, $end] = $this->period();
        $query->when($start !== null, fn (Builder $w) => $w->where('created_at', '>=', $start))
            ->when($end !== null, fn (Builder $w) => $w->where('created_at', '<', $end));

        if ($this->support) {
            $query->whereRaw(self::SUPPORT_ROWS);
        }

        if ($this->session !== '') {
            $query->where('support_session_ulid', $this->session);
        }

        $needle = VietnameseFold::text(trim($this->q));
        if ($needle !== '' && $this->siteId !== null) {
            $this->searchSite($query, $catalog, $needle);
        } elseif ($needle !== '') {
            $like = VietnameseFold::like($needle);
            $codes = $catalog->codesMatching($needle);
            $features = self::featuresNamed($needle, registry: true);
            $amount = self::amount($needle);
            // every matching person and website, as subqueries: a common name ("nguyễn") may match many;
            // trigram indexes on these exact expressions serve them (2039_01_01_000100), so keep them as written
            $users = fn () => User::query()->select('id')
                ->where(fn (Builder $w) => $w->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like])->orWhereRaw('lower(email) LIKE ?', [$like]));
            $sites = Site::query()->select('id')->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like]);
            $raw = trim($this->q);

            $query->where(function (Builder $w) use ($like, $codes, $features, $amount, $users, $sites, $raw): void {
                $w->whereRaw(VietnameseFold::sql("coalesce(actor_label, '')").' LIKE ?', [$like])
                    ->orWhereRaw(VietnameseFold::sql("coalesce(impersonator_label, '')").' LIKE ?', [$like])
                    ->orWhereRaw("ip_address LIKE ? ESCAPE '\\'", [addcslashes($raw, '\\%_').'%'])
                    // the values of the details the screen shows, not their keys ("reason" itself finds
                    // nothing) and not the hidden ones (ids, codes); `->>` on a row stored as `[]` is NULL
                    ->orWhereRaw(VietnameseFold::sql(self::SEARCHED_DETAILS).' LIKE ?', [$like])
                    ->orWhereIn('actor_id', $users())->orWhereIn('impersonator_id', $users())
                    ->orWhereIn('site_id', $sites);
                if ($codes !== []) {
                    $w->orWhereIn('action', $codes);
                }
                if ($features !== []) {
                    $w->orWhereIn(DB::raw("meta->>'feature'"), $features);
                }
                if ($amount !== null) {
                    $w->orWhere(fn (Builder $o) => $o->whereIn(DB::raw("meta->>'feature'"), $amount['features'])
                        ->where(fn (Builder $n) => $n->where(DB::raw("meta->>'value'"), $amount['number'])->orWhere(DB::raw("meta->>'was'"), $amount['number'])));
                }
            });
        }

        return $query;
    }

    /**
     * The search of a website's own log: only what its screen shows. A person is found by the name
     * shown; by the label written with the row only where that label is what is shown (the account
     * is gone). A detail is searched on the rows that show it, and nowhere else.
     *
     * @param  Builder<AuditLog>  $query
     */
    private function searchSite(Builder $query, AuditCatalog $catalog, string $needle): void
    {
        $like = VietnameseFold::like($needle);
        $named = fn () => User::query()->select('id')->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like]);
        $address = addcslashes(trim($this->q), '\\%_').'%';
        $codes = array_values(array_intersect($catalog->codesMatching($needle, onSite: true), array_keys(AuditCatalog::SITE_VISIBLE)));
        $features = self::featuresNamed($needle);

        $query->where(function (Builder $w) use ($like, $named, $address, $codes, $features): void {
            $w->whereIn('actor_id', $named())->orWhereIn('impersonator_id', $named())
                ->orWhereRaw("ip_address LIKE ? ESCAPE '\\'", [$address])
                ->orWhereIn('action', $codes);
            foreach (['actor', 'impersonator'] as $who) {
                $w->orWhere(fn (Builder $o) => $o->whereRaw(VietnameseFold::sql($who.'_label').' LIKE ?', [$like])
                    ->whereNotExists(User::query()->select('id')->whereColumn('users.id', 'site_activity.'.$who.'_id')->where('name', '<>', '')));
            }
            foreach (self::SITE_SEARCHED as $key) {
                // several names are stored as a list and searched as they are shown: "a, b"
                $value = $key === 'hostnames' ? "translate(meta->>'hostnames', '[]\"', '')" : "meta->>'".$key."'";
                $w->orWhere(fn (Builder $o) => $o->whereIn('action', AuditCatalog::siteCodesShowing($key))
                    ->whereRaw(VietnameseFold::sql('coalesce('.$value.", '')").' LIKE ?', [$like]));
            }
            if ($features !== []) {
                $w->orWhere(fn (Builder $o) => $o->whereIn('action', AuditCatalog::siteCodesShowing('feature'))
                    ->whereIn(DB::raw("meta->>'feature'"), $features));
            }
        });
    }

    /**
     * What is typed as the screen writes a limit («2.000 MB», "2,000", «3 ngôn ngữ»): the number as its row
     * keeps it, and the limits counted in the unit typed (every limit when none is). Null for anything else.
     *
     * @return array{number: string, features: list<string>}|null
     */
    private static function amount(string $needle): ?array
    {
        if (preg_match('/^(\d{1,3}(?:[.,\s]\d{3})+|\d+(?=\s))(?:\s+([^\d\s][^\d]*))?$/u', $needle, $typed) !== 1) {
            return null;
        }
        $unit = $typed[2] ?? '';

        return ['number' => (string) preg_replace('/\D/', '', $typed[1]), 'features' => array_values(array_filter(
            array_keys(FeatureRegistry::listed()),
            static fn (string $key): bool => PlanFeatureText::isLimit($key) && str_starts_with(VietnameseFold::text(PlanFeatureText::unit($key)), $unit),
        ))];
    }

    /**
     * The keys of the plan features whose name holds $needle: a row keeps the key and shows the name
     * (AuditEntryView::target()), in the reader's language, and never names an internal plan value. With
     * $registry also by the registry's own name, which other console screens show for the same feature.
     *
     * @return list<string>
     */
    private static function featuresNamed(string $needle, bool $registry = false): array
    {
        $listed = FeatureRegistry::listed();

        return array_values(array_filter(array_keys($listed),
            static fn (string $key): bool => str_contains(VietnameseFold::text(PlanFeatureText::name($key)), $needle)
                || ($registry && str_contains(VietnameseFold::text($listed[$key]['name']), $needle))));
    }

    /**
     * The rows past one row in the given order: the plain bound on created_at repeats the row
     * comparison so the planner can skip the months of the log on the far side of it (it does not
     * prune on a row value).
     *
     * @param  Builder<AuditLog>  $query
     * @return Builder<AuditLog>
     */
    public static function past(Builder $query, string $createdAt, int $id, bool $ascending): Builder
    {
        return $query->where('created_at', $ascending ? '>=' : '<=', $createdAt)
            ->whereRaw('(created_at, id) '.($ascending ? '>' : '<').' (?, ?)', [$createdAt, $id]);
    }

    /**
     * The chosen time span as UTC bounds [start, end), days counted in the platform's zone.
     *
     * @return array{0: CarbonImmutable|null, 1: CarbonImmutable|null}
     */
    private function period(): array
    {
        $zone = app(SiteTime::class)->zone();
        $today = CarbonImmutable::now($zone)->startOfDay();

        if ($this->when !== '' && $this->when !== self::RANGE) {
            $start = $this->when === 'today' ? $today : $today->subDays(Cast::int($this->when) - 1);

            return [$start->utc(), null];
        }

        $day = fn (string $date): ?CarbonImmutable => $date === '' ? null : CarbonImmutable::parse($date, $zone)->startOfDay();
        $start = $day($this->from);
        $end = $day($this->to)?->addDay();

        return [$start?->utc(), $end?->utc()];
    }

    public static function ulidOr(string $value): string
    {
        return Str::isUlid($value) ? $value : '';
    }

    /** "2026-10-08" as the date field sends it, a real day; anything else is dropped. */
    public static function dateOr(string $value): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
    }

    /**
     * @param  array<mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_unique(array_filter($values, 'is_string')));
    }
}
