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
     * became of its run: a new order, at the price in force, once no other one waits and while its plan leaves the
     * time to pay it (PaidWebsiteRefused::LAST_DAYS).
     *
     * With PaidWebsite::$trial the website starts as the free trial and has no order: refused (trial_used) when its
     * customer or the owner has had one, and (plan_not_on_sale) while the free plan is not on offer. The address of a
     * website that is there already goes on only with one that a trial's run left before it was told as done (one open
     * by then ends the new run as done), also after a press with a plan that set nothing up; one that is paused once
     * made is not opened here.
     *
     * @throws PaidWebsiteRefused
     * @throws ValidationException an invoice detail refused, field by field
     */
    public function start(Authenticatable $actor, PaidWebsite $website): PaidWebsiteRun;

    /**
     * Why $actor cannot order a further website, at a new address, for the current website's customer now (one of
     * PaidWebsiteRefused's reasons), or null when start() would go on to what is asked for: for a page that leads to
     * the order. Only reads.
     */
    public function orderRefusal(Authenticatable $actor): ?string;

    /**
     * Why the current website's customer cannot have a website at $hostname (the full address, as typed) that starts as
     * the free trial (one of PaidWebsiteRefused's reasons), or null when it can: what start() answers for a trial at that
     * address, so one that start() goes on with there does not count against it. Whether the free plan is on offer is
     * left to the price list, the address itself to start(): one that cannot be used, is free, or is another customer's
     * changes nothing here and is not told. Only reads. trial_unchecked: it cannot be told now.
     */
    public function trialRefusal(Authenticatable $actor, string $hostname): ?string;

    /**
     * Run $run, for a member who may read what the current website's customer pays; null for any other member,
     * another customer's run, and one that is unknown or no longer kept. Websites are named to the account owner
     * alone; a trial's run that is done tells nothing more (null) once its website is not open any more.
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
