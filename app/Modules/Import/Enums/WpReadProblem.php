<?php

declare(strict_types=1);

namespace App\Modules\Import\Enums;

/** Why an old WordPress website could not be read (see WpReadRefused). */
enum WpReadProblem: string
{
    /** No connection, no such name, or an error of the old website itself. */
    case Unreachable = 'old_site_unreachable';

    /** It answers, but does not give its content: sign-in asked for, a check for robots, a page instead of data. */
    case Refused = 'old_site_refused';

    /** The host is this website, or the platform itself. */
    case ThisWebsite = 'source_is_this_website';

    /** Not a bare public host name. */
    case HostInvalid = 'source_host_invalid';

    /**
     * It sends every request to another place: another host, which the refusal names when it can be read
     * instead, or from https to http or an unusual port, and then no host is named.
     */
    case Moved = 'source_moved';

    /** It asks to be left alone for a while. */
    case Busy = 'old_site_busy';

    /** The answer is not the data WordPress gives. */
    case Unreadable = 'answer_unreadable';

    case TooBig = 'answer_too_big';

    /** The time or the number of requests given to the reader is used up. */
    case OutOfTime = 'out_of_time';
}
