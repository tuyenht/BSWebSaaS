<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\NotificationLink;
use App\Modules\Admin\Support\NotificationRows;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Models\PlatformNotification;
use App\Modules\Notifications\Models\SiteNotification;
use App\Modules\Notifications\Support\NoticeFeed;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;

/**
 * The top bar's bell, one for a website's admin (Livewire\NotificationBell) and the platform console
 * (Livewire\Platform\NotificationBell): the unread badge on every page, the newest notices once the
 * panel opens, opening one, and marking all read. The bell says who may read (reader(), asked first by
 * every action) and from which feed.
 */
trait ShowsNoticeBell
{
    /** The board's panel shows the eight newest; the rest live on the Notifications page. */
    public const int PANEL = 8;

    /** From this many unread on the badge reads "99+". */
    public const int CAP = 100;

    /** The panel has been opened on this page, so its list is drawn. */
    #[Locked]
    public bool $loaded = false;

    public function load(): void
    {
        $this->reader();
        $this->loaded = true;
    }

    /**
     * One notification clicked: marked read (unless a support person is looking), then followed.
     * One that is gone meanwhile (cleaned up while the panel stayed open; never another person's,
     * which answers the same) is not an error page: the panel redraws without it and a toast says so.
     */
    public function open(string $ulid): void
    {
        $user = $this->reader();
        abort_unless(Str::isUlid($ulid), 422);

        $notification = $this->feed()->find($user, $ulid);
        if ($notification === null) {
            $this->dispatch('bs-toast', text: __('admin.bell.gone'));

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

    public function readAll(): void
    {
        $user = $this->reader();

        if ($this->supporting()) {
            $this->dispatch('bs-toast', text: __('admin.bell.read_all_support'));

            return;
        }

        $count = $this->feed()->markAllRead($user);
        $this->dispatch('bs-toast', text: __('admin.bell.read_all_done', ['count' => $count]));
    }

    public function render(): View
    {
        $user = $this->reader();
        $feed = $this->feed();
        $unread = $this->unread($user);

        return view('admin::livewire.notification-bell', [
            'platform' => $this->onConsole(),
            'unread' => $unread,
            'badge' => $unread >= self::CAP ? (self::CAP - 1).'+' : (string) $unread,
            'supporting' => $this->supporting(),
            'days' => $this->loaded ? NotificationRows::days($feed->latest($user, self::PANEL)) : [],
        ]);
    }

    /** How many are unread, up to CAP. */
    private function unread(User $user): int
    {
        return $this->feed()->unreadCountUpTo($user, self::CAP);
    }

    /** The signed-in person, once it is sure that they may read this bell (403 otherwise). */
    abstract private function reader(): User;

    /** @return NoticeFeed<SiteNotification>|NoticeFeed<PlatformNotification> */
    abstract private function feed(): NoticeFeed;

    /** Whether a support person is looking as the member: nothing is marked read for them. */
    abstract private function supporting(): bool;

    /** Whether this is the console's bell (its foot leads to the console's own page). */
    abstract private function onConsole(): bool;
}
