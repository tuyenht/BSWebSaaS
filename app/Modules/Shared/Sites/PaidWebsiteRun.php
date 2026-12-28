<?php

declare(strict_types=1);

namespace App\Modules\Shared\Sites;

/**
 * How the making of a further, paid website is coming along (PaidWebsiteStarter::run()): waiting in the queue,
 * the website being made, its order being opened, done (with the order's reference, a ulid) or failed (with
 * the reason, one of PaidWebsiteRefused's). `lookMissed` names the website whose look was asked for, by this
 * run or an earlier one of the same website, and could not be copied: the new one does not have it, and its
 * order stands all the same; it is told to the account owner only.
 *
 * A run that made a free trial is done without an order: `name` and `address` are then those of its website, which
 * is open, for the account owner only too.
 */
final readonly class PaidWebsiteRun
{
    public const string WAITING = 'waiting';

    public const string MAKING = 'making';

    public const string ORDERING = 'ordering';

    public const string DONE = 'done';

    public const string FAILED = 'failed';

    public function __construct(
        public string $ulid,
        public string $state,
        public ?string $order = null,
        public ?string $reason = null,
        public ?string $lookMissed = null,
        public ?string $name = null,
        public ?string $address = null,
    ) {}
}
