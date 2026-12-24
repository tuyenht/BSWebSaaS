<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

/**
 * What can be wrong with a reported website, in the order the form lists it (board «Báo lạm dụng»). The
 * stored values are pinned by the CHECK on abuse_reports.kind.
 */
enum AbuseReportKind: string
{
    case Fraud = 'fraud';
    case Illegal = 'illegal';
    case Infringement = 'infringement';
    case Malware = 'malware';
    case Other = 'other';

    /** Its words in $locale (the page's language when null). */
    public function label(?string $locale = null): string
    {
        return __('signup.report.kind.'.$this->value, [], $locale);
    }
}
