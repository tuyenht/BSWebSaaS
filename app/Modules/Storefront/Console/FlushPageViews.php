<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Console;

use App\Modules\Shared\Support\SiteTallyFlush;
use App\Modules\Storefront\Models\PageViewDaily;
use App\Modules\Storefront\Support\PageViewCounter;
use App\Modules\Storefront\Support\PageViewStart;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Turns the Valkey-buffered page views (PageViewCounter) into page_view_daily rows. SiteTallyFlush
 * runs the buffer (--batch websites at a time, nothing lost or written twice, one failing website
 * never stopping the others); this command writes one website's views: summed per calendar day of
 * the website (its own timezone), then added to its rows with ONE upsert inside its tenant context
 * (RLS) — views add up, never overwrite. Scheduled every five minutes (routes/console.php). The first
 * run on an installation also writes down when counting began (PageViewStart), visitors or not.
 *
 * One run at a time: «nothing lost or written twice» holds for a run alone that comes to its end. The
 * schedule keeps to that for 30 minutes, when its overlap lock lapses: a run longer than that can be
 * joined by a second one. Do not start one by hand beside it. Exceptions within one run: killed
 * between the moment it starts to write a website's views and the moment it clears them, it loses that
 * website's views of those minutes unless they were already committed (the next run drops them); a write that
 * fails while Valkey is down as well cannot put its views back, and they are lost; Valkey failing as it
 * hands over or takes back a website's views can lose them the same way; and a
 * connection lost while a website's rows are being committed leaves the outcome unknown: its views go
 * back to the buffer and may then be counted twice.
 */
final class FlushPageViews extends Command
{
    #[\Override]
    protected $signature = 'page-views:flush {--batch=500 : Websites taken off the dirty set at a time}';

    #[\Override]
    protected $description = 'Flush the Valkey-buffered page views into page_view_daily';

    public function handle(Tenancy $tenancy, PageViewCounter $counter, SiteTallyFlush $flush, SiteTime $time): int
    {
        $batch = max(1, is_numeric($this->option('batch')) ? (int) $this->option('batch') : 500);
        PageViewStart::mark();

        ['rows' => $rows, 'sites' => $sites, 'failed' => $failed, 'gone' => $gone] = $flush->run(
            $counter->buffer,
            $batch,
            $this,
            'page views',
            fn (int $siteId, array $counts): int => $tenancy->enter($siteId, function () use ($siteId, $counts, $time): int {
                // The memo is keyed by website: a run over thousands of websites must not keep them
                // all, and the day is filed by the timezone the website has now.
                $time->forget();

                return $this->store($siteId, $counts, $time->zone());
            }),
        );

        $this->info("Flushed {$rows} page view row(s) on {$sites} site(s), {$failed} failed.");
        if ($gone > 0) {
            $this->warn("Dropped the page views of {$gone} site(s) that no longer exist.");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Add a website's buffered views to its rows, one row per day, in one statement: the buffer
     * holds PageViewCounter::FIELD_CAP quarter hours at most, so a few dozen days. A field the
     * counter never writes is dropped. A day's count stops at PageViewDaily::MAX_VIEWS: one past it
     * would fail the statement on every run and hold back the website's later days. Returns how many rows were written.
     *
     * @param  array<int|string, int>  $counts  buffered quarter hour → views (PHP turns a numeric key into an int)
     */
    private function store(int $siteId, array $counts, string $zone): int
    {
        $days = [];
        foreach ($counts as $field => $count) {
            $at = PageViewCounter::slotStart((string) $field);
            if ($at === null || $count <= 0) {
                continue;
            }
            $day = CarbonImmutable::createFromTimestamp($at, $zone)->toDateString();
            $days[$day] = ($days[$day] ?? 0) + $count;
        }
        if ($days === []) {
            return 0;
        }

        ksort($days); // the same row order in every run: two side by side never wait for each other in a circle
        $bindings = [];
        foreach ($days as $day => $views) {
            array_push($bindings, $siteId, $day, min($views, PageViewDaily::MAX_VIEWS));
        }
        $most = PageViewDaily::MAX_VIEWS;
        $values = implode(', ', array_fill(0, count($days), '(?, ?::date, ?)'));

        DB::insert(<<<SQL
            insert into page_view_daily (site_id, day, views)
            values {$values}
            on conflict (site_id, day)
            do update set views = least(page_view_daily.views::bigint + excluded.views, {$most}), updated_at = now()
            SQL, $bindings);

        return count($days);
    }
}
