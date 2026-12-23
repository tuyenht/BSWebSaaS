<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Identity\Models\User;

/**
 * What EmailChangeReversals::use() did. `previousEmail` is the address the account signed in with
 * until then. `resetToken` is the plain token of a new password reset link for `user` (the ordinary
 * reset broker's), null when the address could not be given back: hand it to the reset page only,
 * never to a log, a record or a queue.
 */
final readonly class EmailReversalResult
{
    public function __construct(
        public EmailReversalOutcome $outcome,
        public User $user,
        public string $previousEmail,
        #[\SensitiveParameter] public ?string $resetToken,
    ) {}
}
