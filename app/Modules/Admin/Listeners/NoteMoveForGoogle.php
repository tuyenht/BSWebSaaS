<?php

declare(strict_types=1);

namespace App\Modules\Admin\Listeners;

use App\Modules\Admin\Support\GoogleSteps;
use App\Modules\Tenancy\Events\PrimaryDomainMoved;

/**
 * A website that moved to another domain name of its own gets the task «Báo Google website đã đổi địa
 * chỉ» in «Đưa website lên Google». Runs inside the transaction of the change (never queued), so the
 * note and the change are kept or lost together.
 */
final readonly class NoteMoveForGoogle
{
    public function __construct(private GoogleSteps $steps) {}

    public function handle(PrimaryDomainMoved $event): void
    {
        $this->steps->noteMove($event->from, $event->to);
    }
}
