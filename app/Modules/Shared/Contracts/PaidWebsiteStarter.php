<?php

declare(strict_types=1);

namespace App\Modules\Shared\Contracts;

use App\Modules\Shared\Sites\PaidWebsite;
use App\Modules\Shared\Sites\PaidWebsiteEnd;
use App\Modules\Shared\Sites\PaidWebsiteOrder;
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
     * gives the same run while it is under way, or done with an order still to be paid or paid. The address of
     * the customer's own website that was made this way and never paid for goes on with that website, whatever
     * became of its run: a new order, at the price in force, once no other one waits.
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

    /**
     * How to pay for the website of the current website's customer that waits for its first payment, read from
     * any of the customer's websites (its own admin may be closed): the order $order (the reference a run ends
     * with), or whichever one waits. Null for anyone but the customer's account owner, for another customer's
     * order, one paid, cancelled or unknown, and when none waits.
     */
    public function waiting(Authenticatable $actor, ?string $order = null): ?PaidWebsiteOrder;

    /**
     * What became of order $order (the reference a run ends with), which waits no more: paid or cancelled, and
     * the website it was for. Null for whoever waiting() answers null, for an order still to be paid, and for
     * one unknown or of a website in the trash.
     */
    public function ended(Authenticatable $actor, string $order): ?PaidWebsiteEnd;
}
