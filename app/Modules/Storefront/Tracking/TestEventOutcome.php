<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

/** What «Gửi sự kiện thử» found for one tool (TestEvent). */
enum TestEventOutcome: string
{
    /**
     * The platform's own test channel accepted what it checks — nothing is sent into the account:
     * GA4's validation server accepts the event and the measurement id (it never checks the
     * api_secret); a Meta pixel read accepts the token and the pixel id.
     */
    case Accepted = 'accepted';

    /** No server check ran; the tool's tag is printed for a visitor who never consented. */
    case TagPrinted = 'tag_printed';

    /** No server check ran; the tool's tag is written into the page and loads once the visitor allows ads. */
    case WaitingConsent = 'waiting_consent';

    /** No server check ran; the tag loads only for a visitor who allows ads, and the website switched asking off: it runs for nobody. */
    case ConsentOff = 'consent_off';

    /** No server check ran; the tag runs only on the website's own domain, and the website's main address is none. */
    case NeedsOwnDomain = 'needs_own_domain';

    /** No server check ran, and the website does not print this tool's tag yet (not the member's doing). */
    case NotPrinted = 'not_printed';

    /** The saved tool is not switched on with an accepted id. */
    case NotConnected = 'not_connected';

    /** The tool is connected, yet a visitor's page carries no tag of it. */
    case TagMissing = 'tag_missing';

    /** The platform refused the token. */
    case BadToken = 'bad_token';

    /** The platform does not know the id (or the token cannot see it). */
    case BadId = 'bad_id';

    /** The token is valid but has no access to this id. */
    case NoAccess = 'no_access';

    /** The platform's validation found something wrong with the sample event ($codes on the result). */
    case Invalid = 'invalid';

    /** The platform refused for another reason. */
    case Refused = 'refused';

    /** The platform could not be reached in time, or answered with a server error. */
    case Unreachable = 'unreachable';

    /** Nothing was sent: too many requests wait for other services at the moment. */
    case Busy = 'busy';

    /** The tool sends from the server, and the website's server switch or its plan does not allow it now. */
    case ServerOff = 'server_off';

    /** The saved address leads to a private or reserved network: nothing was sent. */
    case Blocked = 'blocked';

    public function passed(): bool
    {
        return in_array($this, [self::Accepted, self::TagPrinted, self::WaitingConsent], true);
    }
}
