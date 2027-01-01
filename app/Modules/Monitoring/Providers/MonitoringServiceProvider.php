<?php

declare(strict_types=1);

namespace App\Modules\Monitoring\Providers;

use App\Modules\Monitoring\Console\CheckCacheMemory;
use App\Modules\Monitoring\Console\CheckWorkerQuota;
use App\Modules\Monitoring\Console\PingHeartbeat;
use App\Modules\Monitoring\Console\SendDailySummary;
use App\Modules\Monitoring\ErrorReporter;
use App\Modules\Monitoring\Listeners\TellOperatorAboutAiCeiling;
use App\Modules\Monitoring\Listeners\TellOperatorAboutMailQuota;
use App\Modules\Monitoring\Support\ReportScope;
use App\Modules\Shared\Events\AiDailyCeilingReached;
use App\Modules\Shared\Events\MailQuotaReached;
use Closure;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Production error notices. The exception handler's report hook lives in bootstrap/app.php; this
 * provider feeds the same reporter the background faults — a queued job that failed for good, a
 * scheduled command that failed — and tells it which job or command is running. Depends on Shared
 * and Tenancy\Context only; no module depends on it (tests/Arch/ModuleBoundariesTest.php).
 */
final class MonitoringServiceProvider extends ServiceProvider
{
    #[\Override]
    public function register(): void
    {
        // Scoped: Octane forgets it between requests and the queue worker between jobs.
        $this->app->scoped(ReportScope::class);
    }

    public function boot(): void
    {
        Queue::createPayloadUsing(static fn (mixed $connection, mixed $queue, array $payload): array => ErrorReporter::siteBesideCommand($payload));

        Queue::failing(fn (JobFailed $event) => self::reporter(fn (ErrorReporter $reporter) => $reporter->jobFailed($event)));

        Event::listen(ScheduledTaskFailed::class, fn (ScheduledTaskFailed $event) => self::reporter(
            fn (ErrorReporter $reporter) => $reporter->scheduledTaskFailed($event),
        ));

        // The scheduler sends no failure event for a command it runs in the background.
        Event::listen(ScheduledBackgroundTaskFinished::class, fn (ScheduledBackgroundTaskFinished $event) => self::reporter(
            fn (ErrorReporter $reporter) => $reporter->backgroundTaskFinished($event),
        ));

        Event::listen(CommandStarting::class, fn (CommandStarting $event) => self::reporter(
            fn (ErrorReporter $reporter) => $reporter->commandStarting((string) $event->command),
        ));

        Event::listen(JobProcessing::class, fn (JobProcessing $event) => self::reporter(
            fn (ErrorReporter $reporter) => $reporter->jobStarting($event->job),
        ));

        Event::listen(JobReleasedAfterException::class, fn (JobReleasedAfterException $event) => self::reporter(
            fn (ErrorReporter $reporter) => $reporter->jobReleased($event),
        ));

        Event::listen(JobProcessed::class, fn () => self::reporter(fn (ErrorReporter $reporter) => $reporter->jobFinished()));

        // A website at its abuse ceiling of the shared outbox, or the platform near its own ceiling.
        Event::listen(MailQuotaReached::class, TellOperatorAboutMailQuota::class);

        // An AI provider near its daily spending ceiling, or at it.
        Event::listen(AiDailyCeilingReached::class, TellOperatorAboutAiCeiling::class);

        if ($this->app->runningInConsole()) {
            $this->commands([SendDailySummary::class, PingHeartbeat::class, CheckWorkerQuota::class, CheckCacheMemory::class]);
        }
    }

    /**
     * Run against the reporter of the CURRENT container (Octane's per-request sandbox), and let
     * nothing escape: these listeners sit on every job and command.
     *
     * @param  Closure(ErrorReporter): void  $call
     */
    private static function reporter(Closure $call): void
    {
        try {
            $call(app(ErrorReporter::class));
        } catch (Throwable) {
            // the reporter guards itself; this only catches a failure to build it
        }
    }
}
