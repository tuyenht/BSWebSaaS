<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\Site;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What the operator audit log («Nhật ký hệ thống») is showing: the search, the filters and the order,
 * cleaned of anything the screen does not know. The list (Livewire\Platform\Audit\Index) and its
 * download (AuditExportController) both build their rows from here, so the file always holds the
 * rows the screen selects, in the order it shows them.
 *
 * Search ignores diacritics and case, and looks at the action's sentence, the people's names and
 * emails, the website's name, the IP address and the row's details.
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

    /** The details searched: those the screen shows as written text (AuditEntryView). */
    private const string SEARCHED_DETAILS = "concat_ws(' ', meta->>'reason', meta->>'hostname', meta->>'role', meta->>'name', meta->>'member', meta->>'was', meta->>'value')";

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

    /** Oldest first, the order the list and the file follow (each with created_at, then id). */
    public function ascending(): bool
    {
        return $this->sort === self::SORT_OLD;
    }

    /**
     * Every chosen filter as one query.
     *
     * @return Builder<AuditLog>
     */
    public function query(AuditCatalog $catalog, bool $skipPeople = false): Builder
    {
        $query = AuditLog::query();

        if ($this->groups !== []) {
            $query->whereIn('action', $catalog->codesIn($this->groups));
        }

        if ($this->sites !== []) {
            $ids = Site::query()->whereIn('ulid', $this->sites)->pluck('id')->all();
            $platform = in_array(self::NO_SITE, $this->sites, true);
            $query->where(fn (Builder $w) => $w->whereIn('site_id', $ids)->when($platform, fn (Builder $o) => $o->orWhereNull('site_id')));
        }

        if (! $skipPeople && $this->people !== []) {
            $ids = User::query()->whereIn('ulid', $this->people)->pluck('id')->all();
            $query->where(fn (Builder $w) => $w->whereIn('actor_id', $ids)->orWhereIn('impersonator_id', $ids));
        }

        [$start, $end] = $this->period();
        $query->when($start !== null, fn (Builder $w) => $w->where('created_at', '>=', $start))
            ->when($end !== null, fn (Builder $w) => $w->where('created_at', '<', $end));

        if ($this->support) {
            // written exactly as the partial index for "Chỉ thao tác hỗ trợ" will be, so it can serve it
            $query->whereRaw("(impersonator_id IS NOT NULL OR action LIKE 'support.%')");
        }

        if ($this->session !== '') {
            $query->where('support_session_ulid', $this->session);
        }

        $needle = VietnameseFold::text(trim($this->q));
        if ($needle !== '') {
            $like = VietnameseFold::like($needle);
            $codes = $catalog->codesMatching($needle);
            // plan features are stored by key and shown by name: search the name (of those staff may see)
            $features = array_keys(array_filter(FeatureRegistry::listed(), fn (array $f): bool => str_contains(VietnameseFold::text($f['name']), $needle)));
            // every matching person and website, as subqueries: a common name ("nguyễn") may match many;
            // trigram indexes on these exact expressions serve them (2039_01_01_000100), so keep them as written
            $users = fn () => User::query()->select('id')
                ->where(fn (Builder $w) => $w->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like])->orWhereRaw('lower(email) LIKE ?', [$like]));
            $sites = Site::query()->select('id')->whereRaw(VietnameseFold::sql('name').' LIKE ?', [$like]);
            $raw = trim($this->q);

            $query->where(function (Builder $w) use ($like, $codes, $features, $users, $sites, $raw): void {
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
            });
        }

        return $query;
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
