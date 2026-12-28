<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\ShowsNoticeBell;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Support\PlatformNotificationFeed;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\Livewire;

/**
 * The bell in the platform console's top bar: the same bell as a website's, reading the platform's own
 * notices (PlatformNotificationFeed: the reader's rows, of the kinds whose right they hold now). Every
 * page pays one bounded count, and none for staff whose rights cover no kind.
 */
final class NotificationBell extends Component
{
    use ConsoleOnly;
    use ShowsNoticeBell {
        unread as private countUnread;
    }

    /** The request attribute in which the «Thông báo» page leaves its unread count for the bell drawn above it. */
    public const string COUNTED = 'platform.notices.unread';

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

    /** The page under this bell may have counted already (Notifications::render, drawn first); any later request counts afresh. */
    private function unread(User $user): int
    {
        $counted = request()->attributes->get(self::COUNTED);

        return is_int($counted) && ! Livewire::isLivewireRequest() ? $counted : $this->countUnread($user);
    }

    private function onConsole(): bool
    {
        return true;
    }
}
