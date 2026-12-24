<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Support\Ai\AiUsageLog;
use App\Modules\Shared\Support\Cast;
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
 *
 * What is shown after a filter, a page or a retry is said in one line for a screen reader; the focus goes to
 * the list's heading when the button pressed may be gone or switched off after it.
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
        $this->toHeading();
    }

    #[Authorize('settings.manage')]
    public function newer(string $cursor): void
    {
        [$this->before, $this->after] = ['', mb_substr($cursor, 0, 26)];
        $this->toHeading();
    }

    /** «Tải lại» of a log that could not be read. */
    #[Authorize('settings.manage')]
    public function reload(): void
    {
        $this->toHeading();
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

        $lines = $page === null ? null : AiUsageLog::lines($page['rows']);
        $view = view('admin::livewire.settings.plan-usage-log', [
            'picked' => $kind,
            'kinds' => AiUsageLog::KINDS,
            'rows' => $lines,
            'live' => $lines === null ? '' : self::live($kind, $lines),
            'older' => $page['older'] ?? null,
            'newer' => $page['newer'] ?? null,
        ]);
        $view->title(__('admin.pu.log'));

        return $view;
    }

    private function toHeading(): void
    {
        $this->dispatch('pu-focus', id: 'pu-log-h');
    }

    /**
     * What the list shows now: the filter, how many charges and from when to when, so each page reads
     * differently from the one before it.
     *
     * @param  list<array{key: string, at: string, what: string, amount: string}>  $lines
     */
    private static function live(string $kind, array $lines): string
    {
        $name = Cast::string(__($kind === '' ? 'admin.pu.log_all' : 'admin.pu.kind.'.$kind));
        if ($lines === []) {
            return $name.': '.Cast::string(__('admin.pu.log_empty'));
        }

        return Cast::string(__('admin.pu.live_log', ['kind' => $name, 'n' => count($lines), 'from' => $lines[0]['at'], 'to' => $lines[count($lines) - 1]['at']]));
    }
}
