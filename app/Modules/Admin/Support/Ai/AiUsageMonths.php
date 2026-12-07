<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Support\Cast;
use Illuminate\Support\Facades\DB;

/**
 * The AI usage log's months (one table per calendar month, UTC), through the functions migration
 * 2108_01_01_000000 created: the app may not create or drop a table itself. An attempt is kept 13
 * months: the running month and the 12 before it, which the database refuses to drop whatever it
 * is asked. Months are written 'YYYY-MM'; the clock is the database's.
 */
final class AiUsageMonths
{
    /** The running month and the KEEP_MONTHS before it are kept (13 months in all). */
    public const int KEEP_MONTHS = 12;

    /** Months ensured ahead of the running one; fewer than WARN_AHEAD ready means writes are at risk. */
    public const int WARN_AHEAD = 2;

    public function ensure(): int
    {
        return Cast::int(DB::scalar('select public.ai_usage_months_ensure()'));
    }

    /** @return list<string> every month that exists, oldest first */
    public function months(): array
    {
        return array_values(array_map(
            fn (mixed $month): string => Cast::string($month),
            DB::table(DB::raw('public.ai_usage_months() as m'))->selectRaw("to_char(m.month, 'YYYY-MM') as month")->pluck('month')->all(),
        ));
    }

    /** How many months in a row are ready after the running one (0 when the running month is missing). */
    public function monthsAhead(): int
    {
        $ready = $this->months();
        $ahead = -1;
        while (in_array(Cast::string(DB::scalar(
            "select to_char(date_trunc('month', now() at time zone 'UTC') + make_interval(months => ?), 'YYYY-MM')",
            [$ahead + 1],
        )), $ready, true)) {
            $ahead++;
        }

        return max(0, $ahead);
    }

    /** @return list<string> the months older than the 13 kept */
    public function expired(): array
    {
        $running = Cast::string(DB::scalar("select to_char(now() at time zone 'UTC', 'YYYY-MM')"));

        return array_values(array_filter($this->months(), fn (string $month): bool => self::isExpired($month, $running)));
    }

    /** Whether a month (YYYY-MM) may go when $running (YYYY-MM) is the running month. */
    public static function isExpired(string $month, string $running): bool
    {
        $index = static fn (string $ym): int => (int) substr($ym, 0, 4) * 12 + (int) substr($ym, 5, 2);

        return $index($running) - $index($month) > self::KEEP_MONTHS;
    }

    /** Drops one month (its own transaction); false when it was gone already. */
    public function drop(string $month): bool
    {
        return DB::transaction(fn (): bool => (bool) DB::scalar('select public.ai_usage_month_drop(?::date)', [$month.'-01']));
    }
}
