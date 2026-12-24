<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Shared\Support\Cast;
use App\Modules\Signup\Models\AbuseReport;
use App\Modules\Signup\Notifications\AbuseReportNotification;
use App\Modules\Tenancy\Context\SiteResolver;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\TrialRules;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * The reports visitors send about a free-trial website («Báo lạm dụng»). A report is stored first, then
 * mailed whole to the platform's support mailbox; whatever happens to the mail, the report is kept.
 *
 * Limits (config signup.report), counted in the sign-up store before anything is stored or mailed: per
 * network address and hour (the same network rule as sign-up), and per website and hour. The mails about one
 * website are capped per day as well: past the cap its reports are stored and not mailed, and the last
 * mail says so.
 *
 * The website's owner never learns that or by whom it was reported: nothing here is written to a website's
 * activity log, notices or tables.
 */
final readonly class AbuseReports
{
    public const int MAX_DESCRIPTION = 2000;

    /** The same report sent again within this many minutes is the one already stored. */
    private const int SAME_MINUTES = 10;

    public function __construct(
        private SiteResolver $sites,
        private Tenancy $tenancy,
        private Entitlement $entitlement,
        private PendingSignups $signups,
    ) {}

    /**
     * The website a link names, when its footer carries the «Báo lạm dụng» link (the plan grants the trial
     * line). Null for every other address, unknown or not, so the answer tells no more than the website's
     * own pages do.
     */
    public function website(string $host): ?ReportedWebsite
    {
        $found = $this->sites->resolve($host);
        if ($found === null) {
            return null;
        }
        if (! $this->tenancy->enter($found->siteId, fn (): bool => $this->entitlement->featureEnabled(TrialRules::FOOTER_NOTICE))) {
            return null;
        }
        $home = $this->sites->resolve($found->primaryHost) ?? $found;

        return new ReportedWebsite(
            $found->siteId,
            $found->primaryHost,
            ($home->mayHaveCertificate() ? 'https://' : 'http://').$found->primaryHost.'/',
        );
    }

    /** Whether the network may still send a report this hour. Counts nothing. */
    public function networkMaySend(string $ip): bool
    {
        return ! $this->limiter()->tooManyAttempts($this->networkKey($ip), $this->limit('per_ip_per_hour', 5));
    }

    /**
     * Stores the report and mails it. Call it after the bot check.
     *
     * @throws Throwable when the report could not be stored
     */
    public function send(ReportedWebsite $website, AbuseReportKind $kind, ?string $description, ?string $email, string $locale, string $ip): AbuseReportResult
    {
        if ($this->limiter()->hit($this->networkKey($ip), 3600) > $this->limit('per_ip_per_hour', 5)) {
            return AbuseReportResult::NetworkLimit;
        }

        $most = $this->limit('per_website_per_hour', 30);
        $count = $this->limiter()->hit('signup:report:website:'.$website->siteId, 3600);
        if ($count > $most) {
            if ($count === $most + 1) {
                Log::warning('A website got more abuse reports within one hour than are accepted.', ['website' => $website->host, 'limit' => $most]);
            }

            return AbuseReportResult::WebsiteLimit;
        }

        $report = $this->store($website, $kind, $description, $email, $locale);
        if ($report !== null) {
            $this->mail($report, $website);
        }

        return AbuseReportResult::Kept;
    }

    /** The stored report, or null when the same one was stored a moment ago (a second press, Back and send again). */
    private function store(ReportedWebsite $website, AbuseReportKind $kind, ?string $description, ?string $email, string $locale): ?AbuseReport
    {
        return DB::transaction(function () use ($website, $kind, $description, $email, $locale): ?AbuseReport {
            // two presses at once: the second waits here, then finds the first one's row
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['abuse-report:'.$website->siteId]);

            $same = AbuseReport::query()
                ->where('site_id', $website->siteId)
                ->where('created_at', '>', now()->subMinutes(self::SAME_MINUTES))
                ->where('kind', $kind->value)
                ->where('description', $description)
                ->where('reporter_email', $email)
                ->exists();
            if ($same) {
                return null;
            }

            $report = new AbuseReport;
            $report->forceFill([
                'ulid' => (string) Str::ulid(),
                'site_id' => $website->siteId,
                'website_host' => $website->host,
                'kind' => $kind,
                'description' => $description,
                'reporter_email' => $email,
                'locale' => $locale,
            ])->save();

            return $report;
        });
    }

    /** Never fails the report: it is stored already. */
    private function mail(AbuseReport $report, ReportedWebsite $website): void
    {
        try {
            $to = trim(Cast::string(config('support.mailbox')) ?: Cast::string(config('mail.from.address')));
            if ($to === '') {
                Log::warning('An abuse report was stored but not mailed: no support address is set.', ['report' => $report->ulid]);

                return;
            }

            $most = $this->limit('mails_per_website_per_day', 10);
            $count = $this->limiter()->hit('signup:report:mail:'.$website->siteId, 86400);
            if ($count > $most) {
                return;
            }

            // in the platform staff's language, whatever the reporter reads
            Notification::route('mail', $to)->notify((new AbuseReportNotification(
                code: $report->ulid,
                website: $report->website_host,
                kind: $report->kind,
                description: $report->description,
                email: $report->reporter_email,
                sentAt: $report->created_at,
                last: $count === $most,
            ))->locale(Cast::string(config('monitoring.locale')) ?: 'vi'));
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function networkKey(string $ip): string
    {
        return 'signup:report:ip:'.$this->signups->network($ip);
    }

    private function limit(string $name, int $default): int
    {
        return max(1, Cast::int(config('signup.report.'.$name), $default));
    }

    private function limiter(): RateLimiter
    {
        return SignupStore::limiter();
    }
}
