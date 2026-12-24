<?php

declare(strict_types=1);

use App\Modules\Admin\Support\Dashboard\ChartScale;
use App\Modules\Admin\Support\Dashboard\ViewsChart;
use App\Modules\Admin\Support\Dashboard\ViewsFigure;
use App\Modules\Admin\Support\Dashboard\ViewsRange;
use Carbon\CarbonImmutable;

/*
 * The drawing of «Lượt xem website» without the application: the axis and its one unit, the days a
 * range covers, the first counted day, and the columns with their highest, average and total.
 */

it('puts a round top over the highest column, with the ticks and every figure in the top\'s unit', function (int $max, string $locale, array $ticks, string $figure, int $unit): void {
    $scale = ChartScale::for($max, $locale);

    expect(array_column($scale->ticks(), 'label'))->toBe($ticks)
        ->and(array_column($scale->ticks(), 'at'))->toBe([156, 78, 0])
        ->and($scale->label($max))->toBe($figure)
        ->and($scale->unit)->toBe($unit)
        ->and($scale->top)->toBeGreaterThanOrEqual($max)
        ->and($scale->column($max))->toBeLessThanOrEqual(156)->toBeGreaterThanOrEqual(2);
})->with([
    'no view at all' => [0, 'vi', ['2', '1', '0'], '0', 0],
    'one' => [1, 'vi', ['2', '1', '0'], '1', 0],
    'three: half the top is whole' => [3, 'vi', ['4', '2', '0'], '3', 0],
    'fourteen' => [14, 'vi', ['20', '10', '0'], '14', 0],
    'a hundred' => [100, 'vi', ['100', '50', '0'], '100', 0],
    '999 stands under a thousand' => [999, 'vi', ['1K', '0,5K', '0'], '1K', 1],
    'a thousand' => [1000, 'vi', ['1K', '0,5K', '0'], '1K', 1],
    '4.420' => [4420, 'vi', ['4,5K', '2,25K', '0'], '4,4K', 1],
    '1.500: half the top is not rounded' => [1500, 'vi', ['1,5K', '0,75K', '0'], '1,5K', 1],
    '45.000 in ten thousands' => [45_000, 'ja', ['4.5万', '2.25万', '0'], '4.5万', 1],
    '1.5 million' => [1_500_000, 'vi', ['1,5Tr', '0,75Tr', '0'], '1,5Tr', 2],
    '2 billion' => [2_000_000_000, 'vi', ['2Tỷ', '1Tỷ', '0'], '2Tỷ', 3],
    'English' => [1_500_000, 'en', ['1.5M', '0.75M', '0'], '1.5M', 2],
    'Japanese counts in ten thousands' => [4420, 'ja', ['4,500', '2,250', '0'], '4,420', 0],
    'Chinese' => [2_000_000_000, 'zh', ['20亿', '10亿', '0'], '20亿', 2],
]);

it('never writes a column with views as nothing, nor draws an empty one higher than its foot', function (): void {
    $scale = ChartScale::for(2_000_000, 'vi');

    expect($scale->label(40))->toBe('<0,1Tr')
        ->and($scale->label(0))->toBe('0')
        ->and($scale->column(40))->toBe(2)
        ->and($scale->column(0))->toBe(2)
        ->and($scale->at(1_000_000))->toBe(78);
});

/** 1 January 2027, half past midnight in Hà Nội (still 31 December in UTC). */
function viewsToday(): CarbonImmutable
{
    return CarbonImmutable::parse('2027-01-01 00:30', 'Asia/Ho_Chi_Minh');
}

it('counts a range from the website\'s own today', function (string $key, string $from, int $columns): void {
    $range = ViewsRange::of($key, '', '', viewsToday());

    expect([$range->from->toDateString(), $range->to->toDateString()])->toBe([$from, '2027-01-01'])
        ->and($range->columns())->toHaveCount($columns);
})->with([
    ['7d', '2026-12-26', 7],
    ['30d', '2026-12-03', 30],
    ['year', '2026-02-01', 12],
    'days that were never picked' => ['custom', '2026-12-26', 7],
    'no such range' => ['99y', '2026-12-26', 7],
]);

it('shows picked days only among the last 90, the first before the second', function (string $from, string $to, ?string $problem): void {
    $range = ViewsRange::of('custom', $from, $to, viewsToday());

    expect(ViewsRange::problem($from, $to, viewsToday()))->toBe($problem)
        ->and($range->key)->toBe($problem === null ? 'custom' : '7d');
    if ($problem === null) {
        expect([$range->from->toDateString(), $range->to->toDateString()])->toBe([$from, $to]);
    }
})->with([
    'the whole window' => ['2026-10-04', '2027-01-01', null],
    'one day' => ['2026-12-31', '2026-12-31', null],
    'a day too early' => ['2026-10-03', '2027-01-01', 'window'],
    'tomorrow' => ['2026-12-31', '2027-01-02', 'window'],
    'the wrong way round' => ['2026-12-31', '2026-12-30', 'order'],
    'a missing day' => ['2026-12-31', '', 'both'],
    'a day that does not exist' => ['2026-11-31', '2026-12-30', 'shape'],
    'no day at all' => ["2026-12-30\n", '2026-12-31', 'shape'],
    'words' => ['yesterday', 'today', 'shape'],
]);

it('fills the days without a view with 0 and sums up the range, today apart from the average', function (): void {
    $range = ViewsRange::of('7d', '', '', viewsToday());
    $figure = ViewsFigure::of($range, ['2026-12-31' => 90, '2027-01-01' => 90, '2026-12-27' => 5, '2020-01-01' => 999], '2020-01-01', viewsToday(), 'vi');

    expect(array_column($figure->columns, 'views'))->toBe([0, 5, 0, 0, 0, 90, 90])
        ->and(array_column($figure->columns, 'tick'))->toBe(['26/12', '27/12', '28/12', '29/12', '30/12', '31/12', '1/1'])
        ->and([$figure->highest, $figure->max(), $figure->average, $figure->total])->toBe([5, 90, 95 / 6, 185])
        ->and(array_column($figure->columns, 'part'))->toBe([false, false, false, false, false, false, true])
        ->and([$figure->unfinished, $figure->leftOut, $figure->someBefore, $figure->allBefore])->toBe([true, true, false, false])
        ->and($figure->columns[5]['name'])->toBe('31/12/2026');
});

it('names the months of a year that crosses into the next, in each language', function (string $locale, string $first, string $last, string $name): void {
    $figure = ViewsFigure::of(ViewsRange::of('year', '', '', viewsToday()), ['2026-02' => 7, '2027-01' => 1], '2026-01-31', viewsToday(), $locale);

    expect([$figure->columns[0]['tick'], $figure->columns[11]['tick'], $figure->columns[0]['name']])->toBe([$first, $last, $name])
        ->and([$figure->columns[0]['views'], $figure->columns[11]['views'], $figure->total])->toBe([7, 1, 8]);
})->with([
    ['vi', 'Th2', 'Th1', 'tháng 2/2026'],
    ['en', 'Feb', 'Jan', 'February 2026'],
    ['ja', '2月', '1月', '2026年2月'],
    ['zh', '2月', '1月', '2026年2月'],
]);

it('keeps the average and the axis sound when every day of the range is 0', function (): void {
    $figure = ViewsFigure::of(ViewsRange::of('30d', '', '', viewsToday()), [], '2026-01-01', viewsToday(), 'vi');

    expect([$figure->max(), $figure->average, $figure->total, $figure->highest])->toBe([0, 0.0, 0, 0])
        ->and($figure->scale->column(0))->toBe(2);
});

it('writes an average under ten with one decimal of the language, and any other like the chart', function (): void {
    expect(ChartScale::for(3, 'vi')->average(8 / 6))->toBe('1,3')
        ->and(ChartScale::for(3, 'en')->average(8 / 6))->toBe('1.3')
        ->and(ChartScale::for(3, 'vi')->average(2.0))->toBe('2')
        ->and(ChartScale::for(3, 'vi')->average(0.03))->toBe('0,1')
        ->and(ChartScale::for(3, 'vi')->average(0.0))->toBe('0')
        ->and(ChartScale::for(90, 'vi')->average(26.4))->toBe('26')
        ->and(ChartScale::for(4420, 'vi')->average(3310.0))->toBe('3,3K')
        ->and(ChartScale::for(4420, 'vi')->average(4.0))->toBe('4');
});

it('counts the days before the first counted one neither as 0 nor in the average', function (): void {
    $of = fn (string $key, string $since, array $views): ViewsFigure => ViewsFigure::of(ViewsRange::of($key, '2026-12-01', '2026-12-05', viewsToday()), $views, $since, viewsToday(), 'vi');

    // counting began on 30 December: that day is not a whole one and 1 January is not over, so 31 December is the average
    $some = $of('7d', '2026-12-30', ['2026-12-31' => 5, '2027-01-01' => 1]);
    expect(array_column($some->columns, 'pre'))->toBe([true, true, true, true, false, false, false])
        ->and([$some->average, $some->total, $some->highest, $some->someBefore, $some->allBefore])->toBe([5.0, 6, 5, true, false]);

    // a month is counted from the month of the first day
    expect(array_column($of('year', '2026-11-20', ['2026-11' => 3])->columns, 'pre'))->toBe([...array_fill(0, 9, true), false, false, false]);

    $none = $of('custom', '2026-12-06', []);
    expect([$none->allBefore, $none->average, $none->unfinished])->toBe([true, 0.0, false]);

    // counting began today: today is all there is, so the average is of it and does not claim to leave it out
    $new = $of('7d', '2027-01-01', ['2027-01-01' => 4]);
    expect([$new->average, $new->unfinished, $new->leftOut])->toBe([4.0, true, false]);
});

it('counts from the later of the day counting began and the day the website was created, on the website\'s calendar', function (?string $started, ?string $created, ?string $oldest, ?string $since): void {
    $at = fn (?string $utc): ?CarbonImmutable => $utc === null ? null : CarbonImmutable::parse($utc, 'UTC');

    // the website's today is 1 January 2027, still 31 December in UTC
    expect(ViewsChart::since($at($started), $at($created), $oldest, viewsToday()))->toBe($since);
})->with([
    'an older website, its first visitor days later' => ['2026-12-24 05:00', '2026-03-01 05:00', '2026-12-30', '2026-12-24'],
    'a website created after counting began' => ['2026-12-24 05:00', '2026-12-28 05:00', '2026-12-30', '2026-12-28'],
    'both days are the website\'s own, past its midnight' => ['2026-12-23 17:30', '2026-12-01 05:00', null, '2026-12-24'],
    'no visitor yet' => ['2026-12-24 05:00', '2026-12-28 05:00', null, '2026-12-28'],
    'a view from before the start was written down' => ['2026-12-24 05:00', '2026-03-01 05:00', '2026-12-23', '2026-12-23'],
    'the start is not written down' => [null, '2026-03-01 05:00', '2026-12-30', '2026-12-30'],
    'nothing is known' => [null, '2026-03-01 05:00', null, null],
    'a row of the website\'s tomorrow' => [null, null, '2027-01-02', '2027-01-01'],
    'a start after today' => ['2027-01-05 05:00', '2026-03-01 05:00', null, '2027-01-01'],
]);

it('leaves a month counted from its middle out of the average once a whole month is there', function (): void {
    $of = fn (string $since, array $views, string $today): ViewsFigure => ViewsFigure::of(ViewsRange::of('year', '', '', CarbonImmutable::parse($today)), $views, $since, CarbonImmutable::parse($today), 'vi');
    $facts = fn (ViewsFigure $f): array => [$f->average, $f->partlyCounted, $f->firstLeftOut, $f->leftOut, $f->someBefore];

    // counting began on 24 December: January is the one whole month
    expect($facts($of('2026-12-24', ['2026-12' => 800, '2027-01' => 3100, '2027-02' => 1000], '2027-02-10')))->toBe([3100.0, true, true, true, true])
        // no whole month yet: December is all there is to go by, and still said to be counted from the 24th
        ->and($facts($of('2026-12-24', ['2026-12' => 800, '2027-01' => 900], '2027-01-10')))->toBe([800.0, true, false, true, true])
        // still December: the month is this one
        ->and($facts($of('2026-12-24', ['2026-12' => 800], '2026-12-31')))->toBe([800.0, true, false, false, true])
        // the first of the twelve months: no column stands before it
        ->and($facts($of('2026-12-24', ['2026-12' => 800, '2027-01' => 3100], '2027-11-10')))->toBe([310.0, true, true, true, false])
        // from the 1st on, and from before the range, the first month is whole
        ->and($facts($of('2026-12-01', ['2026-12' => 800, '2027-01' => 3100], '2027-02-10')))->toBe([1950.0, false, false, true, true])
        ->and($facts($of('2026-11-20', ['2026-12' => 800], '2027-11-10')))->toBe([800 / 11, false, false, true, false]);

});

it('leaves the first counted day of a range of days out of the average once a whole day is there', function (string $from, string $to, string $since, array $views, array $facts): void {
    $figure = ViewsFigure::of(ViewsRange::of('custom', $from, $to, viewsToday()), $views, $since, viewsToday(), 'vi');

    expect([$figure->average, $figure->partlyCounted, $figure->firstLeftOut])->toBe($facts);
})->with([
    'a whole day and today' => ['2026-12-26', '2027-01-01', '2026-12-30', ['2026-12-30' => 100, '2026-12-31' => 500], [500.0, true, true]],
    'a range that ends before today' => ['2026-12-20', '2026-12-31', '2026-12-30', ['2026-12-30' => 100, '2026-12-31' => 500], [500.0, true, true]],
    'the first column of the range' => ['2026-12-30', '2026-12-31', '2026-12-30', ['2026-12-30' => 100, '2026-12-31' => 500], [500.0, true, true]],
    'no whole day yet' => ['2026-12-26', '2027-01-01', '2026-12-31', ['2026-12-31' => 100, '2027-01-01' => 4], [100.0, true, false]],
    'the only day' => ['2026-12-30', '2026-12-30', '2026-12-30', ['2026-12-30' => 100], [100.0, true, false]],
    'counted before the range' => ['2026-12-30', '2026-12-31', '2026-12-29', ['2026-12-30' => 100, '2026-12-31' => 500], [300.0, false, false]],
    'counted after the range' => ['2026-12-20', '2026-12-21', '2026-12-30', [], [0.0, false, false]],
]);

it('knows a website created on the day counting began or later from one that was there before', function (?string $started, ?string $created, ?string $oldest, bool $new): void {
    $at = fn (?string $utc): ?CarbonImmutable => $utc === null ? null : CarbonImmutable::parse($utc, 'UTC');

    $since = ViewsChart::since($at($started), $at($created), $oldest, viewsToday());

    expect(ViewsChart::bornCounted($at($started), $at($created), $since, viewsToday()))->toBe($new);
})->with([
    'created days later' => ['2026-12-24 05:00', '2026-12-28 17:30', '2026-12-29', true],
    'a view older than the creation, after a change of timezone' => ['2026-12-24 05:00', '2026-12-28 17:30', '2026-12-28', false],
    'created hours before counting began, the same day' => ['2026-12-24 05:00', '2026-12-24 02:00', null, true],
    'the same day on the website\'s calendar only' => ['2026-12-24 05:00', '2026-12-23 18:00', '2026-12-24', true],
    'the day before on the website\'s calendar' => ['2026-12-24 05:00', '2026-12-23 16:00', null, false],
    'there long before counting began' => ['2026-12-24 05:00', '2026-03-01 05:00', null, false],
    'the start is not written down' => [null, '2026-12-28 05:00', '2026-12-28', false],
]);

it('knows whether the column of today can show its stripes', function (array $views, bool $striped): void {
    $figure = ViewsFigure::of(ViewsRange::of('7d', '', '', viewsToday()), $views, '2026-01-01', viewsToday(), 'vi');

    expect([$figure->unfinished, $figure->striped])->toBe([true, $striped]);
})->with([
    'no view today' => [['2026-12-31' => 5], false],
    'a view today' => [['2026-12-31' => 5, '2027-01-01' => 1], true],
]);
