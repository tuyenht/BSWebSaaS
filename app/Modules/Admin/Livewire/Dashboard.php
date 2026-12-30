<?php

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Errors\SupportChannels;
use App\Modules\Admin\Livewire\Concerns\ManagesGoogleSteps;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Admin\Support\Dashboard\ChartDates;
use App\Modules\Admin\Support\Dashboard\DashboardReader;
use App\Modules\Admin\Support\Dashboard\RecentActivity;
use App\Modules\Admin\Support\Dashboard\StatCards;
use App\Modules\Admin\Support\Dashboard\TrialRoom;
use App\Modules\Admin\Support\Dashboard\ViewsChart;
use App\Modules\Admin\Support\Dashboard\ViewsRange;
use App\Modules\Admin\Support\GoogleSteps;
use App\Modules\Admin\Support\SiteReopenedNotice;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Billing\Policies\CustomerBillingPolicy;
use App\Modules\Billing\Support\PauseReason;
use App\Modules\Cms\Models\Entry;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Media\Support\MediaStorage;
use App\Modules\Shared\Support\BoundedRead;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Site;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Livewire;

/**
 * "Tổng quan" — the website admin's first screen after signing in. Each card shows only what the
 * member's permissions and the site's modules allow (the same checks the screens it links to make),
 * reads a few rows at most (DashboardReader), and fails on its own: a card whose read breaks shows
 * "Thử lại" while the others stay right.
 *
 * Read-only apart from one choice the member keeps: putting away the "Bắt đầu" list on this
 * website (users.preferences, this member only), which "Hiện lại danh sách Bắt đầu" brings back;
 * and «Đưa website lên Google» (ManagesGoogleSteps), whose marks are the website's.
 */
#[Layout('admin::layouts.app')]
final class Dashboard extends Component
{
    use ManagesGoogleSteps;

    /**
     * The cards that read the database, each retried on its own, with the id the focus goes to once
     * it reads: its heading, or the card itself for a figure card (it has no heading).
     */
    private const array CARDS = [
        'todo' => 'tq-h-todo', 'start' => 'tq-h-start', 'pages' => 'tq-m-pages', 'posts' => 'tq-m-posts', 'catalog' => 'tq-m-catalog',
        'contacts' => 'tq-m-contacts', 'storage' => 'tq-m-storage', 'review' => 'tq-h-rev', 'mine' => 'tq-h-wr', 'recent' => 'tq-h-rec', 'chart' => 'tq-h-chart',
        'activity' => 'tq-h-act',
    ];

    public string $toastMsg = '';

    public int $toastSeq = 0;

    public bool $toastUndo = false;

    /** What «Hoàn tác» in the toast calls: the list just put away comes back. */
    #[Locked]
    public string $toastUndoAction = '';

    /** 'success', or 'error' for a card that still does not read after "Thử lại" (it stays until closed). */
    public string $toastTone = 'success';

    /** «Website đã mở lại»: the member's sign-in opened the website again, said on this visit until put away. */
    #[Locked]
    public bool $reopened = false;

    /** After how many days without a visit it had been paused; null: for another reason, or not known. */
    #[Locked]
    public ?int $reopenedIdleDays = null;

    /** The range «Lượt xem website» shows (ViewsRange), for this visit only; render() reads any value it does not know as 7 days. */
    #[Locked]
    public string $viewsRange = '7d';

    /** The days last picked under «Chọn ngày» (2026-12-24), kept while another range shows: the box opens on them. */
    #[Locked]
    public string $viewsFrom = '';

    #[Locked]
    public string $viewsTo = '';

    /** The card "Thử lại" was pressed on, for this request only (render() says how it went). */
    private ?string $retried = null;

    /** Whether the platform invites upgrades, read once per request for the locked cards (null: not read yet). */
    private ?bool $invites = null;

    /** Whether this member may take a higher plan, read once per request like $invites (null: not read yet). */
    private ?bool $mayTake = null;

    public function mount(): void
    {
        $siteId = app(CurrentSite::class)->id();
        if (SiteReopenedNotice::take(request(), $siteId)) {
            $this->reopened = true;
            $this->reopenedIdleDays = app(PauseReason::class)->idleDays($siteId);
        }
    }

    /** «Đã hiểu» on «Website đã mở lại»: the line goes, the focus moves to the page title. */
    public function ackReopened(): void
    {
        $this->actor();
        $this->reopened = false;
        $this->dispatch('dash-focus', id: 'tq-h1');
    }

    /**
     * "Thử lại" on a card: the next render reads it again (every card is read on each render).
     * When it reads now, the shared toast says so and the focus moves to the card's heading
     * (the button it was on is gone); when it fails again, the card's alert is read out anew.
     */
    public function retry(string $card): void
    {
        abort_unless(array_key_exists($card, self::CARDS), 404);
        if ($card === 'chart') {
            $this->authorizeViews();
        }
        $this->retried = $card;
    }

    /** «7 ngày», «30 ngày», «Năm» on «Lượt xem website»; anything else is 7 days. */
    public function setViewsRange(mixed $range): void
    {
        $this->authorizeViews();
        $this->viewsRange = is_string($range) && in_array($range, ViewsRange::PRESETS, true) ? $range : '7d';
    }

    /**
     * «Áp dụng» under «Chọn ngày»: shows the picked days, or answers with the hint that says what to
     * change (the chart then stays as it is). What no date field sends shows 7 days.
     */
    public function applyViewsDays(mixed $from, mixed $to): string
    {
        $this->authorizeViews();
        $from = is_string($from) ? $from : '?';
        $to = is_string($to) ? $to : '?';
        $today = app(SiteTime::class)->now();
        $problem = ViewsRange::problem($from, $to, $today);
        if ($problem === 'shape') {
            $this->viewsRange = '7d';

            return '';
        }
        if ($problem !== null) {
            $this->skipRender();

            return __('dash.ch_err_'.$problem, [
                'days' => ViewsRange::DAYS_BACK,
                'from' => (new ChartDates(app()->getLocale()))->day(ViewsRange::first($today)),
            ]);
        }
        $this->viewsRange = 'custom';
        $this->viewsFrom = $from;
        $this->viewsTo = $to;

        return '';
    }

    /** "Ẩn danh sách này": the member puts the first-steps list away on this website. */
    public function hideStart(): void
    {
        abort_unless(Gate::allows('settings.manage'), 403);
        $user = $this->actor();
        UserPreferences::set($user, $this->startPath($this->siteUlid()), true);
        UserPreferences::reload($user);
        $this->say(__('dash.start_hidden_toast'), 'showStart');
    }

    /** "Hiện lại danh sách Bắt đầu" (or "Hoàn tác" right after hiding it). */
    public function showStart(): void
    {
        abort_unless(Gate::allows('settings.manage'), 403);
        $user = $this->actor();
        UserPreferences::forget($user, $this->startPath($this->siteUlid()));
        UserPreferences::reload($user);
        $this->clearToast();
    }

    public function closeToast(int $seq): void
    {
        if ($seq === $this->toastSeq) {
            $this->toastMsg = '';
            $this->toastUndo = false;
        }
    }

    public function render(): View
    {
        $user = $this->actor();
        $reader = app(DashboardReader::class);
        $modules = app(Entitlement::class)->entitledModuleKeys();
        // The free trial's meters this member may see; what they need from the website rides its read.
        $roomEntries = $user->can('entries.view');
        $roomProducts = $user->can('catalog.view') && in_array('catalog', $modules, true);
        $roomStorage = in_array('media', $modules, true) && ($user->can('media.view') || $user->can('settings.manage'));
        $trialRoom = $roomEntries || $roomProducts || $roomStorage ? app(TrialRoom::class) : null;
        $site = $this->site($trialRoom?->expressions() ?? []);

        $canDomains = $user->can('domains.manage');
        $canLeads = $user->can('forms.view') && in_array('contacts', $modules, true);
        $isReviewer = Gate::allows('review', Entry::class);
        $isWriter = $user->can('entries.edit.own') && ! $user->can('entries.edit.any');
        $editor = $user->can('entries.create') || $user->can('entries.edit.own') || $user->can('entries.edit.any');
        $workflowOn = ($isReviewer || $isWriter) && $this->read(fn (): bool => $reader->workflowOn())['data'] === true;

        // 1 · Việc cần làm hôm nay — the parts the member may act on.
        $todo = $this->read(function () use ($reader, $canDomains, $canLeads): array {
            return [
                'leads' => $canLeads ? $reader->unreadLeads() : null,
                'groups' => $canDomains ? $reader->domainGroups() : null,
            ];
        });
        $groups = $todo['data']['groups'] ?? null;

        // 2 · Bắt đầu — only for whoever runs the website's settings.
        $start = $user->can('settings.manage')
            ? $this->read(fn (): array => $reader->startSteps($user, $canDomains ? ($groups ?? $reader->domainGroups()) : null))
            : null;

        // «Bắt đầu» shows while it reads wrong or a step is left, unless the member put it away here.
        $startHidden = $site instanceof Site && $this->startHidden($user, $site->ulid);
        $startShow = $start !== null && ! $startHidden
            && (! $start['ok'] || array_filter($start['data'] ?? [], static fn (array $s): bool => ! $s['done']) !== []);

        // Đưa website lên Google — for whoever runs the website's settings, once «Bắt đầu» is not
        // showing (a brand-new website finds «Gắn tên miền riêng» there first): two reads, none before.
        $google = $user->can('settings.manage') && ! $startShow ? ['data' => app(GoogleSteps::class)->read(), 'domains' => GoogleSteps::domainsLink()] : null;

        // Dung lượng đã dùng — for whoever runs the website's settings, locked while the website has
        // no media library; one statement (the library meter's running totals and the plan's limit).
        // A link to the library only for those who may open it.
        $storage = $user->can('settings.manage') ? $this->storage(in_array('media', $modules, true), $user->can('media.view')) : null;

        // Trang · Bài viết · Sản phẩm · Khách liên hệ · 7 ngày: the figure cards the member may open,
        // locked while the website lacks the module, their totals read in one statement (StatCards).
        $stats = $this->stats($user, $modules);

        // Lượt xem website: one statement for the range it shows, and none for a member it is not drawn for.
        $views = $this->seesViews($user) ? $this->views() : null;

        // 3 · Duyệt bài / Bài của tôi / Nội dung gần đây
        $review = $isReviewer && $workflowOn ? $this->read(fn (): array => $reader->review($user)) : null;
        $mine = $isWriter ? $this->read(fn (): array => $reader->mine($user, $workflowOn)) : null;
        $recent = $user->can('entries.view') ? $this->read(fn (): array => $reader->recent($user, $editor)) : null;

        // 4 · Hoạt động gần đây — for whoever may open «Nhật ký hoạt động», asked as that screen asks it.
        $activity = AuditLogFilter::mayReadSite($user)
            ? $this->read(fn (): array => app(RecentActivity::class)->read(app(CurrentSite::class)->id()), quietTimeout: true)
            : null;

        // «Website dùng thử sắp đầy / đã đầy»: nothing off the trial or under 80 %, and nothing when it cannot be read.
        $room = $trialRoom !== null && $site?->getAttribute(TrialRoom::ON_TRIAL) === true
            ? $this->read(fn (): ?array => $trialRoom->card($site->getAttributes(), $roomEntries, $roomProducts, $roomStorage, app()->getLocale()))['data']
            : null;

        // The guide's role box names the website's approval flows, on the first draw only (the guide part
        // keeps what it printed through redraws); null when they cannot be read, so the box says nothing of them.
        $guideWorkflows = Livewire::isLivewireRequest() ? null : $this->read(fn (): array => $reader->workflowNames())['data'];

        $this->afterRetry(['todo' => $todo, 'start' => $start, 'storage' => $storage['read'] ?? null, 'review' => $review, 'mine' => $mine, 'recent' => $recent, 'chart' => $views['read'] ?? null, 'activity' => $activity]
            + array_fill_keys(array_column(array_filter($stats['cards'], fn (array $c): bool => ! $c['locked']), 'key'), $stats['read']), $editor);

        $view = view('admin::livewire.dashboard', [
            'siteName' => $site instanceof Site ? $site->name : '',
            'room' => $room,
            // told whom to ask: who may not take a plan; who runs the website, only while the platform invites to one
            'roomAsk' => $room !== null && ! $this->mayTake() && (! $user->can('settings.manage') || $this->invites()),
            'roomOffer' => $room !== null && $this->mayTake() && $this->invites() && UpgradeInvitation::way()['href'] !== '',
            // the locked cards' button: only for a member who may take a higher plan
            'planOffer' => ($stats['upsell'] || ($storage['upsell'] ?? false)) && $this->mayTake(),
            'todo' => $todo,
            'domains' => $groups !== null ? $reader->domainProblems($groups) : [],
            'start' => $start,
            'startHidden' => $startHidden,
            'startShow' => $startShow,
            'storage' => $storage,
            'google' => $google,
            'stats' => $stats,
            'views' => $views,
            'postSections' => $stats['read'] !== null && $user->can('entries.view') ? $reader->postSectionNames() : [],
            'review' => $review,
            'mine' => $mine,
            'workflowOn' => $workflowOn,
            'guideWorkflows' => $guideWorkflows,
            'recent' => $recent,
            'activity' => $activity,
            'editor' => $editor,
            'canCreate' => $user->can('entries.create'),
            'quick' => $this->quickActions($user, $modules),
            'help' => SupportChannels::all(),
            'postsSection' => $reader->postsSection(),
            'me' => $user,
            'cap' => DashboardReader::CAP,
        ]);
        $view->title(__('admin.dashboard'));

        return $view;
    }

    /**
     * The website's row, with the extra columns asked for read in the same statement. Those are read in a
     * savepoint: when they fail, the row is read again without them and the page stands.
     *
     * @param  array<string, array{0: string, 1: list<int|string>}>  $also  column => the SQL and its bindings
     */
    private function site(array $also): ?Site
    {
        $query = static fn () => Site::query()->whereKey(app(CurrentSite::class)->id())->select(['id', 'ulid', 'name']);
        if ($also !== []) {
            $read = $this->read(function () use ($query, $also): ?Site {
                $site = $query();
                foreach ($also as $column => [$sql, $bindings]) {
                    /** @var literal-string $raw built from the constants of TrialRoom::expressions(); the values go in the bindings */
                    $raw = "({$sql}) as {$column}";
                    $site->selectRaw($raw, $bindings);
                }

                return $site->first();
            });
            if ($read['ok']) {
                return $read['data'];
            }
        }

        return $query()->first();
    }

    /**
     * One card's read inside a savepoint of the request's tenancy transaction: a failed read is
     * reported and leaves the transaction usable for the rest of the page.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @param  bool  $quietTimeout  a read with a time limit of its own: stopped by it, the card says so and nothing is reported
     * @return array{ok: bool, data: T|null}
     */
    private function read(Closure $read, bool $quietTimeout = false): array
    {
        try {
            return ['ok' => true, 'data' => DB::transaction($read)];
        } catch (QueryException $e) {
            if (! $quietTimeout || ! BoundedRead::timedOut($e)) {
                report($e);
            }

            return ['ok' => false, 'data' => null];
        }
    }

    /**
     * The «Dung lượng đã dùng» card: the library meter's own figures (MediaStorage::figures()) when the
     * media module is on, read in a savepoint like every card; else locked, with the plans offered only
     * while the platform invites upgrades (read in a savepoint too: when it cannot be read the lock
     * offers nothing).
     *
     * @return array{locked: bool, upsell: bool, link: bool, read: array{ok: bool, data: array{pct: int, over: bool, warn: bool, used: string, limit: string, left: string}|null}|null}
     */
    private function storage(bool $mediaOn, bool $link): array
    {
        if (! $mediaOn) {
            return ['locked' => true, 'upsell' => $this->invites(), 'link' => false, 'read' => null];
        }
        $locale = app()->getLocale();

        return ['locked' => false, 'upsell' => false, 'link' => $link, 'read' => $this->read(function () use ($locale): array {
            $usage = app(MediaStorage::class)->usage();

            return MediaStorage::figures($usage['used'], $usage['limit'], $locale);
        })];
    }

    /**
     * Whether a locked card offers the plans: while the platform invites upgrades, read once in a
     * savepoint (when it cannot be read, the lock offers nothing).
     */
    private function invites(): bool
    {
        return $this->invites ??= $this->read(fn (): bool => app(UpgradeInvitation::class)->isOn())['data'] === true;
    }

    /**
     * UpgradeInvitation::mayTake(), read once in a savepoint (when it cannot be read, no plan is offered), and only for
     * a member whose permissions, loaded already, hold the right: nobody else costs the page a statement.
     */
    private function mayTake(): bool
    {
        return $this->mayTake ??= Gate::allows(CustomerBillingPolicy::PERMISSION)
            && $this->read(fn (): bool => UpgradeInvitation::mayTake())['data'] === true;
    }

    /**
     * The figure cards, in the board's order, each only for a member with the permission of the list
     * it opens: «Trang» and «Bài viết» (entries.view), «Sản phẩm» (catalog.view; locked while the
     * website has no catalog), «Khách liên hệ · 7 ngày» (forms.view; locked while it has no contacts
     * module). The totals of the open ones are read in one statement, in a savepoint like every card,
     * so a failed read shows «Thử lại» on each of them; null when every card is locked or hidden.
     *
     * @param  list<string>  $modules
     * @return array{cards: list<array{key: string, locked: bool}>, upsell: bool, read: array{ok: bool, data: array<string, int>|null}|null}
     */
    private function stats(User $user, array $modules): array
    {
        $cards = [];
        if ($user->can('entries.view')) {
            $cards[] = ['key' => 'pages', 'locked' => false];
            $cards[] = ['key' => 'posts', 'locked' => false];
        }
        if ($user->can('catalog.view')) {
            $cards[] = ['key' => 'catalog', 'locked' => ! in_array('catalog', $modules, true)];
        }
        if ($user->can('forms.view')) {
            $cards[] = ['key' => 'contacts', 'locked' => ! in_array('contacts', $modules, true)];
        }
        $open = array_column(array_filter($cards, fn (array $card): bool => ! $card['locked']), 'key');
        $read = $open === [] ? null : $this->read(fn (): array => app(StatCards::class)->read(
            in_array('pages', $open, true), in_array('catalog', $open, true), in_array('contacts', $open, true),
        ));
        $locked = count($open) < count($cards);

        return ['cards' => $cards, 'upsell' => $locked && $this->invites(), 'read' => $read];
    }

    /** Who sees «Lượt xem website» (board 02): whoever runs the website's settings or edits everyone's content. */
    private function seesViews(User $user): bool
    {
        return $user->can('settings.manage') || $user->can('entries.edit.any');
    }

    private function authorizeViews(): void
    {
        abort_unless($this->seesViews($this->actor()), 403);
    }

    /**
     * The «Lượt xem website» card: its range counted from the website's own today, and its numbers, read
     * in a savepoint like every card.
     *
     * @return array{range: ViewsRange, today: CarbonImmutable, read: array{ok: bool, data: array{oldest: string|null, since: string|null, new: bool, pruned: bool, views: array<string, int>}|null}}
     */
    private function views(): array
    {
        $today = app(SiteTime::class)->now();
        $range = ViewsRange::of($this->viewsRange, $this->viewsFrom, $this->viewsTo, $today);

        return ['range' => $range, 'today' => $today, 'read' => $this->read(fn (): array => app(ViewsChart::class)->read($range, $today))];
    }

    /**
     * "Làm nhanh": only the shortcuts the member can use on this website.
     *
     * @param  list<string>  $modules
     * @return list<array{label: string, icon: string, url: string}>
     */
    private function quickActions(User $user, array $modules): array
    {
        $on = fn (string $module): bool => in_array($module, $modules, true);
        $quick = [];
        if ($user->can('entries.create')) {
            $quick[] = ['label' => __('dash.quick_page'), 'icon' => 'ri-file-add', 'url' => route('admin.entries.create', ['section' => 'pages'])];
        }
        if ($user->can('catalog.manage') && $on('catalog')) {
            $quick[] = ['label' => __('dash.quick_product'), 'icon' => 'ri-box-3', 'url' => route('admin.catalog.create')];
        }
        if ($user->can('media.upload') && $on('media')) {
            $quick[] = ['label' => __('dash.quick_upload'), 'icon' => 'ri-upload-2', 'url' => route('admin.media.index')];
        }
        if ($user->can('users.invite') && $user->can('users.manage') && $on('users')) {
            $quick[] = ['label' => __('dash.quick_invite'), 'icon' => 'ri-user-add', 'url' => route('admin.users.index')];
        }
        if ($user->can('menus.manage') && $on('menus')) {
            $quick[] = ['label' => __('dash.quick_menus'), 'icon' => 'ri-menu-2', 'url' => route('admin.menus.index')];
        }

        return $quick;
    }

    /**
     * After "Thử lại": a card that reads now is announced through the shared toast (a polite live
     * region) and its heading takes the focus — or the page title, when the card has nothing left
     * to show (a "Việc cần làm" list now empty, a "Bắt đầu" list now done).
     *
     * @param  array<string, array{ok: bool, data: mixed}|null>  $cards
     */
    private function afterRetry(array $cards, bool $editor): void
    {
        $card = $this->retried;
        $this->retried = null;
        if ($card === null || ! isset($cards[$card])) {
            return;
        }

        $label = match ($card) {
            'todo' => __('dash.todo_title'),
            'start' => __('dash.start_title'),
            'storage' => __('dash.st_label'),
            'pages' => __('dash.m_pages'),
            'posts' => __('dash.m_posts'),
            'catalog' => __('dash.m_prod'),
            'contacts' => __('dash.m_ct'),
            'review' => __('dash.rev_title'),
            'mine' => __('dash.wr_title'),
            'chart' => __('dash.ch_title'),
            'activity' => __('dash.act_title'),
            default => __($editor ? 'dash.rec_title_edit' : 'dash.rec_title_view'),
        };
        if ($cards[$card]['ok'] !== true) {
            // the focus stays on "Thử lại", which is still there
            // the sentence that names the help card only while that card lists a way to reach support
            $this->say(SupportChannels::any(SupportChannels::all())
                ? __('dash.retry_failed', ['card' => $label])
                : __('dash.card_error'), tone: 'error');

            return;
        }
        $this->say(__('dash.retry_done', ['card' => $label]));
        $this->dispatch('dash-focus', id: self::CARDS[$card]);
    }

    private function startHidden(User $user, string $siteUlid): bool
    {
        $at = Cast::arr($user->preferences);
        foreach ($this->startPath($siteUlid) as $key) {
            $at = is_array($at) ? ($at[$key] ?? null) : null;
        }

        return $at === true;
    }

    /**
     * Where the choice is kept: per website (a member of several websites puts each list away on
     * its own), under the website's code.
     *
     * @return non-empty-list<string>
     */
    private function startPath(string $siteUlid): array
    {
        return ['dashboard', 'start_hidden', $siteUlid];
    }

    private function siteUlid(): string
    {
        return Cast::string(Site::query()->whereKey(app(CurrentSite::class)->id())->value('ulid'));
    }

    /** @param  string|null  $undo  the action «Hoàn tác» calls (none: no «Hoàn tác») */
    private function say(string $message, ?string $undo = null, string $tone = 'success'): void
    {
        $this->toastMsg = $message;
        $this->toastUndo = $undo !== null;
        $this->toastUndoAction = $undo ?? '';
        $this->toastTone = $tone;
        $this->toastSeq++;
    }

    private function clearToast(): void
    {
        $this->toastMsg = '';
        $this->toastUndo = false;
        $this->toastUndoAction = '';
        $this->toastTone = 'success';
    }

    protected function googleStepsSay(string $message, string $tone): void
    {
        $this->say($message, tone: $tone);
    }

    protected function googleStepsHidden(): void
    {
        $this->say(__('admin.gsteps.hidden_toast'), 'showGoogleSteps');
    }

    protected function googleStepsShown(): void
    {
        $this->clearToast();
    }

    protected function googleStepsFocus(string $target): void
    {
        $this->dispatch('dash-focus', id: $target === 'restore' ? 'tq-gg-show' : 'tq-h-gg');
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
