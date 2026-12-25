<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Dashboard;

use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Models\PageViewDaily;
use App\Modules\Storefront\Support\PageViewStart;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What «Lượt xem website» reads: the website's views in one range (page_view_daily, by site_id and
 * day), a year summed by calendar month in SQL, the oldest day with a view still kept (the first entry
 * of the (site_id, day) index), and what its first counted day follows from: the moment the installation
 * began to count and the website's creation. One statement. A day or month without a view has no row,
 * so it is not in `views`; whether it was counted is only known from the first counted day.
 */
final readonly class ViewsChart
{
    public function __construct(private CurrentSite $site) {}

    /**
     * @param  CarbonImmutable  $today  the website's own, in its timezone
     * @return array{oldest: string|null, since: string|null, new: bool, pruned: bool, views: array<string, int>} oldest the first day with a view among those kept; since the first counted day; new the first counted day is the website's creation, on the day counting began or later; pruned days counted since then are already removed; views by day (2026-12-24), or by month (2026-12) for a year
     */
    public function read(ViewsRange $range, CarbonImmutable $today): array
    {
        $rows = PageViewDaily::query()
            ->where('day', '>=', $range->from->toDateString())
            ->where('day', '<=', $range->to->toDateString())
            ->selectRaw($range->monthly() ? "to_char(day, 'YYYY-MM') as slot, sum(views) as n" : "to_char(day, 'YYYY-MM-DD') as slot, sum(views) as n")
            ->groupBy('slot')
            ->toBase();
        $oldest = PageViewDaily::query()->where('views', '>', 0)->selectRaw('min(day)')->toBase();
        $created = Site::query()->whereKey($this->site->id())->selectRaw('extract(epoch from created_at)::bigint')->toBase();
        [$start, $startBindings] = PageViewStart::expression();

        $row = (array) DB::selectOne(
            "select (select coalesce(json_object_agg(r.slot, r.n), '{}') from ({$rows->toSql()}) r) as views, ({$oldest->toSql()})::text as oldest, ({$created->toSql()}) as created, ({$start}) as started",
            [...$rows->getBindings(), ...$oldest->getBindings(), ...$created->getBindings(), ...$startBindings],
        );

        $views = [];
        foreach (Cast::arr(json_decode(Cast::string($row['views'] ?? null), true)) as $slot => $n) {
            $views[$slot] = Cast::int($n);
        }
        $first = is_string($row['oldest'] ?? null) ? $row['oldest'] : null;
        $started = PageViewStart::from($row['started'] ?? null);
        $made = is_numeric($row['created'] ?? null) ? CarbonImmutable::createFromTimestampUTC((int) $row['created']) : null;
        $since = self::since($started, $made, $first, $today);

        return [
            'oldest' => $first,
            'since' => $since,
            'new' => self::bornCounted($started, $made, $since, $today),
            'pruned' => $since !== null && $since < $today->subDays(PageViewDaily::KEEP_DAYS - 1)->toDateString(),
            'views' => $views,
        ];
    }

    /** Whether the first counted day is the day the website was created, on the day counting began or later, all on its own calendar. A view older than that day (the website changed its timezone) makes it no. */
    public static function bornCounted(?CarbonImmutable $started, ?CarbonImmutable $created, ?string $since, CarbonImmutable $today): bool
    {
        $day = fn (CarbonImmutable $at): string => $at->setTimezone($today->getTimezone())->toDateString();

        return $started !== null && $created !== null && $day($created) >= $day($started) && $since === $day($created);
    }

    /**
     * The first day the website was counted, on its own calendar: the day the installation began to count
     * or the day the website was created, whichever came later. Never after its oldest day with a view, nor
     * after today (a website moved to a timezone further west may hold a row of its tomorrow). While the
     * start is not written down, the oldest day with a view; null when there is none either.
     */
    public static function since(?CarbonImmutable $started, ?CarbonImmutable $created, ?string $oldest, CarbonImmutable $today): ?string
    {
        $day = fn (CarbonImmutable $at): string => $at->setTimezone($today->getTimezone())->toDateString();
        $days = array_filter([
            $started === null ? null : max($day($started), $created === null ? '' : $day($created)),
            $oldest,
        ]);

        return $days === [] ? null : min([...$days, $today->toDateString()]);
    }
}
