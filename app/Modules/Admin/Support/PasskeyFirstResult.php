<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

/**
 * What a call of the sign-in with a passkey instead of the password came to; the value is what the
 * browser gets. (A prompt the person closed never reaches the server.)
 */
enum PasskeyFirstResult: string
{
    /** The options for the browser's prompt come with it. */
    case Ready = 'ready';

    /** Signed in: the page goes on to the admin. */
    case SignedIn = 'signed_in';

    /** This way of signing in is not open here. */
    case SwitchedOff = 'switched_off';

    /** Too many tries: the seconds to wait come with it. */
    case TooManyTries = 'too_many_tries';

    /** The bot check did not pass; the page gets a fresh one. */
    case BotCheck = 'bot_check';

    /**
     * The prompt's challenge ran out, was replaced by a newer one or was already used: nothing was checked
     * or counted, and the page asks for fresh options.
     */
    case Expired = 'expired';

    /** The one ordinary refusal: it never says why, nor whether an account exists. */
    case Refused = 'refused';

    /**
     * The passkey used is on record for nobody on this host (removed here, still in the person's
     * provider); its id comes with it, for PublicKeyCredential.signalUnknownCredential().
     */
    case RemovedKey = 'removed_key';

    /** The device did not check who is using it (PIN, fingerprint or face). */
    case NotUserVerified = 'not_user_verified';

    /** Platform staff with a passkey that may be copied to other devices: they sign in the ordinary way. */
    case SyncedKey = 'synced_key';

    /**
     * The passkey was right, but has not passed step two since the account got its password: the person
     * signs in once with the password, or with Google or Facebook, and this passkey at step two, and it
     * works alone again after that.
     */
    case NeedsPassword = 'needs_password';

    /**
     * The passkey was right, the account's email is not verified yet. A fresh link is sent, unless the
     * address cannot be reached, had its share of links this hour, or no link can be built.
     */
    case EmailUnverified = 'email_unverified';
}
