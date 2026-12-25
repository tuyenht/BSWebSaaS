<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Notifications\Registry\PlatformNotificationKinds;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one reader of the platform console's notices. The table has no RLS, so own() is what keeps a person
 * to their own rows, and to the kinds whose right they hold now: someone who lost a right stops seeing,
 * counting and marking its notices at once. Under a website's host and in a support session there is
 * nothing to read.
 *
 * Indexes, each the reader's slice newest first: platform_notifications_feed (user_id, id DESC) and, for
 * the unread ones (the bell, the "Chưa đọc" tab), platform_notifications_unread (the same, WHERE read_at
 * IS NULL).
 *
 * @extends NoticeFeed<PlatformNotification>
 */
final class PlatformNotificationFeed extends NoticeFeed
{
    /** How many notices one step of a search reads. */
    private const int SEARCH_STEP = 500;

    public function __construct(
        private readonly PlatformAccess $access,
        private readonly SupportSession $support,
        private readonly CurrentSite $site,
    ) {}

    /** The bell's count on every console page: no query for someone who may read no kind at all. */
    #[\Override]
    public function unreadCountUpTo(User $user, int $cap): int
    {
        return $this->kinds($user) === [] ? 0 : parent::unreadCountUpTo($user, $cap);
    }

    /**
     * The facts are folded here, not in a stored line as a website's are: a member of staff has at most
     * 90 days of notices about the platform's own work, read SEARCH_STEP at a time through the feed index
     * and stopping at $limit matches.
     */
    #[\Override]
    public function matches(User $user, ?array $kinds, bool $unread, array $words, int $limit): array
    {
        $found = [];
        $before = null;
        do {
            $rows = $this->filtered($user, $kinds, $unread)
                ->when($before !== null, fn (Builder $query) => $query->where('id', '<', $before))
                ->select(['id', 'data'])->orderByDesc('id')->limit(self::SEARCH_STEP)->get();
            foreach ($rows as $row) {
                $before = Cast::int($row->getKey());
                $line = NotificationSearchText::for($row->data);
                if (array_all($words, fn (string $word): bool => str_contains($line, $word))) {
                    $found[] = $before;
                    if (count($found) >= $limit) {
                        return $found;
                    }
                }
            }
        } while ($rows->count() === self::SEARCH_STEP);

        return $found;
    }

    #[\Override]
    protected function own(User $user): Builder
    {
        return PlatformNotification::query()->where('user_id', $user->getKey())->whereIn('kind', $this->kinds($user));
    }

    /**
     * The kinds $user may read now.
     *
     * @return list<string>
     */
    private function kinds(User $user): array
    {
        if ($this->site->hasId() || $this->support->active()) {
            return [];
        }

        return array_keys(array_filter(
            PlatformNotificationKinds::all(),
            fn (array $kind): bool => $this->access->holds($user, $kind['right']),
        ));
    }
}
