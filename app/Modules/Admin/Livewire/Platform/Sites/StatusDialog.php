<?php

namespace App\Modules\Admin\Livewire\Platform\Sites;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\Sites\SitePermissions;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Billing\Actions\ResumeIdleSite;
use App\Modules\Billing\Actions\SuspendSite;
use App\Modules\Billing\Support\ResumeOutcome;
use App\Modules\Billing\Support\TrialSiteGuard;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * «Tạm ngưng website» and «Mở lại website» (design 04): platform staff suspend open websites, or open suspended
 * ones again, one or several ticked on the list, with one reason kept in the platform's log. One component on the
 * website list and the website page; a page opens it with $dispatch('open-site-status', { mode, ulids }).
 *
 *  - Every method checks platform.sites.manage again, and none answers a support session, which acts as
 *    somebody else. Websites are named by their ulid only, at most MAX at a time.
 *  - Each website is changed on its own, oldest first, in its own short transaction (SuspendSite). Only a website
 *    still in the status the dialog opened on is changed; the others are counted in the message.
 *  - Among websites to open, one paused as a free trial opens by the trial's rules (ResumeIdleSite), which may
 *    keep it paused. Alone it has its own dialog (ReopenDialog), which says why beforehand. A suspended one whose
 *    plan ended meanwhile is held to the same rules (SuspendSite), and is paused when they refuse it. The dialog
 *    says so beforehand when one of its websites is such a one ($byTrial).
 *  - Those that failed stay in the dialog with the reason, for another try; the alert says what became of the
 *    others. At the end, or once the dialog is closed after such a try (dismissed()), the message offers
 *    «Hoàn tác»: exactly the changes made here, each only while nothing changed the website since. None is
 *    offered once a trial was opened, which may have used the trial up.
 *  - However it ends, the page is told (ReopenDialog::CHANGED) and reads its websites again.
 */
class StatusDialog extends Component
{
    use ConsoleOnly;

    public const string SUSPEND = 'suspend';

    public const string RESUME = 'resume';

    /** The most websites one press takes: the list's largest page. */
    public const int MAX = 50;

    /** «suspend» or «resume»; '' while the dialog was not opened. */
    #[Locked]
    public string $mode = '';

    /** @var list<array{ulid: string, name: string, status: string}> the websites still to change, oldest first, with the status the dialog opened on */
    #[Locked]
    public array $sites = [];

    /** Whether one of the websites to open again opened only by the trial's rules when the dialog came up: paused, or its plan ended while suspended. */
    #[Locked]
    public bool $byTrial = false;

    /** The website's name when the dialog was opened for one alone; '' for several. */
    #[Locked]
    public string $name = '';

    /** 'failed' after a try that left the websites in $sites as they were. */
    #[Locked]
    public string $failure = '';

    /** @var list<array{ulid: string, record: string}> the websites changed so far, with the record of each change */
    #[Locked]
    public array $done = [];

    /** How many websites were opened by the trial's rules. */
    #[Locked]
    public int $trials = 0;

    /** How many websites were left as they were: no longer in the status the change starts from. */
    #[Locked]
    public int $changed = 0;

    /** @var list<string> the names of the websites the trial's rules did not let open: each is paused now */
    #[Locked]
    public array $kept = [];

    /** Why the trial's rules did not let the last suspended one open: 'refused', or 'unchecked' when that cannot be told now. */
    #[Locked]
    public string $blocked = '';

    public bool $isOpen = false;

    public string $reason = '';

    /** A submit was tried: a missing reason says so. */
    public bool $tried = false;

    #[Locked]
    public string $toast = '';

    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public int $toastSeq = 0;

    /** @var list<array{ulid: string, record: string}> what «Hoàn tác» of the message shown reverses */
    #[Locked]
    public array $undoable = [];

    /** What that message's change was: suspend or resume. */
    #[Locked]
    public string $undoMode = '';

    #[Locked]
    public string $undoName = '';

    public function boot(): void
    {
        // the console's box only: a website's host never answers it, whoever is signed in there
        abort_unless(AdminPlane::isPlatform(), 404);
        $this->staff();
    }

    /** @param  array<mixed>  $ulids */
    public function open(string $mode, array $ulids): void
    {
        $this->staff();
        $this->resetExcept('toastSeq');
        if (! in_array($mode, [self::SUSPEND, self::RESUME], true)) {
            return;
        }

        $ulids = array_values(array_unique(array_map('strtoupper', array_filter($ulids, static fn (mixed $u): bool => is_string($u) && Str::isUlid($u)))));
        $ulids = array_slice($ulids, 0, self::MAX);
        $found = $ulids === [] ? [] : array_values(Site::query()->whereIn('ulid', $ulids)->orderBy('id')->get(['ulid', 'name', 'status'])
            ->map(static fn (Site $site): array => [
                'ulid' => Cast::string($site->getAttribute('ulid')),
                'name' => Cast::string($site->getAttribute('name')),
                'status' => Cast::string($site->getAttribute('status')),
            ])->all());
        $takes = $mode === self::SUSPEND ? ['active'] : ['suspended', 'paused'];
        $this->mode = $mode;
        $this->name = count($ulids) === 1 ? ($found[0]['name'] ?? '') : '';
        $this->sites = array_values(array_filter($found, static fn (array $site): bool => in_array($site['status'], $takes, true)));
        $this->changed = count($ulids) - count($this->sites);

        if ($this->sites === []) {
            $this->finish($found === [] ? null : $found[0]['status']);

            return;
        }
        if (count($this->sites) === 1 && $this->sites[0]['status'] === 'paused') {
            $ulid = $this->sites[0]['ulid'];
            $this->resetExcept('toastSeq');
            $this->dispatch('open-site-reopen', ulid: $ulid);

            return;
        }
        $this->byTrial = $this->opensByTrial();
        $this->isOpen = true;
    }

    public function submit(): void
    {
        $staff = $this->staff();
        if (! $this->isOpen || $this->sites === []) {
            return;
        }
        $this->tried = true;
        $this->reason = mb_substr($this->reason, 0, ResumeIdleSite::REASON_MAX);
        if (! ResumeIdleSite::saysSomething($this->reason)) {
            $this->js("document.getElementById('wn-status-reason')?.focus()");

            return;
        }

        $ended = $this->ended();
        $failed = [];
        foreach ($this->sites as $site) {
            try {
                $this->changeOne($site, $staff);
            } catch (Throwable $e) {
                report($e);
                $failed[] = $site;
            }
        }
        if ($failed === []) {
            $this->finish($this->name === '' || count($this->done) + $this->trials > 0 ? null : $this->statusOf($this->sites[0]['ulid']));

            return;
        }

        $this->sites = $failed;
        $this->failure = 'failed';
        // the button that was pressed lost the focus while it worked: what went wrong takes it
        $this->js("document.getElementById('wn-status-fail')?.focus()");
        if ($this->ended() > $ended) {
            $this->dispatch(ReopenDialog::CHANGED);
        }
    }

    /**
     * The browser closed the dialog. After a try that failed for some websites only, the message says what became of
     * all of them and offers «Hoàn tác» for those changed. Nothing tried, or every website still waiting for another try: nothing to say.
     */
    public function dismissed(): void
    {
        $this->staff();
        if ($this->failure === '' || $this->ended() === 0) {
            $this->skipRender();

            return;
        }
        $this->finish(null, count($this->sites));
    }

    /** «Hoàn tác» of the message shown: each website it changed goes back, unless it changed since. */
    public function undo(): void
    {
        $staff = $this->staff();
        $undo = $this->undoable;
        $opens = $this->undoMode === self::SUSPEND;
        $name = $this->undoName;
        $this->clearToast();
        if ($undo === []) {
            return;
        }

        $back = $changed = $kept = $failed = 0;
        foreach ($undo as $one) {
            try {
                $id = self::idOf($one['ulid']);
                $undone = $id === null ? null : app(SuspendSite::class)->undo($id, $one['record'], $staff);
                match (true) {
                    $undone === null => $changed++,
                    $undone instanceof ResumeOutcome => $kept++,
                    default => $back++,
                };
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }
        $text = match (true) {
            $back === 0 => self::text('st_undone_none'),
            $name !== '' => self::text($opens ? 'st_undone_open' : 'st_undone_suspended', ['name' => $name]),
            default => self::text($opens ? 'st_undone_open_n' : 'st_undone_suspended_n', ['n' => self::number($back)]),
        };
        $this->say(implode(' ', array_filter([
            $text,
            $changed > 0 ? self::text('st_left_changed', ['n' => self::number($changed)]) : '',
            $kept > 0 ? self::text('st_left_trial', ['n' => self::number($kept)]) : '',
            $failed > 0 ? self::text('st_undo_failed', ['n' => self::number($failed)]) : '',
        ])), $back === 0 || $failed > 0 ? 'error' : 'success');
        $this->dispatch(ReopenDialog::CHANGED);
    }

    /** The message shown goes, its undo with it; an older one's timer changes nothing. */
    public function dismissToast(int $seq): void
    {
        $this->staff();
        if ($seq === $this->toastSeq) {
            $this->clearToast();
        }
    }

    public function render(): View
    {
        return view('admin::livewire.platform.sites.status-dialog');
    }

    /**
     * Changes one website by the rule of the status the dialog opened on, and counts how it ended.
     *
     * @param  array{ulid: string, name: string, status: string}  $site
     *
     * @throws Throwable the website is as it was: it may be tried again
     */
    private function changeOne(array $site, User $staff): void
    {
        $id = self::idOf($site['ulid']);
        if ($id === null) {
            $this->changed++;

            return;
        }
        if ($site['status'] === 'paused') {
            $this->openTrial($site, $id, $staff);

            return;
        }

        $action = app(SuspendSite::class);
        $record = $this->mode === self::SUSPEND ? $action->suspend($id, $staff, $this->reason) : $action->open($id, $staff, $this->reason);
        if ($record === null) {
            $this->changed++;
        } elseif ($record === ResumeOutcome::Opened) {
            $this->trials++;
        } elseif ($record instanceof ResumeOutcome) {
            $this->kept[] = $site['name'];
            $this->blocked = $record === ResumeOutcome::Unchecked ? 'unchecked' : 'refused';
            if ($record === ResumeOutcome::Unchecked) {
                Log::warning('A suspended website was paused, not opened: its trial claim cannot be checked without the claim key', ['site_id' => $id]);
            }
        } else {
            $this->done[] = ['ulid' => $site['ulid'], 'record' => $record];
        }
    }

    /**
     * Opens a paused free trial as its own dialog does; refused, it stays paused.
     *
     * @param  array{ulid: string, name: string, status: string}  $site
     */
    private function openTrial(array $site, int $id, User $staff): void
    {
        $record = null;
        try {
            $outcome = app(ResumeIdleSite::class)->reopenForStaff($id, $staff, $this->reason, $record);
        } catch (Throwable $e) {
            // what follows the commit (the caches, the queue) may fail once the website is open: its record is there
            // then. Without one, somebody else may have changed it meanwhile
            $opened = $record !== null && AuditLog::query()->where('ulid', $record)->exists();
            if (! $opened && $this->statusOf($site['ulid']) === 'paused') {
                throw $e;
            }
            report($e);
            $outcome = $opened ? ResumeOutcome::Opened : ResumeOutcome::NotPaused;
        }
        if ($outcome === ResumeOutcome::Unchecked) {
            // the operator's to set right, as when an owner signs in
            Log::warning('A paused website was not reopened: its trial claim cannot be checked without the claim key', ['site_id' => $id]);
        }
        match ($outcome) {
            ResumeOutcome::Opened => $this->trials++,
            ResumeOutcome::AlreadyOpen, ResumeOutcome::NotPaused => $this->changed++,
            default => $this->kept[] = $site['name'],
        };
    }

    /** How many websites are dealt with so far: changed, opened, refused or left as somebody else changed them. */
    private function ended(): int
    {
        return count($this->done) + $this->trials + $this->changed + count($this->kept);
    }

    /** $byTrial of the websites in $sites. */
    private function opensByTrial(): bool
    {
        if ($this->mode !== self::RESUME) {
            return false;
        }

        return in_array('paused', array_column($this->sites, 'status'), true)
            || app(TrialSiteGuard::class)->judgesAny(array_values(array_map(Cast::int(...), Site::query()->whereIn('ulid', array_column($this->sites, 'ulid'))->pluck('id')->all())));
    }

    /** A live website's number, named by its ulid; null when it is gone. */
    private static function idOf(string $ulid): ?int
    {
        $id = Site::query()->where('ulid', $ulid)->value('id');

        return $id === null ? null : Cast::int($id);
    }

    /** A website's status now; null when it is gone. */
    private function statusOf(string $ulid): ?string
    {
        $status = Site::query()->where('ulid', $ulid)->value('status');

        return $status === null ? null : Cast::string($status);
    }

    /**
     * Closes the dialog, empties it, says how it ended and has the page read its websites again. $status: what
     * the one website asked for is now, when it was not changed (null: it is gone). $failed: how many are left as
     * they were by an error.
     */
    private function finish(?string $status, int $failed = 0): void
    {
        $suspend = $this->mode === self::SUSPEND;
        $made = count($this->done) + $this->trials;
        $undoable = $this->trials === 0 ? $this->done : [];
        $mode = $this->mode;
        $name = $this->name;
        $blocked = $made === 0 && $name !== '' ? $this->blocked : '';
        $text = match (true) {
            $blocked !== '' => self::text($blocked === 'unchecked' ? 'st_resume_unchecked' : 'st_resume_refused', ['name' => $name]),
            $made === 0 && $name !== '' => self::unchanged($suspend, $status, $name),
            $made === 0 && $this->changed + count($this->kept) + $failed < 2 => self::text('notfound_title'),
            $name !== '' => self::text($suspend ? 'st_suspend_done' : 'reopen_done', ['name' => $name]),
            default => implode(' ', array_filter([
                $made === 0
                    ? self::text($suspend ? 'st_suspend_none' : 'st_resume_none')
                    : self::text($suspend ? 'st_suspend_done_n' : 'st_resume_done_n', ['n' => self::number($made)]),
                $this->changed > 0 ? self::text('st_left_changed', ['n' => self::number($this->changed)]) : '',
                $this->kept !== [] ? self::text('st_left_paused', ['n' => self::number(count($this->kept))]) : '',
                $failed > 0 ? self::text('st_undo_failed', ['n' => self::number($failed)]) : '',
            ])),
        };

        $this->resetExcept('toastSeq');
        $this->say($text, match (true) {
            $blocked !== '' || $failed > 0 => 'error',
            default => $made === 0 ? 'info' : 'success',
        });
        $this->undoable = $undoable;
        $this->undoMode = $mode;
        $this->undoName = $name;
        $this->dispatch(ReopenDialog::CHANGED);
    }

    /** What became of the one website that was not changed. */
    private static function unchanged(bool $suspend, ?string $status, string $name): string
    {
        return self::text(match (true) {
            $status === null => 'notfound_title',
            $suspend => $status === 'suspended' ? 'st_suspend_already' : 'st_suspend_not_active',
            default => $status === 'active' ? 'reopen_already' : 'st_resume_not_suspended',
        }, ['name' => $name]);
    }

    private function say(string $text, string $tone): void
    {
        $this->clearToast();
        $this->toast = $text;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }

    private function clearToast(): void
    {
        $this->reset('toast', 'toastTone', 'undoable', 'undoMode', 'undoName');
    }

    /** @param  array<string, string>  $values */
    private static function text(string $key, array $values = []): string
    {
        return Cast::string(__('admin.psites.'.$key, $values));
    }

    private static function number(int $n): string
    {
        return Cast::string(Number::format($n, locale: app()->getLocale()));
    }

    /** The staff member acting: may change websites, and is nobody else's stand-in. */
    private function staff(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(SitePermissions::class)->canManage($user), 403);
        abort_if(app(SupportSession::class)->active(), 403);

        return $user;
    }
}
