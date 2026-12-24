<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\NotificationLink;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Support\NoticeFeed;
use App\Modules\Notifications\Support\NotificationSearchText;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * The «Thông báo» page's list, one for a website (Livewire\Notifications) and the platform console
 * (Livewire\Platform\Notifications): its tabs, «Tải thêm», the search box, marking read with «Hoàn tác»,
 * and opening a notice. The screen says who may read (reader(), asked first by every action), from which
 * feed, and which tabs it has.
 */
trait ListsNotices
{
    /** The board shows eight, and eight more on each "Tải thêm". */
    public const int PAGE = 8;

    /** From this many a tab's count reads "99+". */
    public const int CAP = 100;

    /** The most rows one page draws again (eight per "Tải thêm"; a guard, not a limit people meet). */
    private const int MOST = 1000;

    #[Url(as: 'tab', except: 'tat-ca')]
    #[Locked]
    public string $tab = 'tat-ca';

    /** The oldest notice on screen once "Tải thêm" was pressed (null: the first page). */
    #[Locked]
    public ?string $until = null;

    /** In a search, where the next "Tải thêm" moves the cursor (found by the last draw; null: no more). */
    #[Locked]
    public ?string $nextUntil = null;

    /** What is typed in the search box ('' = no search). */
    public string $q = '';

    public string $toast = '';

    public string $toastTone = 'success';

    public int $toastSeq = 0;

    public bool $toastUndo = false;

    /** What "Hoàn tác" puts back: one notice (its ulid), or the ones "Đánh dấu đã đọc tất cả" marked (their read time). */
    #[Locked]
    public ?string $undoUlid = null;

    #[Locked]
    public ?string $undoStamp = null;

    /** @var list<string>|null the notices the last "Đánh dấu đã đọc tất cả" marked, for its "Hoàn tác" */
    #[Locked]
    public ?array $undoUlids = null;

    public function mount(): void
    {
        $this->reader();
        if (! in_array($this->tab, $this->tabKeys(), true)) {
            $this->tab = 'tat-ca';
        }
    }

    /** A tab: its first page. */
    public function show(string $tab): void
    {
        $this->reader();
        abort_unless(in_array($tab, $this->tabKeys(), true), 404);
        $this->tab = $tab;
        $this->until = null;
        $this->nextUntil = null;
    }

    /** A new search starts at its first page. */
    public function updatedQ(): void
    {
        $this->reader();
        $this->until = null;
        $this->nextUntil = null;
    }

    /** "Bỏ tìm": the box empties and the tab lists everything again. */
    public function clearSearch(): void
    {
        $this->reader();
        $this->q = '';
        $this->until = null;
        $this->nextUntil = null;
    }

    /** "Tải thêm": eight more, older ones. */
    public function more(): void
    {
        $user = $this->reader();
        $feed = $this->feed();
        [$kinds, $unread] = $this->filter();

        if (NotificationSearchText::words($this->q) !== []) {
            // The draw on screen already walked the matches and kept where the next page ends: no second
            // walk here (a word that is rare reads the reader's whole 90 days).
            if ($this->nextUntil !== null) {
                $this->until = $this->nextUntil;
            }

            return;
        }

        $last = $this->until ?? $feed->page($user, $kinds, $unread, self::PAGE)->last()?->ulid;
        if ($last === null) {
            return;
        }
        $this->until = $feed->page($user, $kinds, $unread, self::PAGE, after: $last)->last()->ulid ?? $last;
    }

    /** "Đã đọc" on one notice. */
    public function read(string $ulid): void
    {
        $user = $this->reader();
        abort_unless(Str::isUlid($ulid), 422);

        if ($this->supporting()) {
            $this->say(__('admin.bell.read_all_support'), tone: 'info');

            return;
        }
        if ($this->feed()->markRead($user, $ulid) === 1) {
            $this->undoUlid = $ulid;
            $this->undoStamp = null;
            $this->undoUlids = null;
            $this->say(__('admin.ntf.read_done'), undo: true);
        } elseif (! $this->mine($user, $ulid)) {
            $this->say(__('admin.bell.gone'), tone: 'info');
        }
    }

    public function readAll(): void
    {
        $user = $this->reader();

        if ($this->supporting()) {
            $this->say(__('admin.bell.read_all_support'), tone: 'info');

            return;
        }

        // "Hoàn tác" puts back exactly the notices marked here (by ulid); only above the feed's limit
        // does it fall back to the read time, which keeps whole seconds.
        $stamp = now()->startOfSecond()->format('Y-m-d H:i:sP');
        [$count, $ulids] = $this->feed()->markAllReadForUndo($user, $stamp);
        if ($count === 0) {
            $this->say(__('admin.ntf.none_unread'), tone: 'info');

            return;
        }
        $this->undoUlid = null;
        $this->undoUlids = $ulids;
        $this->undoStamp = $ulids === null ? $stamp : null;
        $this->say(__('admin.ntf.read_all_done', ['count' => $count]), undo: true);
    }

    /** "Hoàn tác" in the toast: the notices just marked read are unread again. */
    public function undo(): void
    {
        $user = $this->reader();
        if ($this->supporting()) {
            return;
        }

        $feed = $this->feed();
        if ($this->undoUlid !== null) {
            $feed->markUnread($user, $this->undoUlid);
        } elseif ($this->undoUlids !== null) {
            $feed->markUnreadMany($user, $this->undoUlids);
        } elseif ($this->undoStamp !== null) {
            $feed->restoreRead($user, $this->undoStamp);
        }
        $this->undoUlid = null;
        $this->undoStamp = null;
        $this->undoUlids = null;
        $this->say(__('admin.ntf.undone'));
    }

    /**
     * One notice opened: marked read (unless a support person is looking), then followed. One that
     * is gone meanwhile (cleaned up; never another person's, which answers the same) is not an error
     * page: the list redraws without it and the toast says so.
     */
    public function open(string $ulid): void
    {
        $user = $this->reader();
        abort_unless(Str::isUlid($ulid), 422);

        $notification = $this->feed()->find($user, $ulid);
        if ($notification === null) {
            $this->say(__('admin.bell.gone'), tone: 'info');

            return;
        }

        if (! $this->supporting()) {
            $this->feed()->markRead($user, $ulid);
        }

        $link = NotificationLink::for($notification);
        if ($link !== null) {
            $this->redirect($link['url'], navigate: true);
        }
    }

    public function dismissToast(?int $seq = null): void
    {
        $this->reader();
        if ($seq === null || $seq === $this->toastSeq) {
            $this->toast = '';
            $this->toastUndo = false;
        }
    }

    /**
     * The rows on screen, whether older ones remain, and in a search how many match (null: no search).
     *
     * @return array{0: Collection<int, SiteNotification>|Collection<int, PlatformNotification>, 1: bool, 2: int|null}
     */
    private function listed(User $user): array
    {
        $feed = $this->feed();
        [$kinds, $unread] = $this->filter();

        $words = NotificationSearchText::words($this->q);
        $found = null;
        if ($words !== []) {
            [$rows, $more, $found] = $this->searched($user, $feed, $kinds, $unread, $words);
        } else {
            $rows = $this->until === null
                ? $feed->page($user, $kinds, $unread, self::PAGE)
                : $feed->page($user, $kinds, $unread, self::MOST, through: $this->until);
            if ($rows->isEmpty() && $this->until !== null) {
                // The oldest notice on screen was cleaned up meanwhile: start again from the first page.
                $this->until = null;
                $rows = $feed->page($user, $kinds, $unread, self::PAGE);
            }
            $last = $rows->last();
            $more = $last !== null && $feed->page($user, $kinds, $unread, 1, after: $last->ulid)->isNotEmpty();
        }

        return [$rows, $more, $found];
    }

    /**
     * One search's rows on screen, whether older matches remain, and how many match (stopping at
     * CAP, like a tab's count): a single walk of the reader's notices (NoticeFeed::matches())
     * finds the ids of the first page's matches and up to CAP of them for the count, or, after "Tải
     * thêm", every match down to the oldest one on screen; then the rows shown are read by id, with
     * the notice the next "Tải thêm" ends at, whose ulid becomes that cursor. The ids stay on the
     * server: the cursors the page holds are ulids, mapped back to an id here.
     *
     * @param  NoticeFeed<SiteNotification>|NoticeFeed<PlatformNotification>  $feed
     * @param  list<string>|null  $kinds
     * @param  list<string>  $words
     * @return array{0: Collection<int, SiteNotification>|Collection<int, PlatformNotification>, 1: bool, 2: int}
     */
    private function searched(User $user, NoticeFeed $feed, ?array $kinds, bool $unread, array $words): array
    {
        $hits = $feed->matches($user, $kinds, $unread, $words, $this->until === null ? self::CAP : self::MOST + 1);
        $shown = self::PAGE;
        if ($this->until !== null) {
            $id = $feed->idOfUlid($user, $this->until);
            $at = $id === null ? false : array_search($id, $hits, true);
            if ($at === false) {
                // The oldest match on screen was cleaned up meanwhile: start again from the first page.
                $this->until = null;
                $hits = array_slice($hits, 0, self::CAP);
            } else {
                $shown = $at + 1;
            }
        }

        $more = count($hits) > $shown && $shown < self::MOST;
        $next = $more ? $hits[min($shown - 1 + self::PAGE, count($hits) - 1, self::MOST - 1)] : null;
        $ids = array_slice($hits, 0, $shown);
        $rows = $feed->rows($user, $next === null ? $ids : [...$ids, $next]);
        $this->nextUntil = null;
        if ($next !== null) {
            $this->nextUntil = $rows->first(fn (SiteNotification|PlatformNotification $row): bool => Cast::int($row->getKey()) === $next)?->ulid;
            $rows = $rows->reject(fn (SiteNotification|PlatformNotification $row): bool => Cast::int($row->getKey()) === $next)->values();
            // The notice the next page ends at was cleaned up between the walk and this read: no
            // "Tải thêm" this time (it could not move), the next draw walks again.
            $more = $this->nextUntil !== null;
        }

        return [$rows, $more, min(count($hits), self::CAP)];
    }

    /**
     * What a search that finds nothing says (as the board draws it): the button empties the box.
     *
     * @return array{icon: string, title: string, desc: string, btn: string|null, url: string|null, all: bool, clear: bool}
     */
    private function noMatch(): array
    {
        return [
            'icon' => 'ri-search', 'title' => __('admin.ntf.empty.search.t', ['q' => mb_substr(trim($this->q), 0, NotificationSearchText::QUERY_MAX)]), 'desc' => __('admin.ntf.empty.search.d'),
            'btn' => __('admin.ntf.empty.search.b'), 'url' => null, 'all' => false, 'clear' => true,
        ];
    }

    /**
     * @param  array<string, int>  $counts
     * @return list<array{key: string, label: string, n: string}>
     */
    private function tabs(array $counts): array
    {
        $tabs = [];
        foreach ($this->tabKeys() as $key) {
            $n = $counts[$key] ?? 0;
            $tabs[] = ['key' => $key, 'label' => __('admin.ntf.tab.'.$key), 'n' => $n >= self::CAP ? (self::CAP - 1).'+' : (string) $n];
        }

        return $tabs;
    }

    private function mine(User $user, string $ulid): bool
    {
        return $this->feed()->find($user, $ulid) !== null;
    }

    private function say(string $message, bool $undo = false, string $tone = 'success'): void
    {
        $this->toast = $message;
        $this->toastUndo = $undo;
        $this->toastTone = $tone;
        $this->toastSeq++;
    }

    /** The signed-in person, once it is sure that they may read this page (403 otherwise). */
    abstract private function reader(): User;

    /** @return NoticeFeed<SiteNotification>|NoticeFeed<PlatformNotification> */
    abstract private function feed(): NoticeFeed;

    /** Whether a support person is looking as the member: nothing is marked read for them. */
    abstract private function supporting(): bool;

    /** @return list<string> the tabs' address words, the first one the default */
    abstract private function tabKeys(): array;

    /** @return array{0: list<string>|null, 1: bool} the kinds the open tab lists (null: every one) and whether only unread ones */
    abstract private function filter(): array;
}
