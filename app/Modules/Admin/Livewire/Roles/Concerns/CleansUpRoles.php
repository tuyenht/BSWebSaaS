<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Roles\Concerns;

use App\Modules\Admin\Support\Members\InvitationDirectory;
use App\Modules\Admin\Support\Members\MemberDirectory;
use App\Modules\Admin\Support\Members\RoleAbilities;
use App\Modules\Rbac\Models\Role;
use App\Modules\Tenancy\Context\CurrentSite;
use Livewire\Attributes\Locked;

/**
 * «Việc dọn dẹp còn làm được»: what the website's owner still does on the roles screen while the plan
 * does not have it — delete a role of the site's own (askDelete()/confirmAsk(), the screen's own), and
 * «Bớt quyền», the screen's editor in a mode where a permission can only be unticked. Its save goes
 * through UpdateCustomRole::takeAway(), which compares with the role as it is stored then.
 *
 * GatesRolesPlan decides who gets it; everyone else sees the locked card and no role is read.
 */
trait CleansUpRoles
{
    /** The values the browser may change while only the clean-up is open: the question closing, and «Tìm việc» of the editor. */
    private const array CLEAN_UP_VALUES = ['asking', 'permSearch'];

    /** The editor only takes permissions away; set by openTrim() alone. */
    #[Locked]
    public bool $trim = false;

    /** «Bớt quyền»: the editor of a role of the site's own, for taking permissions away. */
    public function openTrim(string $name): void
    {
        $this->ensureOpen(cleanUp: true);
        $found = $this->siteRole($name);
        if (! $found instanceof Role) {
            $this->say(__('admin.members.x_gone'), 'error', reload: true);

            return;
        }
        abort_if($found->is_system, 403);   // the list never offers it
        $lock = $this->writeLock();
        if ($lock !== null || ! $this->manageable($found)) {
            $this->say($lock ?? $this->reasonText('changed_elsewhere'), 'error', reload: $lock === null);

            return;
        }
        $this->resetEditor();
        $this->explainRole = '';
        $this->role = $found->name;
        $this->loadEditor($found);
        $this->mode = 'sua';
        $this->trim = true;
        $this->js("window.scrollTo(0, 0); setTimeout(() => document.getElementById('roles-edit-title')?.focus(), 80)");
    }

    /**
     * The roles of the site's own, highest first (CustomRoleRules::MAX_CUSTOM_ROLES at most), and the open question.
     *
     * @return array{rows: list<array{key: string, sub: string, can: bool}>, dialog: array{title: string, lines: list<string>, ok: string|false, cancel: string, danger: bool, icon: string}|null}
     */
    private function cleanUpView(): array
    {
        $roles = Role::query()->where('site_id', app(CurrentSite::class)->id())->get(['id', 'name', 'level', 'is_system', 'site_id']);
        $own = $roles->where('is_system', false)->sortBy([['level', 'desc'], ['name', 'asc']]);
        if ($own->isEmpty()) {
            return ['rows' => [], 'dialog' => null];
        }
        $members = app(MemberDirectory::class)->counts()['roles'];
        $invites = app(InvitationDirectory::class)->roleCounts('pending');
        $rows = [];
        foreach ($own as $role) {
            $rows[] = [
                'key' => $role->name,
                'sub' => RoleAbilities::position($role, $roles).' · '.self::membersText($members[$role->name] ?? 0, $invites[$role->name] ?? 0),
                'can' => $this->manageable($role),
            ];
        }

        return ['rows' => $rows, 'dialog' => $this->dialogView($members, $invites)];
    }

    /** After a delete, or on leaving the editor, the button pressed is gone: the focus goes to the list's heading. */
    private function focusCleanUp(): void
    {
        if (! $this->inPlan('roles')) {
            $this->js("setTimeout(() => document.getElementById('roles-clean-h')?.focus(), 80)");
        }
    }
}
