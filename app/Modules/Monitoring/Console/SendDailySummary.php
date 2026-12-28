<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Console;

use App\Modules\Monitoring\Support\AllSpamSites;
use App\Modules\Monitoring\Support\DayWindow;
use App\Modules\Monitoring\Support\ErrorCounter;
use App\Modules\Monitoring\Support\ErrorEvent;
use App\Modules\Monitoring\Support\NoticeMailer;
use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Shared\Support\Cast;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The morning summary of the counting day that just closed (DayWindow): each fault with its count
 * and the sites it hit, the failed jobs still waiting per job class, the scheduled commands that
 * failed, the websites whose newest leads are all spam, and the server disk once it is fuller than monitoring.disk.warn_percent (dev and prod
 * share it; a deploy stops below 5 GB free), and one line on what the background bot check would have
 * turned away the day before (on its own that line sends no mail). Sent only when there is something to say; a fault
 * lasting days so shows up every morning. Scheduled at monitoring.summary_at in monitoring.timezone (routes/console.php).
 */
final class SendDailySummary extends Command
{
    /** How many spam-only websites the mail names; the rest are counted in one line. */
    public const int SPAM_SITE_LIMIT = 20;

    #[\Override]
    protected $signature = 'monitoring:summary';

    #[\Override]
    protected $description = 'Mail the operator a summary of yesterday\'s faults (only when there were any)';

    public function handle(ErrorCounter $counter, DayWindow $days, NoticeMailer $mailer, AllSpamSites $allSpam): int
    {
        if (! NoticeMailer::enabled()) {
            return self::SUCCESS;
        }

        $id = $days->previous(now());
        $window = $counter->window($id);
        $failedJobs = $this->failedJobsByClass();

        $disk = $this->fullDisk();
        $start = $days->startOf($id);
        $spamSites = $this->allSpamSites($allSpam, CarbonImmutable::instance($start));

        if ($window['counts'] === [] && $window['commands'] === [] && $failedJobs === [] && $disk === null && $spamSites === []) {
            return self::SUCCESS;
        }

        $lines = [$mailer->t('monitoring.mail.summary.intro', [
            'from' => $start->format('H:i d/m/Y'),
            'to' => $start->addDay()->format('H:i d/m/Y'),
        ])];

        if ($window['counts'] !== []) {
            $lines[] = '';
            $lines[] = $mailer->t('monitoring.mail.summary.errors');
            $limit = config('monitoring.summary_limit', 50);
            $limit = is_int($limit) ? $limit : 50;

            foreach (array_slice($window['counts'], 0, $limit, true) as $fingerprint => $count) {
                $lines[] = '- '.$mailer->t('monitoring.mail.summary.error_line', [
                    'count' => $mailer->number($count),
                    'sites' => $mailer->number(count(array_filter($window['sites'][$fingerprint] ?? [], ctype_digit(...)))),
                    'what' => $this->describe($window['samples'][$fingerprint] ?? null, $mailer),
                ]);
            }

            if (count($window['counts']) > $limit) {
                $lines[] = $mailer->t('monitoring.mail.summary.more', ['count' => $mailer->number(count($window['counts']) - $limit)]);
            }
        }

        if ($failedJobs !== []) {
            $lines[] = '';
            $lines[] = $mailer->t('monitoring.mail.summary.failed_jobs');

            foreach ($failedJobs as $job => $count) {
                $lines[] = '- '.$mailer->t('monitoring.mail.summary.failed_job_line', ['job' => $job, 'count' => $mailer->number($count)]);
            }
        }

        if ($window['commands'] !== []) {
            $lines[] = '';
            $lines[] = $mailer->t('monitoring.mail.summary.commands');

            foreach ($window['commands'] as $command => $count) {
                $lines[] = '- '.$mailer->t('monitoring.mail.summary.command_line', ['command' => $command, 'count' => $mailer->number($count)]);
            }
        }

        if ($spamSites !== []) {
            $lines[] = '';
            $lines[] = $mailer->t('monitoring.mail.summary.all_spam', ['count' => (string) AllSpamSites::LAST]);

            foreach (array_slice($spamSites, 0, self::SPAM_SITE_LIMIT) as $site) {
                $lines[] = '- '.$mailer->t('monitoring.mail.summary.all_spam_line', [
                    'site' => $site['label'],
                    'date' => $site['newest']->setTimezone($start->getTimezone())->format('d/m/Y'),
                ]);
            }

            if (count($spamSites) > self::SPAM_SITE_LIMIT) {
                $lines[] = $mailer->t('monitoring.mail.summary.all_spam_more', ['count' => $mailer->number(count($spamSites) - self::SPAM_SITE_LIMIT)]);
            }
        }

        if ($disk !== null) {
            $lines[] = '';
            $lines[] = $mailer->t('monitoring.mail.summary.disk', [
                'percent' => $mailer->number($disk['percent']),
                'free' => $mailer->number($disk['free_gb']),
            ]);
        }

        $botCheck = $this->botCheck($mailer);
        if ($botCheck !== null) {
            $lines[] = '';
            $lines[] = $botCheck;
        }

        $mailer->sendSummary($mailer->t('monitoring.mail.summary.subject', ['date' => $start->format('d/m/Y')]), implode("\n", $lines));

        return self::SUCCESS;
    }

    /**
     * Websites whose newest leads are all spam, the newest filed since the day began. Never fails
     * the summary: a fault reading them is logged and the section is left out.
     *
     * @return list<array{site: int, label: string, newest: CarbonImmutable}>
     */
    private function allSpamSites(AllSpamSites $allSpam, CarbonImmutable $since): array
    {
        try {
            return $allSpam->since($since);
        } catch (Throwable $e) {
            // reported, not only logged: a fault here can be the tenancy check stopping the walk
            report($e);
            Log::warning('monitoring: spam-only websites not read for the summary', ['exception_class' => $e::class]);

            return [];
        }
    }

    /** Yesterday's background bot check in one line, or null without any (or when its counters cannot be read). */
    private function botCheck(NoticeMailer $mailer): ?string
    {
        try {
            $counts = app(BotCheckCounts::class);
            $totals = $counts->totals($counts->day(1));
        } catch (Throwable $e) {
            Log::warning('monitoring: bot check counters not read for the summary', ['exception_class' => $e::class]);

            return null;
        }
        $forms = BotCheckCounts::rates('contact', $totals['contact'] ?? []);
        $signIns = BotCheckCounts::rates('login', $totals['login'] ?? []);

        return $forms['checked'] + $signIns['checked'] === 0 ? null : $mailer->t('monitoring.mail.summary.bot_check', [
            'forms' => $mailer->number($forms['checked']),
            'forms_refused' => $mailer->number($forms['refused']),
            'signins' => $mailer->number($signIns['checked']),
            'signins_refused' => $mailer->number($signIns['refused']),
        ]);
    }

    /**
     * The disk holding the app when it is at or above the warning level, else null (also when the
     * size cannot be read: the summary never fails over it).
     *
     * @return array{percent: int, free_gb: int}|null
     */
    private function fullDisk(): ?array
    {
        $path = base_path();
        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            return null;
        }

        $percent = (int) floor(($total - $free) * 100 / $total);

        return $percent >= Cast::int(config('monitoring.disk.warn_percent'), 85)
            ? ['percent' => $percent, 'free_gb' => (int) floor($free / 1_073_741_824)]
            : null;
    }

    /** What the fault was, from its sample: where it happened, its class and the line of ours. */
    private function describe(mixed $sample, NoticeMailer $mailer): string
    {
        if (! $sample instanceof ErrorEvent) {
            return '?';
        }

        $parts = array_filter([
            $sample->job ?? $sample->command ?? $sample->routeName ?? $sample->routePattern,
            $sample->exception,
            $sample->sqlState,
            $sample->location,
        ], fn (?string $part): bool => $part !== null && $part !== '');

        $what = implode(' · ', $parts);

        return $sample->siteId === null ? $what.' · '.$mailer->t('monitoring.mail.site_platform') : $what;
    }

    /**
     * Failed jobs waiting in the failed-jobs table, counted per job class. Only the class name is
     * read out of the payload; the payload and the exception column never leave the database.
     *
     * @return array<string, int>
     */
    private function failedJobsByClass(): array
    {
        try {
            $table = config('queue.failed.table', 'failed_jobs');
            $connection = config('queue.failed.database');

            $rows = DB::connection(is_string($connection) ? $connection : null)
                ->table(is_string($table) ? $table : 'failed_jobs')
                ->selectRaw("payload::json->>'displayName' as job, count(*) as total")
                ->groupByRaw("payload::json->>'displayName'")
                ->orderByDesc('total')
                ->limit(50)
                ->get();
        } catch (Throwable $e) {
            Log::warning('monitoring: failed jobs not read for the summary', ['exception_class' => $e::class]);

            return [];
        }

        $jobs = [];
        foreach ($rows as $row) {
            $job = isset($row->job) && is_string($row->job) ? $row->job : '?';
            $total = isset($row->total) && is_numeric($row->total) ? (int) $row->total : 0;
            $jobs[$job] = ($jobs[$job] ?? 0) + $total;
        }

        return $jobs;
    }
}
