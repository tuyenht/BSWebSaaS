<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Users\Concerns;

use App\Modules\Admin\Support\Members\InvitationDirectory;
use App\Modules\Admin\Support\Members\MemberDirectory;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Rbac\Models\Role;
use App\Modules\Rbac\Support\RoleHierarchyGuard;
use App\Modules\Rbac\Support\RoleLabel;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Model;

/**
 * «Việc dọn dẹp còn làm được»: what the website's owner still does on the members screen while the
 * plan does not have it — remove a member, withdraw a waiting invitation. Both are the screen's own
 * askRemove()/confirmRemove() and askRevoke()/confirmRevoke(), with the same rules, questions and
 * audit lines; only the list is drawn here, under the locked card. Members and invitations are each
 * read page by page from a cursor, as in the screen's two tables.
 *
 * GatesMembersPlan decides who gets it; everyone else sees the locked card and nothing is read.
 */
trait CleansUpMembers
{
    /** The values the browser may change while only the clean-up is open: the two questions closing, and the page size. */
    private const array CLEAN_UP_VALUES = ['confirmOpen', 'revokeOpen', 'per'];

    /** The page of waiting invitations under the members (an invitation's ulid). */
    public string $invAfter = '';

    public string $invBefore = '';

    public function olderInvitations(string $ulid): void
    {
        $this->ensureOpen(cleanUp: true);
        $this->invAfter = self::ulidOr($ulid);
        $this->invBefore = '';
    }

    public function newerInvitations(string $ulid): void
    {
        $this->ensureOpen(cleanUp: true);
        $this->invBefore = self::ulidOr($ulid);
        $this->invAfter = '';
    }

    /**
     * The list and its open question.
     *
     * @return array{members: list<array{ulid: string, name: string, sub: string, why: string|null}>, invitations: list<array{ulid: string, name: string, sub: string, why: string|null}>, older: string|null, newer: string|null, invOlder: string|null, invNewer: string|null, empty: bool, removeMember: User|null, revoking: Invitation|null}
     */
    private function cleanUpView(): array
    {
        $this->clean();
        $this->invAfter = self::ulidOr($this->invAfter);
        $this->invBefore = self::ulidOr($this->invBefore);
        $directory = app(MemberDirectory::class);
        $invitations = app(InvitationDirectory::class);
        $guard = app(RoleHierarchyGuard::class);
        $actor = $this->actor();

        $page = $directory->page('', [], $this->per, $this->after, $this->before);
        if ($page['rows']->isEmpty() && $this->after.$this->before !== '') {
            // the last ones of that page were just removed
            $this->after = $this->before = '';
            $page = $directory->page('', [], $this->per, '', '');
        }
        $waiting = $invitations->page('pending', '', [], $this->per, $this->invAfter, $this->invBefore);
        if ($waiting['rows']->isEmpty() && $this->invAfter.$this->invBefore !== '') {
            $this->invAfter = $this->invBefore = '';
            $waiting = $invitations->page('pending', '', [], $this->per, '', '');
        }

        $ceiling = $guard->levelCeiling($actor);
        $members = [];
        foreach ($page['rows'] as $member) {
            $members[] = [
                'ulid' => $member->ulid,
                'name' => $member->name,
                'sub' => self::roleNames($member->roles),
                // the rule of touchable(), on the roles the page already read
                'why' => match (true) {
                    $member->id === $actor->id => Cast::string(__('admin.members.why_you')),
                    Cast::int($member->roles->max('level')) >= $ceiling => Cast::string(__('admin.members.why_level')),
                    default => null,
                },
            ];
        }
        $rows = [];
        if ($waiting['rows']->isNotEmpty()) {
            $grantable = Cast::strings($guard->assignableRoles($actor)->pluck('name')->all());
            foreach ($waiting['rows'] as $invitation) {
                $rows[] = [
                    'ulid' => $invitation->ulid,
                    'name' => $invitation->email,
                    'sub' => __('admin.members.clean_waiting', ['roles' => self::roleNames($invitation->roles)]),
                    'why' => self::invitationGrantable($invitation, $grantable) ? null : Cast::string(__('admin.members.inv_why_level_short')),
                ];
            }
        }
        $alone = $members === [] || (count($members) === 1 && $page['older'] === null && $page['newer'] === null && $page['rows']->first()?->id === $actor->id);

        return [
            'members' => $members,
            'invitations' => $rows,
            'older' => $page['older'],
            'newer' => $page['newer'],
            'invOlder' => $waiting['older'],
            'invNewer' => $waiting['newer'],
            'empty' => $alone && $rows === [],
            'removeMember' => $this->confirmOpen && ! $this->removeBulk ? $this->siteMember($this->removeFor) : null,
            'revoking' => $this->revokeOpen ? $this->siteInvitation($this->revokeFor) : null,
        ];
    }

    /** After a removal or a withdrawal the row and its button are gone: the focus goes to the list's heading. */
    private function focusCleanUp(): void
    {
        if (! $this->membersInPlan()) {
            $this->js("setTimeout(() => document.getElementById('members-clean-h')?.focus(), 80)");
        }
    }

    /**
     * The roles as the list names them, highest first.
     *
     * @param  iterable<Model>  $roles
     */
    private static function roleNames(iterable $roles): string
    {
        $names = [];
        foreach ($roles as $role) {
            if ($role instanceof Role) {
                $names[] = ['level' => $role->level, 'name' => RoleLabel::for($role)];
            }
        }
        usort($names, fn (array $a, array $b): int => $b['level'] <=> $a['level']);

        return implode(', ', array_column($names, 'name'));
    }
}
