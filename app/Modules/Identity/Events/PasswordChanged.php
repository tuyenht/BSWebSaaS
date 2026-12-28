<?php

declare(strict_types=1);

namespace App\Modules\Identity\Events;

use App\Modules\Identity\Models\User;

/**
 * A person's password was changed: by themselves, through a reset link, as the account went back to its
 * earlier address, or as support gave the account an address again. Whoever took the account over may have
 * used it until now, so what was given out in the person's name ends with the old password. Every place that stores a new password for an existing account
 * dispatches it, in the transaction that saves the password: the listeners run at once, and both hold or
 * neither does.
 */
final readonly class PasswordChanged
{
    public function __construct(public User $user) {}
}
