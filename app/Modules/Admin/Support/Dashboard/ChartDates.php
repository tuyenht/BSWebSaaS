<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use Carbon\CarbonImmutable;

/**
 * The days and months of a chart in the member's language: 24/12/2026 and «tháng 12/2026» (vi),
 * 12/24/2026 and December 2026 (en), 2026/12/24 and 2026年12月 (ja, zh). Pure.
 */
final readonly class ChartDates
{
    private string $language;

    public function __construct(string $locale)
    {
        $this->language = substr($locale, 0, 2);
    }

    /** Under a column: 24/12. */
    public function tick(CarbonImmutable $day): string
    {
        return $day->format($this->language === 'vi' ? 'j/n' : 'n/j');
    }

    public function day(CarbonImmutable $day): string
    {
        return $day->format(match ($this->language) {
            'en' => 'm/d/Y',
            'ja', 'zh' => 'Y/m/d',
            default => 'd/m/Y',
        });
    }

    /** Under a column of a year: Th12. */
    public function monthTick(CarbonImmutable $month): string
    {
        return match ($this->language) {
            'en' => $month->format('M'),
            'ja', 'zh' => $month->month.'月',
            default => 'Th'.$month->month,
        };
    }

    public function month(CarbonImmutable $month): string
    {
        return match ($this->language) {
            'en' => $month->format('F Y'),
            'ja', 'zh' => $month->year.'年'.$month->month.'月',
            default => 'tháng '.$month->month.'/'.$month->year,
        };
    }

    /** 18/12–24/12/2026; the year is said once when both days are in it. */
    public function range(CarbonImmutable $from, CarbonImmutable $to): string
    {
        if ($from->year !== $to->year) {
            return $this->day($from).'–'.$this->day($to);
        }

        return match ($this->language) {
            'en' => $from->format('m/d').'–'.$this->day($to),
            'ja', 'zh' => $this->day($from).'–'.$to->format('m/d'),
            default => $from->format('d/m').'–'.$this->day($to),
        };
    }
}
