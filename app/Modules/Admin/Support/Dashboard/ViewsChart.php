<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Models\PageViewDaily;
use Illuminate\Support\Facades\DB;

/**
 * What «Lượt xem website» reads: the website's views in one range (page_view_daily, by site_id and
 * day), a year summed by calendar month in SQL, whether the website ever had a view, and its first
 * counted day: the oldest row it has, the first entry of the (site_id, day) index. One statement; a day
 * or month without a row is not in it. Rows older than PageViewDaily::KEEP_DAYS are removed, which is
 * more than any range goes back, so the oldest row of an old website never falls inside a range.
 */
final class ViewsChart
{
    /**
     * @return array{ever: bool, since: string|null, views: array<string, int>} since the first counted day; views by day (2026-12-24), or by month (2026-12) for a year
     */
    public function read(ViewsRange $range): array
    {
        $rows = PageViewDaily::query()
            ->where('day', '>=', $range->from->toDateString())
            ->where('day', '<=', $range->to->toDateString())
            ->selectRaw($range->monthly() ? "to_char(day, 'YYYY-MM') as slot, sum(views) as n" : "to_char(day, 'YYYY-MM-DD') as slot, sum(views) as n")
            ->groupBy('slot')
            ->toBase();
        $ever = PageViewDaily::query()->where('views', '>', 0)->selectRaw('1')->toBase();
        $since = PageViewDaily::query()->selectRaw('min(day)')->toBase();

        $row = (array) DB::selectOne(
            "select (select coalesce(json_object_agg(r.slot, r.n), '{}') from ({$rows->toSql()}) r) as views, exists({$ever->toSql()})::int as ever, ({$since->toSql()})::text as since",
            [...$rows->getBindings(), ...$ever->getBindings(), ...$since->getBindings()],
        );

        $views = [];
        foreach (Cast::arr(json_decode(Cast::string($row['views'] ?? null), true)) as $slot => $n) {
            $views[$slot] = Cast::int($n);
        }

        return [
            'ever' => Cast::int($row['ever'] ?? 0) === 1,
            'since' => is_string($row['since'] ?? null) ? $row['since'] : null,
            'views' => $views,
        ];
    }
}
