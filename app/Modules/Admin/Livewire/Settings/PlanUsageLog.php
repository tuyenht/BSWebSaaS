<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Support\Ai\AiUsageLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * «Nhật ký sử dụng»: every charge of AI words of the current website, newest first, a page at a time, for a
 * member who may open «Gói & mức dùng». The kind and the cursor (a charge's ulid, never its id) live in the
 * address; whatever arrives there is read as «every kind» and «the first page» when it is not a real one.
 */
#[Layout('admin::layouts.app')]
final class PlanUsageLog extends Component
{
    /** One of AiUsageLog::KINDS, or '' for every kind. */
    #[Url(as: 'viec', except: '')]
    public string $kind = '';

    #[Url(as: 'truoc', except: '')]
    public string $before = '';

    #[Url(as: 'sau', except: '')]
    public string $after = '';

    public function boot(): void
    {
        // The livewire/update endpoint bypasses route middleware: the route's own check again.
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    #[Authorize('settings.manage')]
    public function pick(string $kind): void
    {
        $this->kind = in_array($kind, AiUsageLog::KINDS, true) ? $kind : '';
        $this->reset('before', 'after');
    }

    #[Authorize('settings.manage')]
    public function older(string $cursor): void
    {
        [$this->before, $this->after] = [mb_substr($cursor, 0, 26), ''];
    }

    #[Authorize('settings.manage')]
    public function newer(string $cursor): void
    {
        [$this->before, $this->after] = ['', mb_substr($cursor, 0, 26)];
    }

    public function render(): View
    {
        $kind = in_array($this->kind, AiUsageLog::KINDS, true) ? $this->kind : '';
        try {
            // a savepoint: a failed query would leave the request's transaction unusable for the frame
            $page = DB::transaction(fn (): array => app(AiUsageLog::class)->page(
                $kind === '' ? null : $kind,
                $this->before === '' ? null : $this->before,
                $this->after === '' ? null : $this->after,
            ));
        } catch (Throwable $e) {
            report($e);
            $page = null;
        }

        $view = view('admin::livewire.settings.plan-usage-log', [
            'picked' => $kind,
            'kinds' => AiUsageLog::KINDS,
            'rows' => $page === null ? null : AiUsageLog::lines($page['rows']),
            'older' => $page['older'] ?? null,
            'newer' => $page['newer'] ?? null,
        ]);
        $view->title(__('admin.pu.log'));

        return $view;
    }
}
