<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Members;

use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Models\Invitation;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * The current site's invitations, read page by page for the "Lời mời" tab of the members screen.
 * `invitations` is a tenant table (RLS on site_id); every read here also names the site, so the
 * planner keeps to the site's own rows.
 *
 * An invitation is in exactly one state: accepted, revoked (withdrawn and never accepted), expired
 * (neither, and past its expiry) or pending. Last-sent invitation first by default (a resend moves it to the top; or soonest expiry, or email A → Z; SORTS), always then by id,
 * and paged by a keyset cursor on that pair addressed by the boundary invitation's ulid, so the
 * (site_id, sent_at) index serves the page and a page never counts the rows it skips (the rows
 * show when each was last mailed, the date the order follows). The search matches the email as typed, case-insensitively
 * (`%` and `_` only match themselves).
 *
 * The per-state counts are live and read only on the invitations tab; the "Lời mời" tab label
 * counts the waiting invitations only up to TAB_CAP + 1 ("99+").
 */
final class InvitationDirectory
{
    /** @var list<string> the states, in the order the screen offers them */
    public const array STATES = ['pending', 'expired', 'revoked', 'accepted'];

    /** The "Lời mời" tab label counts the waiting invitations up to this, then reads "99+". */
    public const int TAB_CAP = 99;

    public const string SORT_SENT = 'sent';

    public const string SORT_EXPIRES = 'exp';

    public const string SORT_EMAIL = 'em';

    /** @var list<string> the orders the tab offers; the first is the default (last sent first) */
    public const array SORTS = [self::SORT_SENT, self::SORT_EXPIRES, self::SORT_EMAIL];

    public function __construct(private readonly CurrentSite $site) {}

    /**
     * One page of invitations in $state, with the cursors of the pages either side (null: no page that way).
     *
     * @param  list<string>  $roles  role names to keep (any of them); [] keeps every invitation
     * @return array{rows: Collection<int, Invitation>, older: ?string, newer: ?string}
     */
    public function page(string $state, string $search, array $roles, int $per, string $after, string $before, string $sort = self::SORT_SENT): array
    {
        $sort = in_array($sort, self::SORTS, true) ? $sort : self::SORT_SENT;
        // the order's key column and its direction; the id tie-break runs the same way
        [$column, $descending] = match ($sort) {
            self::SORT_EXPIRES => ['expires_at', false],
            self::SORT_EMAIL => ['email', false],
            default => ['sent_at', true],
        };
        $query = $this->filtered($state, $search, $roles)
            ->select(['invitations.id', 'invitations.ulid', 'invitations.site_id', 'invitations.email', 'invitations.message', 'invitations.invited_by',
                'invitations.sent_at', 'invitations.expires_at', 'invitations.accepted_at', 'invitations.revoked_at'])
            ->with(['roles:id,name,level,is_system', 'inviter:id,ulid,name']);

        $cursor = $after !== '' ? $this->cursorOf($after, $column) : ($before !== '' ? $this->cursorOf($before, $column) : null);
        $backwards = $after === '' && $before !== '' && $cursor !== null;
        if ($cursor !== null) {
            // the next page holds the pairs after the boundary in the order's direction, the previous page the ones before
            $query->whereRaw('(invitations.'.$column.', invitations.id) '.($descending !== $backwards ? '<' : '>').' (?, ?)', [$cursor['key'], $cursor['id']]);
        }

        $direction = $descending !== $backwards ? 'desc' : 'asc';
        $rows = $query->orderBy('invitations.'.$column, $direction)->orderBy('invitations.id', $direction)->limit($per + 1)->get();
        $more = $rows->count() > $per;
        $rows = $rows->take($per);
        if ($backwards) {
            $rows = $rows->reverse();
        }
        $rows = $rows->values();

        $first = $rows->first();
        $last = $rows->last();
        $hasNext = $backwards ? true : $more;
        $hasPrev = $backwards ? $more : $cursor !== null;

        return [
            'rows' => $rows,
            'older' => $hasNext && $last instanceof Invitation ? $last->ulid : null,
            'newer' => $hasPrev && $first instanceof Invitation ? $first->ulid : null,
        ];
    }

    /**
     * How many invitations the site has in each state — one statement.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $now = now();
        $row = DB::table('invitations')
            ->where('site_id', $this->site->id())
            ->selectRaw(
                'count(*) filter (where accepted_at is null and revoked_at is null and expires_at > ?) as pending,
                 count(*) filter (where accepted_at is null and revoked_at is null and expires_at <= ?) as expired,
                 count(*) filter (where revoked_at is not null and accepted_at is null) as revoked,
                 count(*) filter (where accepted_at is not null) as accepted',
                [$now, $now],
            )
            ->first();

        $counts = [];
        foreach (self::STATES as $state) {
            $counts[$state] = Cast::int($row->{$state} ?? 0);
        }

        return $counts;
    }

    /**
     * How many invitations wait for an answer, counted up to TAB_CAP + 1 (the "Lời mời" tab label,
     * shown on both tabs): a read of at most TAB_CAP + 1 rows, served by the partial index on the
     * site's open invitations, whatever the site's history holds.
     */
    public function pendingUpTo(): int
    {
        $rows = DB::table('invitations')->where('site_id', $this->site->id())->selectRaw('1');
        $this->inState($rows, 'pending');

        return Cast::int(DB::query()->fromSub($rows->limit(self::TAB_CAP + 1), 'bounded')->count());
    }

    /**
     * Per role name, how many invitations in $state carry it (the role filter's counts) — one statement.
     *
     * @return array<string, int>
     */
    public function roleCounts(string $state): array
    {
        $siteId = $this->site->id();
        $query = DB::table('invitation_roles as ir')
            ->join('roles as r', 'r.id', '=', 'ir.role_id')
            ->whereNull('r.deleted_at')   // an expired or withdrawn invitation may still name a role in the trash
            ->join('invitations', function (JoinClause $join) use ($siteId): void {
                $join->on('invitations.id', '=', 'ir.invitation_id')->where('invitations.site_id', '=', $siteId);
            })
            ->where('ir.site_id', $siteId);
        $this->inState($query, $state);

        $counts = [];
        foreach ($query->selectRaw('r.name as role_name, count(distinct ir.invitation_id) as n')->groupBy('r.name')->pluck('n', 'role_name') as $name => $n) {
            $counts[(string) $name] = Cast::int($n);
        }

        return $counts;
    }

    /**
     * How many invitations in $state match the search and the roles (the "N trong M" line).
     *
     * @param  list<string>  $roles
     */
    public function matchCount(string $state, string $search, array $roles): int
    {
        return $this->filtered($state, $search, $roles)->count();
    }

    /**
     * How many invitations in $state carrying $roles ([] = any) stand before $ulid in the «last sent first»
     * order: where a page starts in the whole list («11–20 / 25»). 0 for a ulid that is not an invitation here.
     *
     * @param  list<string>  $roles
     */
    public function countBefore(string $state, string $ulid, array $roles): int
    {
        $cursor = $this->cursorOf($ulid, 'sent_at');

        return $cursor === null ? 0 : $this->filtered($state, '', $roles)
            ->whereRaw('(invitations.sent_at, invitations.id) > (?, ?)', [$cursor['key'], $cursor['id']])
            ->count();
    }

    /**
     * Which of $userIds still hold a role on this site: an inviter who left reads "Người đã rời website".
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public function stillMembers(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return array_values(array_map(Cast::int(...), DB::table('model_has_roles')
            ->where('site_id', $this->site->id())
            ->where('model_type', User::class)
            ->whereIn('model_id', $userIds)
            ->distinct()
            ->pluck('model_id')
            ->all()));
    }

    /** The state of one invitation, by the same rule as the tabs. */
    public static function stateOf(Invitation $invitation): string
    {
        return match (true) {
            $invitation->accepted_at !== null => 'accepted',
            // reached only when accepted_at is null: withdrawn and never accepted, as inState() and counts() read it
            $invitation->revoked_at !== null => 'revoked',
            $invitation->expires_at->isFuture() => 'pending',
            default => 'expired',
        };
    }

    /**
     * @param  list<string>  $roles
     * @return Builder<Invitation>
     */
    private function filtered(string $state, string $search, array $roles): Builder
    {
        $siteId = $this->site->id();
        $query = Invitation::query()->where('invitations.site_id', $siteId);
        $this->inState($query->getQuery(), $state);

        if ($roles !== []) {
            $query->whereExists(fn (QueryBuilder $r): QueryBuilder => $r->selectRaw('1')
                ->from('invitation_roles as fir')
                ->join('roles as firr', 'firr.id', '=', 'fir.role_id')
                ->whereNull('firr.deleted_at')
                ->whereColumn('fir.invitation_id', 'invitations.id')
                ->where('fir.site_id', $siteId)
                ->whereIn('firr.name', $roles));
        }

        $term = trim(mb_substr(trim($search), 0, MemberDirectory::SEARCH_MAX));
        if ($term !== '' && mb_check_encoding($term, 'UTF-8') && MemberDirectory::searches($term)) {
            $query->whereRaw('lower(invitations.email::text) like ?', ['%'.addcslashes(mb_strtolower($term), '\\%_').'%']);
        }

        return $query;
    }

    private function inState(QueryBuilder $query, string $state): void
    {
        $now = now();
        match ($state) {
            'accepted' => $query->whereNotNull('invitations.accepted_at'),
            'revoked' => $query->whereNotNull('invitations.revoked_at')->whereNull('invitations.accepted_at'),
            'expired' => $query->whereNull('invitations.accepted_at')->whereNull('invitations.revoked_at')->where('invitations.expires_at', '<=', $now),
            default => $query->whereNull('invitations.accepted_at')->whereNull('invitations.revoked_at')->where('invitations.expires_at', '>', $now),
        };
    }

    /**
     * The (key, id) of an invitation of this site addressed by ulid, the key being the order's column: the page boundary. Null
     * when the ulid is not one of the site's invitations (a stale or forged cursor reads the first page).
     *
     * @return array{key: string, id: int}|null
     */
    private function cursorOf(string $ulid, string $column): ?array
    {
        $row = DB::table('invitations')->where('site_id', $this->site->id())->where('ulid', $ulid)->first(['id', $column]);

        return $row === null ? null : ['key' => Cast::string($row->{$column}), 'id' => Cast::int($row->id)];
    }
}
