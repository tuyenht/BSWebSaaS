<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire;

use App\Modules\Admin\Livewire\Concerns\ShowsNoticeBell;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Notifications\Support\NotificationFeed;
use App\Modules\Rbac\Support\PlatformAccess;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

/**
 * The bell in the website admin's top bar (design 01 "Thông báo"): the reader's unread count on
 * every page, and their eight newest notifications on this website once the panel opens.
 *
 *  - Every page pays one bounded count (stops at 100: the badge reads "99+"). The list is read only
 *    after the panel first opens (load()), so a page that never opens it reads nothing more.
 *  - Only the reader's own rows on this site: user_id here, site_id through the global scope + RLS.
 *  - Opening one marks it read and goes where it points (NotificationLink: ulid addresses only).
 *  - A support person signed in as the member reads the bell but never marks anything read for them.
 */
final class NotificationBell extends Component
{
    use ShowsNoticeBell;

    /**
     * The signed-in member of this site — the Livewire endpoint skips the admin's member check, so
     * every request re-checks it here (the page render has it warm from the menu build).
     */
    private function reader(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User && ($user->roles->isNotEmpty() || app(PlatformAccess::class)->isSuperAdmin($user)), 403);

        return $user;
    }

    private function supporting(): bool
    {
        return app(SupportSession::class)->current() !== null;
    }

    private function feed(): NotificationFeed
    {
        return app(NotificationFeed::class);
    }

    private function onConsole(): bool
    {
        return false;
    }
}
