<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck\Console;

use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;

/**
 * Prints how the background bot check would have judged the last days, per page and per website: how many
 * form posts and sign-ins were checked, the share a check that refuses would have turned away, and
 * the solving time 95 in 100 stay under. Reads the counters only.
 */
final class BotCheckRatesCommand extends Command
{
    #[\Override]
    protected $signature = 'bot-check:rates
        {--days=7 : How many days back, today included (at most 35)}
        {--sites=50 : How many websites to list, those with the most checks first (0 = none)}';

    #[\Override]
    protected $description = 'How the background bot check would have judged the last days (nobody is refused by it)';

    public function handle(BotCheckCounts $counts): int
    {
        $days = min(BotCheckCounts::KEEP_DAYS, max(1, Cast::int($this->option('days'), 7)));
        $limit = max(0, Cast::int($this->option('sites'), 50));

        $totals = $websites = [];
        for ($ago = 0; $ago < $days; $ago++) {
            $day = $counts->day($ago);
            $this->addUp($totals, $counts->totals($day));
            foreach ($limit > 0 ? $counts->perWebsite($day) : [] as $website => $pages) {
                $websites[$website] ??= [];
                $this->addUp($websites[$website], $pages);
            }
        }

        $rows = $this->rows('all', $totals);
        $perWebsite = [];
        foreach ($websites as $website => $pages) {
            $perWebsite = [...$perWebsite, ...$this->rows((string) $website, $pages)];
        }
        usort($perWebsite, static fn (array $a, array $b): int => $b[3] <=> $a[3]);

        $this->line("Last {$days} days, today included. Sign-ins: only those with a right password.");
        $this->table(
            ['Website', 'Page', 'Issued', 'Checked', 'Would refuse', 'of which still solving', 'Turnstile passed', 'p95 phone', 'p95 desktop'],
            [...$rows, ...array_slice($perWebsite, 0, $limit)],
        );
        foreach ($totals as $page => $numbers) {
            ksort($numbers);
            $this->line($page.': '.implode(' · ', array_map(static fn (string $name, int $n): string => "{$name} {$n}", array_keys($numbers), $numbers)));
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, array<string, int>>  $into
     * @param  array<string, array<string, int>>  $pages
     */
    private function addUp(array &$into, array $pages): void
    {
        foreach ($pages as $page => $numbers) {
            foreach ($numbers as $counter => $number) {
                $into[$page][$counter] = ($into[$page][$counter] ?? 0) + $number;
            }
        }
    }

    /**
     * @param  array<string, array<string, int>>  $pages
     * @return list<array{string, string, int, int, string, string, int, string, string}>
     */
    private function rows(string $website, array $pages): array
    {
        $rows = [];
        foreach ($pages as $page => $numbers) {
            $rates = BotCheckCounts::rates($page, $numbers);
            $rows[] = [
                $website, $page, $numbers['issued'] ?? 0, $rates['checked'],
                $this->share($rates['refused'], $rates['checked']), $this->share($rates['waiting'], $rates['checked']),
                $rates['turnstile'], $this->band($rates['p95']['phone']), $this->band($rates['p95']['desktop']),
            ];
        }

        return $rows;
    }

    private function share(int $part, int $of): string
    {
        return $of === 0 ? '-' : sprintf('%d (%.2f%%)', $part, $part * 100 / $of);
    }

    private function band(?int $band): string
    {
        if ($band === null) {
            return '-';
        }
        $end = BotCheckCounts::BANDS[$band] ?? null;

        return $end === null ? 'over '.(BotCheckCounts::BANDS[count(BotCheckCounts::BANDS) - 1] / 1000).' s' : 'under '.($end / 1000).' s';
    }
}
