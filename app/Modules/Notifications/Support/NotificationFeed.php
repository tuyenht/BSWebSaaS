<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VietnameseFold;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * A person's notifications on the current site — what the bell and the Notifications page read.
 * Always scoped to the reader (user_id) on top of the site's RLS. The indexes its shapes read, each
 * the reader's slice newest first: every notice site_notifications_feed_covering (site_id, user_id,
 * id DESC), the unread ones (the bell, the "Chưa đọc" tab) site_notifications_unread_feed (the same,
 * WHERE read_at IS NULL), one group site_notifications_kind_feed_covering (site_id, user_id, kind,
 * id DESC) when it is rare (both covering ones also carry the search line for matches(); a common
 * group may be found as fast by walking the feed, and the planner may do that).
 *
 * @extends NoticeFeed<SiteNotification>
 */
final class NotificationFeed extends NoticeFeed
{
    public function unreadCount(User $user): int
    {
        return $this->own($user)->whereNull('read_at')->count();
    }

    /**
     * How far back a search reaches: the 90 days notices are kept. The walk itself has no time filter
     * (created_at is not in the index it reads, see matches()); the daily `notifications:prune`
     * (routes/console.php), whose default this is, removes the older notices, so a search may find a
     * notice up to a day past it, exactly as the list without a search does.
     */
    public const int SEARCH_DAYS = 90;

    /** A search statement slower than this is logged (the signal to revisit how notices are searched). */
    public const int SEARCH_SLOW_MS = 150;

    /**
     * The search box: the reader's notices whose search line (NotificationSearchText) holds every one
     * of $words, newest first, narrowed like page() ($kinds, $unread): the ids of at most $limit. They
     * never leave the server: the page keeps ulids as its cursor (idOf() maps one back) and reads the
     * rows shown by id (rows()).
     *
     * The walk selects only columns of the index it reads, so it is an Index Only Scan of the
     * reader's slice newest first: site_notifications_feed_covering (site_id, user_id, id DESC)
     * INCLUDE (search_text), or site_notifications_kind_feed_covering for one group. site_id, user_id
     * and kind are index conditions (leakproof); each word's LIKE is checked on the index entry (LIKE
     * is not leakproof, so under RLS it is a filter, never an index condition), stopping at $limit
     * matches; the table is read only for a page the visibility map does not mark all-visible (rows
     * changed since the last vacuum). There is no created_at condition: that column is not in the
     * index, and checking it fetched every row from the table again; the daily prune is what bounds
     * the walk (SEARCH_DAYS). A word found nowhere still reads the reader's whole slice of the index,
     * which is why the statement's time is logged past SEARCH_SLOW_MS (without the words: they may be
     * a customer's name or phone).
     *
     * Measured on 11.8 M notices as app_user under RLS (PostgreSQL 17, default settings), the
     * heaviest reader (28,158 notices), a word found nowhere, max of 20 warm runs
     * (plans/reports/notifications-search-covering-measure-261114/): freshly vacuumed 9.8 ms (was
     * 201 ms on the table), after every member of that site marked all read 21 ms, plus 18 days of
     * new notices 29 ms. The walk is only as fast as the visibility map: once nearly every page
     * holding the reader's rows changed since the last vacuum (another site's rows rewritten, on
     * the shared pages) every entry fetches its row again, 192 ms (the old shape 228 ms), until a
     * vacuum runs.
     *
     * @param  list<string>|null  $kinds
     * @param  list<string>  $words  folded, as NotificationSearchText::words() returns them
     * @return list<int>
     */
    #[\Override]
    public function matches(User $user, ?array $kinds, bool $unread, array $words, int $limit): array
    {
        $query = $this->filtered($user, $kinds, $unread)
            ->select('id')
            ->orderByDesc('id')
            ->limit($limit);
        foreach ($words as $word) {
            $query->where('search_text', 'like', VietnameseFold::like($word));
        }

        $started = hrtime(true);
        $rows = $query->toBase()->get();
        $ms = (hrtime(true) - $started) / 1e6;
        if ($ms > self::SEARCH_SLOW_MS) {
            Log::warning('Notifications search was slow', [
                'ms' => round($ms, 1), 'site_id' => app(CurrentSite::class)->hasId() ? app(CurrentSite::class)->id() : null,
                'user_id' => $user->getKey(), 'words' => count($words), 'found' => $rows->count(), 'limit' => $limit,
            ]);
        }

        $found = [];
        foreach ($rows as $row) {
            $found[] = Cast::int($row->id);
        }

        return $found;
    }

    /** @return Builder<SiteNotification> */
    #[\Override]
    protected function own(User $user): Builder
    {
        return SiteNotification::query()->where('user_id', $user->getKey());
    }
}
