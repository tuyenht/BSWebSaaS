<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use Carbon\CarbonImmutable;

/**
 * «Lượt xem website» ready to draw: a column for every day (or month) of the range, with the axis, the
 * highest column, the average and the total. A column before the website's first counted day is not a 0
 * but «not counted» (pre); the one of today, or of this month, is not over yet (part). The average is of
 * the counted columns that are over, or of the counted ones when none is; a first column counted only
 * in part (the first counted day, or in a year a month counted from some day in its middle) is left
 * out as well, while another whole one is there. Pure.
 */
final readonly class ViewsFigure
{
    /** Up to this many columns each may carry its own figure; with more, only the highest does. */
    public const int FIGURES = 12;

    /**
     * @param  non-empty-list<array{tick: string, name: string, views: int, pre: bool, part: bool}>  $columns
     * @param  int  $highest  which column is the highest (the first of equals)
     * @param  bool  $someBefore  a column lies before the first counted day
     * @param  bool  $allBefore  every column does
     * @param  bool  $unfinished  today's (this month's) counted column is in the range
     * @param  bool  $striped  that column has a view, so its stripes can be seen
     * @param  bool  $leftOut  the average leaves that column out
     * @param  bool  $partlyCounted  the first counted day is in the range and, in a year, not the first of its month
     * @param  bool  $firstLeftOut  the average leaves that day (that month) out
     */
    private function __construct(
        public ChartScale $scale,
        public array $columns,
        public int $highest,
        public float $average,
        public int $total,
        public bool $someBefore,
        public bool $allBefore,
        public bool $unfinished,
        public bool $striped,
        public bool $leftOut,
        public bool $partlyCounted,
        public bool $firstLeftOut,
    ) {}

    /**
     * @param  array<string, int>  $views  ViewsChart::read()'s
     * @param  string|null  $since  the first counted day (2026-12-24)
     * @param  CarbonImmutable  $today  the website's own
     */
    public static function of(ViewsRange $range, array $views, ?string $since, CarbonImmutable $today, string $locale): self
    {
        $dates = new ChartDates($locale);
        $first = $since === null ? '' : substr($since, 0, $range->monthly() ? 7 : 10);
        $now = $range->keyOf($today);
        $columns = [];
        $highest = 0;
        $total = $over = $overTotal = $counted = 0;
        $unfinished = $striped = false;
        $partly = $since !== null && $since >= $range->from->toDateString() && $since <= $range->to->toDateString()
            && ! ($range->monthly() && str_ends_with($since, '-01'));
        $partlyViews = null; // that day's (that month's) views, once it is over
        foreach ($range->columns() as $i => $at) {
            $key = $range->keyOf($at);
            $pre = $key < $first;
            $part = ! $pre && $key === $now;
            $n = $pre ? 0 : ($views[$key] ?? 0);
            $columns[] = [
                'tick' => $range->monthly() ? $dates->monthTick($at) : $dates->tick($at),
                'name' => $range->monthly() ? $dates->month($at) : $dates->day($at),
                'views' => $n,
                'pre' => $pre,
                'part' => $part,
            ];
            $total += $n;
            $counted += $pre ? 0 : 1;
            $unfinished = $unfinished || $part;
            $striped = $striped || ($part && $n > 0);
            if (! $pre && ! $part) {
                $over++;
                $overTotal += $n;
                $partlyViews = $partly && $key === $first ? $n : $partlyViews;
            }
            if ($n > $columns[$highest]['views']) {
                $highest = $i;
            }
        }

        $firstLeftOut = $partlyViews !== null && $over > 1;
        if ($firstLeftOut) {
            $over--;
            $overTotal -= $partlyViews;
        }

        return new self(
            scale: ChartScale::for($columns[$highest]['views'], $locale),
            columns: $columns,
            highest: $highest,
            average: $over > 0 ? $overTotal / $over : ($counted > 0 ? $total / $counted : 0.0),
            total: $total,
            someBefore: $counted < count($columns),
            allBefore: $counted === 0,
            unfinished: $unfinished,
            striped: $striped,
            leftOut: $unfinished && $over > 0,
            partlyCounted: $partly,
            firstLeftOut: $firstLeftOut,
        );
    }

    public function max(): int
    {
        return $this->columns[$this->highest]['views'];
    }
}
