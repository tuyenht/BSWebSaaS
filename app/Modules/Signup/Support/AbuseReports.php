<?php

declare(strict_types=1);

namespace App\Modules\Signup\Support;

use App\Modules\Admin\Support\TenantMailer;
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
 * The reports visitors send about a free-trial website («Báo lạm dụng»). A report is stored first, then a
 * mail with the whole of it is queued to the platform's support mailbox; whatever happens to the mail, the
 * report is kept.
 *
 * Limits (config signup.report). Per network address and hour (the same network rule as sign-up), counted
 * in the sign-up store before anything is stored or mailed. Per website and day, counted from the stored
 * rows: so many reports are kept, far more than a website in trouble gets, and so many of them are mailed
 * one by one. A day is a calendar day of the platform's staff (monitoring.timezone).
 *
 * is_mailed on the row: a mail of its own was queued. False when the day had its share of mails, when there is
 * no address or no outbox to send from, when the queue took no mail, and again once a queued mail failed all
 * its tries (keepAsUnmailed()). The next morning's one mail tells of all of these
 * (Signup\Console\SendAbuseReportDigest). What nothing here sees is a mail that is lost without failing: the
 * process dies between storing the report and queueing its mail, or the queue loses the job. The report is
 * then found in the table alone.
 *
 * The website's owner never learns that or by whom it was reported: nothing here is written to a website's
 * activity log, notices or tables.
 */
final readonly class AbuseReports
{
    public const int MAX_DESCRIPTION = 2000;

    /** How often one network may open the page of a report in a minute: each may look a website up. */
    public const int LOOKUPS_PER_MINUTE = 60;

    /** The same report sent again by the same browser within this many minutes is the one already stored. */
    private const int SAME_MINUTES = 10;

    public function __construct(
        private SiteResolver $sites,
        private Tenancy $tenancy,
        private Entitlement $entitlement,
        private PendingSignups $signups,
        private TenantMailer $mailer,
        private AbuseReportDigestMark $digest,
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
     * Stores the report and mails it. Call it after the bot check. $sender is the session it is sent in: the
     * same report again from there is a second press, from another one it is another person's report. A
     * browser that keeps no cookie has a new session on every send, so each of its sends counts.
     *
     * @throws Throwable when the report could not be stored
     */
    public function send(ReportedWebsite $website, AbuseReportKind $kind, ?string $description, ?string $email, string $locale, string $ip, string $sender): AbuseReportResult
    {
        if ($this->limiter()->hit($this->networkKey($ip), 3600) > $this->limit('per_ip_per_hour', 5)) {
            return AbuseReportResult::NetworkLimit;
        }

        $mailbox = $this->mailbox();
        $stored = $this->store($website, $kind, $description, $email, $locale, $sender, $mailbox !== null);
        if ($stored instanceof AbuseReportResult) {
            return $stored;
        }

        ['report' => $report, 'kept' => $kept, 'last' => $last, 'mails_ended' => $mailsEnded] = $stored;
        if ($kept === $this->keptPerDay()) {
            Log::warning('A website got as many abuse reports in one day as are kept; no more are taken today.', ['website' => $website->host, 'limit' => $kept]);
        }
        if ($mailsEnded) {
            Log::warning($mailbox === null
                ? 'An abuse report was stored but not mailed: the platform has no support address or no outbox set up.'
                : 'The abuse reports about a website are stored without a mail of their own for the rest of the day.',
                ['website' => $website->host, 'report' => $report->ulid]);
        }
        if ($report->is_mailed && ! $this->mail($report, (string) $mailbox, $last)) {
            rescue(fn () => $this->keepAsUnmailed($report->ulid));
        }

        return AbuseReportResult::Kept;
    }

    /**
     * Where the staff read about reports: the support mailbox, else the platform's own address. Null when
     * neither is set, or when the platform has no outbox set up: a mail queued then could only fail.
     */
    public function mailbox(): ?string
    {
        $to = trim(Cast::string(config('support.mailbox')) ?: Cast::string(config('mail.from.address')));

        return $to === '' || ! $this->mailer->canSendWith(null) ? null : $to;
    }

    /**
     * No mail of its own told of this report: its mail could not be queued, or failed all its tries. The same
     * report (code, time and all) is stored again as not mailed, since rows are never updated, and the
     * morning mail tells of it, going back to its day when it told of that day already. Nothing happens for a
     * report that is gone or says so already.
     */
    public function keepAsUnmailed(string $code): void
    {
        DB::transaction(function () use ($code): void {
            $row = AbuseReport::query()->where('ulid', $code)->where('is_mailed', true)->toBase()->first();
            if ($row === null || AbuseReport::query()->where('id', $row->id)->toBase()->delete() === 0) {
                return;
            }
            $report = (array) $row;
            unset($report['id']);
            AbuseReport::query()->toBase()->insert(['is_mailed' => false] + $report);

            $this->digest->putBack(CarbonImmutable::parse(Cast::string($row->created_at)));
        });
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
     * The stored report, with how many about the website are kept today, itself included; whether its mail is
     * the last of the day's share; and whether it is the first one after the day's mails to have none. Or why
     * nothing was stored: the same sender sent the same one a moment ago (a second press, Back and send
     * again), or the website has as many as are kept in a day.
     *
     * @return array{report: AbuseReport, kept: int, last: bool, mails_ended: bool}|AbuseReportResult
     */
    private function store(ReportedWebsite $website, AbuseReportKind $kind, ?string $description, ?string $email, string $locale, string $sender, bool $canMail): array|AbuseReportResult
    {
        return DB::transaction(function () use ($website, $kind, $description, $email, $locale, $sender, $canMail): array|AbuseReportResult {
            // one website's reports go one at a time: a second press waits here, then finds the first one's
            // row, and the day's counts below are never read by two at once
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::lockName($website->siteId)]);

            // the store remembers which row it was; a row that was never committed is no report
            $same = self::sameKey($sender, $website->siteId, $kind, $description, $email);
            $code = SignupStore::repository()->get($same);
            if (is_string($code) && AbuseReport::query()->where('ulid', $code)->exists()) {
                return AbuseReportResult::Kept;
            }

            $today = AbuseReport::query()
                ->where('site_id', $website->siteId)
                ->where('created_at', '>=', self::startOfToday())
                ->toBase()
                ->selectRaw('count(*) as kept, count(*) filter (where is_mailed) as mailed, max(ulid) filter (where is_mailed) as last_mailed, max(ulid) filter (where not is_mailed) as last_unmailed')
                ->first();
            $kept = Cast::int($today->kept ?? 0);
            $mailed = Cast::int($today->mailed ?? 0);
            if ($kept >= $this->keptPerDay()) {
                return AbuseReportResult::WebsiteLimit;
            }
            $isMailed = $canMail && $mailed < $this->mailsPerDay();
            // codes are in the order of the reports, and a report stored again as not mailed keeps its own: one
            // that is older than the last mail does not hide that the mails end here
            $lastUnmailed = Cast::string($today->last_unmailed ?? null);
            $mailsEnded = ! $isMailed && ($lastUnmailed === '' || strcmp($lastUnmailed, Cast::string($today->last_mailed ?? null)) < 0);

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

            SignupStore::repository()->put($same, $report->ulid, self::SAME_MINUTES * 60);

            return ['report' => $report, 'kept' => $kept + 1, 'last' => $isMailed && $mailed + 1 === $this->mailsPerDay(), 'mails_ended' => $mailsEnded];
        });
    }

    /** Whether the report's own mail was handed to the queue. Never fails the report: it is stored already. */
    private function mail(AbuseReport $report, string $mailbox, bool $last): bool
    {
        try {
            // in the platform staff's language, whatever the reporter reads
            Notification::route('mail', $mailbox)->notify((new AbuseReportNotification(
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

    /** The lock one website's reports are stored under. */
    public static function lockName(int $siteId): string
    {
        return 'abuse-report:'.$siteId;
    }

    /** What the sign-up store remembers one sender's report under: a digest, nothing typed is readable there. */
    public static function sameKey(string $sender, int $siteId, AbuseReportKind $kind, ?string $description, ?string $email): string
    {
        return 'signup:report:same:'.hash('sha256', json_encode([$sender, $siteId, $kind->value, $description, $email], JSON_THROW_ON_ERROR));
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
