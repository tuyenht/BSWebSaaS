<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\SiteDomains;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Support\NotificationFeed;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\TurnstileHosts;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Domains\DomainCheck;
use App\Modules\Tenancy\Domains\DomainGroup;
use App\Modules\Tenancy\Domains\DomainGroups;
use App\Modules\Tenancy\Domains\DomainName;
use App\Modules\Tenancy\Domains\DomainOverview;
use App\Modules\Tenancy\Domains\OwnershipProof;
use App\Modules\Tenancy\Domains\PointingMethod;
use App\Modules\Tenancy\Domains\PointingRecords;
use App\Modules\Tenancy\Domains\ProbeResults;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Exceptions\DomainChangeRejectedException;
use App\Modules\Tenancy\Models\Site;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Throwable;

/**
 * A website's own domains (design.md §28, design screen 21 "Tên miền"): add a name, point it,
 * prove it is yours when another site holds it, turn HTTPS on, pick the main name and the spelling
 * that runs, ask support to point it — and see what went wrong with each name.
 *
 * Two places serve it: the site's admin (Settings › System › Domains) and the platform console's
 * page for one site (`/sites/{ulid}/domains`). Every change goes through SiteDomains, which checks
 * who may make it and leaves the trail.
 *
 *  - On the site's admin the site must be entitled to the `domains` module first (no page, no
 *    link otherwise); the console is platform-wide.
 *  - Reading needs `domains.view` on the site (`platform.sites.view` on the console). Staff signed
 *    in for support may look; they never change a name — the controls stay visible and say why.
 *  - `domains` has no row-level security: every name the browser sends is looked up among the
 *    site's own names, by name (never by id); a name of another site is "not found".
 *  - Livewire's update endpoint passes no route middleware, so each public method checks again.
 *  - «Kiểm tra» asks DNS on the queue: the press only starts it, the name shows as being checked, and
 *    the screen asks for the outcome every 2 seconds (finishChecks) for as long as a check of this tab
 *    runs. The outcome is written then, as the member's own change. Leaving the page meanwhile writes
 *    nothing: the automatic looks go on, and the name may be checked again after its minute.
 */
final class Domains extends Component
{
    use ConsoleOnly;

    /** Dispatched (embedded only) after a change, so the website page re-reads its address. */
    public const string CHANGED = 'site-domains-changed';

    /**
     * Checks a website may start in a minute (counted from its first press), all names together. It
     * bounds one website's share of the `tracking` queue: at most 5 × 20 s of DNS
     * (CheckDomain::DNS_BUDGET_SECONDS) = 100 of the 120 seconds production's two workers have in
     * that minute. It keeps no worker free: five of the slowest names pressed together hold both
     * workers for 40 s and one of them for 20 s more, and websites that check at the same time add
     * up. Leads and page announcements on that queue wait meanwhile; a check whose turn comes too
     * late asks nothing (ProbeDomain).
     */
    private const int CHECKS_A_MINUTE = 5;

    /** The site, when the platform console opened the page; null on the site's own admin. */
    #[Locked]
    public ?string $siteUlid = null;

    /** Drawn inside the console's website page (its «Tên miền» tab), which already has the title. */
    #[Locked]
    public bool $embedded = false;

    public bool $addOpen = false;

    #[Locked]
    public int $addStep = 1;

    public string $addName = '';

    #[Locked]
    public bool $addWww = false;

    #[Locked]
    public bool $addWwwTouched = false;

    /** The name the add dialog created (its step 2). */
    #[Locked]
    public ?string $addedName = null;

    public bool $confirmOpen = false;

    /** primary · spelling · remove */
    #[Locked]
    public ?string $confirm = null;

    #[Locked]
    public ?string $confirmName = null;

    /** @var array<string, bool> the pointing panels opened or closed by hand, by name */
    #[Locked]
    public array $panels = [];

    /**
     * @var array<string, string> how the owner points `@`, by name: move · ip. Read from the
     *                            names' stored pointing method; a choice is stored when the reader
     *                            may change the site's names, and kept on the screen only otherwise.
     */
    #[Locked]
    public array $apex = [];

    /**
     * The checks this tab started and has no outcome of yet, by name: the token of the answers, when
     * it was pressed (unix time), and how the name stood then (the outcome's sentence depends on it).
     *
     * @var array<string, array{token: string, since: int, runs: string, alt: string|null, state: string, altClaim: bool}>
     */
    #[Locked]
    public array $checks = [];

    /** When the screen began looking again for a certificate on its way (unix time); null when none is. */
    #[Locked]
    public ?int $pollingSince = null;

    /** @var array<string, string> each name's state when the screen last drew it */
    #[Locked]
    public array $seen = [];

    #[Locked]
    public string $toast = '';

    /** success · error · info */
    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public bool $toastUndo = false;

    /**
     * The names the open message says DNS could not be asked about, as shown, each with the name it
     * belongs to and how that stood then. No name's row shows that DNS was silent, so the next
     * message is added to these (keepUnasked) instead of taking their place; any other outcome is
     * how the name stands, which its row says.
     *
     * @var array<string, array{name: string, stood: string|null}>
     */
    #[Locked]
    public array $unasked = [];

    /** The spelling to run again when the owner undoes a switch. */
    #[Locked]
    public ?string $undoHost = null;

    /** Counts the messages shown: a new one — even with the same words — starts its own timer. */
    #[Locked]
    public int $toastSeq = 0;

    private ?Site $consoleSite = null;

    /** This request's read of the site's names; every change goes through change(), which drops it. */
    private ?DomainOverview $overviewMemo = null;

    /** Something was said in this request: a certificate that came in does not take its place (noticeChanges). */
    private bool $told = false;

    /** A change was handed to SiteDomains in this request and the website page has not been told yet. */
    private bool $touched = false;

    /** The page the console opened for one site is the console's face (ConsoleOnly); a site's own admin is not. */
    protected function isConsoleFace(): bool
    {
        return $this->siteUlid !== null;
    }

    public function mount(?string $ulid = null, bool $embedded = false): void
    {
        if ($ulid !== null) {
            $this->siteUlid = $ulid;
            $this->embedded = $embedded;
            $this->authorizeView();
            $this->site();
        } else {
            // A site not entitled to its own domains has no such page (the link is not shown either).
            abort_unless($this->entitled(), 403);
        }

        if (! $this->mayView()) {
            return;
        }

        $overview = $this->overview();

        foreach ($overview->groups as $group) {
            $this->seen[$group->name] = $group->state;

            // The owner's answer for "@", as stored: by number, or moved to a place that points by name.
            if ($group->byNumber) {
                $this->apex[$group->name] = 'ip';
            } elseif ($group->byName) {
                $this->apex[$group->name] = 'move';
            }
        }
    }

    /** Every property the browser changes is a request too. */
    public function updating(): void
    {
        $this->authorizeView();
    }

    public function updatedAddName(): void
    {
        $this->resetErrorBag('addName');

        if (! $this->addWwwTouched) {
            $typed = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim($this->addName));
            $this->addWww = str_starts_with(mb_strtolower($typed), 'www.');
        }
    }

    // ── Adding a name ────────────────────────────────────────────────────────

    public function openAdd(): void
    {
        if (! $this->mayChange()) {
            return;
        }

        $overview = $this->overview();
        $limit = $this->limit();

        if (! $overview->allowsOneMore($limit)) {
            $this->flash($this->limitText($overview, $limit), 'error');

            return;
        }

        $this->resetErrorBag();
        $this->fill(['addName' => '', 'addWww' => false, 'addWwwTouched' => false, 'addStep' => 1, 'addedName' => null, 'addOpen' => true]);
    }

    public function toggleWww(): void
    {
        $this->authorizeView();
        $this->addWww = ! $this->addWww;
        $this->addWwwTouched = true;
    }

    /** Leaving the field: say what is wrong now, before the owner presses Continue. */
    public function checkName(): void
    {
        $this->authorizeView();
        $this->resetErrorBag('addName');

        if (trim($this->addName) === '') {
            return;
        }

        $problem = $this->nameProblem($this->addName);

        if ($problem !== null) {
            $this->addError('addName', $problem);
        }
    }

    public function submitAdd(): void
    {
        if (! $this->mayChange() || $this->addStep !== 1) {
            return;
        }

        $this->resetErrorBag('addName');

        if (trim($this->addName) === '') {
            $this->addError('addName', __('admin.domains_err_invalid_empty'));

            return;
        }

        try {
            $created = $this->change(fn (SiteDomains $d) => $d->attach($this->user(), $this->addName, null, $this->addWww, $this->site()));
        } catch (DomainChangeRejectedException $e) {
            $this->addError('addName', $this->attachMessage($e->getMessage(), $this->addName));

            return;
        }

        $name = DomainName::pairKey($created[0]->hostname);
        $this->addedName = $name;
        $this->addStep = 2;
        $this->seen[$name] = 'wait';
        $this->announceChange();
    }

    #[Renderless]
    public function closeAdd(): void
    {
        $this->authorizeView();
        $this->fill(['addOpen' => false, 'addStep' => 1, 'addName' => '', 'addedName' => null]);
        $this->resetErrorBag();
    }

    /** "Đã trỏ xong — Kiểm tra": close the dialog, then check the new name. */
    public function checkFromAdd(): void
    {
        $name = $this->addedName;
        $this->closeAdd();

        if ($name !== null) {
            $this->check($name);
        }
    }

    // ── Changes to one name ─────────────────────────────────────────────────

    /** Starts a check; finishChecks() writes and tells its outcome. */
    public function check(string $name): void
    {
        $this->withGroup($name, function (DomainGroup $group): void {
            if (! $this->takeCheckTurn($group->name)) {
                $unasked = $this->unasked;
                $this->flash(__('admin.domains_toast_throttle'), 'error');
                $this->keepUnasked($unasked);

                return;
            }

            $this->checks[$group->name] = [
                'token' => app(SiteDomains::class)->startCheck($this->user(), $group->runs, $this->site()),
                'since' => now()->getTimestamp(),
                'runs' => $group->runs,
                'alt' => $group->alt,
                'state' => $group->state,
                'altClaim' => $group->altClaim,
            ];
        });
    }

    /**
     * The screen's poll while a check of this tab runs: writes the first outcome that is in and says
     * it — one a look, after the names DNS could not be asked about when that message is still open.
     * Who may check is asked again first. Someone who no longer may gets nothing written and the
     * screen as they may see it now: refusing the request instead would leave the old screen polling.
     */
    public function finishChecks(): void
    {
        $locked = $this->supportActive();

        if (! $this->mayView() || $locked || ! $this->mayManage()) {
            if ($locked && $this->checks !== [] && $this->mayView()) {
                $this->flash(__('admin.domains_locked'), 'error');
            }
            $this->checks = [];

            return;
        }

        $unasked = $this->unasked;

        foreach ($this->checks as $name => $check) {
            if ($this->finishCheck($name, $check)) {
                $this->keepUnasked(array_diff_key($unasked, [DomainName::display($name) => true, DomainName::display((string) $check['alt']) => true]));
                break;
            }
        }

        $this->announceChange();
    }

    public function enableHttps(string $name): void
    {
        $this->withGroup($name, function (DomainGroup $group): void {
            try {
                $this->change(fn (SiteDomains $d) => $d->enableHttps($this->user(), $group->runs, $this->site()));
            } catch (DomainChangeRejectedException $e) {
                // Still being issued: the screen goes on showing the certificate on its way.
                if ($e->getMessage() === 'in_progress') {
                    $this->seen[$group->name] = 'issuing';

                    return;
                }

                if ($e->getMessage() !== 'too_many_attempts') {
                    throw $e;
                }

                // Said now, with the real wait; the screen also reads it from the limiter and the
                // hold, so it survives a reload.
                $this->flash(__('admin.domains_https_err_ratelimit', ['minutes' => max(1, SiteDomains::httpsWaitMinutes($group->runs))]), 'error');

                return;
            }

            $this->seen[$group->name] = 'issuing';
        });
    }

    public function askPrimary(string $name): void
    {
        $this->withGroup($name, function (DomainGroup $group): void {
            if ($group->state !== 'active') {
                $this->flash(__('admin.domains_menu_primary_need_https'), 'error');

                return;
            }

            $this->ask('primary', $group);
        });
    }

    public function askRemove(string $name): void
    {
        $this->withGroup($name, fn (DomainGroup $group) => $this->ask('remove', $group));
    }

    /** Run the other spelling. The main name asks first; any other name switches at once, with an undo. */
    public function switchSpelling(string $name): void
    {
        $this->withGroup($name, function (DomainGroup $group): void {
            if ($group->alt === null) {
                $this->notFound();

                return;
            }

            if ($group->primary) {
                $this->ask('spelling', $group);

                return;
            }

            try {
                $this->change(fn (SiteDomains $d) => $d->chooseRunningSpelling($this->user(), $group->alt, $this->site()));
            } catch (DomainChangeRejectedException $e) {
                $this->flash($this->spellingRejection($e->getMessage(), $group->alt), 'error');

                return;
            }

            $this->flash(__('admin.domains_toast_www_switched', ['host' => DomainName::display($group->alt)]), 'success', undo: true);
            $this->undoHost = $group->runs;
        });
    }

    public function undo(): void
    {
        $host = $this->undoHost;

        if ($host === null) {
            $this->authorizeView();

            return;
        }

        $this->withGroup(DomainName::pairKey($host), function () use ($host): void {
            $this->change(fn (SiteDomains $d) => $d->chooseRunningSpelling($this->user(), $host, $this->site()));
            $this->clearToast();
        });
    }

    public function confirmOk(): void
    {
        $kind = $this->confirm;
        $name = $this->confirmName;

        if ($kind === null || $name === null) {
            $this->authorizeView();

            return;
        }

        $this->withGroup($name, function (DomainGroup $group) use ($kind): void {
            $this->cancelConfirm();
            $actor = $this->user();
            $site = $this->site();

            if ($kind === 'primary') {
                $this->change(fn (SiteDomains $d) => $d->makePrimary($actor, $group->runs, $site));
                $this->flash(__('admin.domains_toast_primary_set', ['host' => DomainName::display($group->runs)]));
            } elseif ($kind === 'spelling' && $group->alt !== null) {
                try {
                    $this->change(fn (SiteDomains $d) => $d->chooseRunningSpelling($actor, $group->alt, $site));
                } catch (DomainChangeRejectedException $e) {
                    $this->flash($this->spellingRejection($e->getMessage(), $group->alt), 'error');

                    return;
                }
                $this->flash(__('admin.domains_toast_spelling_set', ['host' => DomainName::display($group->alt)]));
            } elseif ($kind === 'remove') {
                $this->change(fn (SiteDomains $d) => $d->remove($actor, $group->runs, $site));
                unset($this->seen[$group->name], $this->panels[$group->name], $this->apex[$group->name], $this->checks[$group->name]);
                $message = __('admin.domains_toast_removed', ['name' => DomainName::display($group->name)]);

                if ($group->primary) {
                    $message .= ' '.__('admin.domains_toast_removed_primary', ['host' => DomainName::display((string) $this->overview()->primary)]);
                }

                $this->flash($message);
            }
        });
    }

    #[Renderless]
    public function cancelConfirm(): void
    {
        $this->authorizeView();
        $this->fill(['confirmOpen' => false, 'confirm' => null, 'confirmName' => null]);
    }

    public function requestHelp(string $name): void
    {
        $this->withGroup($name, function (DomainGroup $group): void {
            try {
                $this->change(fn (SiteDomains $d) => $d->requestHelp($this->user(), $group->runs, $this->site()));
            } catch (DomainChangeRejectedException $e) {
                if ($e->getMessage() !== 'too_many_attempts') {
                    throw $e;
                }

                $this->flash(__('admin.domains_toast_help_wait'), 'error');

                return;
            }

            $this->flash(__('admin.domains_toast_help_sent', ['name' => DomainName::display($group->name)]));
        });
    }

    // ── What only changes the screen ────────────────────────────────────────

    public function togglePanel(string $name): void
    {
        $this->authorizeView();
        $group = $this->find($name);

        if ($group === null) {
            $this->notFound();

            return;
        }

        $this->panels[$group->name] = ! $this->panelOpen($group);
    }

    /**
     * How to point `@` when the registrar cannot point it at a name: move · ip. Stored on the name
     * when the reader may change the site's names (it is who to warn before the server moves);
     * anyone else who may look only sees the rows for it.
     */
    public function pickApex(string $name, string $option): void
    {
        $this->authorizeView();
        $group = $this->find($name);

        if ($group === null || ! in_array($option, ['move', 'ip'], true)) {
            $this->notFound();

            return;
        }

        if ($option === 'ip' && $this->serverIp() === null) {
            $this->flash(__('admin.domains_toast_ip_unknown'), 'error');

            return;
        }

        if ($this->mayManage() && ! $this->supportActive()) {
            try {
                $this->change(fn (SiteDomains $d) => $d->choosePointing($this->user(), $group->runs, $option === 'ip' ? PointingMethod::ARecord : PointingMethod::Alias, $this->site()));
            } catch (DomainChangeRejectedException $e) {
                $this->flash($this->rejectionMessage($e->getMessage()), 'error');

                return;
            }
            $this->announceChange();
        }

        $this->apex[$group->name] = $option;

        if ($option === 'move') {
            $this->flash(__('admin.domains_point_moved_toast'), 'info');
        }
    }

    /** The browser copied a value (target · txt_name · txt_value) of a name, or could not. */
    public function copied(string $what, string $name, bool $ok = true): void
    {
        $this->authorizeView();
        $group = $this->find($name);
        $labels = [
            'target' => 'admin.domains_copied_target', 'txt_name' => 'admin.domains_copied_txt_name', 'txt_value' => 'admin.domains_copied_txt_value',
            'txt2_name' => 'admin.domains_copied_txt2_name', 'txt2_value' => 'admin.domains_copied_txt2_value',
        ];

        if ($group === null || ! isset($labels[$what]) || (str_starts_with($what, 'txt2_') && $group->alt === null)) {
            $this->notFound();

            return;
        }

        if ($ok) {
            $this->flash(__($labels[$what]), 'info');

            return;
        }

        $proof = $this->proof($group);
        $second = $group->alt !== null ? $this->proof($group, $group->alt) : $proof;
        $text = match ($what) {
            'txt_name' => $proof['name'],
            'txt_value' => $proof['value'],
            'txt2_name' => $second['name'],
            'txt2_value' => $second['value'],
            default => PointingRecords::target(),
        };

        $this->flash(__('admin.domains_copy_failed', ['text' => $text]), 'error');
    }

    /** "Đã hiểu" on the notice that another site took a name. */
    public function acknowledgeTaken(string $ulid): void
    {
        $this->authorizeView();

        if ($this->siteUlid === null) {
            app(NotificationFeed::class)->markRead($this->user(), $ulid);
        }
    }

    /**
     * The message $seq hid itself or was closed. Only that message is cleared: a timer that fires
     * while a newer message is on its way never takes the newer one away.
     */
    public function dismissToast(int $seq): void
    {
        $this->authorizeView();

        if ($seq === $this->toastSeq) {
            $this->clearToast();
        }
    }

    public function render(): View
    {
        $view = view('admin::livewire.settings.domains', $this->mayView() ? $this->screen() : ['allowed' => false, 'role' => $this->roleLabel()]);
        $view->title(__('admin.domains_title'));

        if ($this->siteUlid !== null) {
            $view->layout('admin::layouts.platform');
        } else {
            $view->layout('admin::layouts.app');
        }

        return $view;
    }

    /**
     * What the view draws.
     *
     * @return array<string, mixed>
     */
    private function screen(): array
    {
        try {
            $overview = $this->overview();
            $limit = $this->limit();
        } catch (Throwable $e) {
            report($e);

            return ['allowed' => true, 'failed' => true];
        }

        $this->noticeChanges($overview);
        [$taken, $recovered] = $this->notices();
        $poll = $this->pollEvery($overview);
        $manage = $this->mayManage();
        $site = $this->site();

        return [
            'allowed' => true,
            'failed' => false,
            'overview' => $overview,
            'limit' => $limit,
            'manage' => $manage,
            'locked' => $this->supportActive(),
            'console' => $site?->name,
            'taken' => $taken,
            'recovered' => $recovered,
            'platformHost' => $this->platformHost($overview),
            'limitText' => $this->limitText($overview, $limit),
            'open' => array_combine(
                array_map(fn (DomainGroup $g): string => $g->name, $overview->groups),
                array_map(fn (DomainGroup $g): bool => $this->panelOpen($g), $overview->groups),
            ),
            'records' => fn (DomainGroup $g): array => PointingRecords::for($g->runs, $g->alt, ($this->apex[$g->name] ?? null) === 'ip' ? $this->serverIp() : null),
            'proof' => fn (DomainGroup $g): array => $this->proof($g),
            'twinProof' => fn (DomainGroup $g): ?array => $g->altClaim && $g->alt !== null ? $this->proof($g, $g->alt) : null,
            'retryLater' => $this->retryLater($overview),
            'poll' => $poll,
            'added' => $this->addStep === 2 && $this->addedName !== null ? $overview->find($this->addedName) : null,
            'confirmGroup' => $this->confirmName !== null ? $overview->find($this->confirmName) : null,
            'addPreview' => $this->addPreview(),
        ];
    }

    /**
     * The minutes each name whose HTTPS failed must wait before «Thử lại» may ask again.
     *
     * @return array<string, int>
     */
    private function retryLater(DomainOverview $overview): array
    {
        $wait = [];

        foreach ($overview->groups as $group) {
            $minutes = $group->state === 'https_err' ? SiteDomains::httpsWaitMinutes($group->runs) : 0;

            if ($minutes > 0) {
                $wait[$group->name] = $minutes;
            }
        }

        return $wait;
    }

    // ── Results ──────────────────────────────────────────────────────────────

    /**
     * Every check asks DNS several times: one a minute per name, whatever its state, and
     * CHECKS_A_MINUTE per website. A press the website's limit refuses leaves the name its turn, and
     * one the name's own turn refuses costs the website nothing.
     */
    private function takeCheckTurn(string $name): bool
    {
        $turn = 'domain-check:'.$this->siteId().':'.$name;

        // Counted first, then compared: presses sent at the same moment cannot all read the old count.
        if (RateLimiter::hit($turn, 60) > 1) {
            return false;
        }

        if (RateLimiter::hit('domain-checks:'.$this->siteId(), 60) > self::CHECKS_A_MINUTE) {
            RateLimiter::clear($turn);

            return false;
        }

        return true;
    }

    /**
     * One running check: true when it ended with something to say, false while its answers are not in.
     *
     * @param  array{token: string, since: int, runs: string, alt: string|null, state: string, altClaim: bool}  $check
     */
    private function finishCheck(string $name, array $check): bool
    {
        $group = $this->find($name);

        if ($group === null) {
            unset($this->checks[$name]);
            $this->flash(__('admin.domains_err_not_found'), 'error');

            return true;
        }

        try {
            $result = app(SiteDomains::class)->finishCheck($this->user(), $check['runs'], $check['token'], $this->site());
        } catch (DomainChangeRejectedException $e) {
            unset($this->checks[$name]);
            $this->overviewMemo = null;
            $this->flash($this->rejectionMessage($e->getMessage(), $check['runs']), 'error');

            return true;
        }

        if ($result !== null) {
            unset($this->checks[$name]);
            $this->overviewMemo = null;
            $this->touched = true;
            $this->checked(new DomainGroup($name, false, $check['state'], $check['runs'], $check['alt'], false, altClaim: $check['altClaim']), $result);

            return true;
        }

        if (now()->getTimestamp() - $check['since'] < ProbeResults::WAIT_SECONDS) {
            return false;
        }

        unset($this->checks[$name]);

        // Settled meanwhile by another look (or by this one, its reply lost on the way): the row
        // already says how the name stands, and "could not be asked" would be wrong.
        if ($group->state !== $check['state']) {
            return false;
        }

        $this->flashUnasked([DomainName::display($name) => $name]);

        return true;
    }

    /** @param  DomainGroup  $before  how the name stood when the check was pressed */
    private function checked(DomainGroup $before, DomainCheck $result): void
    {
        $name = DomainName::display($before->name);

        if ($result->status === 'needs_proof') {
            $this->flash(__('admin.domains_msg_claim'), 'error');

            return;
        }

        // DNS gave no answer: nothing is known about the name, so it is not called "not pointed".
        if ($result->status === 'dns_unknown') {
            $this->flashUnasked([$name => $before->name]);

            return;
        }

        if (! $result->verified()) {
            $this->flash(__('admin.domains_toast_not_pointed', ['name' => $name]), 'error');

            return;
        }

        // A live name is fine; its other spelling could not be asked about.
        if ($before->state === 'active' && $before->alt !== null && $result->twin?->status === 'dns_unknown') {
            $this->flashUnasked([DomainName::display($before->alt) => $before->name]);

            return;
        }

        $twinVerified = $result->twin?->verified() === true;
        $live = $before->alt !== null && in_array($before->state, ['verified', 'issuing', 'https_err', 'active'], true);
        // A live name whose other spelling is held by another site too: that one still needs its own
        // TXT line (the proof is per hostname). A name that just went live says so in its block.
        $twinProof = $live && $result->twin?->status === 'needs_proof'
            ? Cast::string(__('admin.domains_toast_twin_proof', ['alt' => DomainName::display((string) $before->alt)]))
            : null;

        $message = Cast::string(match (true) {
            $twinProof !== null => $twinProof,
            // Only the other spelling's line was left: proved now, so it is this site's as well.
            $live && $before->altClaim && $twinVerified => __('admin.domains_toast_alt_claim_ok', ['alt' => DomainName::display((string) $before->alt), 'run' => DomainName::display($before->runs)]),
            $before->state === 'claim' => __('admin.domains_toast_claim_ok', ['name' => $name]),
            in_array($before->state, ['failing', 'expiring', 'lost'], true) => __('admin.domains_toast_recovered', ['name' => $name]),
            $live && $twinVerified => __('admin.domains_toast_alt_pointed', ['alt' => DomainName::display((string) $before->alt), 'run' => DomainName::display($before->runs)]),
            $before->state === 'active' && $before->alt !== null => __('admin.domains_toast_not_pointed', ['name' => DomainName::display($before->alt)]),
            // HTTPS already on, or failed (its retry is the owner's «Thử lại»): nothing turns on by itself.
            in_array($before->state, ['active', 'https_err'], true) => __('admin.domains_toast_pointed', ['name' => $name]),
            default => __('admin.domains_toast_verified', ['name' => $name]),
        });

        // A sentence the owner still has to act on stays until it is closed.
        $this->flash($message, $twinProof !== null || ($before->state === 'active' && ! $twinVerified) ? 'error' : 'success');
    }

    /**
     * A certificate that was on its way is on now: say so once (of two in one look, the last; every
     * row shows its own padlock). An outcome told in this same request
     * goes first.
     */
    private function noticeChanges(DomainOverview $overview): void
    {
        $told = $this->told;
        $unasked = $this->unasked;

        foreach ($overview->groups as $group) {
            if (($this->seen[$group->name] ?? null) === 'issuing' && $group->state === 'active' && ! $told) {
                $this->flash(__('admin.domains_toast_https_on', ['name' => DomainName::display($group->name)]));
                $this->keepUnasked($unasked);
            }

            $this->seen[$group->name] = $group->state;
        }
    }

    /**
     * The newest unread "another site took your name" notice, and the names that work again —
     * both from the reader's own bell, on the site's admin only.
     *
     * @return array{0: array{ulid: string, name: string}|null, 1: array<string, true>}
     */
    private function notices(): array
    {
        if ($this->siteUlid !== null) {
            return [null, []];
        }

        $rows = SiteNotification::query()
            ->where('user_id', $this->user()->getKey())->whereNull('read_at')
            ->whereIn('kind', ['security.domain_taken_over', 'system.domain_problem'])
            ->orderByDesc('id')->limit(20)
            ->get(['ulid', 'kind', 'data']);

        $taken = null;
        $recovered = [];

        foreach ($rows as $row) {
            $data = $row->data;
            $first = trim(explode(',', Cast::string($data['domains'] ?? ''))[0]);

            if ($first === '') {
                continue;
            }

            if ($row->kind === 'security.domain_taken_over') {
                $taken ??= ['ulid' => Cast::string($row->ulid), 'name' => DomainName::display(DomainName::pairKey($first))];
            } elseif (($data['sentence'] ?? null) === 'recovered') {
                $recovered[DomainName::pairKey($first)] = true;
            }
        }

        return [$taken, $recovered];
    }

    // ── Who may do what ─────────────────────────────────────────────────────

    private function mayView(): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        if ($this->siteUlid !== null) {
            $platform = app(PlatformAccess::class);

            return $platform->isSuperAdmin($user) || $platform->can($user, 'platform.sites.view');
        }

        return $this->entitled() && Gate::forUser($user)->allows('domains.view');
    }

    /** Entitlement before RBAC: the site may use its own domains at all (the console is platform-wide). */
    private function entitled(): bool
    {
        // Entitlement remembers the answer for the request, so the admin nav and this page share it.
        return in_array('domains', app(Entitlement::class)->entitledModuleKeys(), true);
    }

    private function mayManage(): bool
    {
        $user = $this->user();

        if ($this->siteUlid !== null) {
            $platform = app(PlatformAccess::class);

            return $platform->isSuperAdmin($user) || $platform->can($user, 'platform.sites.manage');
        }

        return Gate::forUser($user)->allows('domains.manage');
    }

    private function authorizeView(): void
    {
        abort_unless($this->mayView(), 403);
    }

    /**
     * A change may be made: the reader may view, is not support staff signed in as a member (who
     * hear why instead), and may manage the site's domains.
     */
    private function mayChange(): bool
    {
        $this->authorizeView();

        if ($this->supportActive()) {
            $this->flash(__('admin.domains_locked'), 'error');

            return false;
        }

        abort_unless($this->mayManage(), 403);

        return true;
    }

    private function supportActive(): bool
    {
        return $this->siteUlid === null && app(SupportSession::class)->active();
    }

    /**
     * Run a change on one of the site's own names; anything else is "not found".
     *
     * @param  Closure(DomainGroup): void  $change
     */
    private function withGroup(string $name, Closure $change): void
    {
        if (! $this->mayChange()) {
            return;
        }

        $group = $this->find($name);

        if ($group === null) {
            $this->notFound();

            return;
        }

        try {
            $change($group);
        } catch (DomainChangeRejectedException $e) {
            $this->flash($this->rejectionMessage($e->getMessage(), $group->runs), 'error');

            return;
        }

        $this->announceChange();
    }

    /** Inside the website page the address in its header must follow a change made in this tab. */
    private function announceChange(): void
    {
        if ($this->embedded && $this->touched) {
            $this->touched = false;
            $this->dispatch(self::CHANGED);
        }
    }

    private function ask(string $kind, DomainGroup $group): void
    {
        $this->fill(['confirm' => $kind, 'confirmName' => $group->name, 'confirmOpen' => true]);
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    private function overview(): DomainOverview
    {
        return $this->overviewMemo ??= $this->inSite(fn (): DomainOverview => app(DomainGroups::class)->forSite($this->siteId()));
    }

    private function find(string $name): ?DomainGroup
    {
        try {
            $key = DomainName::pairKey(DomainName::parse($name));
        } catch (DomainChangeRejectedException) {
            return null;
        }

        return $this->overview()->find($key);
    }

    private function limit(): int
    {
        return $this->inSite(fn (): int => (int) app(Entitlement::class)->featureValue('custom_domains.max'));
    }

    /**
     * The TXT record that proves a contested spelling is this site's — the running one unless
     * $host names the other: the proof is per hostname.
     *
     * @return array{name: string, value: string}
     */
    private function proof(DomainGroup $group, ?string $host = null): array
    {
        $proof = app(OwnershipProof::class);
        $host ??= $group->runs;

        return ['name' => $proof->recordName($host), 'value' => $proof->recordValue($this->siteId(), $host)];
    }

    /**
     * How often the screen looks again while a certificate is on its way: every 5 seconds for the
     * first 3 minutes, every 30 seconds up to 30 minutes, then no more (the message stays; a reload
     * starts again). Null when nothing is on its way.
     */
    private function pollEvery(DomainOverview $overview): ?string
    {
        if (! $overview->pending()) {
            $this->pollingSince = null;

            return null;
        }

        $this->pollingSince ??= now()->getTimestamp();
        $waited = now()->getTimestamp() - $this->pollingSince;

        return match (true) {
            $waited < 180 => '5s',
            $waited < 1800 => '30s',
            default => null,
        };
    }

    private function panelOpen(DomainGroup $group): bool
    {
        return ! $group->platform && ($this->panels[$group->name] ?? in_array($group->state, ['wait', 'failing', 'expiring', 'lost'], true));
    }

    /** The site the console opened, read once per request; null on the site's own admin. */
    private function site(): ?Site
    {
        if ($this->siteUlid === null) {
            return null;
        }

        return $this->consoleSite ??= Site::query()->where('ulid', $this->siteUlid)->firstOrFail(['id', 'ulid', 'name']);
    }

    private function siteId(): int
    {
        return $this->siteUlid !== null ? Cast::int($this->site()?->getKey()) : app(CurrentSite::class)->id();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private function inSite(Closure $read): mixed
    {
        return $this->siteUlid !== null ? app(Tenancy::class)->enter($this->siteId(), $read) : $read();
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * Every change made by a press goes through here (a check's outcome does the same in
     * finishCheck(), only once it is in): it drops this request's read of the names, and only a change
     * that went through (no rejection thrown) is marked for the website page's header.
     *
     * @template T
     *
     * @param  Closure(SiteDomains): T  $call
     * @return T
     */
    private function change(Closure $call): mixed
    {
        $this->overviewMemo = null;
        $result = $call(app(SiteDomains::class));
        $this->touched = true;

        return $result;
    }

    private function serverIp(): ?string
    {
        return PointingRecords::serverIp();
    }

    private function platformHost(DomainOverview $overview): string
    {
        foreach ($overview->groups as $group) {
            if ($group->platform) {
                return $group->name;
            }
        }

        return '';
    }

    /** The reader's role on the site, as the no-permission card names it. */
    private function roleLabel(): string
    {
        $user = auth()->user();

        if (! $user instanceof User || $this->siteUlid !== null) {
            return '';
        }

        return RoleLabel::topOf($user) ?? '';
    }

    // ── Words ────────────────────────────────────────────────────────────────

    private function flash(string $message, string $tone = 'success', bool $undo = false): void
    {
        $this->fill(['toast' => $message, 'toastTone' => $tone, 'toastUndo' => $undo, 'undoHost' => null, 'unasked' => [], 'toastSeq' => $this->toastSeq + 1]);
        $this->told = true;
    }

    /**
     * DNS could not be asked about these names, then $also.
     *
     * @param  array<string, string>  $names  as shown => the name it belongs to
     */
    private function flashUnasked(array $names, string $also = ''): void
    {
        $this->flash(trim(Cast::string(__('admin.domains_toast_dns_unknown', ['name' => implode(', ', array_keys($names))])).' '.$also), 'error');
        $this->unasked = array_map(fn (string $name): array => ['name' => $name, 'stood' => $this->stands($name)], $names);
    }

    /**
     * Says the message just told after the names of the one it replaced: those that still stand as
     * they did then. One another look verified, lost or found contested since, or one removed, leaves;
     * a name that still waits stays, for its row looks the same as when DNS was silent.
     *
     * @param  array<string, array{name: string, stood: string|null}>  $unasked
     */
    private function keepUnasked(array $unasked): void
    {
        $still = array_filter($unasked, fn (array $was): bool => $was['stood'] !== null && $this->stands($was['name']) === $was['stood']);

        if ($still !== []) {
            $this->flashUnasked(
                array_map(static fn (array $was): string => $was['name'], [...$still, ...$this->unasked]),
                $this->unasked === [] ? $this->toast : '',
            );
        }
    }

    /** How a name stands, both spellings; null when it is not on the screen. */
    private function stands(string $name): ?string
    {
        $group = $this->find($name);

        return $group === null ? null : implode('|', [$group->state, (int) $group->altVerified, (int) $group->altClaim]);
    }

    private function clearToast(): void
    {
        $this->fill(['toast' => '', 'toastTone' => 'success', 'toastUndo' => false, 'undoHost' => null, 'unasked' => []]);
    }

    private function notFound(): void
    {
        $this->cancelConfirm();
        $this->flash(__('admin.domains_err_not_found'), 'error');
    }

    /** @param  string|null  $host  the name the change was for, when known (the wait it must keep) */
    private function rejectionMessage(string $code, ?string $host = null): string
    {
        return match ($code) {
            'https_not_on', 'not_verified' => __('admin.domains_menu_primary_need_https'),
            'redirect_only' => __('admin.domains_err_redirect_only'),
            'too_many_attempts' => __('admin.domains_https_err_ratelimit', ['minutes' => max(1, $host !== null ? SiteDomains::httpsWaitMinutes($host) : 0)]),
            'platform_subdomain' => __('admin.domains_msg_platform'),
            default => __('admin.domains_err_not_found'),
        };
    }

    /** Why the other spelling cannot run yet (it would take the main name's place). */
    private function spellingRejection(string $code, string $alt): string
    {
        return match ($code) {
            'not_verified' => __('admin.domains_spelling_need_pointed', ['alt' => DomainName::display($alt)]),
            'https_not_on' => __('admin.domains_spelling_need_https', ['alt' => DomainName::display($alt)]),
            default => $this->rejectionMessage($code),
        };
    }

    /** Why a typed name cannot be added, before trying: null when it may be. */
    private function nameProblem(string $typed): ?string
    {
        try {
            $host = DomainName::parse($typed);
        } catch (DomainChangeRejectedException) {
            return __('admin.domains_err_invalid_format');
        }

        if (DomainName::isReserved($host)) {
            return $this->attachMessage('reserved', $typed);
        }

        $overview = $this->overview();

        if ($overview->find(DomainName::pairKey($host)) !== null) {
            return Cast::string(__('admin.domains_err_already_attached'));
        }

        $limit = $this->limit();

        return $overview->allowsOneMore($limit) ? null : Cast::string(__('admin.domains_err_limit_reached', ['l' => $limit]));
    }

    private function attachMessage(string $code, string $typed): string
    {
        if ($code === 'reserved') {
            try {
                $host = DomainName::parse($typed);
            } catch (DomainChangeRejectedException) {
                $host = '';
            }

            foreach (TurnstileHosts::bases() as $base) {
                if ($host !== $base && str_ends_with($host, '.'.$base)) {
                    return __('admin.domains_err_platform_subdomain', ['root' => $base, 'host' => $this->platformHost($this->overview())]);
                }
            }

            return __('admin.domains_err_reserved');
        }

        return match ($code) {
            'already_attached' => __('admin.domains_err_already_attached'),
            'limit_reached' => __('admin.domains_err_limit_reached', ['l' => $this->limit()]),
            default => __('admin.domains_err_invalid_format'),
        };
    }

    private function limitText(DomainOverview $overview, int $limit): string
    {
        if ($limit === 0) {
            return __('admin.domains_limit_none');
        }

        $ready = $overview->roomByRunningOn($limit);

        if ($ready !== null) {
            return __('admin.domains_limit_make_primary', ['name' => DomainName::display($ready->name)]).' '.__('admin.domains_limit_contact');
        }

        $text = __('admin.domains_limit_full', ['l' => $limit, 'u' => $overview->used]);

        if ((! $overview->runsOnOwn() || $overview->used > $limit) && $overview->lostMakeRoom($limit)) {
            $text .= ' '.__('admin.domains_limit_lost');
        }

        return $text.' '.__('admin.domains_limit_contact');
    }

    /**
     * The add dialog's preview: where the website will run, and whether typing `www.` turned the
     * switch on.
     *
     * @return array{name: string, runs: string, alt: string, typedWww: bool}
     */
    private function addPreview(): array
    {
        $typed = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim(mb_strtolower($this->addName)));
        $typed = (string) preg_replace('#[/?\#:\s].*$#', '', $typed);
        $typed = rtrim($typed, '.');
        $typedWww = str_starts_with($typed, 'www.');
        $name = $typedWww ? substr($typed, 4) : $typed;

        return [
            'name' => $name,
            'runs' => $this->addWww ? 'www.'.$name : $name,
            'alt' => $this->addWww ? $name : 'www.'.$name,
            'typedWww' => $typedWww && ! $this->addWwwTouched,
        ];
    }
}
