<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Ai;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\Ai\Console\AiConsoleData;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * «Điều phối AI» (console, read only): what the AI costs this month and what needs attention, the
 * providers, their models and prices, and each job's route. AiConsoleAccess decides the tabs on every
 * request, actions included; staff with none read why. A key is only ever counted here.
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;

    #[Url(except: AiConsoleAccess::OVERVIEW)]
    public string $tab = AiConsoleAccess::OVERVIEW;

    /** How the month's cost is split: AiConsoleData::BY_PROVIDER or BY_JOB. */
    public string $by = AiConsoleData::BY_PROVIDER;

    public function boot(): void
    {
        abort_unless(app(PlatformAccess::class)->isOperator($this->member()), 403);
    }

    public function openTab(string $tab): void
    {
        abort_unless(in_array($tab, $this->allowedTabs(), true), 403);
        $this->tab = $tab;
        $this->keepFocus();
    }

    public function splitBy(string $by): void
    {
        abort_unless(app(AiConsoleAccess::class)->maySeeCost($this->member()), 403);
        $this->by = $by === AiConsoleData::BY_JOB ? AiConsoleData::BY_JOB : AiConsoleData::BY_PROVIDER;
    }

    /** «Thử lại»: read again. */
    public function retry(): void
    {
        abort_if($this->allowedTabs() === [], 403);
        $this->keepFocus();
    }

    public function render(): View
    {
        $user = $this->member();
        $tabs = app(AiConsoleAccess::class)->tabs($user);
        $this->tab = in_array($this->tab, $tabs, true) ? $this->tab : ($tabs[0] ?? AiConsoleAccess::OVERVIEW);
        $this->by = $this->by === AiConsoleData::BY_JOB ? AiConsoleData::BY_JOB : AiConsoleData::BY_PROVIDER;

        $data = app(AiConsoleData::class);
        $catalog = null;
        $cost = 0;
        $split = [];
        if ($tabs !== []) {
            try {
                $read = $data->catalog($this->tab === AiConsoleAccess::ROUTES);
                if ($this->tab === AiConsoleAccess::OVERVIEW) {
                    $cost = $data->monthCost();
                    $split = $data->monthSplit($this->by, $cost);
                }
                $catalog = $read;
            } catch (QueryException $e) {
                report($e);
            }
        }

        $view = view('admin::livewire.platform.ai.index', [
            'tabs' => $tabs,
            'manages' => app(AiConsoleAccess::class)->mayManage($user),
            'group' => PlatformStaffWords::group(app(PlatformStaffRoster::class)->roleOf($user) ?? ''),
            'catalog' => $catalog,
            'cost' => $cost,
            'split' => $split,
            'day' => $data->dayOfMonth(),
            'time' => app(SiteTime::class),
        ]);
        $view->title(__('admin.aic.title'));

        return $view;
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
