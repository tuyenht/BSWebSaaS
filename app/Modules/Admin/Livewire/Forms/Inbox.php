<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Forms;

use App\Modules\Admin\Support\Leads\LeadCsvExport;
use App\Modules\Admin\Support\Leads\LeadExportTicket;
use App\Modules\Admin\Support\Leads\LeadFileRows;
use App\Modules\Admin\Support\Leads\LeadListQuery;
use App\Modules\Admin\Support\Leads\LeadSource;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Cms\Routing\FormPagePaths;
use App\Modules\Forms\Actions\DeleteLeadFile;
use App\Modules\Forms\Actions\EraseLead;
use App\Modules\Forms\Actions\SetFormStatus;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Forms\Support\LeadCounts;
use App\Modules\Forms\Support\LeadRetention;
use App\Modules\Forms\Support\LeadSpamReview;
use App\Modules\Forms\Support\TrialLeadMails;
use App\Modules\Identity\Actions\ConfirmIdentity;
use App\Modules\Identity\Actions\IdentityCheck;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterTake;
use App\Modules\Shared\Support\PlatformBrand;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * "Khách liên hệ" (tenant plane): the site's leads on the left, the one being read on the right
 * (below 940px one at a time, with "Quay lại danh sách"). Status groups, search without
 * diacritics, the forms and time filters, ticking rows for a status change, and every change
 * undone from its message. «Thùng rác» holds the leads moved there (no question asked, «Hoàn tác» on
 * the message) for LeadTrash::DAYS days, last trashed first; «Khôi phục» brings one back as it was.
 *
 * Reads need forms.view, writes forms.manage, both asked on every request (the livewire/update
 * endpoint carries no route middleware); the plan is asked first. Leads are site-scoped by
 * BelongsToSite + RLS and addressed by ulid. A "new" lead turns "read" only when a manager opens
 * it; the lead shown first on a wide screen without being opened stays as it was.
 */
#[Layout('admin::layouts.app')]
final class Inbox extends Component
{
    /** Rows read at first, and on each "Tải thêm". */
    public const int PAGE = 15;

    /** The most rows the list holds at once, and the most rows a tick can hold. */
    public const int MAX_ROWS = 300;

    /** The key the spam not yet looked at is read under, beside the group counts. */
    private const string SPAM_UNREAD = 'spam_unread';

    /** The key the leads held in the last hour are read under, on «Thư rác» only. */
    private const string HELD_HOUR = 'held_hour';

    /** «Tải danh sách về máy»: at most this many files per member per hour. */
    public const int EXPORTS_PER_HOUR = 10;

    #[Url(as: 'status', except: 'all')]
    public string $tab = 'all';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<string> ulids of the forms ticked */
    #[Url(as: 'form', except: [])]
    public array $formF = [];

    #[Url(as: 'when', except: '')]
    public string $when = '';

    #[Url(as: 'from', except: '')]
    public string $from = '';

    #[Url(as: 'to', except: '')]
    public string $to = '';

    /** «Sắp xếp» (LeadListQuery::SORTS); an unknown value in the address reads as the default. */
    #[Url(as: 'sort', except: LeadListQuery::SORT_NEW)]
    public string $sort = LeadListQuery::SORT_NEW;

    /** The lead opened (its ulid); '' = none opened (a wide screen shows the first row). */
    #[Url(as: 'lead', except: '')]
    public string $lead = '';

    /** The lead last drawn on the right, opened or shown first on a wide screen: the only one whose CV can be deleted. */
    #[Locked]
    public string $shown = '';

    /** The cursor of the last row loaded after "Tải thêm" (`created_at|ulid`, or `rank|created_at|ulid` under «Cần xử lý trước»); null = the first page only. */
    #[Locked]
    public ?string $until = null;

    /** @var list<string> ulids of the ticked rows */
    public array $selected = [];

    public string $toastMsg = '';

    public string $toastTone = 'success';

    public int $toastSeq = 0;

    /** @var array{items: array<string, string>, set: string, held?: list<string>}|null what "Hoàn tác" puts back: ulid => the status before; `set` is the status the action gave them (LeadListQuery::TRASH: they went to the Trash); `held` names those that were «Bị giữ lại» */
    #[Locked]
    public ?array $undoOp = null;

    /** The «Xóa theo yêu cầu của khách» question is open (entangled with the dialog). */
    public bool $eraseOpen = false;

    /** @var array{ulid: string, name: string}|null the lead the question names, read when it opened */
    #[Locked]
    public ?array $erasing = null;

    /** «Tải danh sách về máy» is open (entangled with the dialog). */
    public bool $exportOpen = false;

    /** The dialog asks for the authenticator app's code instead of the password. */
    #[Locked]
    public bool $exportByCode = false;

    /** Why the last try opened no file (a wrong password, too many tries…); '' = none. */
    #[Locked]
    public string $exportError = '';

    /** «Thời hạn lưu giữ liên hệ» is open (entangled with the dialog). */
    public bool $retentionOpen = false;

    /** The period picked in it: '12', '24', '36' or 'none' (LeadRetention::key). */
    public string $retentionPick = '24';

    /** Why the last «Lưu thời hạn» saved nothing; '' = none. */
    #[Locked]
    public string $retentionError = '';

    /**
     * «Mới vào» on the rows of «Thư rác» filed after the member's previous look: set when this view
     * first opens the tab (the look it records moves the member's mark to now), then kept while the
     * screen stays open, as board 16 keeps it. $spamSince is that previous look (ISO 8601), null when
     * the member had never opened the tab. $spamNew is how many they had not seen then: at most that
     * many of the newest filed leads are marked, those from ($spamFloorAt, $spamFloorKey) on, by
     * (created_at, ulid); no floor when fewer are filed now.
     */
    #[Locked]
    public bool $spamFresh = false;

    #[Locked]
    public ?string $spamSince = null;

    #[Locked]
    public int $spamNew = 0;

    #[Locked]
    public ?string $spamFloorAt = null;

    #[Locked]
    public ?string $spamFloorKey = null;

    public function boot(): void
    {
        $user = Auth::user();
        abort_unless($user instanceof User && ($user->roles->isNotEmpty() || app(PlatformAccess::class)->isSuperAdmin($user)), 403);
    }

    /** `/admin/forms/{ulid}` opens that lead (the old detail address keeps working). */
    public function mount(?string $ulid = null): void
    {
        if (is_string($ulid) && $ulid !== '') {
            $this->lead = $ulid;
        }
        $this->clean();
        if ($this->lead !== '' && $this->entitled() && Gate::allows('forms.view')) {
            $this->markRead($this->lead);
        }
        // «Thư rác» opened by its address (a reload, a link): the look is recorded on this page load, the
        // one write a GET of this screen makes. Once GET requests read in READ ONLY transactions, this
        // write needs its own transaction.
        if ($this->tab === 'spam') {
            $this->sawSpam();
        }
        // a download that could not start (its pass expired or was already used, or another
        // one is still running) comes back here
        $notice = session('leads.notice');
        if (is_string($notice) && $notice !== '') {
            $this->say($notice, 'error');
        }
    }

    /** A filter changed from the browser: start the list again from its top, with nothing ticked. */
    public function updated(string $property): void
    {
        if ($property === 'when' && $this->when !== LeadListQuery::RANGE) {
            $this->from = $this->to = '';
        }
        if ($property === 'from' || $property === 'to') {
            $this->when = self::dateOr($this->from) !== '' || self::dateOr($this->to) !== '' ? LeadListQuery::RANGE : '';
        }
        if (in_array(explode('.', $property)[0], ['tab', 'search', 'formF', 'when', 'from', 'to', 'sort'], true)) {
            $this->clean();
            $this->until = null;
            $this->selected = [];
        }
        if ($property === 'tab' && $this->tab === 'spam') {
            $this->sawSpam();
        }
    }

    public function openLead(string $ulid): void
    {
        $this->guardRead();
        $this->lead = $ulid;
        $this->markRead($ulid);
    }

    public function closeLead(): void
    {
        $this->guardRead();
        $this->lead = '';
    }

    /** A new order starts the list again from its top; what is ticked stays. */
    public function setSort(string $key): void
    {
        $this->guardRead();
        $this->sort = in_array($key, LeadListQuery::SORTS, true) ? $key : LeadListQuery::SORT_NEW;
        $this->until = null;
    }

    public function loadMore(): void
    {
        $this->guardRead();
        [$forms, $hidden] = $this->knownForms();
        $this->until = $this->listQuery($forms, $hidden)->nextCursor($this->tab, $this->until, self::PAGE, self::PAGE);
    }

    public function removeForm(string $ulid): void
    {
        $this->guardRead();
        $this->formF = array_values(array_diff($this->formF, [$ulid]));
        $this->updated('formF');
    }

    public function resetFilterGroup(string $group): void
    {
        $this->guardRead();
        match ($group) {
            'form' => $this->formF = [],
            'when' => $this->when = $this->from = $this->to = '',
            default => null,
        };
        $this->updated('formF');
    }

    public function clearAllFilters(): void
    {
        $this->guardRead();
        $this->tab = 'all';
        $this->search = '';
        $this->formF = [];
        $this->when = $this->from = $this->to = '';
        $this->updated('formF');
    }

    /**
     * «Bật lại» on the band over the list: the switched-off form takes leads again at once. Asks
     * the leads write permission and then FormPolicy, as the «Biểu mẫu» screen's own switch does.
     */
    public function turnFormOn(string $ulid): void
    {
        $this->guardWrite();
        $form = Form::query()->where('ulid', $ulid)->first();
        if ($form === null || Gate::denies('update', $form)) {
            $this->say(__('form_builder.toast_cannot'), 'error');

            return;
        }
        if (! app(SetFormStatus::class)->handle($form, true)) {
            $this->say(__('form_builder.toast_gone'), 'error');

            return;
        }
        $name = FormDraft::text($form->name, app()->getLocale());
        $this->say(__('leads.form_on_toast', ['name' => $name !== '' ? $name : __('leads.form_untitled')]));
    }

    /**
     * The status of the lead being read (the status buttons, "Là thư rác", "Không phải thư rác", «Đưa vào
     * hộp thư»). Any change ends «Bị giữ lại», and with it the spam flag, which only the hold had set.
     */
    public function setStatus(string $ulid, string $status): void
    {
        $this->guardWrite();
        abort_unless(in_array($status, LeadListQuery::STATUSES, true), 422);
        // locked before it is read: a colleague moving the same lead waits, then reads the status this left
        $lead = LeadListQuery::leads()->where('ulid', $ulid)->select(['id', 'ulid', 'status', 'is_held'])->lockForUpdate()->first();
        if ($lead === null) {
            $this->say(__('leads.gone'), 'error');

            return;
        }
        if ($lead->status === $status) {
            return;
        }
        $before = $lead->status;
        $held = $lead->isHeld();
        app(LeadCounts::class)->idsChanging([(int) $lead->id], $status);
        $lead->forceFill(['status' => $status, 'is_held' => false] + ($held ? ['is_spam' => false] : []))->save();
        $message = match (true) {
            $status === 'spam' => __('leads.toast_spam'),
            $held && $status === 'new' => __('leads.toast_released'),
            $before === 'spam' => __('leads.toast_not_spam'),
            default => __('leads.toast_status', ['status' => __('leads.st_'.$status)]),
        };
        $this->say($message, 'success', ['items' => [$ulid => $before], 'set' => $status, 'held' => $held ? [$ulid] : []]);
    }

    /**
     * «Xóa theo yêu cầu của khách» in the lead's ⋮: the question names the visitor and says the lead
     * goes for good, with no undo, and what the log keeps. LeadPolicy decides who may; support staff
     * signed in for a member never erase a visitor's data on their behalf (the member does it).
     */
    public function askErase(string $ulid): void
    {
        $this->guardWrite();
        app(SupportSession::class)->forbid();
        $lead = LeadListQuery::leads(trashed: null)->where('ulid', $ulid)->select(['id', 'ulid', 'name', 'email', 'phone'])->first();
        if ($lead === null) {
            $this->say(__('leads.gone'), 'error');

            return;
        }
        Gate::authorize('delete', $lead);
        $this->erasing = ['ulid' => $lead->ulid, 'name' => self::who($lead)];
        $this->eraseOpen = true;
    }

    /** The dialog's red button: the lead, and the bell's notices of it, go for good; one audit row says so. */
    public function confirmErase(): void
    {
        $asked = $this->erasing;
        $this->cancelErase();
        $this->guardWrite();
        app(SupportSession::class)->forbid();
        if ($asked === null) {
            return;
        }
        $lead = LeadListQuery::leads(trashed: null)->where('ulid', $asked['ulid'])->select(['id', 'ulid'])->first();
        if ($lead !== null) {
            Gate::authorize('delete', $lead);
        }
        if ($lead === null || ! app(EraseLead::class)->handle($lead->ulid)) {
            $this->say(__('leads.gone'), 'error');

            return;
        }
        $this->selected = array_values(array_diff($this->selected, [$asked['ulid']]));
        if ($this->lead === $asked['ulid']) {
            $this->lead = '';
        }
        $this->say(__('leads.toast_erased'));
    }

    #[Renderless]
    public function cancelErase(): void
    {
        $this->guardRead();
        $this->eraseOpen = false;
        $this->erasing = null;
    }

    /**
     * «Xoá CV» on a file of the lead on the screen, once its row has asked: that CV goes for good, the lead
     * and its other files stay. Only a CV with a keeping period, of the lead being shown; LeadPolicy
     * decides who may, support staff signed in for a member never do it. A CV already deleted, or whose
     * period has ended, is said to be gone. The page puts the focus back on the files either way.
     */
    public function deleteFile(string $ulid): void
    {
        $this->guardWrite();
        app(SupportSession::class)->forbid();
        $lead = $this->shown === '' ? null : LeadListQuery::leads(trashed: null)->where('ulid', $this->shown)->select(['id', 'ulid'])->first();
        if ($lead !== null) {
            Gate::authorize('delete', $lead);
        }
        $file = $lead === null || ! Str::isUlid($ulid) ? null
            : $lead->files()->where('ulid', strtoupper($ulid))->whereNotNull('delete_after')->first(['id', 'ulid', 'original_name']);
        if ($file !== null && app(DeleteLeadFile::class)->handle($file->ulid)) {
            $this->say(__('leads.toast_file_deleted', ['name' => $file->original_name]));
        } else {
            $this->say(__('leads.file_gone'), 'error');
        }
        $this->dispatch('kl-file-gone');
    }

    /**
     * «Chuyển vào Thùng rác» in the lead's ⋮: no question, the message offers «Hoàn tác» (10 s). The
     * lead keeps its status, so «Khôi phục» and «Hoàn tác» put it back exactly as it was. LeadPolicy
     * decides who may; one audit row says a lead went there, never who the visitor was. Support
     * staff signed in for a member never do it: the Trash is emptied for good after its days.
     */
    public function moveToTrash(string $ulid): void
    {
        $this->guardWrite();
        app(SupportSession::class)->forbid();
        $lead = LeadListQuery::leads()->where('ulid', $ulid)->select(['id', 'ulid', 'form_id', 'status'])->lockForUpdate()->first();
        if ($lead === null) {
            $this->say(__('leads.gone'), 'error');

            return;
        }
        Gate::authorize('trash', $lead);
        FormSubmission::query()->whereKey($lead->id)->update(['deleted_at' => now(), 'updated_at' => now()]);
        $this->auditTrash('forms.lead.trashed', $lead);
        $this->selected = array_values(array_diff($this->selected, [$lead->ulid]));
        if ($this->lead === $lead->ulid) {
            $this->lead = '';
        }
        $this->say(__('leads.toast_trashed'), 'success', ['items' => [$lead->ulid => $lead->status], 'set' => LeadListQuery::TRASH]);
    }

    /** «Khôi phục» on a lead in the Trash: it goes back to its group, with the status it had. */
    public function restoreLead(string $ulid): void
    {
        $this->guardWrite();
        $lead = LeadListQuery::leads(trashed: true)->where('ulid', $ulid)->select(['id', 'ulid', 'form_id', 'status'])->lockForUpdate()->first();
        if ($lead === null) {
            $this->say(__('leads.gone'), 'error');

            return;
        }
        Gate::authorize('restore', $lead);
        FormSubmission::query()->whereKey($lead->id)->update(['deleted_at' => null, 'updated_at' => now()]);
        $this->auditTrash('forms.lead.restored', $lead);
        if ($this->lead === $lead->ulid) {
            $this->lead = '';
        }
        $this->say(__('leads.toast_restored'));
    }

    /**
     * «Tải danh sách về máy» in the screen's ⋮: the leads the list shows now (its group, search,
     * forms and time) as a file. A file of visitors' personal data, so only a member who manages
     * leads, never support staff signed in for a member, and only after typing their password (or
     * their authenticator code) again.
     */
    public function openExport(): void
    {
        $this->guardWrite();
        app(SupportSession::class)->forbid();
        $this->clean();
        if ($this->tab === LeadListQuery::TRASH) {
            // the file never holds the Trash: the screen offers no download there
            return;
        }
        $this->exportByCode = false;
        $this->exportError = '';
        $this->exportOpen = true;
    }

    /** «Dùng mã xác thực 2 lớp thay mật khẩu» / «Dùng mật khẩu»: the code only when the member has the app set up. */
    public function useExportCode(bool $code): void
    {
        $this->guardWrite();
        $this->exportByCode = $code && $this->actingUser()->two_factor_confirmed_at !== null;
        $this->exportError = '';
    }

    #[Renderless]
    public function cancelExport(): void
    {
        $this->guardWrite();
        $this->exportOpen = false;
        $this->exportByCode = false;
        $this->exportError = '';
    }

    /**
     * «Tải tệp về máy (N)»: the password or code is checked (ConfirmIdentity: its own limit on wrong
     * tries), then a one-time pass for this member, this website and the filter shown now is issued,
     * and the browser is sent to the download (LeadExportController), which writes the audit row. The
     * secret is an argument, never a property: it is not kept in the page between requests.
     */
    public function confirmExport(string $secret): void
    {
        $this->guardWrite();
        app(SupportSession::class)->forbid();
        $this->clean();
        if (! $this->exportOpen || $this->tab === LeadListQuery::TRASH) {
            return;
        }
        $user = $this->actingUser();
        $limit = 'lead-export:'.$user->id;
        $full = static fn (): string => __('leads.export_limit', ['max' => self::EXPORTS_PER_HOUR, 'minutes' => (int) ceil(max(1, RateLimiter::availableIn($limit)) / 60)]);
        if (RateLimiter::tooManyAttempts($limit, self::EXPORTS_PER_HOUR)) {
            $this->exportError = $full();

            return;
        }
        $confirm = app(ConfirmIdentity::class);
        $check = $this->exportByCode ? $confirm->code($user, $secret) : $confirm->password($user, $secret);
        if (! $check->confirmed()) {
            $this->exportError = match ($check) {
                IdentityCheck::Throttled => __('leads.export_throttled', ['seconds' => $confirm->retryIn($user)]),
                IdentityCheck::NoPassword => __('leads.export_no_password'),
                IdentityCheck::NoTwoFactor => __('leads.export_no_code'),
                IdentityCheck::Missing => $this->exportByCode ? __('leads.export_code_format') : __('leads.export_pw_required'),
                default => $this->exportByCode ? __('leads.export_code_wrong') : __('leads.export_pw_wrong'),
            };

            return;
        }
        if (! LimiterTake::one($limit, self::EXPORTS_PER_HOUR, 3600)) {
            $this->exportError = $full(); // another press at the same moment took the hour's last one

            return;
        }

        [$forms, $hidden] = $this->knownForms();
        $count = $this->listQuery($forms, $hidden)->tabCounts()[$this->tab] ?? 0;
        $token = LeadExportTicket::issue($user, app(CurrentSite::class)->id(), [
            'tab' => $this->tab, 'search' => trim($this->search), 'forms' => $this->formF,
            'when' => $this->when, 'from' => $this->from, 'to' => $this->to,
        ]);
        $this->exportOpen = false;
        $this->exportByCode = false;
        $this->exportError = '';
        $this->dispatch('leads-export-ready', url: route('admin.forms.export', ['token' => $token], false));
        $this->say(__('leads.export_done', [
            'file' => LeadCsvExport::fileName(app(SiteTime::class)),
            'count' => $count > LeadListQuery::CAP ? Cast::string(__('catalog.count_over')) : Cast::string(Number::format($count, locale: app()->getLocale())),
        ]));
    }

    /**
     * «Thời hạn lưu giữ liên hệ» in the screen's ⋮, for a member who manages leads: the dialog opens on
     * the period saved (24 months when never set).
     */
    public function openRetention(): void
    {
        $this->guardWrite();
        $this->retentionPick = LeadRetention::key(LeadRetention::current()['months']);
        $this->retentionError = '';
        $this->retentionOpen = true;
    }

    #[Renderless]
    public function cancelRetention(): void
    {
        $this->guardWrite();
        $this->retentionOpen = false;
        $this->retentionError = '';
    }

    /**
     * «Lưu thời hạn»: the period picked is saved for the website (LeadRetention); a shorter one
     * deletes nothing before LeadRetention::WAIT_DAYS. Support staff signed in for a member never
     * shorten it: older leads would be deleted for good, a delayed erase. A change is audited with
     * the months before and after, nothing else. Read and written under the row's lock, so two tabs
     * saving at once never lose the wait.
     */
    public function saveRetention(): void
    {
        $this->guardWrite();
        $to = LeadRetention::fromKey($this->retentionPick);
        if ($to === false) {
            $this->retentionError = __('leads.ret_invalid');

            return;
        }
        $support = app(SupportSession::class)->active();
        $save = fn (): string => DB::transaction(function () use ($to, $support): string {
            $row = SiteSetting::query()->where('group_name', LeadRetention::GROUP)->where('key', LeadRetention::KEY)->lockForUpdate()->first();
            $setting = LeadRetention::shape($row?->value);
            $from = $setting['valid'] ? $setting['months'] : null;
            if ($support && LeadRetention::shorter($to, $from)) {
                return 'support';
            }
            if ($setting['valid'] && $to === $from) {
                return 'same';
            }
            $value = LeadRetention::next($setting, $to, CarbonImmutable::now());
            SiteSetting::query()->updateOrCreate(['group_name' => LeadRetention::GROUP, 'key' => LeadRetention::KEY], ['value' => $value]);
            Audit::record('forms.leads.retention_changed', ['meta' => ['from' => $from, 'to' => $to, 'waits' => $value['shortened_at'] !== null]]);

            return 'saved';
        });
        try {
            $outcome = $save();
        } catch (UniqueConstraintViolationException) {
            // a first save from another tab inserted the row between the read and the write: read it again
            $outcome = $save();
        }
        if ($outcome === 'support') {
            $this->retentionError = __('leads.ret_support');

            return;
        }
        $this->retentionOpen = false;
        $this->retentionError = '';
        $this->say($to === null ? __('leads.ret_saved_none') : __('leads.ret_saved', ['months' => $to]));
    }

    /**
     * The check boxes: a row's box and "Chọn tất cả" send the ulids they stand for. All of them
     * already ticked → they are unticked, else they are added. Nothing is trusted until an action
     * looks the leads up again.
     *
     * @param  list<string>  $ulids
     */
    public function toggleSelect(array $ulids): void
    {
        $this->guardWrite();
        $ulids = array_slice(array_values(array_unique(array_filter($ulids, 'is_string'))), 0, self::MAX_ROWS);
        $allIn = $ulids !== [] && array_diff($ulids, $this->selected) === [];
        $next = $allIn ? array_diff($this->selected, $ulids) : [...$this->selected, ...$ulids];
        $this->selected = array_slice(array_values(array_unique($next)), 0, self::MAX_ROWS);
    }

    public function clearSelection(): void
    {
        $this->guardRead();
        $this->selected = [];
    }

    /** "Đã xem (N)": the ticked leads that are new or done. */
    public function bulkRead(): void
    {
        $this->bulk('read', ['new', 'archived'], 'leads.bulk_done_read');
    }

    /** "Đã xử lý (N)": the ticked leads that are new or read. */
    public function bulkDone(): void
    {
        $this->bulk('archived', ['new', 'read'], 'leads.bulk_done_archived');
    }

    /** "Là thư rác (N)": the ticked leads that are not spam yet. */
    public function bulkSpam(): void
    {
        $this->bulk('spam', ['new', 'read', 'archived'], 'leads.bulk_done_spam');
    }

    /** "Hoàn tác": each lead goes back to the status it had («Bị giữ lại» included), looked up again in this website. */
    public function undoLast(): void
    {
        $op = $this->undoOp;
        $this->undoOp = null;
        $this->toastMsg = '';
        if ($op === null) {
            return;
        }
        $this->guardWrite();
        if ($op['set'] === LeadListQuery::TRASH) {
            $this->untrash(array_map(strval(...), array_keys(array_slice($op['items'], 0, self::MAX_ROWS, true))));

            return;
        }
        $held = array_flip($op['held'] ?? []);
        $groups = [];
        foreach (array_slice($op['items'], 0, self::MAX_ROWS, true) as $ulid => $status) {
            if (in_array($status, LeadListQuery::STATUSES, true)) {
                $wasHeld = $status === 'spam' && isset($held[$ulid]);
                $groups[$status.($wasHeld ? '+held' : '')] ??= ['status' => $status, 'held' => $wasHeld, 'ulids' => []];
                $groups[$status.($wasHeld ? '+held' : '')]['ulids'][] = (string) $ulid;
            }
        }
        $back = 0;
        $asked = 0;
        foreach ($groups as ['status' => $status, 'held' => $wasHeld, 'ulids' => $ulids]) {
            $asked += count($ulids);
            // only a lead still in the state the action gave it (never a held one: an action ends the hold;
            // no spam flag on one it took out of the hold): one a colleague changed since stays.
            // Locked in id order before they are counted, so a colleague's undo of the same leads waits
            // and then finds them moved.
            $ids = array_values(LeadListQuery::leads()->whereIn('ulid', $ulids)->where('status', $op['set'])
                ->where('is_held', false)->when($wasHeld, fn ($leads) => $leads->where('is_spam', false))
                ->orderBy('id')->lockForUpdate()->pluck('id')
                ->map(static fn (mixed $id): int => Cast::int($id))->all());
            if ($ids === []) {
                continue;
            }
            app(LeadCounts::class)->idsChanging($ids, $status);
            $back += FormSubmission::query()->whereIn('id', $ids)
                ->update(['status' => $status, 'updated_at' => now()] + ($wasHeld ? ['is_spam' => true, 'is_held' => true] : []));
        }
        if ($asked === 0) {
            return;
        }
        if ($back === 0) {
            $this->say(__('leads.undo_changed'), 'error');
        } elseif ($back < $asked) {
            $this->say(__('leads.undo_partial', ['count' => $back, 'left' => $asked - $back]));
        } else {
            $this->say(__('leads.toast_undone'));
        }
    }

    /**
     * «Hoàn tác» after «Chuyển vào Thùng rác»: the leads still in the Trash come back (one a colleague
     * restored or erased since is left as it is).
     *
     * @param  list<string>  $ulids
     */
    private function untrash(array $ulids): void
    {
        if ($ulids === []) {
            return;
        }
        $leads = LeadListQuery::leads(trashed: true)->whereIn('ulid', $ulids)->select(['id', 'ulid', 'form_id', 'status'])
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($leads as $lead) {
            Gate::authorize('restore', $lead);
        }
        if ($leads->isNotEmpty()) {
            FormSubmission::query()->whereIn('id', $leads->pluck('id')->all())->update(['deleted_at' => null, 'updated_at' => now()]);
            foreach ($leads as $lead) {
                $this->auditTrash('forms.lead.restored', $lead);
            }
        }
        $back = $leads->count();
        if ($back === 0) {
            $this->say(__('leads.undo_changed'), 'error');
        } elseif ($back < count($ulids)) {
            $this->say(__('leads.undo_partial', ['count' => $back, 'left' => count($ulids) - $back]));
        } else {
            $this->say(__('leads.toast_undone'));
        }
    }

    /** One audit row for a move into or out of the Trash: the lead's form key, nothing of the visitor. */
    private function auditTrash(string $action, FormSubmission $lead): void
    {
        Audit::record($action, [
            'auditable_type' => FormSubmission::class,
            'auditable_id' => $lead->id,
            'meta' => ['form' => Cast::string(Form::query()->withoutGlobalScope(Form::NOT_DELETING)->whereKey($lead->form_id)->value('key'))],
        ]);
    }

    /** Close the message the member (or its timer) names; a newer message stays. */
    public function closeToast(int $seq): void
    {
        $this->guardRead();
        if ($seq === $this->toastSeq) {
            $this->toastMsg = '';
            $this->undoOp = null;
        }
    }

    public function render(): View
    {
        // The plan first, then the permission: either card, and no lead is read.
        if (! $this->entitled()) {
            return $this->titled(view('admin::livewire.forms.plan', ['supportMail' => $this->supportMail()]));
        }
        if (! Gate::allows('forms.view')) {
            return $this->titled(view('admin::livewire.forms.noperm', ['role' => RoleLabel::topOf($this->actingUser()), 'viewRoles' => $this->viewRoles()]));
        }

        $this->clean();
        $siteTime = app(SiteTime::class);
        $canManage = Gate::allows('forms.manage');

        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable for the page
            $read = DB::transaction(function () use ($canManage): array {
                [$forms, $hidden] = $this->knownForms();
                $list = $this->listQuery($forms, $hidden);
                $trialMails = app(TrialLeadMails::class);
                [$capSql, $trialSql] = $trialMails->noticeExpressions();
                // read with the group counts, in their statement: «Thư rác chưa xem lại» (the website's running
                // number less this member's mark, at most the leads filed there that sit in «Thư rác» now, with how
                // many of them are held), on «Thư rác» how many of the last hour's leads are held,
                // and the trial strip's cap, whether the website is on the trial and the platform's upgrade
                // invitation (a website off the trial or without a cap costs no further query)
                $leads = fn () => LeadListQuery::leads($hidden);
                [$counts, $also] = $list->tabCountsAnd(($this->tab === 'spam' ? [self::HELD_HOUR => LeadSpamReview::heldLastHourSql($leads())] : []) + [
                    self::SPAM_UNREAD => app(LeadSpamReview::class)->unreadSql(Cast::int($this->actingUser()->getKey()), $leads()),
                    'trial_cap' => $capSql,
                    'on_trial' => $trialSql,
                    'upsell' => UpgradeInvitation::expression(),
                ]);
                $unread = LeadSpamReview::unreadOf($also[self::SPAM_UNREAD] ?? null);
                $rows = $list->rows($this->tab, $this->until, self::PAGE, self::MAX_ROWS);
                $open = $this->lead !== '' ? ($rows->firstWhere('ulid', $this->lead) ?? $this->findLead($this->lead, $hidden)) : $rows->first();
                // the lead's «Tệp đính kèm», in the order they came: one read, none when its row
                // already counted no file
                $open?->setRelation('files', $open->getAttribute('files_count') === 0
                    ? new Collection
                    : $open->files()->select(['id', 'ulid', 'form_submission_id', 'field_key', 'original_name', 'size_bytes', 'status', 'keep_months', 'delete_after'])->get());
                // «Khách đến từ đâu» of the lead shown: one statement, none when no lead is
                $source = $open !== null ? (LeadSource::of([Cast::int($open->getKey())])[Cast::int($open->getKey())] ?? null) : null;
                $formIds = array_values($forms->pluck('id')->map(fn (mixed $id): int => Cast::int($id))->all());
                $any = $counts['all'] + $counts['spam'] + $counts[LeadListQuery::TRASH] > 0 || $this->filtering() || $this->leadsExist($hidden);

                return [
                    'forms' => $forms,
                    'counts' => $counts,
                    'rows' => $rows,
                    'open' => $open,
                    'source' => $source,
                    'formCounts' => $list->formCounts($this->tab, $formIds, $counts[$this->tab] ?? 0),
                    'whenCounts' => $list->whenCounts($this->tab),
                    'total' => $this->filtering() ? $list->total($this->tab) : null,
                    // the ticked leads still in what is shown, with their status (the bar's counts)
                    'picked' => $canManage && $this->selected !== [] && $this->tab !== LeadListQuery::TRASH ? $this->pickedStatuses($list) : [],
                    'any' => $any,
                    // «Xem trang Liên hệ» on the empty card: a page visitors open the contact form on
                    'contactPage' => $any ? null : $this->contactPage($forms),
                    'spamUnread' => $unread['n'],
                    'spamUnreadHeld' => $unread['held'],
                    'heldHour' => Cast::int($also[self::HELD_HOUR] ?? 0),
                    // its counts stop at the cap (TrialLeadMails::received), so a render reads at most twice the cap's rows
                    'trialMail' => $this->trialMail($trialMails->noticeFrom($also['trial_cap'] ?? null, $also['on_trial'] ?? null), UpgradeInvitation::isOnFrom($also['upsell'] ?? null)),
                ];
            });
        } catch (QueryException $e) {
            report($e);
            $read = ['forms' => new Collection, 'counts' => array_fill_keys([...LeadListQuery::TABS, LeadListQuery::TRASH], 0), 'rows' => new Collection, 'open' => null, 'source' => null,
                'formCounts' => null, 'whenCounts' => [], 'total' => null, 'picked' => [], 'any' => true, 'contactPage' => null, 'spamUnread' => 0, 'spamUnreadHeld' => 0, 'heldHour' => 0, 'trialMail' => null, 'failed' => true];
        }

        $this->selected = array_keys($read['picked']);
        $this->shown = Cast::string($read['open']?->ulid);
        /** @var Form|null $openForm */
        $openForm = $read['open'] !== null ? $read['forms']->firstWhere('id', $read['open']->form_id) : null;

        return $this->titled(view('admin::livewire.forms.inbox', [
            'forms' => $read['forms'],
            'counts' => $read['counts'],
            'rows' => $read['rows'],
            'open' => $read['open'],
            'openForm' => $openForm,
            'source' => $read['source'],
            'opened' => $this->lead !== '' && $read['open'] !== null,
            'formCounts' => $read['formCounts'],
            'whenCounts' => $read['whenCounts'],
            'total' => $read['total'],
            'picked' => $read['picked'],
            'empty' => ! $read['any'],
            'contactPage' => $read['contactPage'],
            'trialMail' => $read['trialMail'],
            'failed' => $read['failed'] ?? false,
            'canManage' => $canManage,
            'support' => app(SupportSession::class)->active(),
            'files' => $read['open'] !== null ? LeadFileRows::of($read['open']->files, $openForm, app()->getLocale()) : [],
            // «Tải về» for a member given forms.files (a lead in the trash: who may also manage leads)
            'canFiles' => $read['open'] !== null && Gate::allows('downloadFile', $read['open']),
            // «Xoá» on a CV: who may erase the lead for good, never support staff signed in for a member
            'canDeleteFile' => $read['open'] !== null && ! app(SupportSession::class)->active() && Gate::allows('delete', $read['open']),
            'offForms' => $this->offForms($read['forms']),
            'filterCount' => count($this->formF) + ($this->when !== '' ? 1 : 0),
            'siteTime' => $siteTime,
            'cap' => LeadListQuery::CAP,
            'canCode' => $canManage && $this->actingUser()->two_factor_confirmed_at !== null,
            'inTrash' => $this->tab === LeadListQuery::TRASH,
            'spamUnread' => $read['spamUnread'],
            'spamUnreadHeld' => $read['spamUnreadHeld'],
            'heldHour' => $read['heldHour'],
            // «Mới vào»: only on «Thư rác», after this screen opened it
            'isFresh' => $this->freshSpam(),
        ]));
    }

    /**
     * @param  array<int, string>  $from  the statuses this action changes
     */
    private function bulk(string $to, array $from, string $doneKey): void
    {
        $this->guardWrite();
        $targets = LeadListQuery::leads()->whereIn('ulid', array_slice($this->selected, 0, self::MAX_ROWS))
            ->whereIn('status', $from)->select(['id', 'ulid', 'status'])->orderBy('id')->lockForUpdate()->get();
        if ($targets->isEmpty()) {
            return;
        }
        $undo = [];
        foreach ($targets as $lead) {
            $undo[$lead->ulid] = $lead->status;
        }
        app(LeadCounts::class)->idsChanging(array_values($targets->map(fn (FormSubmission $lead): int => (int) $lead->id)->all()), $to);
        FormSubmission::query()->whereIn('id', $targets->pluck('id')->all())
            ->update(['status' => $to, 'is_spam' => DB::raw('is_spam AND NOT is_held'), 'is_held' => false, 'updated_at' => now()]);
        $this->selected = [];
        $this->say(__($doneKey, ['count' => count($undo)]), 'success', ['items' => $undo, 'set' => $to]);
    }

    /**
     * The member opened «Thư rác»: what was filed there so far counts as seen (the count and the
     * band go), and the first time on this screen the previous look is kept for «Mới vào». Anyone
     * who may read leads, for themselves; nothing for a member without the plan or the permission.
     */
    private function sawSpam(): void
    {
        if (! $this->entitled() || ! Gate::allows('forms.view')) {
            return;
        }
        $before = app(LeadSpamReview::class)->markSeen(Cast::int($this->actingUser()->getKey()), LeadListQuery::leads());
        if (! $this->spamFresh) {
            $this->spamFresh = true;
            $this->spamSince = $before['at']?->format('Y-m-d\TH:i:s.uP');
            $this->spamNew = $before['waiting'];
            $this->spamFloorAt = $before['floor'] !== null ? $before['floor']['at']->format('Y-m-d\TH:i:s.uP') : null;
            $this->spamFloorKey = $before['floor'] !== null ? $before['floor']['ulid'] : null;
        }
    }

    /**
     * Whether a row reads «Mới vào»: on «Thư rác» after this screen opened it, a lead filed there on arrival,
     * from the previous look on and among the newest the member had not seen. Times compare from the
     * start of their second: a lead's time is kept to the second, so one filed in the same second as
     * the previous look is marked rather than missed.
     *
     * @return \Closure(FormSubmission): bool
     */
    private function freshSpam(): \Closure
    {
        $on = $this->spamFresh && $this->spamNew > 0 && $this->tab === 'spam';
        $since = $this->spamSince !== null ? CarbonImmutable::parse($this->spamSince)->startOfSecond() : null;
        $floor = $this->spamFloorAt !== null ? CarbonImmutable::parse($this->spamFloorAt)->startOfSecond() : null;
        $floorKey = $this->spamFloorKey ?? '';

        return static function (FormSubmission $lead) use ($on, $since, $floor, $floorKey): bool {
            $at = $lead->created_at;
            if (! $on || $lead->deleted_at !== null || $at === null || ! LeadSpamReview::filedForReview($lead)) {
                return false;
            }
            if ($since !== null && $at->lessThan($since)) {
                return false;
            }

            return $floor === null || $at->greaterThan($floor) || ($at->equalTo($floor) && strcmp($lead->ulid, $floorKey) >= 0);
        };
    }

    /** A manager opening a new lead has read it; anyone else leaves it as it was. */
    private function markRead(string $ulid): void
    {
        if (! Gate::allows('forms.manage')) {
            return;
        }
        LeadListQuery::leads()->where('ulid', $ulid)->where('status', 'new')->update(['status' => 'read', 'updated_at' => now()]);
    }

    /**
     * The lead the address names, among those the group shows: the Trash's in the Trash, the kept
     * ones elsewhere (a bell's link to a lead moved to the Trash finds nothing).
     *
     * @param  list<int>  $hidden  the site's forms being deleted
     */
    private function findLead(string $ulid, array $hidden): ?FormSubmission
    {
        return LeadListQuery::leads($hidden, $this->tab === LeadListQuery::TRASH)->where('ulid', $ulid)
            ->select(LeadListQuery::ROW_COLUMNS)
            ->first();
    }

    /** @return array{0: Collection<int, Form>, 1: list<int>} */
    private function knownForms(): array
    {
        return LeadListQuery::knownForms();
    }

    /**
     * @param  Collection<int, Form>  $forms
     * @param  list<int>  $hidden  the site's forms being deleted
     */
    private function listQuery(Collection $forms, array $hidden): LeadListQuery
    {
        return LeadListQuery::of($this->search, $this->formF, $this->when, self::dateOr($this->from), self::dateOr($this->to), $forms, $hidden, app(SiteTime::class), $this->sort);
    }

    /**
     * The ticked leads that are still in what the screen shows: ulid => status.
     *
     * @return array<string, string>
     */
    private function pickedStatuses(LeadListQuery $list): array
    {
        $rows = LeadListQuery::inTab($list->base(), $this->tab)->whereIn('ulid', $this->selected)
            ->select(['ulid', 'status'])->limit(self::MAX_ROWS)->get();
        $out = [];
        foreach ($rows as $row) {
            $out[$row->ulid] = $row->status;
        }

        return $out;
    }

    private function filtering(): bool
    {
        return trim($this->search) !== '' || $this->formF !== [] || $this->when !== '';
    }

    /**
     * Whether the site has any lead at all (asked only when the groups under the filters are all empty).
     *
     * @param  list<int>  $hidden  the site's forms being deleted
     */
    private function leadsExist(array $hidden): bool
    {
        return LeadListQuery::leads($hidden)->toBase()->limit(1)->exists();
    }

    /**
     * The roles of this site that can read leads, as people read them (the no-permission card).
     *
     * @return list<string>
     */
    private function viewRoles(): array
    {
        $roles = Role::query()->where('site_id', app(CurrentSite::class)->id())
            ->where(fn ($q) => $q->where('name', 'owner')->orWhereHas('permissions', fn ($p) => $p->where('name', 'forms.view')))
            ->select(['id', 'name', 'is_system', 'level'])->orderByDesc('level')->limit(20)->get();

        return array_values($roles->map(fn (Role $role): string => RoleLabel::for($role))->all());
    }

    /** Keep only values the screen knows: a pasted address with anything else falls back to the default. */
    private function clean(): void
    {
        if (! in_array($this->tab, [...LeadListQuery::TABS, LeadListQuery::TRASH], true)) {
            $this->tab = 'all';
        }
        $this->search = mb_substr($this->search, 0, 100);
        $this->formF = array_slice(array_values(array_unique(array_filter($this->formF, fn (mixed $v): bool => preg_match('/^[0-9A-Za-z]{26}$/', Cast::string($v)) === 1))), 0, 50);
        if (! in_array($this->sort, LeadListQuery::SORTS, true)) {
            $this->sort = LeadListQuery::SORT_NEW;
        }
        if (! in_array($this->when, [...LeadListQuery::WHEN, LeadListQuery::RANGE], true)) {
            $this->when = '';
        }
        $this->from = self::dateOr($this->from);
        $this->to = self::dateOr($this->to);
        if ($this->when === LeadListQuery::RANGE && $this->from === '' && $this->to === '') {
            $this->when = '';
        }
        if (preg_match('/^[0-9A-Za-z]{26}$/', $this->lead) !== 1) {
            $this->lead = '';
        }
        $this->selected = array_slice(array_values(array_filter($this->selected, 'is_string')), 0, self::MAX_ROWS);
    }

    /** How a lead is named to the member: the visitor's name, else the phone, else the email they left. */
    private static function who(FormSubmission $lead): string
    {
        foreach ([$lead->name, $lead->phone, $lead->email] as $value) {
            if (Cast::string($value) !== '') {
                return Cast::string($value);
            }
        }

        return __('leads.no_name');
    }

    private static function dateOr(string $value): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
    }

    /**
     * @param  array{items: array<string, string>, set: string, held?: list<string>}|null  $undo
     */
    private function say(string $message, string $tone = 'success', ?array $undo = null): void
    {
        $this->toastMsg = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
        $this->undoOp = $undo;
    }

    private function guardRead(): void
    {
        abort_unless($this->entitled(), 403);
        abort_unless(Gate::allows('forms.view'), 403);
    }

    /** A write from the browser: refused unless the plan has the module and the member manages leads. */
    private function guardWrite(): void
    {
        abort_unless($this->entitled(), 403);
        abort_unless(Gate::allows('forms.manage'), 403);
    }

    /**
     * The public address of one page a visitor sees the website's own contact form on (the site's
     * default language first), or null while no such page is open to visitors.
     *
     * @param  Collection<int, Form>  $forms
     */
    private function contactPage(Collection $forms): ?string
    {
        $contact = $forms->first(fn (Form $form): bool => $form->isSystem());
        if ($contact === null) {
            return null;
        }
        $id = Cast::int($contact->id);

        return app(FormPagePaths::class)->of([$id], app(SiteLocale::class)->default())[$id] ?? null;
    }

    /**
     * The band over the list speaks of the website's own contact form only, whatever the form
     * filter holds: when it is switched off, most leads stop.
     *
     * @param  Collection<int, Form>  $forms
     * @return Collection<int, Form>
     */
    private function offForms(Collection $forms): Collection
    {
        return $forms->filter(fn (Form $form): bool => $form->status === 'disabled' && $form->isSystem())->values();
    }

    /** Whether this site's plan includes "Khách liên hệ" (read once per request). */
    private function entitled(): bool
    {
        return in_array('contacts', app(Entitlement::class)->entitledModuleKeys(), true);
    }

    private function titled(View $view): View
    {
        $view->title(__('leads.title'));

        return $view;
    }

    /**
     * Board 16's trial strip: on the free trial, which caps the month's lead emails (50), «Sắp hết» from 90% of
     * the cap (45 of 50) and «Đã hết» once the next lead would go without its email; null below that, off the
     * trial and on every plan without a cap. $month is TrialLeadMails::noticeFrom(), counted as the lead email
     * itself counts. While the platform invites upgrades ($upsell), who handles the website's payments gets «Xem gói
     * nâng cấp» as the page's locked card offers it (UpgradeInvitation::mayTake(), and way() for where it leads: no
     * way, no button), and any other member a line saying whom to ask. With the invitation off, neither.
     *
     * @param  array{used: int, cap: int, from: CarbonImmutable, until: CarbonImmutable}|null  $month
     * @return array{out: bool, used: int, cap: int, left: int, month: int, monthName: string, next: string, ask: bool, upgrade: bool}|null
     */
    private function trialMail(?array $month, bool $upsell): ?array
    {
        if ($month === null) {
            return null;
        }
        ['used' => $used, 'cap' => $cap] = $month;
        $out = $used >= $cap;
        if (! $out && $used * 10 < $cap * 9) {
            return null;
        }
        $named = $month['from']->locale(app()->getLocale());
        $until = $month['until']->locale(app()->getLocale());
        $offer = $upsell && UpgradeInvitation::mayTake();

        return [
            'out' => $out,
            'used' => $used,
            'cap' => $cap,
            'left' => max(0, $cap - $used),
            'month' => $month['from']->month,
            'monthName' => $named instanceof CarbonImmutable ? $named->isoFormat('MMMM') : (string) $month['from']->month,
            // day and month only, in the reader's language's own order (leads.trial_date_format): the day is always
            // the first of next month, so the year adds nothing
            'next' => $until instanceof CarbonImmutable ? $until->isoFormat(__('leads.trial_date_format')) : $month['until']->format('d/m'),
            'ask' => $upsell && ! $offer,
            'upgrade' => $offer && UpgradeInvitation::way()['href'] !== '',
        ];
    }

    /** Where a website writes for a higher plan: the support mailbox, else the platform's sender address. */
    private function supportMail(): string
    {
        return app(PlatformBrand::class)->supportEmail();
    }

    private function actingUser(): User
    {
        $user = Auth::user();
        assert($user instanceof User);

        return $user;
    }
}
