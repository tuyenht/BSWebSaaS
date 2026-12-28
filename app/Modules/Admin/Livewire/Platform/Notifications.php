<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\ListsNotices;
use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Support\NotificationRows;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Support\PlatformNotificationFeed;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * "Thông báo" in the platform console (design c-thong-bao, the platform plane; the console bell's
 * "Xem tất cả thông báo"): the same screen as a website's with two tabs (Tất cả, Chưa đọc), reading the
 * platform's own notices (PlatformNotificationFeed: the reader's rows, of the kinds whose right they
 * hold now, so no row here is ever one they may no longer act on).
 */
#[Layout('admin::layouts.platform')]
final class Notifications extends Component
{
    use ConsoleOnly;
    use ListsNotices;

    private const array TABS = ['tat-ca', 'chua-doc'];

    public function render(): View
    {
        $user = $this->reader();
        [$rows, $more, $found] = $this->listed($user);
        $counts = $this->feed()->countsUpTo($user, self::CAP, [
            'tat-ca' => ['kinds' => null, 'unread' => false],
            'chua-doc' => ['kinds' => null, 'unread' => true],
        ]);
        request()->attributes->set(NotificationBell::COUNTED, $counts['chua-doc']);

        $days = NotificationRows::days($rows);
        foreach ($days as $d => $day) {
            foreach ($day['items'] as $i => $item) {
                $days[$d]['items'][$i] += ['denied' => false, 'meta' => __('admin.ntf.group.'.$item['group']).' · '.$item['ago']];
            }
        }

        $view = view('admin::livewire.notifications', [
            'desc' => __('admin.ntf.desc_platform'),
            'searchHint' => __('admin.ntf.search_ph_platform'),
            'tab' => $this->tab,
            'tabs' => $this->tabs($counts),
            'days' => $days,
            'shown' => $rows->count(),
            'total' => $found ?? $counts[$this->tab],
            'q' => $this->q,
            'more' => $more,
            'cap' => self::CAP,
            'supporting' => false,
            'unread' => $counts['chua-doc'],
            'empty' => $rows->isEmpty() ? ($found !== null ? ['desc' => __('admin.ntf.empty.search.d_platform')] + $this->noMatch() : $this->emptyState()) : null,
        ]);
        $view->title(__('admin.notifications'));

        return $view;
    }

    /** @return array{icon: string, title: string, desc: string, btn: string, url: string|null, all: bool, clear: bool} */
    private function emptyState(): array
    {
        return $this->tab === 'chua-doc'
            ? ['icon' => 'ri-check-double', 'title' => __('admin.ntf.empty.unread.t'), 'desc' => __('admin.ntf.empty.unread.d'),
                'btn' => __('admin.ntf.see_all'), 'url' => null, 'all' => true, 'clear' => false]
            : ['icon' => 'ri-notification-off', 'title' => __('admin.ntf.empty.all.t'), 'desc' => __('admin.ntf.empty.all.d_platform'),
                'btn' => __('admin.ntf.prefs'), 'url' => AdminPlane::route('account', ['tab' => 'prefs']), 'all' => false, 'clear' => false];
    }

    /** @return list<string> */
    private function tabKeys(): array
    {
        return self::TABS;
    }

    /** @return array{0: null, 1: bool} */
    private function filter(): array
    {
        return [null, $this->tab === 'chua-doc'];
    }

    /** A platform operator — the Livewire endpoint skips the console's middleware, so each request checks. */
    private function reader(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && app(PlatformAccess::class)->isOperator($user), 403);

        return $user;
    }

    private function feed(): PlatformNotificationFeed
    {
        return app(PlatformNotificationFeed::class);
    }

    /** Never on the console: a support session signs in on a website, and PlatformNotificationFeed shows it nothing. */
    private function supporting(): bool
    {
        return false;
    }
}
