<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Ai;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Ai\Console\AiCallFilter;
use App\Modules\Admin\Support\Ai\Console\AiCallLog;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\Ai\Console\AiConsoleCatalog;
use App\Modules\Admin\Support\Ai\Console\AiConsoleData;
use App\Modules\Admin\Support\AuditLogFilter;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Billing\Support\AiTopupDesk;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Điều phối AI» (console): what the AI costs this month and what needs attention, the
 * providers (EditsAiProviders changes them), their models and prices (EditsAiPrices adds one), each job's route, the log of the calls of every website, and customers'
 * requests for more (Requests, a screen of its own that this one only counts).
 * AiConsoleAccess decides the tabs on every request, actions included; staff with none read why, and those
 * who may not see costs are never sent one.
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;
    use EditsAiPrices;
    use EditsAiProviders;

    #[Url(except: AiConsoleAccess::OVERVIEW)]
    public string $tab = AiConsoleAccess::OVERVIEW;

    /** How the month's cost is split: AiConsoleData::BY_PROVIDER or BY_JOB. */
    public string $by = AiConsoleData::BY_PROVIDER;

    /** The log: part of a website's name. */
    #[Url(except: '')]
    public string $q = '';

    /** The log: a key of AiCallFilter::RESULTS, '' for every call. */
    #[Url(except: '')]
    public string $res = '';

    /** The ulid of the call the log's page starts after (older calls) … */
    #[Url(except: '')]
    public string $after = '';

    /** … or before (newer calls). */
    #[Url(except: '')]
    public string $before = '';

    /** Whether the page on screen is the error card, which has no search box to change the search in. */
    #[Locked]
    public bool $failed = false;

    public function boot(): void
    {
        abort_unless(app(PlatformAccess::class)->isOperator($this->member()), 403);
    }

    public function openTab(string $tab): void
    {
        abort_unless(in_array($tab, $this->allowedTabs(), true), 403);
        $this->tab = $tab;
        if ($this->failed) {
            $this->wholeLog();
        }
        $this->after = $this->before = '';
        $this->keepFocus();
    }

    public function updatedQ(): void
    {
        $this->mayReadLog();
        $this->after = $this->before = '';
    }

    public function pick(string $result): void
    {
        $this->mayReadLog();
        $this->res = $result;
        $this->after = $this->before = '';
    }

    /** «Bỏ lọc»: every call again. */
    public function clearLog(): void
    {
        $this->mayReadLog();
        $this->wholeLog();
        $this->keepFocus();
    }

    public function older(string $ulid): void
    {
        $this->mayReadLog();
        $this->after = $ulid;
        $this->before = '';
        $this->keepFocus();
    }

    public function newer(string $ulid): void
    {
        $this->mayReadLog();
        $this->before = $ulid;
        $this->after = '';
        $this->keepFocus();
    }

    public function splitBy(string $by): void
    {
        abort_unless(app(AiConsoleAccess::class)->maySeeCost($this->member()), 403);
        $this->by = $by === AiConsoleData::BY_JOB ? AiConsoleData::BY_JOB : AiConsoleData::BY_PROVIDER;
    }

    /**
     * «Thử lại»: read again. The error takes the place of the log's search box, so a search that is itself
     * too slow would fail for ever: the log is read whole.
     */
    public function retry(): void
    {
        abort_if($this->allowedTabs() === [], 403);
        $this->wholeLog();
        $this->keepFocus();
    }

    /** A request was taken or closed in its tab: the next draw counts the new ones again. */
    #[On(Requests::CHANGED)]
    public function requestsChanged(): void
    {
        abort_unless(in_array(AiConsoleAccess::REQUESTS, $this->allowedTabs(), true), 403);
    }

    public function render(): View
    {
        $user = $this->member();
        $access = app(AiConsoleAccess::class);
        $tabs = $access->tabs($user);
        $this->tab = in_array($this->tab, $tabs, true) ? $this->tab : ($tabs[0] ?? AiConsoleAccess::OVERVIEW);
        $this->by = $this->by === AiConsoleData::BY_JOB ? AiConsoleData::BY_JOB : AiConsoleData::BY_PROVIDER;

        $filter = AiCallFilter::from($this->q, $this->res);
        $this->q = $filter->q;
        $this->res = $filter->result;
        $this->after = AuditLogFilter::ulidOr($this->after);
        $this->before = AuditLogFilter::ulidOr($this->before);

        $data = app(AiConsoleData::class);
        $log = app(AiCallLog::class);
        $catalog = $today = $calls = $counts = null;
        $spend = [];
        $this->failed = false;
        $cost = $waiting = 0;
        $split = [];
        // read apart, in a savepoint: a count that fails shows no number and takes no other tab with it
        if (in_array(AiConsoleAccess::REQUESTS, $tabs, true)) {
            try {
                $waiting = DB::transaction(fn (): int => app(AiTopupDesk::class)->counts($user)['new']);
            } catch (QueryException $e) {
                report($e);
            }
        }
        if ($tabs !== []) {
            try {
                // the catalog holds prices: it is not read for whoever may not see one
                if ($access->maySeeCost($user)) {
                    $catalog = $data->catalog($this->tab === AiConsoleAccess::ROUTES);
                    // on every tab, as a ceiling come near counts among what needs attention; nothing is asked while none is entered
                    if ($this->tab === AiConsoleAccess::PROVIDERS || $catalog->hasCeiling()) {
                        $spend = $this->spentToday($data, $catalog);
                    }
                }
                // with no provider entered, the cost also decides what needs attention, on every tab
                if ($this->tab === AiConsoleAccess::OVERVIEW || $catalog?->providers->isEmpty()) {
                    $cost = $data->monthCost();
                }
                if ($this->tab === AiConsoleAccess::OVERVIEW) {
                    $split = $data->monthSplit($this->by, $cost);
                    $today = $log->today($user);
                }
                if ($this->tab === AiConsoleAccess::LOG) {
                    $calls = $log->page($user, $filter, $this->after, $this->before);
                    $counts = $log->counts($user, $filter);
                }
            } catch (QueryException $e) {
                report($e);
                // the requests' tab shows none of these figures: its list stays, with the result being written in it
                $this->failed = $this->tab !== AiConsoleAccess::REQUESTS;
                $catalog = null;
                $spend = [];
            }
        }
        if ($calls !== null && $calls['newer'] === null) {
            $this->after = $this->before = '';
        }

        $view = view('admin::livewire.platform.ai.index', [
            'tabs' => $tabs,
            'manages' => $access->mayManage($user),
            'seesCost' => $access->maySeeCost($user),
            'seesLog' => $access->maySeeLog($user),
            'today' => $today,
            'calls' => $calls,
            'counts' => $counts,
            'waiting' => $waiting,
            'group' => PlatformStaffWords::group(app(PlatformStaffRoster::class)->roleOf($user) ?? ''),
            'catalog' => $catalog,
            'spend' => $spend,
            'jobsOf' => $this->editor()->jobsOf(...),
            'cost' => $cost,
            'split' => $split,
            'day' => $data->dayOfMonth(),
            'time' => app(SiteTime::class),
        ]);
        $view->title(__('admin.aic.title'));

        return $view;
    }

    /**
     * AiConsoleData::today(), read apart: the sum has a shorter time limit than the lists, and one that fails must not
     * take away the list where a provider is paused or its ceiling changed. The overview does fail with it: without it
     * a provider near its ceiling would be missing from what needs attention.
     *
     * @return array<int, array{spent: int, state: 'near'|'reached'|null}> empty: not known
     */
    private function spentToday(AiConsoleData $data, AiConsoleCatalog $catalog): array
    {
        try {
            return $data->today($catalog);
        } catch (QueryException $e) {
            if ($this->tab === AiConsoleAccess::OVERVIEW) {
                throw $e;
            }
            report($e);

            return [];
        }
    }

    /** The log from its newest call, of every website and every result. */
    private function wholeLog(): void
    {
        $this->q = $this->res = $this->after = $this->before = '';
    }

    private function mayReadLog(): void
    {
        abort_unless(app(AiConsoleAccess::class)->maySeeLog($this->member()), 403);
    }

    /** The pressed button may be gone from the new content: the open tab takes the focus then. */
    private function keepFocus(): void
    {
        $this->dispatch('aic-focus', id: 'ai-panel-tab-'.$this->tab);
    }

    /** @return list<string> */
    private function allowedTabs(): array
    {
        return app(AiConsoleAccess::class)->tabs($this->member());
    }

    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
