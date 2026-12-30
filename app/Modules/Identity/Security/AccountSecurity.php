<?php

declare(strict_types=1);

namespace App\Modules\Identity\Security;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Passkeys\PasskeyService;

/**
 * A member's security check on the address the page is open on (a passkey works on one address
 * only): one indexed query (does the member hold a passkey here?), the rest from the user row
 * already loaded. Called once per page by the admin shell; the account page builds its check from
 * the passkey rows it already lists (SecurityCheck::of).
 */
final readonly class AccountSecurity
{
    public function __construct(private PasskeyService $passkeys) {}

    /** $hasPasskey: whether they hold a passkey for $host, from a caller that has read it already. */
    public function check(User $user, string $host, ?bool $hasPasskey = null): SecurityCheck
    {
        return SecurityCheck::of($user, $hasPasskey ?? $this->passkeys->has($user, $host));
    }
}
