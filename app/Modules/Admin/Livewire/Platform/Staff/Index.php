<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Staff;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Support\Staff\PlatformStaffDirectory;
use App\Modules\Admin\Support\Staff\PlatformStaffInvitationMail;
use App\Modules\Admin\Support\Staff\PlatformStaffWords;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Rbac\Actions\AcceptPlatformInvitation;
use App\Modules\Rbac\Actions\InvitePlatformStaff;
use App\Modules\Rbac\Actions\ManagePlatformStaff;
use App\Modules\Rbac\Exceptions\PlatformStaffRejectedException;
use App\Modules\Rbac\Models\PlatformInvitation;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Rbac\Support\IssuedPlatformInvitation;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteTime;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * «Nhân sự vận hành» in the platform console: the platform's own staff and the open invitations to
 * it, with inviting, changing someone's group, mailing an invitation again and taking someone off.
 * Needs platform.users.manage; any other operator sees the no-right card and nothing is read.
 *
 * Every request re-checks in boot() that the member is an operator, every action asks the right
 * again, and the actions it calls (InvitePlatformStaff, ManagePlatformStaff) ask once more inside
 * the staff lock. A row is named by its ulid; whether that is a person or an invitation is looked up
 * here (target()), so the browser never says which.
 */
#[Layout('admin::layouts.platform')]
final class Index extends Component
{
    use ConsoleOnly;

    public const string PREFS = 'platform.staff';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: PlatformStaffDirectory::TAB_ALL)]
    public string $tab = PlatformStaffDirectory::TAB_ALL;

    /** '' (every group) or a platform role's name */
    #[Url(as: 'group', except: '')]
    public string $role = '';

    #[Url(as: 'page', except: 1)]
    public int $pageNo = 1;

    public int $per = PlatformStaffDirectory::PER_PAGE_DEFAULT;

    public bool $inviteOpen = false;

    public string $inviteEmail = '';

    public string $inviteName = '';

    public string $inviteRole = 'support';

    public bool $groupOpen = false;

    public string $newRole = '';

    public bool $removeOpen = false;

    /** The row the open dialog is about, and what the dialog says of it. */
    #[Locked]
    public string $target = '';

    #[Locked]
    public string $targetName = '';

    #[Locked]
    public string $targetRole = '';

    /** The address, when that row is an invitation nobody has answered; '' for one of the staff. */
    #[Locked]
    public string $targetEmail = '';

    /** Why the change in the open group dialog was refused. */
    #[Locked]
    public string $groupError = '';

    /** The last group change, for «Hoàn tác»: whose, from which role, to which. */
    #[Locked]
    public string $undoTarget = '';

    #[Locked]
    public string $undoFrom = '';

    #[Locked]
    public string $undoTo = '';

    #[Locked]
    public string $toast = '';

    #[Locked]
    public string $toastTone = 'success';

    #[Locked]
    public int $toastSeq = 0;

    public function boot(): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User && app(PlatformAccess::class)->isOperator($user), 403);
    }

    public function mount(): void
    {
        $view = Cast::arr(Cast::arr(Cast::arr($this->member()->preferences)['lists'] ?? null)[self::PREFS] ?? null);
        $this->per = Cast::int($view['per'] ?? PlatformStaffDirectory::PER_PAGE_DEFAULT);
        $this->clean();
    }

    public function updated(string $property): void
    {
        $user = $this->authorized();
        $this->clean();
        if (in_array($property, ['search', 'tab', 'role', 'per'], true)) {
            $this->pageNo = 1;
        }
        if ($property === 'per') {
            UserPreferences::set($user, ['lists', self::PREFS, 'per'], $this->per);
        }
        if ($property === 'inviteEmail') {
            $this->resetValidation('inviteEmail');
            $this->emailFits();
        }
        if ($property === 'newRole') {
            $this->groupError = '';
        }
    }

    /** The pager's «Sau»: $page is the page to show (a page past the end reads as the last one). */
    public function older(string $page): void
    {
        $this->authorized();
        $this->pageNo = max(1, (int) $page);
    }

    /** The pager's «Trước». */
    public function newer(string $page): void
    {
        $this->authorized();
        $this->pageNo = max(1, (int) $page);
    }

    /** A group chip: a second press on the chosen one shows every group again. */
    public function pickRole(string $role): void
    {
        $this->authorized();
        $this->role = $this->role === $role ? '' : $role;
        $this->pageNo = 1;
        $this->clean();
    }

    /** «Bỏ lọc»: the search, the group and the tab go; the page size stays. */
    public function clearFilters(): void
    {
        $this->authorized();
        $this->showEveryone();
    }

    public function openInvite(): void
    {
        $this->authorized();
        $this->closeDialogs();
        $this->reset('inviteEmail', 'inviteName', 'inviteRole');
        $this->resetValidation();
        $this->inviteOpen = true;
    }

    public function sendInvite(): void
    {
        $user = $this->authorized();
        $this->resetValidation();
        if (! $this->emailFits()) {
            return;
        }

        try {
            $issued = app(InvitePlatformStaff::class)->handle($user, $this->inviteEmail, $this->inviteRole, $this->inviteName);
        } catch (AuthorizationException) {
            $this->addError('inviteRole', __('staff.lock_above'));

            return;
        } catch (PasswordReplaced) {
            throw new AuthenticationException;   // what the next request of this session is told
        } catch (PlatformStaffRejectedException $e) {
            $this->addError($e->reason === 'unknown_role' ? 'inviteRole' : 'inviteEmail', PlatformStaffWords::refused($e->reason));

            return;
        }

        $this->inviteOpen = false;
        $this->showEveryone();
        $email = $issued->invitation->email;
        $this->mailed($issued, $user)
            ? $this->notify(__('staff.invited_toast', ['email' => $email, 'group' => PlatformStaffWords::group($issued->invitation->role)]))
            : $this->notify(__('staff.invited_not_mailed', ['email' => $email]), 'error');
    }

    /** ⋮ › «Gửi lại lời mời»: a new link, the old one stops working at once. */
    public function resend(string $ulid): void
    {
        $user = $this->authorized();
        $issued = null;
        if (! $this->guarded(function () use ($user, $ulid, &$issued): void {
            $issued = app(InvitePlatformStaff::class)->resend($user, $ulid);
        }) || ! $issued instanceof IssuedPlatformInvitation) {
            return;
        }

        $email = $issued->invitation->email;
        $this->mailed($issued, $user)
            ? $this->notify(__('staff.resent_toast', ['email' => $email]))
            : $this->notify(__('staff.resent_not_mailed', ['email' => $email]), 'error');
    }

    public function openGroup(string $ulid): void
    {
        $this->open($ulid, 'change');
    }

    /** «Chuyển sang …»: the same change for a person and for an invitation nobody has answered yet. */
    public function changeGroup(): void
    {
        $user = $this->authorized();
        if ($this->target === '' || $this->newRole === $this->targetRole) {
            return;
        }

        [$ulid, $name, $from, $to] = [$this->target, $this->targetName, $this->targetRole, $this->newRole];
        try {
            $this->move($user, $ulid, $from, $to);
        } catch (AuthorizationException) {
            $this->groupError = __('staff.lock_above');

            return;
        } catch (PlatformStaffRejectedException $e) {
            $this->groupError = $e->reason === 'last_admin' ? __('staff.last_admin_dialog', ['name' => $name]) : PlatformStaffWords::refused($e->reason);

            return;
        }

        $this->closeDialogs();
        $this->notify(__('staff.moved_toast', ['name' => $name, 'group' => PlatformStaffWords::group($to)]));
        if ($to !== 'super_admin' || app(PlatformStaffRoster::class)->soleAdministrator() !== $ulid) {
            [$this->undoTarget, $this->undoFrom, $this->undoTo] = [$ulid, $from, $to];
        }
    }

    /** «Hoàn tác»: back to the group before, unless someone changed it again meanwhile. */
    public function undoGroup(): void
    {
        $user = $this->authorized();
        [$ulid, $from, $to] = [$this->undoTarget, $this->undoFrom, $this->undoTo];
        $this->clearToast();
        if ($ulid === '') {
            return;
        }
        $now = $this->target($ulid);
        if ($now === null) {
            $this->notify($this->answered($ulid) ?? __('staff.undo_late'), 'error');

            return;
        }
        if ($this->guarded(fn () => $this->move($user, $ulid, $to, $from), changed: 'staff.undo_late')) {
            $this->notify(__('staff.moved_toast', ['name' => $now['name'], 'group' => PlatformStaffWords::group($from)]));
        }
    }

    public function openRemove(string $ulid): void
    {
        $this->open($ulid, 'remove');
    }

    public function cancelRemove(): void
    {
        $this->authorized();
        $this->closeDialogs();
    }

    /** «Gỡ quyền»: a person leaves the staff. «Rút lời mời»: an invitation is withdrawn. */
    public function remove(): void
    {
        $user = $this->authorized();
        [$ulid, $name, $from, $email] = [$this->target, $this->targetName, $this->targetRole, $this->targetEmail];
        $this->closeDialogs();
        if ($ulid === '') {
            return;
        }

        if ($this->guarded(function () use ($user, $ulid, $from): void {
            $person = $this->person($ulid);
            $person === null
                ? app(InvitePlatformStaff::class)->revoke($user, $ulid)
                : app(ManagePlatformStaff::class)->remove($user, $person, $from);
        })) {
            $this->notify($email === '' ? __('staff.removed_toast', ['name' => $name]) : __('staff.revoked_toast', ['email' => $email]));
        }
    }

    public function dismissToast(?int $seq = null): void
    {
        $this->authorized();
        if ($seq === null || $seq === $this->toastSeq) {
            $this->clearToast();
        }
    }

    public function render(): View
    {
        $this->clean();
        $user = $this->member();
        $roster = app(PlatformStaffRoster::class);
        $allowed = $roster->mayManage($user);
        $data = null;
        $sole = null;
        $groupSubtitle = null;
        if ($allowed) {
            try {
                $data = app(PlatformStaffDirectory::class)->page($user, $this->tab, $this->role, $this->search, $this->pageNo, $this->per);
                $sole = $roster->soleAdministrator();
                $this->pageNo = $data->page;
                $groupSubtitle = $this->groupSubtitle();
            } catch (QueryException $e) {
                report($e);
            }
        }
        $own = $roster->roleOf($user) ?? '';

        $view = view('admin::livewire.platform.staff.index', [
            'allowed' => $allowed,
            'data' => $data,
            'sole' => $sole,
            'groupSubtitle' => $groupSubtitle,
            'above' => PlatformStaffWords::above($own),
            'ownGroup' => PlatformStaffWords::group($own),
            'siteTime' => app(SiteTime::class),
        ]);
        $view->title(__('staff.title'));

        return $view;
    }

    /** The member, who must be allowed to manage the staff now (a fresh read, never a memo). */
    private function authorized(): User
    {
        $user = $this->member();
        abort_unless(app(PlatformStaffRoster::class)->mayManage($user), 403);

        return $user;
    }

    private function member(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** Open the group or the removal dialog on a row, or say why that row stays as it is. */
    private function open(string $ulid, string $kind): void
    {
        $user = $this->authorized();
        $this->closeDialogs();
        $row = $this->target($ulid);
        if ($row === null) {
            $this->notify($this->answered($ulid) ?? PlatformStaffWords::refused('not_staff'), 'error');

            return;
        }
        $roster = app(PlatformStaffRoster::class);
        $why = PlatformStaffWords::lock($kind, $row['name'], $user->ulid === $ulid,
            $roster->soleAdministrator() === $ulid, ! $roster->reaches($user, $row['role']));
        if ($why !== '') {
            $this->notify($why, 'error');

            return;
        }

        $this->target = $ulid;
        $this->targetName = $row['name'];
        $this->targetRole = $this->newRole = $row['role'];
        $this->targetEmail = $row['invitedEmail'];
        $kind === 'change' ? $this->groupOpen = true : $this->removeOpen = true;
    }

    /**
     * Who or what a row's ulid names now: one of the staff, or an open invitation.
     *
     * @return array{name: string, role: string, invitedEmail: string}|null
     */
    private function target(string $ulid): ?array
    {
        $person = $this->person($ulid);
        if ($person !== null) {
            $role = app(PlatformStaffRoster::class)->roleOf($person);

            return $role === null ? null : ['name' => $person->name, 'role' => $role, 'invitedEmail' => ''];
        }
        $invitation = $this->invitation($ulid);

        return $invitation === null || ! $invitation->isOpen() ? null
            : ['name' => $invitation->name ?? Str::before($invitation->email, '@'), 'role' => $invitation->role, 'invitedEmail' => $invitation->email];
    }

    private function person(string $ulid): ?User
    {
        return Str::isUlid($ulid) ? User::query()->where('ulid', $ulid)->first() : null;
    }

    private function invitation(string $ulid): ?PlatformInvitation
    {
        return Str::isUlid($ulid) ? PlatformInvitation::query()->where('ulid', $ulid)->first() : null;
    }

    /** What became of an invitation that is no longer open; null when $ulid does not name such a one. */
    private function answered(string $ulid): ?string
    {
        $invitation = $this->invitation($ulid);

        return match (true) {
            $invitation === null || $invitation->isOpen() => null,
            default => PlatformStaffWords::refused($invitation->accepted_at !== null ? 'used' : 'revoked'),
        };
    }

    /**
     * The line under the title of the open group dialog. An invitation is read again each time, since
     * it can be answered, withdrawn or run out while the dialog is open: that its link works is said
     * only while accepting it would succeed (the same check as on accepting) and no refusal is shown;
     * once it is no longer open there is nothing left to say.
     */
    private function groupSubtitle(): ?string
    {
        if (! $this->groupOpen || $this->targetRole === '') {
            return null;
        }
        $key = 'staff.group_sub';
        if ($this->targetEmail !== '') {
            $invitation = $this->invitation($this->target);
            if ($invitation === null || ! $invitation->isOpen()) {
                return null;
            }
            $works = $this->groupError === '' && ! $invitation->isExpired()
                && app(AcceptPlatformInvitation::class)->inviterMayStill($invitation);
            $key = $works ? 'staff.group_sub_invite' : 'staff.group_sub_expired';
        }

        return __($key, ['group' => PlatformStaffWords::group($this->targetRole)]);
    }

    /**
     * @throws AuthorizationException
     * @throws PlatformStaffRejectedException
     */
    private function move(User $actor, string $ulid, string $from, string $role): void
    {
        $person = $this->person($ulid);
        $person === null
            ? app(InvitePlatformStaff::class)->changeRole($actor, $ulid, $from, $role)
            : app(ManagePlatformStaff::class)->changeRole($actor, $person, $from, $role);
    }

    /** Run a change; a refusal is said in the toast ($changed: the words when someone else changed the group). */
    private function guarded(\Closure $change, string $changed = 'staff.error_changed_meanwhile'): bool
    {
        try {
            $change();

            return true;
        } catch (AuthorizationException) {
            $this->notify(__('staff.lock_above'), 'error');
        } catch (PasswordReplaced) {
            throw new AuthenticationException;   // what the next request of this session is told
        } catch (PlatformStaffRejectedException $e) {
            $this->notify($e->reason === 'changed_meanwhile' ? __($changed) : PlatformStaffWords::refused($e->reason), 'error');
        }

        return false;
    }

    /** The invitation is committed by now: a mail that cannot be handed over leaves it in place. */
    private function mailed(IssuedPlatformInvitation $issued, User $inviter): bool
    {
        try {
            app(PlatformStaffInvitationMail::class)->send($issued, $inviter);

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private function emailFits(): bool
    {
        $email = trim($this->inviteEmail);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            return true;
        }
        $this->addError('inviteEmail', __($email === '' ? 'staff.email_missing' : 'staff.error_invalid_email', ['example' => PlatformStaffWords::exampleEmail()]));

        return false;
    }

    private function showEveryone(): void
    {
        $this->search = $this->role = '';
        $this->tab = PlatformStaffDirectory::TAB_ALL;
        $this->pageNo = 1;
    }

    private function closeDialogs(): void
    {
        $this->inviteOpen = $this->groupOpen = $this->removeOpen = false;
        $this->target = $this->targetName = $this->targetRole = $this->targetEmail = $this->newRole = $this->groupError = '';
    }

    private function clearToast(): void
    {
        $this->toast = $this->undoTarget = $this->undoFrom = $this->undoTo = '';
    }

    private function notify(string $message, string $tone = 'success'): void
    {
        $this->clearToast();
        $this->toast = $message;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }

    /** Public properties come from the browser: keep only values the screen knows. */
    private function clean(): void
    {
        $this->search = mb_substr($this->search, 0, PlatformStaffDirectory::SEARCH_MAX);
        $this->tab = in_array($this->tab, PlatformStaffDirectory::TABS, true) ? $this->tab : PlatformStaffDirectory::TAB_ALL;
        $this->role = in_array($this->role, PermissionRegistry::platformRoleNames(), true) ? $this->role : '';
        $this->per = in_array($this->per, PlatformStaffDirectory::PER_PAGE, true) ? $this->per : PlatformStaffDirectory::PER_PAGE_DEFAULT;
        $this->pageNo = max(1, $this->pageNo);
        $this->inviteEmail = mb_substr($this->inviteEmail, 0, 255);
        $this->inviteName = mb_substr($this->inviteName, 0, 120);
    }
}
