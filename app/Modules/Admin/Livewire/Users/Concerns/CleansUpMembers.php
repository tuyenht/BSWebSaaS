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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * «Việc dọn dẹp còn làm được»: what the website's owner still does on the members screen while the
 * plan does not have it — remove a member, withdraw a waiting invitation. Both are the screen's own
 * askRemove()/confirmRemove() and askRevoke()/confirmRevoke(), with the same rules, questions and
 * audit lines; only the list is drawn here, under the locked card, in two parts: the members and the
 * waiting invitations, each read page by page from a cursor, as in the screen's two tables. The roles
 * screen leads here with one role chosen (?nhom=…): the list then keeps to its holders and their
 * invitations, a line above it says so and «Xem tất cả» takes the filter off; each part's heading counts
 * the matching against all of that part. A role nobody holds any more says that no one matches. A role
 * name the website does not have is left out of the filter.
 *
 * GatesMembersPlan decides who gets it; everyone else sees the locked card and nothing is read.
 */
trait CleansUpMembers
{
    /** The values the browser may change while only the clean-up is open: the two questions closing. */
    private const array CLEAN_UP_VALUES = ['confirmOpen', 'revokeOpen'];

    /** Rows on a page of each part. */
    private const int CLEAN_UP_PER = 10;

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

    /** «Xem tất cả»: the role filter goes and both parts start from their first page. */
    public function showAllCleanUp(): void
    {
        $this->ensureOpen(cleanUp: true);
        $this->groups = [];
        $this->after = $this->before = $this->invAfter = $this->invBefore = '';
        $this->focusCleanUp();
    }

    /**
     * The list and its open question.
     *
     * @return array{members: list<array{ulid: string, name: string, sub: string, why: string|null}>, invitations: list<array{ulid: string, name: string, sub: string, why: string|null}>, older: string|null, newer: string|null, from: int, total: int, invOlder: string|null, invNewer: string|null, invFrom: int, invTotal: int, filter: string|null, all: int|null, invAll: int|null, nobody: bool, empty: bool, listed: bool, removeMember: User|null, revoking: Invitation|null}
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

        // the filter keeps only roles this website has: the address may name anything
        $filterRoles = $this->siteRoles($this->groups);
        if ($this->groups !== []) {
            $this->groups = array_values(array_intersect($this->groups, Cast::strings($filterRoles->pluck('name')->all())));
        }
        $filtered = $this->groups !== [];
        [$page, $waiting] = $this->cleanUpPages($directory, $invitations);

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

        // under a filter the parts are drawn only when something in them can be acted on, or there is another page to read
        $actionable = in_array(null, array_column([...$members, ...$rows], 'why'), true)
            || array_filter([$page['older'], $page['newer'], $waiting['older'], $waiting['newer']]) !== [];

        return [
            'members' => $members,
            'invitations' => $rows,
            'older' => $page['older'],
            'newer' => $page['newer'],
            'from' => $page['newer'] === null ? 1 : $directory->countBefore($page['newer'], $this->groups) + 1,
            'total' => $directory->matchCount('', $this->groups),
            'invOlder' => $waiting['older'],
            'invNewer' => $waiting['newer'],
            'invFrom' => $waiting['newer'] === null ? 1 : $invitations->countBefore('pending', $waiting['newer'], $this->groups) + 1,
            'invTotal' => $invitations->matchCount('pending', '', $this->groups),
            'filter' => $filtered ? self::roleNames($filterRoles) : null,
            'all' => $filtered && $members !== [] ? $directory->matchCount('', []) : null,
            'invAll' => $filtered && $rows !== [] ? $invitations->matchCount('pending', '', []) : null,
            'nobody' => $filtered && $members === [] && $rows === [],
            'empty' => ! $filtered && self::onlyThemselves($page, $actor) && $rows === [],
            'listed' => $filtered ? $actionable : ! (self::onlyThemselves($page, $actor) && $rows === []),
            'removeMember' => $this->confirmOpen && ! $this->removeBulk ? $this->siteMember($this->removeFor) : null,
            'revoking' => $this->revokeOpen ? $this->siteInvitation($this->revokeFor) : null,
        ];
    }

    /**
     * The page of members and the page of waiting invitations in view; a page whose last rows were just removed gives way to the first.
     *
     * @return array{0: array{rows: Collection<int, User>, older: ?string, newer: ?string}, 1: array{rows: Collection<int, Invitation>, older: ?string, newer: ?string}}
     */
    private function cleanUpPages(MemberDirectory $directory, InvitationDirectory $invitations): array
    {
        $page = $directory->page('', $this->groups, self::CLEAN_UP_PER, $this->after, $this->before);
        if ($page['rows']->isEmpty() && $this->after.$this->before !== '') {
            $this->after = $this->before = '';
            $page = $directory->page('', $this->groups, self::CLEAN_UP_PER, '', '');
        }
        $waiting = $invitations->page('pending', '', $this->groups, self::CLEAN_UP_PER, $this->invAfter, $this->invBefore);
        if ($waiting['rows']->isEmpty() && $this->invAfter.$this->invBefore !== '') {
            $this->invAfter = $this->invBefore = '';
            $waiting = $invitations->page('pending', '', $this->groups, self::CLEAN_UP_PER, '', '');
        }

        return [$page, $waiting];
    }

    /**
     * No member on the list but, at most, the one reading it.
     *
     * @param  array{rows: Collection<int, User>, older: ?string, newer: ?string}  $page
     */
    private static function onlyThemselves(array $page, User $actor): bool
    {
        return $page['rows']->isEmpty()
            || ($page['rows']->count() === 1 && $page['older'] === null && $page['newer'] === null && $page['rows']->first()->id === $actor->id);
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
