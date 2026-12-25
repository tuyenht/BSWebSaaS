<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Console;

use App\Modules\Shared\Support\SiteTallyFlush;
use App\Modules\Storefront\Support\ContactClickCounter;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Theme\Chrome\FloatingContact;
use App\Modules\Theme\Theming\StorefrontSettings;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns the Valkey-buffered contact button taps (ContactClickCounter) into contact_click_daily rows.
 * SiteTallyFlush runs the buffer (--batch websites at a time, one failing website never stopping the
 * others; its own note says when counts can be lost or written twice); this command writes one website's taps: grouped by
 * the website's calendar day (its own timezone), then added to its rows with ONE upsert inside its
 * tenant context (RLS) — clicks add up, never overwrite. A website's own channel (`c1`, `c2`, …)
 * counts only while the website's floating contact setting still has it; the built-in channels and
 * the "Mua hàng" button always count. Scheduled every five minutes (routes/console.php).
 */
final class FlushContactClicks extends Command
{
    /** Rows per INSERT; a website flushed every five minutes has far fewer. */
    private const int ROWS_PER_INSERT = 1000;

    #[\Override]
    protected $signature = 'contact:flush-clicks {--batch=500 : Websites taken off the dirty set at a time}';

    #[\Override]
    protected $description = 'Flush the Valkey-buffered contact button taps into contact_click_daily';

    public function handle(Tenancy $tenancy, ContactClickCounter $counter, SiteTallyFlush $flush, SiteTime $time, StorefrontSettings $settings): int
    {
        $batch = max(1, is_numeric($this->option('batch')) ? (int) $this->option('batch') : 500);

        ['rows' => $rows, 'sites' => $sites, 'failed' => $failed, 'gone' => $gone] = $flush->run(
            $counter->buffer,
            $batch,
            $this,
            'contact clicks',
            fn (int $siteId, array $counts): int => $tenancy->enter(
                $siteId,
                fn (): int => $this->store($siteId, $counts, $time->zone(), $settings),
            ),
        );

        $this->info("Flushed {$rows} contact click row(s) on {$sites} site(s), {$failed} failed.");
        if ($gone > 0) {
            $this->warn("Dropped the taps of {$gone} site(s) that no longer exist.");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Add a website's buffered taps to its rows: grouped by the website's day, channel and
     * placement, then one upsert (per ROWS_PER_INSERT rows). A field the counter never writes is
     * dropped, and so is a website's own channel its floating contact setting no longer has
     * (logged as a count). Returns how many rows were written.
     *
     * @param  array<string, int>  $counts  buffered field → taps
     */
    private function store(int $siteId, array $counts, string $zone, StorefrontSettings $settings): int
    {
        $saved = self::savedCustomKeys($settings->get('storefront', 'floating_contact'));
        // The memo is keyed by website: a run over thousands of websites must not keep them all.
        $settings->forget();

        /** @var array<string, array{0: string, 1: string, 2: string, 3: int}> $grouped */
        $grouped = [];
        $unsaved = 0;
        foreach ($counts as $field => $count) {
            $tap = ContactClickCounter::parse($field);
            if ($tap === null || $count <= 0) {
                continue;
            }
            if (! ContactClickCounter::isBuiltIn($tap['channel']) && ! isset($saved[$tap['channel']])) {
                $unsaved++;

                continue;
            }
            $day = CarbonImmutable::createFromTimestamp($tap['at'], $zone)->toDateString();
            $key = $day.'|'.$tap['channel'].'|'.$tap['placement'];
            $grouped[$key] = [$day, $tap['channel'], $tap['placement'], ($grouped[$key][3] ?? 0) + $count];
        }
        if ($unsaved > 0) {
            Log::notice('contact clicks: dropped taps on channels the website has not saved', ['site_id' => $siteId, 'fields' => $unsaved]);
        }

        ksort($grouped); // the same row order in every run: two side by side never wait for each other in a circle
        foreach (array_chunk(array_values($grouped), self::ROWS_PER_INSERT) as $chunk) {
            $bindings = [];
            foreach ($chunk as [$day, $channel, $placement, $clicks]) {
                array_push($bindings, $siteId, $day, $channel, $placement, $clicks);
            }
            $values = implode(', ', array_fill(0, count($chunk), '(?, ?::date, ?, ?, ?)'));

            DB::insert(<<<SQL
                insert into contact_click_daily (site_id, day, channel, placement, clicks)
                values {$values}
                on conflict (site_id, day, channel, placement)
                do update set clicks = contact_click_daily.clicks + excluded.clicks, updated_at = now()
                SQL, $bindings);
        }

        return count($grouped);
    }

    /**
     * The website's own channel keys (`c1`, `c2`, …) in its saved floating contact setting
     * (`channels`: a list of {key, on, value, …}, FloatingContact), switched on or not: a channel
     * switched off keeps the taps it had.
     *
     * @return array<string, true>
     */
    private static function savedCustomKeys(mixed $raw): array
    {
        $channels = is_array($raw) && is_array($raw['channels'] ?? null) ? $raw['channels'] : [];
        $keys = [];
        foreach ($channels as $channel) {
            $key = is_array($channel) ? ($channel['key'] ?? null) : null;
            if (is_string($key) && preg_match(FloatingContact::CUSTOM_KEY, $key) === 1) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }
}
