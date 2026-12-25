<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Listeners;

use App\Modules\Identity\Events\PasswordChanged;
use App\Modules\Mcp\Actions\EndConnectionsOfPerson;

/** A new password ends every connection the person allowed, in the transaction that saves it and holds their row. */
final readonly class StopConnectionsOnPasswordChange
{
    public function __construct(private EndConnectionsOfPerson $connections) {}

    public function handle(PasswordChanged $event): void
    {
        $this->connections->endAllOf($event->user->id);
    }
}
