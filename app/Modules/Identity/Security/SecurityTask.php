<?php

declare(strict_types=1);

namespace App\Modules\Identity\Security;

/**
 * One thing a member should do to make their account safer, in the order they are recommended
 * (safest first): a passkey, the authenticator app in place of the emailed code, a new set of
 * recovery codes when few are left.
 */
enum SecurityTask: string
{
    /** No passkey on this address: the safest way to sign in (a fake page cannot take it). */
    case Passkey = 'passkey';

    /** Step two is the emailed code: whoever holds the mailbox gets in. */
    case AuthenticatorApp = 'app';

    /** The authenticator app is on but fewer than SecurityCheck::FEW_CODES recovery codes are left. */
    case RecoveryCodes = 'codes';
}
