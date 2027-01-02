<?php

namespace App\Modules\Admin\Livewire\Platform\Support;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\SiteOwner;
use App\Modules\Admin\Support\Sites\SiteDirectory;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Admin\Support\SupportSignIn;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterTake;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Đăng nhập hỗ trợ» (design 20, the start box), opened from the website list and the
 * website page (design 04): the staff member picks one of the website's members, writes a reason and
 * a duration, and the browser goes to the website's own admin through a single-use link
 * (SupportSignIn). One component on both pages; a page opens it with
 * $dispatch('open-support-start', { ulid }).
 *
 *  - Every request needs platform.sites.impersonate (boot): the pages draw neither the buttons nor
 *    this component for anyone else.
 *  - open() reads the website once, inside one tenant context: whether anyone may be signed in as
 *    a member now (the website is active, has its verified platform address, its owner allows
 *    support sign-in) and, when they may, its members — never the staff member, never platform
 *    staff, the owner first, then by role level and name, at most MEMBER_CAP of them. submit() takes
 *    only a member shown in that list.
 *  - The link is built on the website's platform subdomain, read from the database, never on a
 *    domain the customer owns: the token must only ever reach a host the platform controls.
 *  - What was being started is kept in this console session for PENDING_SECONDS (support.pending).
 *    A website that refuses the link or ends the session sends the browser back
 *    (platform.support.back), and the box opens again from it, the reason kept.
 */
final class StartDialog extends Component
{
    use ConsoleOnly;

    public const int MEMBER_CAP = 50;

    public const int REASON_MAX = 500;

    /** Links one staff member may ask for in TRIES_WINDOW seconds. */
    public const int TRIES = 10;

    public const int TRIES_WINDOW = 600;

    public const int PENDING_SECONDS = 600;

    public const string PENDING = 'support.pending';

    /** The code a website sent the browser back with, flashed for the next page (SupportBackController). */
    public const string BACK = 'support.back';

    /** What a website may send the browser back with. */
    public const array BACK_CODES = ['link_invalid', 'ended', 'member_invalid', 'site_inactive', 'switched_off'];

    /** Of those, what the box says in its own alert; a lock is read again when the box opens. */
    private const array SAID_BACK = ['link_invalid', 'ended', 'member_invalid'];

    #[Locked]
    public string $siteUlid = '';

    public bool $isOpen = false;

    #[Locked]
    public string $siteName = '';

    #[Locked]
    public string $siteHost = '';

    /** Why nobody may be signed in as a member of this website now: '' · site_inactive · switched_off. */
    #[Locked]
    public string $lock = '';

    /**
     * The members shown, in order (the only ones submit() takes).
     *
     * @var list<array{ulid: string, name: string, email: string, roles: string}>
     */
    #[Locked]
    public array $members = [];

    /** How many members could be chosen in all (more than MEMBER_CAP: the list says it shows the first ones). */
    #[Locked]
    public int $memberTotal = 0;

    /** The chosen member's ulid. */
    public string $member = '';

    public string $reason = '';

    #[Locked]
    public int $minutes = 30;

    /** A submit was tried: a missing reason says so. */
    public bool $tried = false;

    /** What the last try was refused for: '' · link_invalid · ended · member_invalid · duration_invalid · rate_limited. */
    #[Locked]
    public string $failure = '';

    /** The link is made and the browser is on its way to the website. */
    #[Locked]
    public bool $busy = false;

    public function boot(): void
    {
        // the console's box only: a website's host never answers it, whoever is signed in there
        abort_unless(AdminPlane::isPlatform(), 404);
        abort_unless(app(SitePermissions::class)->canImpersonate(auth()->user()), 403);
    }

    /** Back from a website that refused the link or ended the session: open again on what was pending. */
    public function mount(): void
    {
        $session = session()->driver();
        if (! $session instanceof Session) {
            return;
        }
        $code = $session->get(self::BACK);
        $pending = self::pending($session);
        if (! is_string($code) || ! in_array($code, self::BACK_CODES, true) || $pending === null) {
            return;
        }
        // shown once: the same way back opened again (a reload, the address replayed) is the plain list
        $session->forget(self::PENDING);

        $this->open($pending['site']);
        if (! $this->isOpen) {
            return;
        }
        $this->reason = $pending['reason'];
        $this->minutes = in_array($pending['minutes'], SupportSignIn::DURATIONS, true) ? $pending['minutes'] : 30;
        if (in_array($pending['member'], array_column($this->members, 'ulid'), true)) {
            $this->member = $pending['member'];
        }
        $this->failure = $this->lock === '' && in_array($code, self::SAID_BACK, true) ? $code : '';
    }

    public function open(string $siteUlid): void
    {
        $this->siteUlid = $this->siteName = $this->siteHost = $this->lock = $this->member = $this->reason = $this->failure = '';
        $this->members = [];
        $this->memberTotal = 0;
        $this->minutes = 30;
        $this->tried = $this->busy = $this->isOpen = false;

        $site = Str::isUlid($siteUlid)
            ? Site::query()->where('ulid', strtoupper($siteUlid))
                ->with(['domains' => fn (HasMany $q) => $q->select(SiteDirectory::DOMAIN_COLUMNS)->orderBy('id')])
                ->first(['id', 'ulid', 'name', 'status'])
            : null;
        if ($site === null) {
            return;
        }

        $siteId = Cast::int($site->getKey());
        $staffId = Cast::int($this->staff()->getKey());
        [$lock, $members, $total] = app(Tenancy::class)->enter($siteId, function () use ($siteId, $staffId): array {
            $lock = $this->lockNow($siteId);

            return $lock !== '' ? [$lock, [], 0] : ['', ...$this->memberRows($siteId, $staffId)];
        });

        $this->siteUlid = Cast::string($site->getAttribute('ulid'));
        $this->siteName = Cast::string($site->getAttribute('name'));
        $this->siteHost = SiteDirectory::shownHost($site) ?? '';
        $this->lock = $lock;
        $this->members = $members;
        $this->memberTotal = $total;
        $this->member = $members[0]['ulid'] ?? '';
        $this->isOpen = true;
    }

    public function pickMinutes(int $minutes): void
    {
        if (! in_array($minutes, SupportSignIn::DURATIONS, true)) {
            return;
        }
        $this->minutes = $minutes;
        if ($this->failure === 'duration_invalid') {
            $this->failure = '';
        }
    }

    public function updatedMember(): void
    {
        if ($this->failure === 'member_invalid') {
            $this->failure = '';
        }
    }

    public function submit(): void
    {
        $staff = $this->staff();
        if ($this->busy || ! $this->isOpen) {
            return;
        }
        $site = $this->siteUlid === '' ? null : Site::query()->where('ulid', $this->siteUlid)->first(['id', 'ulid', 'name', 'status']);
        if ($site === null) {
            $this->isOpen = false;

            return;
        }

        $this->failure = '';
        $this->tried = true;
        $this->reason = mb_substr($this->reason, 0, self::REASON_MAX);
        if ($this->lock !== '') {
            return;
        }
        if (trim($this->reason) === '') {
            $this->js("document.getElementById('sup-reason')?.focus()");

            return;
        }
        if (! in_array($this->minutes, SupportSignIn::DURATIONS, true)) {
            $this->failure = 'duration_invalid';

            return;
        }
        if ($this->member === '' || ! in_array($this->member, array_column($this->members, 'ulid'), true)) {
            $this->failure = 'member_invalid';

            return;
        }

        // The same click sent twice (a double click, two tabs): the first one is already on its way,
        // the second asks for no link of its own and spends none of the tries.
        $staffId = Cast::int($staff->getKey());
        $once = Cache::lock('support-issue-run:'.$staffId, 10);
        if (! $once->get()) {
            return;
        }

        try {
            $this->issue($staff, $site);
        } finally {
            $once->release();
        }
    }

    public function render(): View
    {
        $staff = $this->staff();
        $chosen = null;
        foreach ($this->members as $row) {
            if ($row['ulid'] === $this->member) {
                $chosen = $row;
            }
        }
        // what every owner is told, as the notice will say it; the reason is filled in as it is typed
        $mark = "\u{E000}";
        $notice = explode($mark, Cast::string(__('notifications.security.support_sign_in', [
            'staff' => SupportSession::staffLabel($staff),
            'platform' => app(PlatformBrand::class)->name(),
            'member' => $chosen['name'] ?? '…',
            'at' => app(SiteTime::class)->now()->format('d/m/Y H:i'),
            'reason' => $mark,
        ])), 2);

        return view('admin::livewire.platform.support.start-dialog', [
            'chosen' => $chosen,
            'noticeBefore' => $notice[0],
            'noticeAfter' => $notice[1] ?? '',
        ]);
    }

    /**
     * What is being started, while it is still pending: the website and member (ulids), the reason
     * and the minutes.
     *
     * @return array{site: string, member: string, reason: string, minutes: int}|null
     */
    public static function pending(Session $session): ?array
    {
        $value = $session->get(self::PENDING);
        if (! is_array($value) || Cast::int($value['until'] ?? null) < now()->getTimestamp()) {
            return null;
        }
        $site = Cast::string($value['site'] ?? null);

        return $site === '' ? null : [
            'site' => $site,
            'member' => Cast::string($value['member'] ?? null),
            'reason' => mb_substr(Cast::string($value['reason'] ?? null), 0, self::REASON_MAX),
            'minutes' => Cast::int($value['minutes'] ?? null),
        ];
    }

    private function issue(User $staff, Site $site): void
    {
        $key = 'support-issue:'.Cast::int($staff->getKey());
        if (! LimiterTake::one($key, self::TRIES, self::TRIES_WINDOW)) {
            $this->failure = 'rate_limited';

            return;
        }

        $siteId = Cast::int($site->getKey());
        $member = User::query()->where('ulid', $this->member)->first();
        if (! $member instanceof User) {
            $this->failure = 'member_invalid';

            return;
        }
        // the only host the link may name; no token is made without it
        $host = app(SiteResolver::class)->platformSubdomainFor($siteId);
        if ($host === null) {
            $this->lock = 'site_inactive';

            return;
        }

        try {
            $token = app(SupportSignIn::class)->issue($staff, $site, $member, trim($this->reason), $this->minutes, (string) request()->userAgent());
        } catch (AuthorizationException) {
            abort(403);
        } catch (ValidationException $e) {
            $this->refused($e, $siteId);

            return;
        }

        session()->put(self::PENDING, [
            'site' => $this->siteUlid,
            'member' => $this->member,
            'reason' => $this->reason,
            'minutes' => $this->minutes,
            'until' => now()->addSeconds(self::PENDING_SECONDS)->getTimestamp(),
        ]);
        $this->busy = true;
        $this->redirect($this->linkOn($host, $token));
    }

    /** SupportSignIn refused the link: say why, as the box draws it. */
    private function refused(ValidationException $e, int $siteId): void
    {
        $errors = $e->errors();
        if (isset($errors['site'])) {
            $this->lock = app(Tenancy::class)->enter($siteId, fn (): string => $this->lockNow($siteId));
            $this->failure = $this->lock === '' ? 'link_invalid' : '';
        } elseif (isset($errors['minutes'])) {
            $this->failure = 'duration_invalid';
        } elseif (isset($errors['member'])) {
            $this->failure = 'member_invalid';
        }
    }

    /**
     * The sign-in link on the website's platform subdomain. A copy of the URL generator builds it, so
     * the origin never reaches the URLs the rest of this request (one Octane worker) builds.
     */
    private function linkOn(string $host, string $token): string
    {
        $url = clone app(UrlGenerator::class);
        $url->setRequest(request());
        $url->useOrigin(request()->getScheme().'://'.$host);

        return $url->route('admin.support.enter', ['token' => $token]);
    }

    /** Inside the website's context: '' · site_inactive · switched_off. */
    private function lockNow(int $siteId): string
    {
        if (app(SiteResolver::class)->platformSubdomainFor($siteId) === null) {
            return 'site_inactive';
        }

        return app(SupportSignIn::class)->siteRefusal() ?? '';
    }

    /**
     * The members who may be chosen: a role on this website (its own, or one that belongs to no website, as
     * the link itself asks; not in the trash), never the staff member, never platform staff (their ids read first, in one query); the owner first, then by highest role
     * level, then by name. One query for the page and the total.
     *
     * @return array{0: list<array{ulid: string, name: string, email: string, roles: string}>, 1: int}
     */
    private function memberRows(int $siteId, int $staffId): array
    {
        $operators = DB::table('model_has_roles')
            ->where('site_id', PermissionRegistry::PLATFORM_TEAM_ID)
            ->where('model_type', User::class)
            ->distinct()
            ->pluck('model_id')
            ->map(fn (mixed $id): int => Cast::int($id))
            ->all();

        $rows = DB::table('users as u')
            ->join('model_has_roles as m', fn (JoinClause $join) => $join->on('m.model_id', '=', 'u.id')
                ->where('m.model_type', User::class)
                ->where('m.site_id', $siteId))
            ->join('roles as r', fn (JoinClause $join) => $join->on('r.id', '=', 'm.role_id')->whereNull('r.deleted_at')
                ->where(static fn (Builder $own): Builder => $own->whereNull('r.site_id')->orWhere('r.site_id', $siteId)))
            ->whereNotIn('u.id', [$staffId, ...$operators])
            ->groupBy('u.id')
            ->orderByRaw('bool_or(r.name = ?) desc', [SiteOwner::ROLE])
            ->orderByRaw('max(r.level) desc')
            ->orderBy('u.name')
            ->orderBy('u.id')
            ->limit(self::MEMBER_CAP)
            ->get([
                'u.ulid', 'u.name', 'u.email',
                DB::raw("json_agg(json_build_object('name', r.name, 'system', r.is_system) order by r.level desc, r.id) as roles"),
                DB::raw('count(*) over () as total'),
            ]);

        $members = [];
        $total = 0;
        foreach ($rows as $row) {
            $total = Cast::int($row->total);
            $labels = [];
            foreach (Cast::arr(json_decode(Cast::string($row->roles), true)) as $role) {
                $role = Cast::arr($role);
                $labels[] = RoleLabel::forName(Cast::string($role['name'] ?? null), (bool) ($role['system'] ?? false));
            }
            $name = trim(Cast::string($row->name));
            $members[] = [
                'ulid' => Cast::string($row->ulid),
                'name' => $name !== '' ? $name : Cast::string($row->email),
                'email' => Cast::string($row->email),
                'roles' => implode(', ', $labels),
            ];
        }

        return [$members, $total];
    }

    private function staff(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
