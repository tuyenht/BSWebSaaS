<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Cms\Models\EditSession;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Registry\PermissionRegistry;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Who has a page, a post or a product of the current website open in its editor (edit_sessions).
 *
 * The open editor calls touch() about every 30 seconds and leave() when it closes; a person not seen
 * for LIVE_SECONDS counts as gone, so a closed laptop or a lost leave() holds nothing for longer.
 * This class tells who is there and nothing more: it asks no right. A caller asks the policy (the
 * right to change the item) before touch().
 *
 * It lives in Cms because Catalog builds on Cms and never the other way round; so an item is named by
 * its kind and id, never by the product's class.
 *
 * Who is «a person»: the one at the keyboard. In a support session the platform's staff member is
 * signed in AS a member, so the row carries the staff member: the member whose account it is sees that
 * somebody else is working, and is seen beside them. How a person is named to the others:
 *  - somebody with a role on this website: their name;
 *  - the platform's staff (a platform role, none here): «Nhân viên hỗ trợ», never a name or an e-mail;
 *  - anybody else (removed from the website a moment ago): not named at all.
 *
 * Holds the request's website: scoped, never kept in an object that outlives the request.
 */
final readonly class EditPresence
{
    /** How long a person counts as present after their last sign of life: three missed beats. */
    public const int LIVE_SECONDS = 90;

    public function __construct(private CurrentSite $current, private SupportSession $support) {}

    /**
     * $user is working on this item now. One statement: a new row, or the row renewed, which keeps
     * started_at while the person was still present and starts it again when they had been gone.
     */
    public function touch(EditTargetKind $kind, int $targetId, User $user): void
    {
        $now = CarbonImmutable::now();
        $still = "edit_sessions.seen_at > excluded.seen_at - interval '".self::LIVE_SECONDS." seconds'";

        EditSession::query()->upsert(
            [[
                'site_id' => $this->current->id(),
                $kind->column() => $targetId,
                'user_id' => $this->person($user),
                'started_at' => $now,
                'seen_at' => $now,
            ]],
            ['site_id', $kind->column(), 'user_id'],
            [
                'started_at' => DB::raw("case when {$still} then edit_sessions.started_at else excluded.started_at end"),
                'seen_at' => DB::raw('excluded.seen_at'),
            ],
        );
    }

    /**
     * $user closed this item. A second tab of the same person shares the row: its next beat puts it
     * back.
     */
    public function leave(EditTargetKind $kind, int $targetId, User $user): void
    {
        EditSession::query()->where($kind->column(), $targetId)->where('user_id', $this->person($user))->delete();
    }

    /**
     * The other people on each of these items, whoever came first ahead: one query for a whole page of
     * a list. An item nobody else has open is not in the answer.
     *
     * @param  list<int>  $targetIds
     * @return array<int, non-empty-list<array{name: string, since: CarbonImmutable}>> by item id
     */
    public function othersOn(EditTargetKind $kind, array $targetIds, User $viewer): array
    {
        if ($targetIds === [] || ! $this->current->hasId()) {
            return [];
        }

        // the highest site_id among the person's roles here and on the platform: this website's id for
        // a member, the platform's 0 for staff, null for neither
        $standing = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereNull('roles.deleted_at')
            ->whereColumn('model_has_roles.model_id', 'edit_sessions.user_id')
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->whereIn('model_has_roles.site_id', [PermissionRegistry::PLATFORM_TEAM_ID, $this->current->id()])
            ->selectRaw('max(model_has_roles.site_id)');

        $rows = EditSession::query()
            ->join('users', 'users.id', '=', 'edit_sessions.user_id')
            ->whereIn('edit_sessions.'.$kind->column(), $targetIds)
            ->where('edit_sessions.user_id', '<>', $this->person($viewer))
            ->where('edit_sessions.seen_at', '>', CarbonImmutable::now()->subSeconds(self::LIVE_SECONDS))
            ->orderBy('edit_sessions.started_at')->orderBy('edit_sessions.id')
            ->select(['edit_sessions.'.$kind->column(), 'edit_sessions.started_at', 'users.name'])
            ->selectSub($standing, 'standing')
            ->get();

        $others = [];
        foreach ($rows as $row) {
            $standing = $row->getAttribute('standing');
            if ($standing === null) {
                continue;
            }
            $others[Cast::int($row->getAttribute($kind->column()))][] = [
                'name' => self::nameOf(Cast::int($standing), Cast::string($row->getAttribute('name'))),
                'since' => $row->started_at,
            ];
        }

        return $others;
    }

    /** The name of the first other person on this item, or null when $viewer has it to themselves. */
    public function heldByOther(EditTargetKind $kind, int $targetId, User $viewer): ?string
    {
        return $this->othersOn($kind, [$targetId], $viewer)[$targetId][0]['name'] ?? null;
    }

    private static function nameOf(int $standing, string $name): string
    {
        if ($standing === PermissionRegistry::PLATFORM_TEAM_ID) {
            return __('admin.support.staff');
        }

        return trim($name) !== '' ? trim($name) : __('entries.unnamed');
    }

    /** The account at the keyboard: the staff member while $user is the one a support session is signed in as. */
    private function person(User $user): int
    {
        $id = Cast::int($user->getKey());

        return Auth::id() === $id ? ($this->support->current()['staff_id'] ?? $id) : $id;
    }
}
