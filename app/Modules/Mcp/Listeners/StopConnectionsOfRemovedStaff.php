<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Listeners;

use App\Modules\Identity\Models\User;
use App\Modules\Mcp\Actions\EndConnectionsOfPerson;
use App\Modules\Rbac\Events\PlatformStaffJoined;
use App\Modules\Rbac\Events\PlatformStaffRemoved;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Someone taken off the platform's staff has every connection they allowed ended, on every website: invited back
 * later, they allow an application again. Their row is held first, as everywhere in this module, so a consent on
 * its way is found once it is done, or waits and is refused. The removal is committed by then, so a failure is
 * reported, never thrown: every call and renewal of theirs is refused all the same while they are not staff.
 * Whoever joins the staff goes through the same, so what a failed ending left behind is ended then;
 * should that fail as well, the log says so, and «mcp:revoke --user» withdraws it on each website.
 */
final readonly class StopConnectionsOfRemovedStaff
{
    public function __construct(private EndConnectionsOfPerson $connections) {}

    public function handle(PlatformStaffRemoved|PlatformStaffJoined $event): void
    {
        try {
            DB::transaction(function () use ($event): void {
                User::query()->whereKey($event->person->id)->lockForUpdate()->first(['id']);
                $this->connections->endAllOf($event->person->id);
            });
        } catch (Throwable $e) {
            report($e);
        }
    }
}
