<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

/** What became of a report (AbuseReports::send()). */
enum AbuseReportResult
{
    /** Stored, now or by the same report sent a moment ago. */
    case Kept;

    /** The sender's network sent its share for the hour. */
    case NetworkLimit;

    /** Not stored: the website has as many reports today as are kept in a day. */
    case WebsiteLimit;
}
