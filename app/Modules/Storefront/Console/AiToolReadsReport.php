<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Console;

use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Markdown\AiToolReads;
use App\Modules\Tenancy\Context\SiteDirectory;
use Illuminate\Console\Command;

/**
 * Prints how often AI tools read the public websites in the last months: per tool and kind of reading, then the
 * websites whose Markdown, link list or llms.txt they read most. Reads the counters only.
 */
final class AiToolReadsReport extends Command
{
    #[\Override]
    protected $signature = 'ai-reads:report
        {--months=3 : How many calendar months back, this one included (at most 13; the websites one by one at most 3)}
        {--sites=20 : How many websites to list a month, those read most first (0 = none)}';

    #[\Override]
    protected $description = 'How often AI tools read the public pages, their Markdown and llms.txt';

    /** The months the numbers per website are sure to be kept for (AiToolReads::KEEP_DAYS_PER_WEBSITE). */
    private const int WEBSITE_MONTHS = 3;

    public function handle(AiToolReads $reads, SiteDirectory $directory): int
    {
        $months = min(13, max(1, Cast::int($this->option('months'), 3)));
        $limit = max(0, Cast::int($this->option('sites'), 20));

        for ($ago = 0; $ago < $months; $ago++) {
            $month = $reads->month($ago);
            $title = substr($month, 4).'/'.substr($month, 0, 4);
            $bots = $reads->byBot($month);
            if ($bots === []) {
                $this->line("{$title}: nothing counted.");

                continue;
            }
            $this->line("{$title}, every website:");
            $this->table(['Tool', 'Page', 'Markdown', 'Links', 'llms.txt'], self::rows($bots));

            $websites = $ago < self::WEBSITE_MONTHS && $limit > 0 ? $reads->byWebsite($month) : [];
            if ($websites !== []) {
                $this->line((count($websites) === 1 ? '1 website' : count($websites).' websites').' had the Markdown, links or llms.txt read; the most read:');
                $listed = array_slice(self::rows($websites), 0, $limit);
                $hosts = $directory->hostsOfMany(array_map(static fn (array $row): int => (int) $row[0], $listed));
                $this->table(['Website', 'Markdown', 'Links', 'llms.txt'], array_map(
                    // the address it is served at; one that is not open by its oldest, one with none left by its number
                    static fn (array $row): array => [$directory->addressInService((int) $row[0])['host'] ?? $hosts[(int) $row[0]][0] ?? 'no. '.$row[0], $row[2], $row[3], $row[4]],
                    $listed,
                ));
            }
        }
        $this->line('A tool is what the request calls itself; anybody can use such a name, and the check of AI crawlers in the admin does so to test a website.');
        $this->line('Only reads that reached the application: copies the edge served by itself are not in these numbers.');

        return self::SUCCESS;
    }

    /**
     * The most read first; at equal numbers by name, so two runs print the same.
     *
     * @param  array<array-key, array<string, int>>  $table
     * @return list<array{string, int, int, int, int}>
     */
    private static function rows(array $table): array
    {
        $rows = [];
        foreach ($table as $name => $kinds) {
            [$page, $markdown, $links, $index] = array_map(static fn (string $kind): int => $kinds[$kind] ?? 0, AiToolReads::KINDS);
            $rows[] = [(string) $name, $page, $markdown, $links, $index];
        }
        usort($rows, static fn (array $a, array $b): int => [$b[1] + $b[2] + $b[3] + $b[4], $a[0]] <=> [$a[1] + $a[2] + $a[3] + $a[4], $b[0]]);

        return $rows;
    }
}
