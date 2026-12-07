<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/** What a passkey try at step two of sign-in came to (PasskeySignIn::attempt). */
enum PasskeySignInResult
{
    /** Signed in: the caller sends the member on (redirectIntended). */
    case SignedIn;

    /** Nobody is waiting at step two (or not staff on the console): the caller goes back to sign-in. */
    case NotStaged;

    /** The shared second-step budget is spent: the caller shows the wait (SecondFactorGuesses::retryIn). */
    case Locked;

    /** The passkey did not prove it: the caller says so and the member may try again or use a code. */
    case Refused;

    /**
     * Refused as above, and the passkey used is on record for nobody on this host (removed here,
     * still in the member's provider): the caller says the same as for Refused and may also call
     * PublicKeyCredential.signalUnknownCredential() with PasskeySignIn::unknownCredentialId().
     */
    case Unknown;
}
