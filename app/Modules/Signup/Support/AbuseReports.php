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
use Carbon\CarbonImmutable;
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
 * Limits (config signup.report). Per network address and hour (the same network rule as sign-up), counted
 * in the sign-up store before anything is stored or mailed. Per website and day, counted from the stored
 * rows: so many reports are kept, far more than a website in trouble gets, and so many of them are mailed
 * one by one. Every report kept past the mails says so on its row (is_mailed) and is told in the next
 * morning's one mail (Signup\Console\SendAbuseReportDigest), so none stays unseen. A day is a calendar day
 * of the platform's staff (monitoring.timezone).
 *
 * The website's owner never learns that or by whom it was reported: nothing here is written to a website's
 * activity log, notices or tables.
 */
final readonly class AbuseReports
{
    public const int MAX_DESCRIPTION = 2000;

    /** How often one network may open the page of a report in a minute: each may look a website up. */
    public const int LOOKUPS_PER_MINUTE = 60;

    /** The same report sent again within this many minutes is the one already stored. */
    private const int SAME_MINUTES = 10;

    public function __construct(
        private SiteResolver $sites,
        private Tenancy $tenancy,
        private Entitlement $entitlement,
        private PendingSignups $signups,
    ) {}

    /**
     * The website a link names, when its footer carries the «Báo lạm dụng» link: its pages are served (an
     * active website, the rule of EnsureSiteActive) and its plan grants the trial line. Null for every other
     * address, unknown or not, so the answer tells no more than the website's own pages do.
     */
    public function website(string $host): ?ReportedWebsite
    {
        $found = $this->sites->resolve($host);
        if ($found === null) {
            return null;
        }
        $linked = $this->tenancy->enter($found->siteId, fn (): bool => $this->entitlement->siteStatus() === 'active'
            && $this->entitlement->featureEnabled(TrialRules::FOOTER_NOTICE));
        if (! $linked) {
            return null;
        }
        $home = $this->sites->resolve($found->primaryHost) ?? $found;

        return new ReportedWebsite(
            $found->siteId,
            $found->primaryHost,
            ($home->mayHaveCertificate() ? 'https://' : 'http://').$found->primaryHost.'/',
        );
    }

    /** Counts one more opening of the page by this network; false once it is over its share for the minute. */
    public function mayLookUp(string $ip): bool
    {
        return $this->limiter()->hit('signup:report:lookup:'.$this->signups->network($ip), 60) <= self::LOOKUPS_PER_MINUTE;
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

        $stored = $this->store($website, $kind, $description, $email, $locale);
        if ($stored instanceof AbuseReportResult) {
            return $stored;
        }

        ['report' => $report, 'kept' => $kept, 'mailed' => $mailed] = $stored;
        if ($kept === $this->keptPerDay()) {
            Log::warning('A website got as many abuse reports in one day as are kept; no more are taken today.', ['website' => $website->host, 'limit' => $kept]);
        }
        if (! $report->is_mailed) {
            // the first of the day without a mail of its own: the next morning's mail tells of them all
            if ($kept === $mailed + 1) {
                Log::warning(self::mailbox() === null
                    ? 'An abuse report was stored but not mailed: no support address is set.'
                    : 'The abuse reports about a website are stored without a mail of their own for the rest of the day.',
                    ['website' => $website->host, 'report' => $report->ulid]);
            }
        } elseif (! $this->mail($report, $mailed === $this->mailsPerDay())) {
            rescue(fn () => $this->keepAsUnmailed($report));
        }

        return AbuseReportResult::Kept;
    }

    /** Where the staff read about reports: the support mailbox, else the platform's own address; null when neither is set. */
    public static function mailbox(): ?string
    {
        $to = trim(Cast::string(config('support.mailbox')) ?: Cast::string(config('mail.from.address')));

        return $to === '' ? null : $to;
    }

    /** The moment the staff's calendar day began, in UTC as the rows are stored. */
    public static function startOfToday(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone())->startOfDay()->utc();
    }

    public static function timezone(): string
    {
        return Cast::string(config('monitoring.timezone')) ?: 'Asia/Ho_Chi_Minh';
    }

    /**
     * The stored report, with how many reports about the website today are kept and mailed, itself included;
     * or why nothing was stored: the same one was, a moment ago (a second press, Back and send again), or the
     * website has as many as are kept in a day.
     *
     * @return array{report: AbuseReport, kept: int, mailed: int}|AbuseReportResult
     */
    private function store(ReportedWebsite $website, AbuseReportKind $kind, ?string $description, ?string $email, string $locale): array|AbuseReportResult
    {
        return DB::transaction(function () use ($website, $kind, $description, $email, $locale): array|AbuseReportResult {
            // one website's reports go one at a time: a second press waits here, then finds the first one's
            // row, and the day's counts below are never read by two at once
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::lockName($website->siteId)]);

            $same = AbuseReport::query()
                ->where('site_id', $website->siteId)
                ->where('created_at', '>', now()->subMinutes(self::SAME_MINUTES))
                ->where('kind', $kind->value)
                ->where('description', $description)
                ->where('reporter_email', $email)
                ->exists();
            if ($same) {
                return AbuseReportResult::Kept;
            }

            $today = AbuseReport::query()
                ->where('site_id', $website->siteId)
                ->where('created_at', '>=', self::startOfToday())
                ->toBase()
                ->selectRaw('count(*) as kept, count(*) filter (where is_mailed) as mailed')
                ->first();
            $kept = Cast::int($today->kept ?? 0);
            $mailed = Cast::int($today->mailed ?? 0);
            if ($kept >= $this->keptPerDay()) {
                return AbuseReportResult::WebsiteLimit;
            }
            $isMailed = $mailed < $this->mailsPerDay() && self::mailbox() !== null;

            $report = new AbuseReport;
            $report->forceFill([
                'ulid' => (string) Str::ulid(),
                'site_id' => $website->siteId,
                'website_host' => $website->host,
                'kind' => $kind,
                'description' => $description,
                'reporter_email' => $email,
                'locale' => $locale,
                'is_mailed' => $isMailed,
            ])->save();

            return ['report' => $report, 'kept' => $kept + 1, 'mailed' => $mailed + ($isMailed ? 1 : 0)];
        });
    }

    /** Whether the report's own mail was handed to the queue. Never fails the report: it is stored already. */
    private function mail(AbuseReport $report, bool $last): bool
    {
        try {
            // in the platform staff's language, whatever the reporter reads
            Notification::route('mail', self::mailbox())->notify((new AbuseReportNotification(
                code: $report->ulid,
                website: $report->website_host,
                kind: $report->kind,
                description: $report->description,
                email: $report->reporter_email,
                sentAt: $report->created_at,
                last: $last,
            ))->locale(Cast::string(config('monitoring.locale')) ?: 'vi'));

            return true;
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Its mail could not be queued: the same report again, as one no mail told of (rows are never updated). */
    private function keepAsUnmailed(AbuseReport $report): void
    {
        DB::transaction(function () use ($report): void {
            $row = $report->getAttributes();
            unset($row['id']);
            $report->delete();
            (new AbuseReport)->forceFill(['is_mailed' => false] + $row)->save();
        });
    }

    /** The lock one website's reports are stored under. */
    public static function lockName(int $siteId): string
    {
        return 'abuse-report:'.$siteId;
    }

    private function keptPerDay(): int
    {
        return $this->limit('per_website_per_day', 1000);
    }

    private function mailsPerDay(): int
    {
        return $this->limit('mails_per_website_per_day', 10);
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
