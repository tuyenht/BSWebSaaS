<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a bell and a Notifications page read, whichever store holds the notices: a website's
 * (NotificationFeed) or the platform console's (PlatformNotificationFeed). Each says in own() which
 * notices the reader may see; everything here reads and changes those alone. Lists page by keyset
 * (newest first, cursor = the last item's ulid: no bigint leaves the server).
 *
 * @template TNotice of Model
 */
abstract class NoticeFeed
{
    /**
     * The notices $user may read, before any other narrowing: every read and every change below starts
     * here, so what a reader may see is decided in this one place.
     *
     * @return Builder<TNotice>
     */
    abstract protected function own(User $user): Builder;

    /**
     * The search box: the ids of at most $limit of the reader's notices that hold every one of $words
     * among their facts, newest first, narrowed like page().
     *
     * @param  list<string>|null  $kinds
     * @param  list<string>  $words  folded, as NotificationSearchText::words() returns them
     * @return list<int>
     */
    abstract public function matches(User $user, ?array $kinds, bool $unread, array $words, int $limit): array;

    /**
     * One of the reader's notices with what opening it needs, or null when it is not theirs or is gone.
     *
     * @return TNotice|null
     */
    public function find(User $user, string $ulid): ?Model
    {
        return $this->own($user)->where('ulid', $ulid)->select(['id', 'ulid', 'kind', 'data'])->first();
    }

    /**
     * The unread count, stopping at $cap: the bell on every admin page reads "99+" from 100 on,
     * so one query that walks at most $cap entries of the store's unread index is enough.
     */
    public function unreadCountUpTo(User $user, int $cap): int
    {
        $unread = $this->own($user)->whereNull('read_at')->select('id')->limit($cap);

        return $unread->getQuery()->newQuery()->fromSub($unread, 'unread')->count();
    }

    /**
     * @return Collection<int, TNotice>
     */
    public function latest(User $user, int $limit = 20, ?string $afterUlid = null): Collection
    {
        $query = $this->own($user)
            ->select(['id', 'ulid', 'kind', 'data', 'read_at', 'created_at'])
            ->orderByDesc('id')
            ->limit($limit);

        if ($afterUlid !== null) {
            $query->where('id', '<', $this->own($user)->where('ulid', $afterUlid)->select('id'));
        }

        return $query->get();
    }

    /**
     * One page of the Notifications page's list, newest first: $kinds narrows it to one group, $unread
     * to the unread ones. Keyset on id, never OFFSET: $after = the rows older than that notice (the
     * next page); $through = the rows from the newest down to and including that notice (the pages
     * already on screen, drawn again). Each shape reads the reader's slice of an index of its store,
     * newest first (NotificationFeed and PlatformNotificationFeed name them). A cursor that is not
     * the reader's, or is gone, matches nothing.
     *
     * @param  list<string>|null  $kinds
     * @return Collection<int, TNotice>
     */
    public function page(User $user, ?array $kinds, bool $unread, int $limit, ?string $after = null, ?string $through = null): Collection
    {
        $query = $this->filtered($user, $kinds, $unread)
            ->select(['id', 'ulid', 'kind', 'data', 'read_at', 'created_at'])
            ->orderByDesc('id')
            ->limit($limit);

        if ($after !== null) {
            $query->where('id', '<', $this->idOf($user, $after));
        }
        if ($through !== null) {
            $query->where('id', '>=', $this->idOf($user, $through));
        }

        return $query->get();
    }

    /** The id of the reader's notice $ulid (a cursor the page holds), or null when it is not theirs or is gone. */
    public function idOfUlid(User $user, string $ulid): ?int
    {
        $id = $this->idOf($user, $ulid)->toBase()->value('id');

        return $id === null ? null : Cast::int($id);
    }

    /**
     * The notices matches() found, by their ids, newest first, with what the list shows (the
     * reader's own only).
     *
     * @param  list<int>  $ids
     * @return Collection<int, TNotice>
     */
    public function rows(User $user, array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        return $this->own($user)
            ->whereIn('id', $ids)
            ->select(['id', 'ulid', 'kind', 'data', 'read_at', 'created_at'])
            ->orderByDesc('id')
            ->get();
    }

    /**
     * How many notices each tab holds, each count stopping at $cap (the tab then reads "99+"), in one
     * statement: every count reads at most $cap entries of the index that serves its tab (see page()).
     *
     * @param  array<string, array{kinds: list<string>|null, unread: bool}>  $tabs
     * @return array<string, int>
     */
    public function countsUpTo(User $user, int $cap, array $tabs): array
    {
        $query = DB::query();
        foreach ($tabs as $key => $tab) {
            $matches = $this->filtered($user, $tab['kinds'], $tab['unread'])->select('id')->limit($cap);
            $query->selectSub(DB::query()->fromSub($matches, 'm')->selectRaw('count(*)'), $key);
        }

        $row = (array) $query->first();
        $counts = [];
        foreach (array_keys($tabs) as $key) {
            $value = $row[$key] ?? 0;
            $counts[$key] = is_numeric($value) ? (int) $value : 0;
        }

        return $counts;
    }

    /**
     * Mark one of the reader's own notifications read; another person's ulid changes nothing.
     * Returns 1 when it was unread until now, else 0.
     */
    public function markRead(User $user, string $ulid): int
    {
        return $this->own($user)
            ->where('ulid', $ulid)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    /** How many notices "Hoàn tác" after "Đánh dấu đã đọc tất cả" puts back one by one. */
    public const int UNDO_EXACT_LIMIT = 200;

    /**
     * Mark every unread notice of the reader read, all with the read time $stamp (read_at keeps whole
     * seconds, rounded).
     */
    public function markAllRead(User $user, ?string $stamp = null): int
    {
        return $this->own($user)
            ->whereNull('read_at')
            ->update(['read_at' => $stamp ?? now()]);
    }

    /** "Hoàn tác" after marking one read: it is unread again (the reader's own only). */
    public function markUnread(User $user, string $ulid): int
    {
        return $this->own($user)
            ->where('ulid', $ulid)
            ->whereNotNull('read_at')
            ->update(['read_at' => null]);
    }

    /**
     * "Đánh dấu đã đọc tất cả" that "Hoàn tác" can undo exactly: up to UNDO_EXACT_LIMIT unread notices
     * are marked by their ulids, which come back so that undo puts back these and nothing else (a
     * notice that arrives meanwhile stays unread: the reader has not seen it). Above the limit every
     * unread notice is marked with $stamp and the ulids are null: undo then puts back the rows that
     * carry that second.
     *
     * @return array{0: int, 1: list<string>|null}
     */
    public function markAllReadForUndo(User $user, string $stamp): array
    {
        $ulids = array_values($this->own($user)
            ->whereNull('read_at')
            ->orderByDesc('id')
            ->limit(self::UNDO_EXACT_LIMIT + 1)
            ->pluck('ulid')
            ->map(fn (mixed $ulid): string => Cast::string($ulid))
            ->all());
        if (count($ulids) > self::UNDO_EXACT_LIMIT) {
            return [$this->markAllRead($user, $stamp), null];
        }
        if ($ulids === []) {
            return [0, []];
        }

        $count = $this->own($user)
            ->whereIn('ulid', $ulids)
            ->whereNull('read_at')
            ->update(['read_at' => $stamp]);

        return [$count, $ulids];
    }

    /**
     * "Hoàn tác" after an exact "Đánh dấu đã đọc tất cả": these notices are unread again (the reader's own only).
     *
     * @param  list<string>  $ulids
     */
    public function markUnreadMany(User $user, array $ulids): int
    {
        if ($ulids === []) {
            return 0;
        }

        return $this->own($user)
            ->whereIn('ulid', array_slice($ulids, 0, self::UNDO_EXACT_LIMIT))
            ->whereNotNull('read_at')
            ->update(['read_at' => null]);
    }

    /** "Hoàn tác" after a large "Đánh dấu đã đọc tất cả": the notices that carry its $stamp are unread again. */
    public function restoreRead(User $user, string $stamp): int
    {
        return $this->own($user)
            ->where('read_at', $stamp)
            ->update(['read_at' => null]);
    }

    /**
     * The reader's notices, narrowed to $kinds and/or the unread ones.
     *
     * @param  list<string>|null  $kinds
     * @return Builder<TNotice>
     */
    protected function filtered(User $user, ?array $kinds, bool $unread): Builder
    {
        $query = $this->own($user);
        if ($kinds !== null) {
            $query->whereIn('kind', $kinds);
        }
        if ($unread) {
            $query->whereNull('read_at');
        }

        return $query;
    }

    /** @return Builder<TNotice> */
    private function idOf(User $user, string $ulid): Builder
    {
        return $this->own($user)->where('ulid', $ulid)->select('id');
    }
}
