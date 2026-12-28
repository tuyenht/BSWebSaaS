<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Support\GoogleSteps;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Events\PrimaryDomainMoved;
use LogicException;

/**
 * A website that moved to another domain name of its own gets the task «Báo Google website đã đổi địa
 * chỉ» in «Đưa website lên Google». Runs inside the transaction of the change (never queued), so the
 * note and the change are kept or lost together.
 */
final readonly class NoteMoveForGoogle
{
    public function __construct(private GoogleSteps $steps, private CurrentSite $current) {}

    public function handle(PrimaryDomainMoved $event): void
    {
        if ($event->siteId !== $this->current->id()) {
            throw new LogicException('A move of a website\'s primary domain is noted inside that website\'s own context.');
        }
        $this->steps->noteMove($event->from, $event->to);
    }
}
