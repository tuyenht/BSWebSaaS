<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use Illuminate\Support\Number;

/**
 * The vertical axis of a column chart, as design board 02 draws it: a round top over the highest
 * column, a tick at the top, at half and at zero, and one unit (vi K / Tr / Tỷ, by the language:
 * StatCards::units()) for the axis and every figure on the chart, taken from the top. Under a
 * thousand the three ticks are whole numbers; in a larger unit they are exact, with two decimals at
 * most, and the figures are rounded to one. Pure: no application, no database.
 */
final readonly class ChartScale
{
    /** The height of a column that reaches the top, in pixels (the plot is 180 high: a figure stands above it). */
    public const int HEIGHT = 156;

    /** The least height of a column, so a day with few views, or none, still shows its foot. */
    private const int FOOT = 2;

    /**
     * @param  int  $top  the number at the top of the axis, never 0
     * @param  int  $unit  which unit of the language the chart is written in: 0 none, 1 the smallest (K, 万), and so on
     */
    private function __construct(public int $top, public int $unit, private int $div, private string $sign, private string $locale) {}

    /** The scale for a chart whose highest column is $max (0 and below: an axis of 2, so nothing divides by zero). */
    public static function for(int $max, string $locale): self
    {
        $max = max(1, $max);
        $power = 10 ** (strlen((string) $max) - 1);
        // half steps of the leading digit; whole ones under a hundred, where half the top must stay a whole number
        $step = match ($power) {
            1 => 2,
            10 => 10,
            default => intdiv($power, 2),
        };
        $top = intdiv($max + $step - 1, $step) * $step;

        $units = StatCards::units($locale);
        $rank = count($units);
        foreach ($units as $div => $sign) {
            if ($top >= $div) {
                return new self($top, $rank, $div, $sign, $locale);
            }
            $rank--;
        }

        return new self($top, 0, 1, '', $locale);
    }

    /** A number in the chart's unit («4,4K»); a few views under a large unit read «<0,1K», never 0. */
    public function label(int $n): string
    {
        if ($n <= 0 || $this->unit === 0) {
            return StatCards::full(max(0, $n), $this->locale);
        }
        $short = round($n / $this->div, 1);

        return ($short <= 0.0 ? '<' : '').Number::format(max(0.1, $short), maxPrecision: 1, locale: $this->locale).$this->sign;
    }

    /** An average: under ten with one decimal («1,4»), else like every number of the chart. */
    public function average(float $n): string
    {
        return $n > 0 && $n < 10
            ? (string) Number::format(max(0.1, round($n, 1)), maxPrecision: 1, locale: $this->locale)
            : $this->label((int) round($n));
    }

    /** How high a number stands above zero, in pixels. */
    public function at(int|float $n): int
    {
        return (int) round(max(0, min($n, $this->top)) / $this->top * self::HEIGHT);
    }

    /** The height of a column, in pixels. */
    public function column(int $n): int
    {
        return max(self::FOOT, $this->at($n));
    }

    /**
     * The ticks from the top down, with their height in pixels.
     *
     * @return list<array{at: int, label: string}>
     */
    public function ticks(): array
    {
        return array_map(
            fn (int $n): array => ['at' => $this->at($n), 'label' => $this->unit === 0 || $n === 0
                ? $this->label($n)
                : Number::format($n / $this->div, maxPrecision: 2, locale: $this->locale).$this->sign],
            [$this->top, intdiv($this->top, 2), 0],
        );
    }
}
