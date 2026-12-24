<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteRefused;
use App\Modules\Shared\Sites\PaidWebsiteRun;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;

/**
 * Starts a further website of the current website's customer, which waits for its first payment: for the
 * admin, which may not name Provisioning (Provisioning builds on it). Provisioning binds the implementation.
 */
interface PaidWebsiteStarter
{
    /**
     * Called at the button press, inside the current website's context. Checks everything that can be told
     * now, then queues the work once the caller's transaction commits. Pressing again with the same details
     * gives the same run while it is under way or done; after a failure it goes on with the same website.
     *
     * @throws PaidWebsiteRefused
     * @throws ValidationException an invoice detail refused, field by field
     */
    public function start(Authenticatable $actor, PaidWebsite $website): PaidWebsiteRun;

    /**
     * Run $run, for a member who may read what the current website's customer pays; null for any other member,
     * another customer's run, and one that is unknown or no longer kept.
     */
    public function run(Authenticatable $actor, string $run): ?PaidWebsiteRun;
}
