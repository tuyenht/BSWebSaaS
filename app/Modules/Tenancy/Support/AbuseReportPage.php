<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Support;

use App\Modules\Shared\Support\TurnstileVerifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Whether the page on the sign-up host that reports a free-trial website is there. The one answer for the
 * page itself (GuardSignupHost in the Signup module) and for the footer link that leads to it (Theme's
 * TrialNotices): nobody is sent to a form whose every send would be refused.
 */
final readonly class AbuseReportPage
{
    /** Held for a day once the missing keys were logged. */
    private const string WARNED = 'abuse-report-page:no-bot-check';

    public function __construct(private TurnstileVerifier $botCheck) {}

    /**
     * The host the page is served on, sign-up open or closed. Null when no sign-up host is set, or when the
     * bot check no report gets past has no keys; the staff read of that in the log, once a day at most.
     */
    public function host(): ?string
    {
        $host = SignupHost::host();
        if ($host === null || $this->botCheck->passable()) {
            return $host;
        }
        if (Cache::add(self::WARNED, true, 86400)) {
            Log::warning('The page that reports a free-trial website is closed and no website links to it: the bot check has no keys (services.turnstile).');
        }

        return null;
    }
}
