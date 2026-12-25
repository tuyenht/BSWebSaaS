<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Support\SignedInDevices;
use App\Modules\Rbac\Events\PlatformStaffRemoved;
use Throwable;

/**
 * Someone taken off the platform's staff is signed out everywhere at once, however they signed in.
 * The removal is committed by then, so a store that does not answer is reported, never thrown: the
 * console's pages and components ask for the permission again themselves. A support session they opened
 * on a website ends at its next request (EnforceSupportSession).
 */
final class EndRemovedStaffSessions
{
    public function handle(PlatformStaffRemoved $event): void
    {
        try {
            // taken here, not in a constructor: under Octane a listener is built by the application that
            // booted, whose current website is never this request's
            app(SignedInDevices::class)->signOutOthers($event->person, '');   // no session is spared
        } catch (Throwable $e) {
            report($e);
        }
    }
}
