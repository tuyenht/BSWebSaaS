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

    /** The website's share for the hour is used up. */
    case WebsiteLimit;
}
