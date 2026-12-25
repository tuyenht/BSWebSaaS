<?php

namespace App\Modules\Admin\Livewire\Users;

use App\Modules\Admin\Livewire\Users\Concerns\CleansUpMembers;
use App\Modules\Admin\Livewire\Users\Concerns\DrawsCategoryScopes;
use App\Modules\Admin\Livewire\Users\Concerns\GatesMembersPlan;
use App\Modules\Admin\Livewire\Users\Concerns\LimitsInvitationCategories;
use App\Modules\Admin\Livewire\Users\Concerns\LimitsMemberCategories;
use App\Modules\Admin\Livewire\Users\Concerns\ManagesInvitations;
use App\Modules\Admin\Livewire\Users\Concerns\SelectsMembers;
use App\Modules\Admin\Notifications\MemberInvitationNotification;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\FirstHints;
use App\Modules\Admin\Support\Mail\MailTemplates;
use App\Modules\Admin\Support\Members\InvitationDirectory;
use App\Modules\Admin\Support\Members\MemberDirectory;
use App\Modules\Admin\Support\Members\RoleAbilities;
use App\Modules\Cms\Actions\InviteMemberWithCategories;
use App\Modules\Cms\Actions\SetMemberCategoryScopes;
use App\Modules\Cms\Exceptions\CategoryScopeRejectedException;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Cms\Taxonomy\TaxonomyTree;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passwords\PasswordReplaced;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Notifications\Messages\SiteNotice;
use App\Modules\Rbac\Actions\AssignRole;
use App\Modules\Rbac\Actions\InviteMember;
use App\Modules\Rbac\Actions\RevokeRole;
use App\Modules\Rbac\Exceptions\InvitationRejectedException;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\IssuedInvitation;
use App\Modules\Rbac\Support\MembershipLock;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Rbac\Support\RoleHierarchyGuard;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The site's members and the roles each one holds (design 22 "Thành viên"): a search that ignores
 * accents, a role filter, the list read page by page from a (name, id) cursor, a panel that sets a
 * member's roles, removal behind a confirmation that says what it means, and the invitation dialog.
 *
 * Who may do what is never decided here: every grant and revoke goes through AssignRole / RevokeRole
 * (strictly below the actor's own level, within the permissions they hold), every invitation through
 * InviteMember, and all of them refuse while support staff are signed in as a member. The screen only
 * draws those rules ahead of time: a member at or above your level, and your own row, show why they
 * cannot be changed instead of buttons; the role choices list only roles you may grant.
 *
 * A member without `users.manage` sees the no-permission card; nothing below is read for them, and
 * every public method checks it again (the livewire/update endpoint bypasses route middleware).
 * Then the website's plan: without the `users` module the locked card, and every later request of the
 * screen is refused before it reaches a method (GatesMembersPlan), but for what the website's owner may
 * still tidy up (CleansUpMembers).
 *
 * `users` is global identity (D6, no RLS): a member is always addressed by ulid and resolved among
 * this site's members only (siteMember()), never by a bigint from the browser.
 *
 * @phpstan-import-type AxisView from DrawsCategoryScopes
 */
#[Layout('admin::layouts.app')]
final class Index extends Component
{
    use CleansUpMembers;
    use DrawsCategoryScopes;
    use GatesMembersPlan;
    use LimitsInvitationCategories;
    use LimitsMemberCategories;
    use ManagesInvitations;
    use SelectsMembers;

    /** Where this list's page size lives in the member's preferences. */
    public const string PREFS = 'site.members';

    /** The members table's optional columns («Cột»), in the menu's order; all of them show by default. */
    public const array MEMBER_COLS = ['email', 'status'];

    /** The invitations table's optional columns, chosen apart from the members'. */
    public const array INVITE_COLS = ['roles', 'by', 'sent'];

    /** Addresses one send may hold: more is refused with a message, never cut short in silence. */
    public const int INVITE_MAX = 50;

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<string> role names */
    #[Url(as: 'nhom', except: [])]
    public array $groups = [];

    /** The members tab's order (MemberDirectory::SORTS); anything else reads as the default. */
    #[Url(as: 'xep', except: MemberDirectory::SORT_LEVEL)]
    public string $sort = MemberDirectory::SORT_LEVEL;

    /** The invitations tab's order (InvitationDirectory::SORTS); anything else reads as the default. */
    #[Url(as: 'xepl', except: InvitationDirectory::SORT_SENT)]
    public string $invSort = InvitationDirectory::SORT_SENT;

    #[Url(except: '')]
    public string $after = '';

    #[Url(except: '')]
    public string $before = '';

    public int $per = 20;

    /** @var list<string> the optional columns the members table shows */
    public array $memberCols = self::MEMBER_COLS;

    /** @var list<string> the optional columns the invitations table shows */
    public array $inviteCols = self::INVITE_COLS;

    /** The member whose roles the panel is changing (ulid), '' while it is closed. */
    public string $panelFor = '';

    /** @var list<string> the roles ticked in the panel */
    public array $panelRoles = [];

    public string $panelError = '';

    public bool $confirmOpen = false;

    /** The member the removal question is about (ulid). */
    public string $removeFor = '';

    public bool $inviteOpen = false;

    /** One address or several, separated by commas, semicolons, spaces or new lines. */
    public string $inviteEmail = '';

    /** @var list<string> */
    public array $inviteRoles = [];

    public string $inviteMessage = '';

    public bool $inviteTried = false;

    /** @var list<array{email: string, ok: bool, text: string}> what happened to each address */
    public array $inviteResults = [];

    public ?string $toast = null;

    public string $toastTone = 'success';

    public int $toastSeq = 0;

    /** The toast offers «Tải lại»: what it says has gone out of date (a member who left, an invitation answered meanwhile). */
    public bool $toastReload = false;

    /** «Nhóm này làm được gì?»: the role it explains, by name — resolved again among this website's roles on every render. */
    public string $explainRole = '';

    public bool $explainOpen = false;

    /** @var array<string, mixed>|null the roles a member had before the last change ({ulid, roles}); it comes back from the browser, so it is read with care */
    public ?array $undoRoles = null;

    public function mount(): void
    {
        if (! $this->open() || ! $this->membersInPlan()) {
            return;
        }
        $view = Cast::arr(Cast::arr(Cast::arr($this->actor()->preferences)['lists'] ?? null)[self::PREFS] ?? null);
        $this->per = in_array($view['per'] ?? null, MemberDirectory::PER_PAGE, true) ? Cast::int($view['per']) : 20;
        $this->memberCols = is_array($view['cols'] ?? null) ? Cast::strings($view['cols']) : self::MEMBER_COLS;
        $this->inviteCols = is_array($view['invite_cols'] ?? null) ? Cast::strings($view['invite_cols']) : self::INVITE_COLS;
        $this->clean();

        // ?mo=<member ulid> (the bell's "Mở thành viên" on an access request): that member's panel,
        // through openPanel's own checks — an unknown member or one above the reader says so
        $open = request()->query('mo');
        if (is_string($open) && Str::isUlid($open)) {
            $this->openPanel($open);
        } elseif ($open !== null) {
            $this->say(__('admin.member_not_found'), 'error');
        }
    }

    public function updated(string $property): void
    {
        $name = Str::before($property, '.');
        $this->ensureOpen(cleanUp: in_array($name, self::CLEAN_UP_VALUES, true));
        $this->clean();
        if (in_array($name, ['search', 'groups', 'per', 'tab', 'state', 'sort', 'invSort'], true)) {
            $this->after = $this->before = $this->invAfter = $this->invBefore = '';
        }
        if ($name === 'per') {
            UserPreferences::set($this->actor(), ['lists', self::PREFS, 'per'], $this->per);
        }
        if ($name === 'memberCols') {
            UserPreferences::set($this->actor(), ['lists', self::PREFS, 'cols'], $this->memberCols);
        }
        if ($name === 'inviteCols') {
            UserPreferences::set($this->actor(), ['lists', self::PREFS, 'invite_cols'], $this->inviteCols);
        }
        if ($name === 'panelRoles') {
            $this->panelError = '';
        }
    }

    /** «Sắp xếp»: the order of the tab in view; the page goes back to the first. */
    public function setSort(string $key): void
    {
        $this->ensureOpen();
        if ($this->tab === 'loi-moi') {
            $this->invSort = in_array($key, InvitationDirectory::SORTS, true) ? $key : InvitationDirectory::SORT_SENT;
        } else {
            $this->sort = in_array($key, MemberDirectory::SORTS, true) ? $key : MemberDirectory::SORT_LEVEL;
        }
        $this->after = $this->before = '';
    }

    public function older(string $ulid): void
    {
        $this->ensureOpen(cleanUp: true);
        $this->after = self::ulidOr($ulid);
        $this->before = '';
    }

    public function newer(string $ulid): void
    {
        $this->ensureOpen(cleanUp: true);
        $this->before = self::ulidOr($ulid);
        $this->after = '';
    }

    /** Bỏ lọc: the search and the roles go; the page size stays. */
    public function clearFilters(): void
    {
        $this->ensureOpen();
        $this->search = '';
        $this->groups = [];
        $this->after = $this->before = '';
    }

    public function clearSearch(): void
    {
        $this->ensureOpen();
        $this->search = '';
        $this->after = $this->before = '';
    }

    public function removeGroup(string $name): void
    {
        $this->ensureOpen();
        $this->groups = array_values(array_diff($this->groups, [$name]));
        $this->after = $this->before = '';
    }

    public function clearGroups(): void
    {
        $this->ensureOpen();
        $this->groups = [];
        $this->after = $this->before = '';
    }

    /** Open the roles panel for one member you may change. */
    public function openPanel(string $memberUlid): void
    {
        $this->ensureOpen();
        if ($this->refusedLocked()) {
            return;
        }
        $target = $this->siteMember($memberUlid);
        if (! $target instanceof User) {
            $this->say(__('admin.member_not_found'), 'error', reload: true);

            return;
        }
        if (! $this->touchable($target)) {
            $this->say(__('admin.members.cannot_touch'), 'error');

            return;
        }
        $this->panelFor = $target->ulid;
        $this->panelRoles = Cast::strings($target->roles()->pluck('name')->all());
        $this->panelError = '';
        $this->fillPanelScope($target);
    }

    public function closePanel(): void
    {
        $this->panelFor = '';
        $this->panelBulk = false;
        $this->panelRoles = [];
        $this->panelError = '';
        $this->resetPanelScope();
    }

    /**
     * Save the panel: the member holds exactly the ticked roles afterwards (at least one), and — for
     * one member — the categories picked in "Phạm vi làm việc" on each axis shown, in the same
     * transaction (SetMemberCategoryScopes decides; a refusal changes nothing).
     */
    public function saveRoles(): void
    {
        $this->ensureOpen();
        $this->validate([
            'panelRoles' => 'array|max:50',
            'panelRoles.*' => 'string|max:125|distinct',
            ...self::scopeRules('panelScope', 'panelCategories', 'panelCatQ'),
        ]);
        if ($this->refusedLocked()) {
            return;
        }
        if ($this->panelBulk) {
            $roles = $this->siteRoles($this->panelRoles);
            if ($roles->isEmpty()) {
                $this->panelError = __('admin.members.panel_need_one');

                return;
            }
            $this->saveBulkRoles($roles);

            return;
        }
        $target = $this->siteMember($this->panelFor);
        if (! $target instanceof User) {
            $this->closePanel();
            $this->say(__('admin.member_not_found'), 'error', reload: true);

            return;
        }
        if (! $this->touchable($target)) {
            $this->closePanel();
            $this->say(__('admin.members.cannot_touch'), 'error');

            return;
        }
        $roles = $this->siteRoles($this->panelRoles);
        if ($roles->isEmpty()) {
            $this->panelError = __('admin.members.panel_need_one');

            return;
        }
        // "Phạm vi làm việc": "only" with nothing picked is a choice not made yet, said on its axis
        $scope = $this->panelScopeState($this->actor(), $target, $roles);
        if ($scope['bad'] !== []) {
            $errors = self::eachAxis('');
            foreach ($scope['bad'] as $axis) {
                $errors[$axis] = self::axisWords($axis)['need'];
            }
            $this->panelScopeError = $errors;

            return;
        }
        // the axes whose limits change; a role that is never limited drops them all by itself
        $changes = [];
        if (! $scope['high']) {
            foreach ($scope['axes'] as $axis => $view) {
                $now = $scope['init'][$axis];
                $next = $scope['next'][$axis];
                sort($now);
                sort($next);
                if (! $view['ro'] && $now !== $next) {
                    $changes[$axis] = $scope['next'][$axis];
                }
            }
        }

        // a refusal because they left the website meanwhile is closed by render() with «Tải lại»
        $before = [];
        $refused = $this->applyRolesAndScopes($target, $roles, $changes, $before);
        if ($refused !== null) {
            if ($this->raisedMeanwhile($target)) {
                $this->closePanel();
                $this->say(__('admin.members.cannot_touch'), 'error');

                return;
            }
            $this->panelError = $refused;

            return;
        }
        $after = Cast::strings($roles->pluck('name')->all());
        $rolesChanged = array_diff($before, $after) !== [] || array_diff($after, $before) !== [];

        $this->closePanel();
        $said = $this->scopeSaidLines($target, $changes);
        if ($said === []) {
            $this->say(__('admin.members.saved_roles', ['name' => $target->name]), 'success', ['ulid' => $target->ulid, 'roles' => $before]);
        } elseif ($rolesChanged) {
            // "Hoàn tác" gives back roles only: it is not offered once the limits changed too
            $this->say(__('admin.members.saved_roles_scope', ['name' => $target->name, 'scopes' => implode('; ', $said)]));
        } else {
            $this->say(__('admin.members.saved_scope', ['scopes' => implode('; ', $said)]));
        }
    }

    /** "Hoàn tác" on the toast: give the member back the roles they had before the last change. */
    public function undo(): void
    {
        $this->ensureOpen();
        // the earlier roles come back from the browser: the same limits as the panel's list
        try {
            $this->validate([
                'undoRoles' => 'nullable|array',
                'undoRoles.ulid' => 'string|max:26',
                'undoRoles.roles' => 'array|max:50',
                'undoRoles.roles.*' => 'string|max:125|distinct',
            ]);
        } catch (ValidationException) {
            $this->say(__('admin.members.undo_failed'), 'error');

            return;
        }
        $undo = $this->undoRoles;
        $this->undoRoles = null;
        if ($undo === null || $this->refusedLocked()) {
            return;
        }
        $ulid = Cast::string($undo['ulid'] ?? '');
        $target = $this->siteMember($ulid);
        $roles = $this->siteRoles(Cast::strings(Cast::arr($undo['roles'] ?? [])));
        if (! $target instanceof User || ! $this->touchable($target) || $roles->isEmpty() || ! $this->applyRoles($target, $roles)) {
            // someone removed from the website, before or while this was saved, has no roles to open again
            if (! $target instanceof User || ! $this->siteMember($ulid) instanceof User) {
                $this->say(__('admin.member_not_found'), 'error', reload: true);

                return;
            }
            $this->say(__($this->raisedMeanwhile($target) ? 'admin.members.cannot_touch' : 'admin.members.undo_failed'), 'error');

            return;
        }
        $this->say(__('admin.members.undone', ['name' => $target->name]));
    }

    /** Ask before removing a member (from the row's ⋮). */
    public function askRemove(string $memberUlid): void
    {
        $this->ensureOpen(cleanUp: true);
        if ($this->refusedLocked()) {
            return;
        }
        $target = $this->siteMember($memberUlid);
        if (! $target instanceof User) {
            $this->say(__('admin.member_not_found'), 'error', reload: true);

            return;
        }
        if (! $this->touchable($target)) {
            $this->say(__('admin.members.cannot_touch'), 'error');

            return;
        }
        $this->removeFor = $target->ulid;
        $this->confirmOpen = true;
    }

    #[Renderless]
    public function cancelRemove(): void
    {
        $this->confirmOpen = false;
        $this->removeFor = '';
        $this->removeBulk = false;
    }

    /** Remove the member asked about: every role they hold on this site goes, or none does. */
    public function confirmRemove(): void
    {
        $this->ensureOpen(cleanUp: ! $this->removeBulk);   // the ticked members are not part of the clean-up list
        $ulid = $this->removeFor;
        $bulk = $this->removeBulk;
        $this->cancelRemove();
        if ($this->refusedLocked()) {
            return;
        }
        if ($bulk) {
            $this->removePicked();

            return;
        }
        $actor = $this->actor();
        $target = $this->siteMember($ulid);
        if (! $target instanceof User) {
            $this->say(__('admin.member_not_found'), 'error', reload: true);

            return;
        }
        if (! $this->touchable($target)) {
            $this->say(__('admin.members.cannot_touch'), 'error');

            return;
        }

        try {
            // a role above the actor (which cannot be stripped) rolls the whole removal back
            DB::transaction(fn () => $this->takeEveryRole($actor, $target));
        } catch (AuthorizationException) {
            $this->say($this->lockReason() ?? __('admin.member_remove_denied'), 'error');

            return;
        }

        $this->undoRoles = null;
        $this->say(__($this->membersInPlan() ? 'admin.members.removed' : 'admin.members.removed_off', ['name' => $target->name]));
        $this->focusCleanUp();
    }

    public function openInvite(): void
    {
        $this->ensureOpen();
        if (! $this->mayInvite() || $this->refusedLocked()) {
            return;
        }
        if ($this->siteFull()) {
            $this->say(__('admin.members.inv_full', ['max' => InviteMember::DAILY_LIMIT]), 'error');

            return;
        }
        $this->inviteResults = [];
        $this->inviteTried = false;
        $this->resetErrorBag();
        if (! $this->inviteScopeTouched()) {
            $this->resetInviteScope();
        }
        $this->inviteOpen = true;
    }

    public function closeInvite(): void
    {
        $this->inviteOpen = false;
        if ($this->inviteResults !== []) {
            $this->reset('inviteEmail', 'inviteRoles', 'inviteMessage', 'inviteResults', 'inviteTried');
            $this->resetInviteScope();
        }
    }

    /** "Mời thêm" after the results: a clean form, the dialog stays open. */
    public function inviteAgain(): void
    {
        $this->ensureOpen();
        $this->reset('inviteEmail', 'inviteRoles', 'inviteMessage', 'inviteResults', 'inviteTried');
        $this->resetInviteScope();
        $this->resetErrorBag();
    }

    /**
     * Send one invitation per address. The answer for an address is the same whether or not it
     * holds an account anywhere on the platform (no probing the platform's users); the mail goes
     * to the address, and its holder signs in or creates the account from the link.
     */
    public function sendInvites(): void
    {
        $this->ensureOpen();
        $this->inviteTried = true;
        $this->validate([
            'inviteEmail' => 'required|string|max:5000',
            'inviteRoles' => 'array|max:50',
            'inviteRoles.*' => 'string|max:125',
            'inviteMessage' => 'nullable|string|max:500',
            ...self::scopeRules('inviteScope', 'inviteCategories', 'inviteCatQ'),
        ], [], ['inviteEmail' => __('admin.members.inv_email'), 'inviteMessage' => __('admin.members.inv_msg')]);

        $actor = $this->actor();
        if (! $this->mayInvite() || $this->refusedLocked()) {
            return;
        }

        [$valid, $bad] = self::addresses($this->inviteEmail);
        if ($bad !== []) {
            $this->addError('inviteEmail', __('admin.members.inv_email_bad', ['email' => $bad[0]]));

            return;
        }
        if ($valid === []) {
            $this->addError('inviteEmail', __('admin.members.inv_email_need'));

            return;
        }
        if (count($valid) > self::INVITE_MAX) {
            $this->addError('inviteEmail', __('admin.members.inv_too_many', ['n' => count($valid), 'max' => self::INVITE_MAX]));

            return;
        }
        $roles = $this->siteRoles($this->inviteRoles);
        if ($roles->isEmpty()) {
            $this->addError('inviteRoles', __('admin.members.inv_role_need'));

            return;
        }
        // "Phạm vi làm việc": "only" with nothing picked is a choice not made yet, said on its axis
        $scope = $this->inviteScopeState($actor, $roles);
        $errors = self::eachAxis('');
        foreach ($scope['axes'] as $axis => $view) {
            if ($view['tree'] && $view['ids'] === []) {
                $errors[$axis] = $view['words']['need'];
            }
        }
        if (array_filter($errors) !== []) {
            $this->inviteScopeError = $errors;

            return;
        }
        // an axis the block does not show is left as an open invitation has it (none on a new one)
        $postIds = $scope['axes'][CategoryScopes::POSTS]['ids'] ?? [];
        $productIds = isset($scope['axes'][CategoryScopes::PRODUCTS]) ? $scope['axes'][CategoryScopes::PRODUCTS]['ids'] : null;
        // the invitation's link exists only in its mail: with «Lời mời thành viên» off, no invitation is made
        if (app(MailTemplates::class)->isOff('team_invite')) {
            $this->addError('inviteEmail', __('admin.members.inv_mail_off'));

            return;
        }
        // nor when the site has no platform address for the link (AdminPlane::accountRoute): it would reach nobody
        if (! AdminPlane::hasAccountHost()) {
            $this->addError('inviteEmail', __('admin.members.inv_res_no_host'));

            return;
        }
        // what the site may still mail today, said up front: the action would refuse the addresses past it one by one
        $siteId = app(CurrentSite::class)->id();
        $left = max(0, InviteMember::DAILY_LIMIT - app(InviteMember::class)->sentToday($siteId));
        if (count($valid) > $left) {
            $this->addError('inviteEmail', $left === 0
                ? __('admin.members.inv_quota_none', ['max' => InviteMember::DAILY_LIMIT])
                : __('admin.members.inv_over_quota', ['n' => count($valid), 'left' => $left, 'max' => InviteMember::DAILY_LIMIT]));

            return;
        }

        $message = trim($this->inviteMessage) === '' ? null : trim($this->inviteMessage);
        // read once for every address: the mail names the site and the roles the invitation carries ($roles, synced as is)
        $siteName = $this->siteName($siteId);
        $roleList = $this->mailRoles($roles->all());
        $results = [];
        foreach ($valid as $email) {
            try {
                $issued = app(InviteMemberWithCategories::class)->handle($actor, $email, array_values($roles->all()), $message, $postIds, $productIds);
                $this->mailInvitation($issued, $actor, $siteName, $roleList);
                $results[] = ['email' => $issued->invitation->email, 'ok' => true, 'text' => __('admin.members.inv_res_ok', ['days' => InviteMember::VALID_DAYS])];
            } catch (AuthorizationException) {
                $results[] = ['email' => $email, 'ok' => false, 'text' => __('admin.role_change_denied')];
            } catch (PasswordReplaced) {
                throw new AuthenticationException;   // what the next request of this session is told: it ends the list, not one address
            } catch (InvitationRejectedException $e) {
                $results[] = ['email' => $email, 'ok' => false, 'text' => __('rbac.invitation.error_'.$e->reason)];
            } catch (CategoryScopeRejectedException $e) {
                $results[] = ['email' => $email, 'ok' => false, 'text' => __('admin.members.inv_sc_err_'.$e->reason)];
            }
        }
        $this->inviteResults = $results;
    }

    public function dismissToast(int $seq = 0): void
    {
        if ($seq === 0 || $seq === $this->toastSeq) {
            $this->toast = null;
            $this->undoRoles = null;
            $this->toastReload = false;
        }
    }

    /**
     * «Tải lại» on a message about something that changed meanwhile: the list read afresh, the
     * ticks and any open panel let go (they were drawn from the list as it was).
     */
    public function reloadList(): void
    {
        $this->ensureOpen(cleanUp: true);
        $this->picked = [];
        $this->closePanel();
        $this->closeExplain();
        $this->dismissToast();
    }

    /**
     * «Nhóm này làm được gì?» (a member's or an invitation's row menu, «Xem chi tiết» beside a role):
     * what the role lets its holder do. Only this website's roles: any other name says it is gone.
     */
    public function openExplain(string $role): void
    {
        $this->ensureOpen();
        $found = mb_strlen($role) <= 125 ? $this->siteRoles([$role])->first() : null;
        if (! $found instanceof Role) {
            $this->closeExplain();
            $this->say(__('admin.members.x_gone'), 'error', reload: true);

            return;
        }
        $this->explainRole = $found->name;
        $this->explainOpen = true;
    }

    #[Renderless]
    public function closeExplain(): void
    {
        $this->explainOpen = false;
        $this->explainRole = '';
    }

    /**
     * «Lưu và rời đi» of the unsaved-changes dialog: the roles panel is saved as by «Lưu nhóm» (a
     * refusal keeps it open with its message, so the page stays). An invitation being written is
     * never sent from here: it stays, typed, for «Gửi lời mời».
     */
    public function saveForLeave(): void
    {
        $this->ensureOpen();
        if ($this->panelFor !== '' || $this->panelBulk) {
            $this->saveRoles();
        }
    }

    /** «Bỏ thay đổi và rời đi»: the roles panel and the invitation being written are dropped. */
    public function discardDraft(): void
    {
        $this->ensureOpen();
        $this->closePanel();
        $this->inviteOpen = false;
        $this->inviteEmail = '';
        $this->inviteMessage = '';
        $this->inviteRoles = [];
        $this->inviteTried = false;
        $this->inviteResults = [];
    }

    public function render(): View
    {
        $title = __('admin.members.title');
        $actor = $this->actor();
        if (! $this->open()) {
            return $this->page('admin::livewire.users.noperm', $title, ['role' => RoleLabel::topOf($actor)]);
        }
        if (! $this->membersInPlan()) {
            return $this->page('admin::livewire.users.plan', $title, ['cleanUp' => $this->mayCleanUp() ? $this->cleanUpView() : null]);
        }

        $this->clean();
        $directory = app(MemberDirectory::class);
        $invitations = app(InvitationDirectory::class);
        $guard = app(RoleHierarchyGuard::class);
        $siteId = app(CurrentSite::class)->id();
        $onInvites = $this->tab === 'loi-moi';
        $canInvite = $this->mayInvite();
        $support = app(SupportSession::class)->active();
        $lockedWhy = $this->lockReason();

        $failed = false;
        $rows = new Collection;
        $invRows = new Collection;
        $older = $newer = null;
        $counts = ['total' => 0, 'roles' => []];
        $invCounts = array_fill_keys(InvitationDirectory::STATES, 0);
        $invPending = 0;
        $invRoleCounts = [];
        $matched = 0;
        $scopes = [];
        $stayed = [];
        $invScopes = [];
        try {
            // a savepoint inside the request's tenancy transaction: a failed read leaves it usable for the rest of the page
            $read = DB::transaction(function () use ($directory, $invitations, $siteId, $onInvites): array {
                $counts = $directory->counts();
                $narrowed = MemberDirectory::searches($this->search) || $this->groups !== [];
                if ($onInvites) {
                    // the per-state counts (the state row) are read only here; the tab label reuses the waiting one
                    $invCounts = $invitations->counts();
                    $page = $invitations->page($this->state, $this->search, $this->groups, $this->per, $this->after, $this->before, $this->invSort);
                    $inviters = array_values(array_unique(array_filter($page['rows']->pluck('invited_by')->all(), 'is_int')));

                    return [
                        'page' => $page,
                        'counts' => $counts,
                        'invCounts' => $invCounts,
                        'invPending' => min($invCounts['pending'], InvitationDirectory::TAB_CAP + 1),
                        'invRoleCounts' => $invitations->roleCounts($this->state),
                        'matched' => $narrowed ? $invitations->matchCount($this->state, $this->search, $this->groups) : $invCounts[$this->state],
                        'stayed' => $invitations->stillMembers($inviters),
                        'invScopes' => $this->invitationScopeNames($page['rows'], $siteId),
                    ];
                }
                $page = $directory->page($this->search, $this->groups, $this->per, $this->after, $this->before, sort: $this->sort);

                return [
                    'page' => $page,
                    'counts' => $counts,
                    'invPending' => $invitations->pendingUpTo(),
                    'matched' => $narrowed ? $directory->matchCount($this->search, $this->groups) : $counts['total'],
                    'scopes' => $this->scopeNames($page['rows'], $siteId),
                ];
            });
            if ($onInvites) {
                $invRows = $read['page']['rows'];
            } else {
                $rows = $read['page']['rows'];
            }
            $older = $read['page']['older'];
            $newer = $read['page']['newer'];
            $counts = $read['counts'];
            $invCounts = $read['invCounts'] ?? $invCounts;
            $invPending = $read['invPending'];
            $invRoleCounts = $read['invRoleCounts'] ?? [];
            $matched = $read['matched'];
            $scopes = $read['scopes'] ?? [];
            $stayed = $read['stayed'] ?? [];
            $invScopes = $read['invScopes'] ?? [];
        } catch (QueryException $e) {
            report($e);
            $failed = true;
        }

        $siteRoles = Role::query()->where('site_id', $siteId)->orderByDesc('level')->orderBy('name')->get(['id', 'name', 'level', 'is_system']);
        $assignable = $guard->assignableRoles($actor)->loadMissing('permissions')->sortByDesc('level')->values();
        $ceiling = $guard->levelCeiling($actor);

        // the site's invitation mail over the last 24 hours: the quota line (invitations), the near-limit note (an inviter)
        $sent = ($onInvites || ($canInvite && $lockedWhy === null)) ? app(InviteMember::class)->sentToday($siteId) : 0;
        $reopens = $sent >= InviteMember::DAILY_LIMIT ? app(InviteMember::class)->reopensAt($siteId, $sent) : null;

        $picked = ! $onInvites && $this->picked !== [] ? $this->pickedMembers() : new Collection;
        $pickedOk = $picked->isEmpty() ? $picked : $this->pickedTouchable($picked);

        $panelMember = $this->panelFor !== '' ? $this->siteMember($this->panelFor) : null;
        if ($this->panelFor !== '' && ! $panelMember instanceof User) {
            // they left the website while the panel was open (another admin, another tab): said, not just gone
            $this->closePanel();
            $this->say(__('admin.member_not_found'), 'error', reload: true);
        }
        if ($this->panelBulk && $pickedOk->isEmpty()) {
            $this->closePanel();
        }
        $panelBefore = $panelMember instanceof User ? $panelMember->roles()->with('permissions')->get() : new Collection;
        $removeMember = $this->confirmOpen && $this->removeFor !== '' ? $this->siteMember($this->removeFor) : null;
        $revoking = $this->revokeOpen && $this->revokeFor !== '' ? $this->siteInvitation($this->revokeFor) : null;
        // "Phạm vi làm việc" of the invite dialog, read only while its form is open
        $invScope = null;
        $ivRoles = new Collection;
        if ($canInvite && $this->inviteOpen && $this->inviteResults === []) {
            $ivRoles = $this->siteRoles($this->inviteRoles);
            $invScope = $this->inviteScopeState($actor, $ivRoles, true);
        }
        // ... and of one member's panel, read only while it is open
        $pnScope = null;
        $pnRoles = new Collection;
        if ($panelMember instanceof User && ! $this->panelBulk && $this->panelRoles !== []) {
            $pnRoles = $this->siteRoles($this->panelRoles);
            $pnScope = $this->panelScopeState($actor, $panelMember, $pnRoles, true);
        }
        // the ticked members whose limits a role that is never limited would drop (bulk panel)
        $bulkDrop = 0;
        if ($this->panelBulk && $pickedOk->isNotEmpty() && Cast::int($this->siteRoles($this->panelRoles)->max('level')) >= CategoryScopes::EXEMPT_LEVEL) {
            $limitedIds = [];
            foreach (app(CategoryScopes::class)->rootIdsOfEachAxis(array_values(array_map(fn (User $u): int => (int) $u->id, $pickedOk->all()))) as $byUser) {
                $limitedIds += $byUser;
            }
            $bulkDrop = count($limitedIds);
        }

        $catalogOn = $this->catalogOn();
        // the sentence of what the person can do: one member's panel, and the invite form
        $pnSum = '';
        if ($pnScope !== null && $panelMember instanceof User) {
            $first = Str::afterLast(trim($panelMember->name), ' ');
            $pnSum = RoleAbilities::sentence($first !== '' ? $first : $panelMember->name, $pnRoles->loadMissing('permissions'), $this->sentenceScopes($pnScope['axes'], true), $catalogOn);
        }
        $ivSum = '';
        if ($invScope !== null && $ivRoles->isNotEmpty()) {
            $ivSum = RoleAbilities::sentence(__('admin.members.sm_invitee'), $ivRoles->loadMissing('permissions'), $this->sentenceScopes($invScope['axes'], false), $catalogOn);
        }
        // «Nhóm này làm được gì?», read only while it is open
        $explain = null;
        if ($this->explainOpen) {
            $explain = $this->explainView($siteRoles, $failed ? null : $counts['roles'], $catalogOn);
            if ($explain === null) {
                $this->closeExplain();
            }
        }

        return $this->page('admin::livewire.users.index', $title, [
            'failed' => $failed,
            'onInvites' => $onInvites,
            'rows' => $rows,
            'invRows' => $invRows,
            'older' => $older,
            'newer' => $newer,
            'total' => $counts['total'],
            'roleCounts' => $onInvites ? $invRoleCounts : $counts['roles'],
            'invCounts' => $invCounts,
            'invPending' => $invPending,
            'invCap' => InvitationDirectory::TAB_CAP,
            'matched' => $matched,
            'searching' => MemberDirectory::searches($this->search),
            'scopes' => $scopes,
            'invScopes' => $invScopes,
            'stayed' => $stayed,
            'siteRoles' => $siteRoles,
            'assignable' => $assignable,
            'ceiling' => $ceiling,
            'me' => $actor,
            'support' => $support,
            'lockedWhy' => $lockedWhy,
            'canInvite' => $canInvite,
            'youHint' => ! FirstHints::dismissed(FirstHints::MEMBERS_YOU, $actor),
            'pickedRows' => $picked,
            'pickedOk' => $pickedOk,
            'panelMember' => $panelMember,
            'panelBefore' => $panelBefore,
            'removeMember' => $removeMember,
            'revoking' => $revoking,
            'sent' => $sent,
            'reopens' => $reopens,
            'inviteLeft' => max(0, InviteMember::DAILY_LIMIT - $sent),
            'invScope' => $invScope,
            'pnScope' => $pnScope,
            'bulkDrop' => $bulkDrop,
            'pnSum' => $pnSum,
            'ivSum' => $ivSum,
            'explain' => $explain,
            'dirty' => $this->draftCount(Cast::strings($panelBefore->pluck('name')->all()), $pnScope),
        ]);
    }

    /**
     * The unsaved-changes count (design 22): an invitation being written (addresses or a message
     * typed, not sent yet), or a roles panel whose roles or working scope differ from what is saved.
     *
     * @param  list<string>  $before  the names of the member's roles as saved
     * @param  array{axes: array<string, AxisView>, init: array<string, list<int>>}|null  $scope
     */
    private function draftCount(array $before, ?array $scope): int
    {
        if ($this->inviteOpen && $this->inviteResults === [] && (trim($this->inviteEmail) !== '' || trim($this->inviteMessage) !== '')) {
            return 1;
        }
        if ($this->panelBulk) {
            return $this->panelRoles !== [] ? 1 : 0;
        }
        if ($this->panelFor === '') {
            return 0;
        }
        $now = $before;
        $ticked = array_values(array_unique($this->panelRoles));
        sort($now);
        sort($ticked);
        if ($now !== $ticked) {
            return 1;
        }
        foreach ($scope['axes'] ?? [] as $axis => $view) {
            $saved = $scope['init'][$axis] ?? [];
            $next = $view['ids'];
            sort($saved);
            sort($next);
            // an editor held to categories always sees "only" (they never hand out every category): only the picks count then
            $modeChanged = ! $view['limited'] && $view['mode'] !== ($saved === [] ? 'all' : 'only');
            if (! $view['ro'] && ($modeChanged || $saved !== $next)) {
                return 1;
            }
        }

        return 0;
    }

    /**
     * The categories the sentence names on each axis shown: their names, [] for "only" with none
     * picked yet, null for every category.
     *
     * @param  array<string, AxisView>  $axes
     * @return array<string, list<string>|null>
     */
    private function sentenceScopes(array $axes, bool $panel): array
    {
        $out = [];
        foreach ($axes as $axis => $view) {
            if ($view['tree'] && $view['ids'] === []) {
                $out[$axis] = [];
            } elseif ($view['ids'] !== [] && ($panel || $view['mode'] === 'only')) {
                $out[$axis] = $this->axisNames($axis, $view['ids']);
            } else {
                $out[$axis] = null;
            }
        }

        return $out;
    }

    /**
     * The dialog «Nhóm này làm được gì?» for the role open in it, or null when it is not one of this
     * website's roles any more.
     *
     * @param  Collection<int, Role>  $siteRoles
     * @param  array<string, int>|null  $members  members per role name; null when the list could not be read (no count is said then)
     * @return array{name: string, meta: string, areas: list<array{key: string, name: string, off: string, items: list<array{ok: bool, text: string}>}>}|null
     */
    private function explainView(Collection $siteRoles, ?array $members, bool $catalogOn): ?array
    {
        $role = $this->explainRole !== '' ? $this->siteRoles([$this->explainRole])->load('permissions')->first() : null;
        if (! $role instanceof Role) {
            return null;
        }
        $invites = $members === null ? 0 : (app(InvitationDirectory::class)->roleCounts('pending')[$role->name] ?? 0);
        $meta = [
            $role->is_system ? __('admin.members.x_sys') : __('admin.members.x_custom'),
            RoleAbilities::position($role, $siteRoles),
        ];
        if ($members !== null) {
            $meta[] = trans_choice('admin.members.x_members', $members[$role->name] ?? 0, ['n' => $members[$role->name] ?? 0]);
        }
        if ($invites > 0) {
            $meta[] = trans_choice('admin.members.x_invites', $invites, ['n' => $invites]);
        }

        return [
            'name' => RoleLabel::for($role),
            'meta' => implode(' · ', $meta),
            'areas' => RoleAbilities::explain(Cast::strings($role->permissions->pluck('name')->all()), $catalogOn),
        ];
    }

    /**
     * Split what was typed into addresses: valid ones (lower-cased, each once) and the ones that
     * are not an email.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    public static function addresses(string $text): array
    {
        $parts = preg_split('/[\s,;]+/u', trim($text)) ?: [];
        $valid = [];
        $bad = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (filter_var($part, FILTER_VALIDATE_EMAIL) !== false && mb_strlen($part) <= 254) {
                $valid[mb_strtolower($part)] = true;
            } else {
                $bad[] = $part;
            }
        }

        return [array_keys($valid), $bad];
    }

    /**
     * Give $target exactly $roles: grant the new ones first (they never drop out of the site midway),
     * then revoke the others, all in one transaction — a refused step rolls everything back.
     *
     * @param  Collection<int, Role>  $roles
     */
    private function applyRoles(User $target, Collection $roles): bool
    {
        $actor = $this->actor();
        $ceiling = app(RoleHierarchyGuard::class)->levelCeiling($actor);
        try {
            DB::transaction(function () use ($actor, $target, $roles, $ceiling): void {
                $this->giveRoles($target, $roles, $ceiling);
                app(SetMemberCategoryScopes::class)->assertNoneLeftOpen($actor, $target, array_values($roles->all()));
            });
        } catch (AuthorizationException) {
            $locked = $this->lockReason();
            if ($locked !== null) {
                $this->say($locked, 'error');
            }

            return false;
        } catch (CategoryScopeRejectedException) {
            return false;   // they left the website, or a limited actor would leave them working in every category
        }

        return true;
    }

    /**
     * applyRoles(), then the member's category limits on each axis of $changes, all in one
     * transaction: a refused step changes nothing. The roles go first, so the limits are judged on
     * the roles the member ends up with.
     *
     * @param  Collection<int, Role>  $roles
     * @param  array<string, list<int>>  $changes  the new limits by axis ([] = every category of it)
     * @param  list<string>  $before  set to the names of the roles this change replaced
     * @return string|null why nothing was saved, or null when it was
     */
    private function applyRolesAndScopes(User $target, Collection $roles, array $changes, array &$before): ?string
    {
        $actor = $this->actor();
        $ceiling = app(RoleHierarchyGuard::class)->levelCeiling($actor);
        try {
            DB::transaction(function () use ($actor, $target, $roles, $changes, $ceiling, &$before): void {
                if ($changes !== []) {
                    // the category tree before the member's lock (giveRoles), in the order the
                    // category actions and SetMemberCategoryScopes take them: no deadlock with a
                    // category being deleted
                    TaxonomyTree::lock(app(CurrentSite::class)->id());
                }
                $before = $this->giveRoles($target, $roles, $ceiling);
                foreach ($changes as $axis => $ids) {
                    app(SetMemberCategoryScopes::class)->handle($actor, $target, $ids, $axis);
                }
                // a limited actor never leaves the member working in every category of their axis
                app(SetMemberCategoryScopes::class)->assertNoneLeftOpen($actor, $target, array_values($roles->all()));
            });
        } catch (AuthorizationException) {
            $locked = $this->lockReason();
            if ($locked !== null) {
                $this->say($locked, 'error');
            }

            return __('admin.role_change_denied');
        } catch (CategoryScopeRejectedException $e) {
            if ($e->reason === 'not_member') {
                return __('admin.member_not_found');
            }
            // without the plan feature no categories are shown to choose from: someone else must change the roles
            if ($e->reason === 'needs_limits' && ! app(Entitlement::class)->featureEnabled('rbac.category_scopes')) {
                return __('admin.members.pn_sc_err_needs_limits_off');
            }

            return __('admin.members.pn_sc_err_'.$e->reason);
        }

        return null;
    }

    /**
     * Grant $target the roles of $roles they lack, then revoke the others (the caller holds the transaction).
     * The roles held are read once the person is locked: a change someone else is saving is waited for, then seen.
     * Someone removed from the website meanwhile stays removed: only an invitation brings a person in. Someone
     * raised to the actor's own level meanwhile is no longer theirs to change.
     *
     * @param  Collection<int, Role>  $roles
     * @param  int  $ceiling  the level every role of $target must stay below (levelCeiling() of the actor)
     * @return list<string> the names of the roles they held until now
     *
     * @throws AuthorizationException a person or a step out of the actor's reach
     * @throws CategoryScopeRejectedException not_member: they hold no role on the website any more
     */
    private function giveRoles(User $target, Collection $roles, int $ceiling): array
    {
        $actor = $this->actor();
        app(PlatformStaffRoster::class)->lockPerson($target);
        $held = $target->roles()->get();
        if ($held->isEmpty()) {
            throw new CategoryScopeRejectedException('not_member');
        }
        if (Cast::int($held->max('level')) >= $ceiling) {
            throw new AuthorizationException;
        }
        $wanted = $roles->pluck('id')->all();
        $changed = false;
        foreach ($roles as $role) {
            if (! $held->contains('id', $role->id)) {
                app(AssignRole::class)->handle($actor, $target, $role);
                $changed = true;
            }
        }
        foreach ($held as $existing) {
            if ($existing instanceof Role && ! in_array($existing->id, $wanted, true)) {
                app(RevokeRole::class)->handle($actor, $target, $existing);
                $changed = true;
            }
        }
        // the member hears of it ("Bạn sẽ nhận chuông khi được cấp quyền"), in this transaction:
        // a refused save tells nobody; never the person making the change
        if ($changed && $target->id !== $actor->id) {
            $target->notify(new SiteNotice('member.role_changed', [
                ...SitePersonName::actorFacts($actor, app(CurrentSite::class)->id()),
                // the roles' names, not their labels: the member reads them in their own language
                'roles' => $roles->sortByDesc('level')->map(fn (Role $role): array => ['name' => $role->name, 'system' => (bool) $role->is_system])->values()->all(),
            ]));
        }

        return Cast::strings($held->pluck('name')->all());
    }

    /** The site's name for the invitation mail (its host when it has none). */
    private function siteName(int $siteId): string
    {
        $name = Site::query()->whereKey($siteId)->value('name');

        return is_string($name) && $name !== '' ? $name : request()->getHost();
    }

    /** The site has mailed DAILY_LIMIT invitations in the last 24 hours: inviting and re-sending wait. */
    private function siteFull(): bool
    {
        return app(InviteMember::class)->sentToday(app(CurrentSite::class)->id()) >= InviteMember::DAILY_LIMIT;
    }

    /** After a refusal: $target is out of the actor's reach by now, and nothing else (a website closed for changes) refused it. */
    private function raisedMeanwhile(User $target): bool
    {
        return $this->lockReason() === null && ! $this->touchable($target);
    }

    /** Whether the actor may change $target at all: not themselves, and every role strictly below their own level. */
    private function touchable(User $target): bool
    {
        $actor = $this->actor();
        if ($target->id === $actor->id) {
            return false;
        }
        $max = $target->roles()->max('level');

        return (is_numeric($max) ? (int) $max : 0) < app(RoleHierarchyGuard::class)->levelCeiling($actor);
    }

    /**
     * The categories each limited member on the page may work in, by user id, then axis (names in
     * the site's default language), each with whether the member's roles work on that axis today
     * (design 22: "(đang không áp dụng)" when they do not). Owners and admins are never limited,
     * whatever rows exist. Product limits are listed only where the website sells products.
     *
     * @param  Collection<int, User>  $rows
     * @return array<int, array<string, array{names: list<string>, off: bool}>>
     */
    private function scopeNames(Collection $rows, int $siteId): array
    {
        $ids = array_values($rows->filter(fn (User $u): bool => Cast::int($u->roles->max('level')) < CategoryScopes::EXEMPT_LEVEL)->map(fn (User $u): int => (int) $u->id)->all());
        $roots = [];
        foreach (app(CategoryScopes::class)->rootIdsOfEachAxis($ids) as $axis => $byUser) {
            foreach ($byUser as $userId => $taxonomyIds) {
                $roots[$userId] = [...$roots[$userId] ?? [], ...$taxonomyIds];
            }
        }
        $named = $this->namedRoots($roots, $siteId);
        if ($named === []) {
            return [];
        }
        // only the members with limits: their roles' permissions say whether each axis applies
        $limited = $rows->filter(fn (User $u): bool => isset($named[$u->id]));
        $limited->loadMissing('roles.permissions');
        $out = [];
        foreach ($limited as $member) {
            $roles = array_values(array_filter($member->roles->all(), fn (mixed $role): bool => $role instanceof Role));
            foreach ($named[$member->id] as $axis => $names) {
                if ($axis === CategoryScopes::PRODUCTS && ! $this->catalogOn()) {
                    continue;
                }
                $works = $axis === CategoryScopes::PRODUCTS ? InviteMemberWithCategories::managesProducts($roles) : InviteMemberWithCategories::writesPosts($roles);
                $out[$member->id][$axis] = ['names' => $names, 'off' => ! $works];
            }
        }

        return $out;
    }

    /**
     * The categories each invitation on the page limits its new member to, by invitation id, then
     * axis, by name (in the site's default language). Product limits are listed only where the
     * website sells products.
     *
     * @param  BaseCollection<int, Invitation>  $rows
     * @return array<int, array<string, list<string>>>
     */
    private function invitationScopeNames(BaseCollection $rows, int $siteId): array
    {
        $ids = array_values(array_map(static fn (mixed $id): int => Cast::int($id), $rows->pluck('id')->all()));
        $named = $this->namedRoots(app(CategoryScopes::class)->invitationRootIdsOf($ids), $siteId);
        foreach ($named as $id => $byAxis) {
            if (isset($byAxis[CategoryScopes::PRODUCTS]) && ! $this->catalogOn()) {
                unset($named[$id][CategoryScopes::PRODUCTS]);
            }
        }

        return array_filter($named);
    }

    /**
     * Category ids by owner, as names by owner and axis (the vocabulary of each category, sorted),
     * read in one query.
     *
     * @param  array<int, list<int>>  $roots
     * @return array<int, array<string, list<string>>>
     */
    private function namedRoots(array $roots, int $siteId): array
    {
        if ($roots === []) {
            return [];
        }
        $label = [];
        foreach (DB::table('taxonomy_translations as tt')
            ->join('taxonomies as t', fn (JoinClause $join) => $join->on('t.id', '=', 'tt.taxonomy_id')->on('t.site_id', '=', 'tt.site_id'))
            ->where('tt.site_id', $siteId)
            ->where('tt.locale', app(SiteLocale::class)->default())
            ->whereIn('tt.taxonomy_id', array_values(array_unique(array_merge(...array_values($roots)))))
            ->whereIn('t.vocabulary', CategoryScopes::AXES)
            ->limit(1000)
            ->get(['tt.taxonomy_id', 'tt.name', 't.vocabulary']) as $row) {
            $label[Cast::int($row->taxonomy_id)] = [Cast::string($row->vocabulary), Cast::string($row->name)];
        }
        $names = [];
        foreach ($roots as $ownerId => $taxonomyIds) {
            foreach ($taxonomyIds as $taxonomyId) {
                if (isset($label[$taxonomyId])) {
                    [$axis, $name] = $label[$taxonomyId];
                    $names[$ownerId][$axis][] = $name;
                }
            }
            foreach ($names[$ownerId] ?? [] as $axis => $list) {
                sort($list);
                $names[$ownerId][$axis] = $list;
            }
        }

        return $names;
    }

    /** A member of the CURRENT site (holds a role in its team), addressed by public ulid. */
    private function siteMember(string $ulid): ?User
    {
        if (! Str::isUlid($ulid)) {
            return null;
        }

        return User::query()
            ->where('ulid', $ulid)
            ->whereExists(fn (Builder $membership): Builder => $membership->selectRaw('1')
                ->from('model_has_roles')
                ->whereColumn('model_has_roles.model_id', 'users.id')
                ->where('model_has_roles.model_type', User::class)
                ->where('model_has_roles.site_id', app(CurrentSite::class)->id()))
            ->first();
    }

    /**
     * This site's roles among $names (unknown names are dropped).
     *
     * @param  list<string>  $names
     * @return Collection<int, Role>
     */
    private function siteRoles(array $names): Collection
    {
        $names = array_values(array_unique(array_filter($names, fn (string $n): bool => $n !== '')));
        if ($names === []) {
            return new Collection;
        }

        return Role::query()
            ->where('site_id', app(CurrentSite::class)->id())
            ->whereIn('name', $names)
            ->get();
    }

    /**
     * A short message at the bottom of the screen; with $undo the member's earlier roles, so
     * "Hoàn tác" can give them back.
     *
     * @param  array{ulid: string, roles: list<string>}|null  $undo
     */
    private function say(string $message, string $tone = 'success', ?array $undo = null, bool $reload = false): void
    {
        $this->toast = $message;
        $this->toastTone = $tone;
        $this->undoRoles = $undo;
        $this->toastReload = $reload;
        $this->toastSeq++;
    }

    /**
     * Support staff signed in as a member, and platform staff with no role on this website, change
     * nobody's membership (MembershipLock — the actions refuse too): say so and stop.
     */
    private function refusedLocked(): bool
    {
        $locked = $this->lockReason();
        if ($locked !== null) {
            $this->say($locked, 'error');

            return true;
        }

        return false;
    }

    /** Why members cannot be changed here by this person, in the screen's words; null when they can. */
    private function lockReason(): ?string
    {
        return app(MembershipLock::class)->reason($this->actor(), app(CurrentSite::class)->id());
    }

    /** May this person manage the website's members? Their real permission here (MembershipLock::permits — never the platform bypass for staff who hold a role). */
    private function open(): bool
    {
        return app(MembershipLock::class)->permits($this->actor(), app(CurrentSite::class)->id(), 'users.manage');
    }

    /** May this person send invitations here? As open(), for `users.invite`. */
    private function mayInvite(): bool
    {
        return app(MembershipLock::class)->permits($this->actor(), app(CurrentSite::class)->id(), 'users.invite');
    }

    private function actor(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** Public properties come from the browser: keep only values the screen knows. */
    private function clean(): void
    {
        $this->search = mb_substr($this->search, 0, MemberDirectory::SEARCH_MAX);
        $this->groups = array_slice(array_values(array_unique(array_filter(Cast::strings($this->groups), fn (string $v): bool => $v !== '' && mb_strlen($v) <= 125))), 0, 50);
        $this->per = in_array($this->per, MemberDirectory::PER_PAGE, true) ? $this->per : 20;
        $this->after = self::ulidOr($this->after);
        $this->before = self::ulidOr($this->before);
        $this->sort = in_array($this->sort, MemberDirectory::SORTS, true) ? $this->sort : MemberDirectory::SORT_LEVEL;
        $this->invSort = in_array($this->invSort, InvitationDirectory::SORTS, true) ? $this->invSort : InvitationDirectory::SORT_SENT;
        $this->tab = $this->tab === 'loi-moi' ? 'loi-moi' : '';
        $this->state = in_array($this->state, InvitationDirectory::STATES, true) ? $this->state : 'pending';
        // only known keys, in the menu's order, whatever the browser or the stored choice holds
        $this->memberCols = array_values(array_intersect(self::MEMBER_COLS, Cast::strings($this->memberCols)));
        $this->inviteCols = array_values(array_intersect(self::INVITE_COLS, Cast::strings($this->inviteCols)));
    }

    private static function ulidOr(string $value): string
    {
        return Str::isUlid($value) ? strtoupper($value) : '';
    }

    /**
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    private function page(string $view, string $title, array $data): View
    {
        $page = view($view, $data);
        $page->title($title);

        return $page;
    }

    /**
     * Queue the invitation mail. Everything is composed here, in the request: the worker has no
     * host to build the link from and no site context to read names in. Same mail for every
     * address — the invitation page decides whether to sign in or create the account. It leaves
     * after the commit: a link whose invitation was rolled back would open nothing.
     *
     * @param  list<array{name: string, system: bool}>  $roles
     */
    private function mailInvitation(IssuedInvitation $issued, User $actor, string $siteName, array $roles): void
    {
        $invitation = $issued->invitation;
        $expiresAt = app(SiteTime::class)->forDisplay($invitation->expires_at);
        $facts = SitePersonName::actorFacts($actor, $invitation->site_id);

        $notification = (new MemberInvitationNotification(
            acceptUrl: AdminPlane::accountRoute('invitations.accept', ['token' => $issued->token]),
            siteName: $siteName,
            inviterName: $facts['by_platform'] === true ? null : ($facts['actor'] ?? ''),
            roles: $roles,
            personalMessage: $invitation->message,
            expiresOn: $expiresAt?->format('d/m/Y H:i') ?? '',
        ))->validUntil($invitation->expires_at)->forCurrentSite();

        Notification::route('mail', $invitation->email)
            ->notify($notification->locale(app(SiteLocale::class)->default())->afterCommit());
    }
}
