<?php

declare(strict_types=1);

namespace App\Modules\Shared\Support\BotCheck\Console;

use App\Modules\Shared\Support\BotCheck\BotCheckCounts;
use App\Modules\Shared\Support\BotCheck\BotCheckScope;
use App\Modules\Shared\Support\Cast;
use Illuminate\Console\Command;

/**
 * Prints how the background bot check would have judged the last days, per page and per website: how many
 * form posts and sign-ins were checked, the share a check that refuses would have turned away, and
 * the solving time 95 in 100 stay under, with what the numbers cannot tell. Reads the counters only.
 */
final class BotCheckRatesCommand extends Command
{
    #[\Override]
    protected $signature = 'bot-check:rates
        {--days=7 : How many days back, today included (at most 35; the websites one by one at most 14)}
        {--sites=50 : How many websites to list, those with the most checks first (0 = none)}';

    #[\Override]
    protected $description = 'How the background bot check would have judged the last days (nobody is refused by it)';

    private const array COLUMNS = ['Website', 'Page', 'Issued', 'Asked too often', 'Checked', 'Would refuse', 'Still solving', 'Failed', 'Turnstile passed, would refuse', 'Turnstile refused', 'p95 phone', 'p95 desktop'];

    public function handle(BotCheckCounts $counts): int
    {
        $days = min(BotCheckCounts::KEEP_DAYS, max(1, Cast::int($this->option('days'), 7)));
        $limit = max(0, Cast::int($this->option('sites'), 50));
        $siteDays = $limit > 0 ? min(BotCheckCounts::KEEP_DAYS_PER_WEBSITE, $days) : 0;

        $totals = $websites = [];
        for ($ago = 0; $ago < $days; $ago++) {
            $day = $counts->day($ago);
            $this->addUp($totals, $counts->totals($day));
            foreach ($ago < $siteDays ? $counts->perWebsite($day) : [] as $website => $pages) {
                $websites[$website] ??= [];
                $this->addUp($websites[$website], $pages);
            }
        }

        $perWebsite = [];
        foreach ($websites as $website => $pages) {
            $perWebsite = [...$perWebsite, ...$this->rows((string) $website, $pages)];
        }
        usort($perWebsite, static fn (array $a, array $b): int => $b[4] <=> $a[4]);

        $this->line("Last {$days} days, today included. Sign-ins: only those with a right password.");
        $this->table(self::COLUMNS, $this->rows('all', $totals));
        if ($perWebsite !== []) {
            $this->line($siteDays < $days
                ? "Per website: the last {$siteDays} days only, as they are kept no longer."
                : 'Per website, the same days:');
            $this->table(self::COLUMNS, array_slice($perWebsite, 0, $limit));
        }
        $this->line('Still solving, Failed: parts of «Would refuse»; the browser was not done yet, or got no answer (our address, or a browser that cannot).');
        $this->line('Both, and p95, are what the sender said. Where Turnstile is not asked, do not take them off «Would refuse»: a script can send the same words.');
        $this->line('Issued, Asked too often: the reset page asks for its challenges at the sign-in\'s address, so they are in the sign-in\'s numbers. Asked too often: no challenge was given; on a domain behind its own Cloudflare all visitors share one limit, so one sender can use it up, and everyone after that is in «Failed».');
        $this->line('Turnstile passed, would refuse: of the posts Turnstile passed, those this check would have refused; the forms\' number to decide on. Turnstile refused: posts it turned away itself, not in «Checked». Not counted for sign-in and reset (-).');
        $this->line('Turnstile is asked only on the platform\'s own addresses. On any other domain nothing tells bots from people there: `missing` holds both bots and people whose script did not run.');
        $this->line('p95: solving only; the time to fetch the script, the worker and the challenge comes on top.');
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
     * @return list<array{string, string, int|string, int|string, int, string, string, string, string, int|string, string, string}>
     */
    private function rows(string $website, array $pages): array
    {
        $rows = [];
        foreach ($pages as $page => $numbers) {
            $rates = BotCheckCounts::rates($page, $numbers);
            $byTurnstile = $page === BotCheckScope::Contact->value;
            $rows[] = [
                $website, $page, $page === 'reset' ? '-' : ($numbers['issued'] ?? 0), $page === 'reset' ? '-' : ($numbers['limited'] ?? 0), $rates['checked'],
                $this->share($rates['refused'], $rates['checked']), $this->share($rates['waiting'], $rates['checked']), $this->share($rates['failed'], $rates['checked']),
                $byTurnstile ? $this->share($rates['turnstile_only'], $rates['turnstile_passed']) : '-', $byTurnstile ? $rates['turnstile_refused'] : '-', $this->band($rates['p95']['phone']), $this->band($rates['p95']['desktop']),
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
