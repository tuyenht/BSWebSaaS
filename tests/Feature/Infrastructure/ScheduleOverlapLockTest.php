<?php

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

/*
 * A scheduled run cut short (a restart, a crash) leaves its overlap lock in the shared cache. The lock
 * must lapse by itself soon enough that the task is not held back for long: before the next run of a
 * task that runs hourly or less often, within half an hour for one that runs more often.
 */

/** Minutes between two runs of the task in a row, the shortest over its next ten. */
function minutesBetweenRuns(Event $event): int
{
    $cron = new CronExpression($event->expression);
    $runs = $cron->getMultipleRunDates(11, Carbon::parse('2026-01-01 00:00:00', 'UTC'));
    $gaps = [];
    for ($i = 1; $i < count($runs); $i++) {
        $gaps[] = intdiv($runs[$i]->getTimestamp() - $runs[$i - 1]->getTimestamp(), 60);
    }

    return min($gaps);
}

it('gives every overlap lock a time to lapse before it holds the task back for long', function (): void {
    $locked = array_filter(app(Schedule::class)->events(), fn (Event $event): bool => $event->withoutOverlapping);
    expect(count($locked))->toBeGreaterThan(30);

    $long = [];
    foreach ($locked as $event) {
        $most = max(30, minutesBetweenRuns($event) - 1);
        if ($event->expiresAt > $most) {
            $long[] = "{$event->command}: {$event->expiresAt} minutes, at most {$most}";
        }
    }

    expect($long)->toBe([]);
});

it('lets the tasks that run every minute start again within ten minutes of a cut run', function (): void {
    $everyMinute = array_filter(app(Schedule::class)->events(), fn (Event $event): bool => $event->withoutOverlapping && $event->expression === '* * * * *');
    expect($everyMinute)->not->toBeEmpty();

    foreach ($everyMinute as $event) {
        expect($event->expiresAt)->toBeLessThanOrEqual(10);
    }
});
