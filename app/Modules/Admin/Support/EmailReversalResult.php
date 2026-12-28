<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;
use Carbon\CarbonInterface;

/**
 * What EmailChangeReversals::use() did. `previousEmail` is the address the account signed in with
 * until then, `changedAt` the moment of the change that was undone. `resetToken` is the plain token of a new password reset link for `user` (the ordinary
 * reset broker's), null when the address was not given back: hand it to the reset page only,
 * never to a log, a record or a queue.
 */
final readonly class EmailReversalResult
{
    public function __construct(
        public EmailReversalOutcome $outcome,
        public User $user,
        public string $previousEmail,
        public CarbonInterface $changedAt,
        #[\SensitiveParameter] public ?string $resetToken,
    ) {}
}
