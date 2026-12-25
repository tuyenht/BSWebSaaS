<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/* A billing mail waits in the queue with the customer's address and what they pay: never in the clear. */
arch('billing mails are queued encrypted')
    ->expect('App\Modules\Billing\Notifications')
    ->toImplement(ShouldQueue::class)
    ->toImplement(ShouldBeEncrypted::class);
