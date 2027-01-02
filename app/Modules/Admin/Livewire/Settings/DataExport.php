<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\StartSiteExport;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Dữ liệu & Phục hồi» (board «Khung quản trị», section `backup`): its group «Xuất dữ liệu», the part that
 * works. What to take out, in which format, and one action row that says how the newest export stands and
 * whose one button follows it: «Tạo bản xuất», nothing to press while one is made, «Tải về» while its file
 * is kept (SiteExportDownloadController). The row asks again by itself only while an export is waited for.
 *
 * settings.manage on every request; whoever holds it without the other rights of SiteExportAccess has no
 * menu entry; they, and a member limited to some categories, read here why in place of the group. A support session sees how it stands
 * and can neither create nor download.
 */
#[Layout('admin::layouts.app')]
final class DataExport extends Component
{
    /** What goes out: the select's one choice so far. */
    public string $scope = SiteExport::CONTENT;

    /** The format the next export is asked for in: one of FORMATS (updatingFormat()). */
    public string $format = SiteExport::ARCHIVE;

    #[Locked]
    public string $toast = '';

    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public int $toastSeq = 0;

    /** @var list<string> */
    private const array FORMATS = [SiteExport::ARCHIVE, SiteExport::CSV];

    public function boot(): void
    {
        // the livewire/update endpoint bypasses the route's own check
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        // a press on «Tải về» whose file is gone comes back here with its sentence
        $notice = session('site_export.notice');
        if (is_string($notice) && $notice !== '') {
            $this->notify($notice, 'info');
        }
    }

    public function updatingScope(mixed $value): void
    {
        abort_unless($value === SiteExport::CONTENT, 422);
    }

    public function updatingFormat(mixed $value): void
    {
        abort_unless(in_array($value, self::FORMATS, true), 422);
    }

    /** «Tạo bản xuất». Nothing is started while one is being made or its file is still kept. */
    #[Authorize('settings.manage')]
    public function createExport(StartSiteExport $export, SupportSession $support): void
    {
        abort_unless(self::refusal() === null, 403);
        $support->forbid();
        abort_unless($this->scope === SiteExport::CONTENT && in_array($this->format, self::FORMATS, true), 422);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $newest = self::newest();
        $held = $newest !== null && ($newest->isActive() || $newest->isDownloadable());
        if ($held || ! $export->start($user, $this->format, route('admin.settings.backup'), SiteExport::CONTENT)) {
            $this->notify($held || ! $export->isOutOfTries() ? __('site_export.screen.already') : self::triesOver($newest), 'info');

            return;
        }
        $this->notify(__($user->hasNoAddress() ? 'site_export.screen.started_no_mail' : 'site_export.screen.started'));
    }

    public function dismissToast(int $seq): void
    {
        if ($seq === $this->toastSeq) {
            $this->toast = '';
        }
    }

    public function render(SiteTime $time, SupportSession $support, StartSiteExport $export): View
    {
        $refusal = self::refusal();
        if ($refusal !== null) {
            return self::page(['refusal' => __('site_export.screen.'.$refusal)]);
        }

        $row = $this->row(self::newest(), $time, $export);
        $support = $support->active();

        return self::page([
            'refusal' => null,
            'support' => $support,
            'row' => $row,
            // the button does what the row says; a support session presses nothing
            'act' => $support ? 'none' : $row['act'],
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private static function page(array $data): View
    {
        $view = view('admin::livewire.settings.data-export', $data);
        $view->title(__('site_export.screen.title'));

        return $view;
    }

    /** Why this member may not take the content out (the key of its sentence), or null when they may: SiteExportAccess in words. */
    private static function refusal(): ?string
    {
        $user = Auth::user();
        if (! $user instanceof User || ! Gate::check(SiteExportAccess::PERMISSIONS)) {
            return 'noperm_body';
        }

        return app(SiteExportAccess::class)->limited($user) ? 'noperm_limited' : null;
    }

    private static function newest(): ?SiteExport
    {
        return SiteExport::query()->orderByDesc('id')
            ->first(['id', 'site_id', 'ulid', 'format', 'status', 'day', 'storage_key', 'error_code', 'requested_at', 'finished_at', 'expires_at']);
    }

    /**
     * How the newest export stands: its state, the sentence that says so, and what the button does
     * (create · download · none).
     *
     * @return array{state: string, says: string, act: string, ulid: string}
     */
    private function row(?SiteExport $export, SiteTime $time, StartSiteExport $start): array
    {
        if ($export === null) {
            return self::state('none', __(self::mailed() ? 'site_export.screen.none' : 'site_export.screen.none_no_mail'), 'create');
        }
        if ($export->isActive() || $export->isDownloadable()) {
            // the select shows what is being made, or what «Tải về» gives
            $this->format = $export->format;
        }
        if ($export->isActive()) {
            return self::state($export->status, __('site_export.screen.'.$export->status), 'none');
        }
        if ($export->isDownloadable()) {
            return self::state('ready', __('site_export.screen.ready', [
                'made' => self::when($export->finished_at, $time),
                'until' => self::when($export->expires_at, $time),
            ]), 'download', $export->ulid);
        }
        if ($export->status === SiteExport::FAILED && $start->isOutOfTries()) {
            return self::state('failed', self::triesOver($export), 'none');
        }
        if ($export->status === SiteExport::FAILED) {
            return self::state('failed', __('site_export.screen.failed', [
                'when' => self::when($export->requested_at, $time),
                'why' => self::why($export),
            ]), 'create');
        }
        // only a change of the website's time zone can make a file's day outlast its 24 hours
        if ($export->day === $time->now()->toDateString()) {
            return self::state('used', __('site_export.screen.used'), 'none');
        }

        return self::state('expired', __('site_export.screen.expired', ['when' => self::when($export->requested_at, $time)]), 'create');
    }

    /** @return array{state: string, says: string, act: string, ulid: string} */
    private static function state(string $state, string $says, string $act, string $ulid = ''): array
    {
        return ['state' => $state, 'says' => $says, 'act' => $act, 'ulid' => $ulid];
    }

    /** Why the last try failed stays in the sentence: a member no mail reaches learns it here only. */
    private static function triesOver(?SiteExport $export): string
    {
        return __('site_export.screen.tries_over', ['count' => StartSiteExport::MAX_FAILED, 'why' => self::why($export)]);
    }

    private static function why(?SiteExport $export): string
    {
        return __('site_export.error.'.($export->error_code ?? 'fault'));
    }

    /** Whether the mail about the file reaches this member. */
    private static function mailed(): bool
    {
        $user = Auth::user();

        return $user instanceof User && ! $user->hasNoAddress();
    }

    /** «14:05, 01/01/2027» in the website's time zone. */
    private static function when(?Carbon $at, SiteTime $time): string
    {
        return $time->forDisplay($at)?->format('H:i').', '.$time->day($at, app()->getLocale());
    }

    private function notify(string $message, string $tone = 'success'): void
    {
        $this->toast = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }
}
