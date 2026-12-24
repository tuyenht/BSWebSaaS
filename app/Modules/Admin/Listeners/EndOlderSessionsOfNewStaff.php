<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Rbac\Events\PlatformStaffJoined;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Staff sign in on the platform's own host only. An account that joins may still be signed in on a
 * website's host from before: every session but the one that accepts the invitation ends, and every one
 * of an administrator made on the server itself. The joining is committed by then, so a store that does not answer is reported, never thrown.
 */
final class EndOlderSessionsOfNewStaff
{
    public function handle(PlatformStaffJoined $event): void
    {
        try {
            $here = Auth::id() === $event->person->getKey() ? session()->getId() : '';
            // taken here, not in a constructor (see EndRemovedStaffSessions)
            app(SignedInDevices::class)->signOutOthers($event->person, $here);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
