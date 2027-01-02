<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Http\Controllers\SiteExportDownloadController;
use App\Modules\Admin\Models\SiteExport;
use App\Modules\Admin\Support\SiteExport\SiteExportAccess;
use App\Modules\Admin\Support\SiteExport\SiteExportOutcome;
use App\Modules\Admin\Support\SiteExport\StartSiteExport;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Livewire\Attributes\Authorize;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * «Dữ liệu & Phục hồi» (board «Khung quản trị», section `backup`): its group «Xuất dữ liệu», the part that
 * works. What to take out, in which format, and one action row that says how the newest export stands and
 * whose one button follows it: «Tạo bản xuất», nothing to press while one is made, «Tải về» while its file
 * is kept (SiteExportDownloadController). An export of several files lists them under the row, each with its
 * own «Tải về». The row asks again by itself only while an export is waited for.
 *
 * settings.manage on every request. A member is offered the scopes SiteExportAccess lets them take out;
 * whoever may take out none reads here why in place of the group. A support session sees how it stands
 * and can neither create nor download.
 */
#[Layout('admin::layouts.app')]
final class DataExport extends Component
{
    /** What goes out: one of the scopes offered to this member (updatingScope()). */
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

    /** @var list<string>|null offered(), asked once a request */
    private ?array $offered = null;

    public function boot(): void
    {
        // the livewire/update endpoint bypasses the route's own check
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(): void
    {
        $this->scope = $this->offered()[0] ?? SiteExport::CONTENT;

        // a press on «Tải về» whose file is gone comes back here with its sentence
        $notice = session('site_export.notice');
        if (is_string($notice) && $notice !== '') {
            $this->notify($notice, 'info');
        }
    }

    public function updatingScope(mixed $value): void
    {
        abort_unless(in_array($value, $this->offered(), true), 422);
    }

    public function updatingFormat(mixed $value): void
    {
        abort_unless(in_array($value, self::FORMATS, true), 422);
    }

    /** «Tạo bản xuất». Nothing is started while one is being made or its file is still kept. */
    #[Authorize('settings.manage')]
    public function createExport(StartSiteExport $export, SupportSession $support): void
    {
        abort_unless($this->refusal() === null, 403);
        $support->forbid();
        // pictures only go out in an archive
        abort_unless(in_array($this->scope, $this->offered(), true) && in_array($this->format, self::FORMATS, true)
            && ($this->scope === SiteExport::CONTENT || $this->format === SiteExport::ARCHIVE), 422);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $newest = self::newest();
        $held = $newest !== null && ($newest->isActive() || $newest->isDownloadable());
        if ($held || ! $export->start($user, $this->format, route('admin.settings.backup'), $this->scope)) {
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
        $refusal = $this->refusal();
        if ($refusal !== null) {
            return self::page(['refusal' => __('site_export.screen.'.$refusal)]);
        }

        $newest = self::newest();
        $row = $this->row($newest, $time, $export);
        $support = $support->active();
        // an export of what this member may not take out is told of: neither its files nor how much it holds
        $others = $newest !== null && self::others($newest, $this->offered());
        $shown = $others ? null : $newest;
        $several = $row['state'] === 'ready' && $shown !== null && $shown->finishedFiles() > 1;

        return self::page([
            'refusal' => null,
            'support' => $support,
            'notYours' => ! $support && $others,
            'scopes' => $this->offered(),
            'row' => $row,
            // the button does what the row says; a support session presses nothing
            'act' => $support || $others ? 'none' : $row['act'],
            'several' => $several,
            'files' => $several ? self::files($shown, ! $support) : [],
            'progress' => $row['state'] === 'running' && $shown !== null ? self::progress($shown) : null,
            'leftOut' => $row['state'] === 'ready' && $shown !== null ? self::leftOut($shown) : null,
        ]);
    }

    /**
     * The pictures packed so far, once a file is finished; null before that, and when there is none to pack.
     *
     * @return array{says: string, bar: string, percent: int}|null
     */
    private static function progress(SiteExport $export): ?array
    {
        $total = $export->counts['pictures_total'] ?? 0;
        if ($export->finishedFiles() === 0 || $total === 0) {
            return null;
        }
        $done = $export->counts['pictures'] ?? 0;
        $numbers = ['done' => self::number($done), 'total' => self::number($total)];

        return [
            'says' => __('site_export.screen.progress', ['files' => self::number($export->finishedFiles()), ...$numbers]),
            'bar' => __('site_export.screen.progress_bar', $numbers),
            'percent' => (int) min(100, round($done * 100 / $total)),
        ];
    }

    /** The sentence about pictures the export could not take, or null when it has them all. */
    private static function leftOut(SiteExport $export): ?string
    {
        $unread = $export->counts['pictures_unread'] ?? 0;

        return $unread > 0 ? Cast::string(__('site_export.screen.left_out', ['count' => self::number($unread)])) : null;
    }

    /**
     * The files of a ready export of several, in order.
     *
     * @return list<array{name: string, what: string, label: string, getting: string, url: string|null}>
     */
    private static function files(SiteExport $export, bool $mayGet): array
    {
        $files = $export->files ?? [];
        $total = self::number(count($files));
        $list = [];
        foreach ($files as $at => $file) {
            $numbers = ['n' => self::number($at + 1), 'total' => $total];
            $size = Bytes::size($file['bytes']);
            // the content goes in the first file; a file may hold nothing of the library when the store gave none of its items
            $content = $at === 0 && $export->scope === SiteExport::SITE;
            $holds = $file['pictures'] === 0 ? ($content ? 'holds_content' : 'holds_none') : ($content ? 'holds_site' : 'holds_library');
            $list[] = [
                'name' => __('site_export.screen.file_name', $numbers),
                'what' => __('site_export.screen.'.$holds).' · '.$size,
                'label' => __('site_export.screen.file_download', [...$numbers, 'size' => $size]),
                'getting' => __('site_export.screen.file_getting', $numbers),
                'url' => $mayGet ? route('admin.settings.backup.download', ['ulid' => $export->ulid, SiteExportDownloadController::FILE => $at + 1]) : null,
            ];
        }

        return $list;
    }

    private static function number(int $n): string
    {
        return Cast::string(Number::format($n, locale: app()->getLocale()));
    }

    /** @param  array<string, mixed>  $data */
    private static function page(array $data): View
    {
        $view = view('admin::livewire.settings.data-export', $data);
        $view->title(__('site_export.screen.title'));

        return $view;
    }

    /** @return list<string> the scopes this member may take out, in the order the select has them */
    private function offered(): array
    {
        if ($this->offered === null) {
            $user = Auth::user();
            $this->offered = $user instanceof User ? app(SiteExportAccess::class)->scopes($user) : [];
        }

        return $this->offered;
    }

    /** Why this member may take nothing out (the key of its sentence), or null when they may take something. */
    private function refusal(): ?string
    {
        if ($this->offered() !== []) {
            return null;
        }
        $user = Auth::user();

        return $user instanceof User && Gate::check(SiteExportAccess::PERMISSIONS) && app(SiteExportAccess::class)->limited($user)
            ? 'noperm_limited' : 'noperm_body';
    }

    private static function newest(): ?SiteExport
    {
        return SiteExport::query()->orderByDesc('id')
            ->first(['id', 'site_id', 'ulid', 'scope', 'format', 'status', 'day', 'storage_key', 'counts', 'files', 'error_code', 'requested_at', 'finished_at', 'expires_at']);
    }

    /**
     * How the newest export stands: its state, the sentence that says so, and what the button does
     * (create · download · none). Sets the two selects to what is held, or else to a pair that fits.
     *
     * @return array{state: string, says: string, act: string, ulid: string}
     */
    private function row(?SiteExport $export, SiteTime $time, StartSiteExport $start): array
    {
        if ($export !== null && ($export->isActive() || $export->isDownloadable())) {
            // the selects show what is being made, or what «Tải về» gives
            [$this->scope, $this->format] = [$export->scope, $export->format];
        } else {
            $this->scope = in_array($this->scope, $this->offered(), true) ? $this->scope : $this->offered()[0];
            $this->format = $this->scope === SiteExport::CONTENT ? $this->format : SiteExport::ARCHIVE;
        }
        if ($export === null) {
            return self::state('none', __(self::mailed() ? 'site_export.screen.none' : 'site_export.screen.none_no_mail'), 'create');
        }
        // who may not take it out is not told to download it
        $for = self::others($export, $this->offered()) ? '_other' : '';
        if ($export->isActive()) {
            // between two files the export waits in the queue: with a file done it is being made
            $state = $export->finishedFiles() > 0 ? SiteExport::RUNNING : $export->status;

            return self::state($state, __('site_export.screen.'.$state.$for), 'none');
        }
        if ($export->isDownloadable()) {
            $when = ['made' => self::when($export->finished_at, $time), 'until' => self::when($export->expires_at, $time)];
            if ($export->finishedFiles() > 1) {
                // each file has its own «Tải về»; who sees none of them keeps the row's, with nothing to press (render())
                return self::state('ready', __('site_export.screen.ready_many'.$for, ['count' => self::number($export->finishedFiles()), ...$when]), $for === '' ? 'none' : 'download');
            }

            return self::state('ready', __('site_export.screen.ready'.$for, $when), 'download', $export->ulid);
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

    /**
     * Whether the export, being made or kept, holds what this member may not take out.
     *
     * @param  list<string>  $offered
     */
    private static function others(SiteExport $export, array $offered): bool
    {
        return ($export->isActive() || $export->isDownloadable()) && ! in_array($export->scope, $offered, true);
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
        return SiteExportOutcome::sentence($export->error_code ?? SiteExportOutcome::FAULT, $export->scope ?? SiteExport::CONTENT);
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
