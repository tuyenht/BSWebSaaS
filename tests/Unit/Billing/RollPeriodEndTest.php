<?php

use App\Modules\Billing\Actions\RollPeriod;
use Carbon\CarbonImmutable;

/*
 * The end of a plan's next period (RollPeriod::nextEnd): a month or a year after the one ending, on the day
 * of the month the period is anchored to (the later of its start's and end's days), or the month's last
 * day when it is shorter; in UTC, the time of day kept.
 */

it('counts a period on to the day it is anchored to, the time of day kept', function (string $start, string $end, int $months, string $next): void {
    expect(RollPeriod::nextEnd(CarbonImmutable::parse($start), CarbonImmutable::parse($end), $months)->format('Y-m-d H:i:s.u'))->toBe($next);
})->with([
    'into a short February' => ['2026-12-31 17:45:12.123456Z', '2027-01-31 17:45:12.123456Z', 1, '2027-02-28 17:45:12.123456'],
    'back from February' => ['2027-01-31 17:45:12.123456Z', '2027-02-28 17:45:12.123456Z', 1, '2027-03-31 17:45:12.123456'],
    'into a leap February' => ['2027-12-31 03:00:00Z', '2028-01-31 03:00:00Z', 1, '2028-02-29 03:00:00.000000'],
    'back from a leap February' => ['2028-01-31 03:00:00Z', '2028-02-29 03:00:00Z', 1, '2028-03-31 03:00:00.000000'],
    'a 30-day month and back' => ['2028-03-31 03:00:00Z', '2028-04-30 03:00:00Z', 1, '2028-05-31 03:00:00.000000'],
    'the 30th through February' => ['2027-01-30 03:00:00Z', '2027-02-28 03:00:00Z', 1, '2027-03-30 03:00:00.000000'],
    'a mid-month day' => ['2027-01-15 03:00:00Z', '2027-02-15 03:00:00Z', 1, '2027-03-15 03:00:00.000000'],
    'a year' => ['2026-03-15 03:00:00Z', '2027-03-15 03:00:00Z', 12, '2028-03-15 03:00:00.000000'],
    'a month into a year from a clamped end' => ['2027-01-31 03:00:00Z', '2027-02-28 03:00:00Z', 12, '2028-02-29 03:00:00.000000'],
    'in UTC whatever the offset given' => ['2027-01-31 03:00:00+07:00', '2027-02-28 03:00:00+07:00', 1, '2027-03-30 20:00:00.000000'],
    'a yearly plan begun on 29 February stays on the 28th once clamped twice' => ['2030-02-28 03:00:00Z', '2031-02-28 03:00:00Z', 12, '2032-02-28 03:00:00.000000'],
]);
