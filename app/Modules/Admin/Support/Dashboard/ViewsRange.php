<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use Carbon\CarbonImmutable;

/**
 * The days «Lượt xem website» shows: the last 7 or 30 days, the twelve calendar months ending with
 * this one, or days the member picked among the last DAYS_BACK. Always counted from the website's own
 * today, which the caller passes; days are dates at midnight UTC, so no clock change moves them.
 * Whatever does not name a range is the last 7 days. Pure.
 */
final readonly class ViewsRange
{
    /** How far back the member may pick, today included. */
    public const int DAYS_BACK = 90;

    /** The ranges of one press; «custom» only comes from pick(). */
    public const array PRESETS = ['7d', '30d', 'year'];

    private function __construct(public string $key, public CarbonImmutable $from, public CarbonImmutable $to) {}

    /** The range a key names; «custom» with days that cannot be shown (any more), and any other key, are the last 7 days. */
    public static function of(string $key, string $from, string $to, CarbonImmutable $today): self
    {
        $today = self::date($today);
        if ($key === 'custom' && self::problem($from, $to, $today) === null) {
            return new self($key, self::parse($from) ?? $today, self::parse($to) ?? $today);
        }

        return match ($key) {
            '30d' => new self($key, $today->subDays(29), $today),
            'year' => new self($key, $today->startOfMonth()->subMonths(11), $today),
            default => new self('7d', $today->subDays(6), $today),
        };
    }

    /**
     * Why two picked days cannot be shown: 'both' one is missing, 'order' the first is after the
     * second, 'window' one is not among the last DAYS_BACK, 'shape' not dates at all (no date field
     * sends that); null when they can.
     *
     * @return 'both'|'order'|'window'|'shape'|null
     */
    public static function problem(string $from, string $to, CarbonImmutable $today): ?string
    {
        if ($from === '' || $to === '') {
            return 'both';
        }
        $a = self::parse($from);
        $b = self::parse($to);

        return match (true) {
            $a === null || $b === null => 'shape',
            $a > $b => 'order',
            $a < self::first($today) || $b > self::date($today) => 'window',
            default => null,
        };
    }

    /** The first day the member may pick. */
    public static function first(CarbonImmutable $today): CarbonImmutable
    {
        return self::date($today)->subDays(self::DAYS_BACK - 1);
    }

    public function monthly(): bool
    {
        return $this->key === 'year';
    }

    /**
     * The first day of each column, oldest first: one per day, or one per month.
     *
     * @return non-empty-list<CarbonImmutable>
     */
    public function columns(): array
    {
        $columns = [$this->from];
        for ($at = $this->next($this->from); $at <= $this->to; $at = $this->next($at)) {
            $columns[] = $at;
        }

        return $columns;
    }

    /** The key of a column in ViewsChart::read(): its day, or its month in a year. */
    public function keyOf(CarbonImmutable $at): string
    {
        return $at->format($this->monthly() ? 'Y-m' : 'Y-m-d');
    }

    private function next(CarbonImmutable $at): CarbonImmutable
    {
        return $this->monthly() ? $at->addMonth() : $at->addDay();
    }

    private static function date(CarbonImmutable $at): CarbonImmutable
    {
        return CarbonImmutable::createMidnightDate($at->year, $at->month, $at->day, 'UTC');
    }

    private static function parse(string $day): ?CarbonImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        return CarbonImmutable::createMidnightDate((int) $m[1], (int) $m[2], (int) $m[3], 'UTC');
    }
}
