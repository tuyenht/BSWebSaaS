<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/** What using a request of EmailChangeReversals did with the sign-in address. */
enum EmailReversalOutcome: string
{
    /** The account signs in with the address it had before the change again. */
    case Restored = 'restored';

    /** Another account holds that address now: everything else was done, and no mail reaches the account's address. */
    case AddressTaken = 'address_taken';
}
